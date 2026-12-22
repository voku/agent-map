<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Search\ChunkExtractor;
use voku\AgentMap\Search\HybridSearch;
use voku\AgentMap\Search\SearchIndexStore;
use voku\AgentMap\Search\SearchReadinessInspector;

/**
 * `related` and `search` answer from the symbols file, and `search` only reads its database.
 *
 * Decoding the relations is most of the time and memory of a read on a large map. Taking the
 * relations file away is the check: it does not depend on how fast the machine is.
 */
final class RelationFreeReadCommandTest extends TestCase
{
    private string $root;

    private string $mapFile = 'map.json';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-relation-free-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        foreach (['A', 'B', 'C'] as $name) {
            $this->writeClass($name);
        }
        file_put_contents($this->root . '/cases.json', json_encode(['cases' => [
            ['id' => 'one', 'category' => 'exact', 'query' => 'retry upload', 'expected' => ['method:Demo\\A::attempt']],
        ]], JSON_THROW_ON_ERROR));
        [$exit] = $this->cli(['build', '--paths=src', '--out=' . $this->map(), '--backend=structural']);
        self::assertSame(0, $exit);
    }

    protected function tearDown(): void
    {
        IndexReader::clearCache();
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function relationFreeCommands(): iterable
    {
        yield 'related' => [['related', 'Demo\\A']];
        yield 'search' => [['search', 'retry upload', '--format=json']];
        yield 'search benchmark' => [['search', 'benchmark', '--format=json', '--cases=cases.json']];
    }

    /** @param list<string> $command */
    #[DataProvider('relationFreeCommands')]
    public function testTheAnswerNeedsNoRelationsFile(array $command): void
    {
        if ($command[0] === 'search') {
            $this->buildSearchIndex();
            $command[] = '--database=' . $this->database();
        }
        $command[] = '--index=' . $this->map();
        [$exit, $expected] = $this->cli($command);
        self::assertSame(0, $exit);
        self::assertNotSame('', $expected);

        unlink(MapArtifactPaths::relationsFileFor($this->map()));
        IndexReader::clearCache();

        self::assertSame([0, $expected], $this->cli($command));
    }

    public function testRelatedStillRepairsAStaleMap(): void
    {
        $this->writeClass('A', 'added');

        [$exit, $output] = $this->cli(['related', 'Demo\\A', '--index=' . $this->map(), '--backend=structural']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('added', $output);
        // The repair publishes the whole map, relations included.
        self::assertSame([], (new IndexReader())->read($this->map())->staleEntries());
    }

    public function testSearchRefusesAMissingIndexInsteadOfCreatingAnEmptyOne(): void
    {
        $this->requireFts5();

        [$exit, $output, $error] = $this->process(['search', 'retry', '--index=' . $this->map(), '--database=' . $this->database()]);

        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertStringContainsString($this->searchIndexCommand('build', $this->database()), $error);
        self::assertFileDoesNotExist($this->database());
    }

    public function testSearchAnswersWhileAnotherProcessWritesTheIndex(): void
    {
        $this->buildSearchIndex();
        $writer = new PDO('sqlite:' . $this->database(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $writer->exec('BEGIN IMMEDIATE');
        try {
            [$exit, $output] = $this->cli(['search', 'retry upload', '--index=' . $this->map(), '--database=' . $this->database()]);
        } finally {
            $writer->exec('ROLLBACK');
        }

        self::assertSame(0, $exit);
        self::assertStringContainsString('src/A.php', $output);
    }

    public function testAnInterruptedWriteAsksForARefreshThatRepairsTheIndex(): void
    {
        $this->buildSearchIndex();
        // Copying the files in the middle of a large transaction gives what a killed writer leaves.
        $copy = $this->root . '/interrupted.sqlite';
        $writer = new PDO('sqlite:' . $this->database(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $writer->exec('PRAGMA cache_size = 1');
        $writer->exec('BEGIN IMMEDIATE');
        $writer->exec("INSERT INTO search_meta VALUES ('filler', hex(zeroblob(500000)))");
        copy($this->database(), $copy);
        copy($this->database() . '-journal', $copy . '-journal');
        $writer->exec('ROLLBACK');

        $search = ['search', 'retry upload', '--index=' . $this->map(), '--database=' . $copy];
        [$exit, , $error] = $this->process($search);
        self::assertSame(1, $exit);
        self::assertStringContainsString('was interrupted', $error);
        // The default database is another file: without its path the advice would repair the wrong index.
        self::assertStringContainsString($this->searchIndexCommand('refresh', $copy), $error);

        self::assertSame(0, $this->cli(['search-index', 'refresh', '--index=' . $this->map(), '--database=' . $copy])[0]);
        [$exit, $output] = $this->cli($search);
        self::assertSame(0, $exit);
        self::assertStringContainsString('src/A.php', $output);
    }

    public function testEqualRankedHitsKeepTheirOrderAfterARefresh(): void
    {
        $this->buildSearchIndex();
        $before = $this->rankedFiles();
        self::assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $before);

        // The refresh replaces the chunks of A, which moves them behind B and C in the table.
        $this->writeClass('A', 'other');
        self::assertSame(0, $this->cli(['build', '--paths=src', '--out=' . $this->map(), '--backend=structural'])[0]);
        self::assertSame(0, $this->cli(['search-index', 'refresh', '--index=' . $this->map(), '--database=' . $this->database()])[0]);
        $this->writeClass('A');
        self::assertSame(0, $this->cli(['build', '--paths=src', '--out=' . $this->map(), '--backend=structural'])[0]);
        self::assertSame(0, $this->cli(['search-index', 'refresh', '--index=' . $this->map(), '--database=' . $this->database()])[0]);

        self::assertSame($before, $this->rankedFiles());
    }

    public function testAReadOnlyIndexStillAnswersSemanticSearch(): void
    {
        $this->buildSearchIndex();
        $store = SearchIndexStore::openReadOnly($this->database());
        if (!$store->enableVectorSupport() || $store->vectorCount() === 0) {
            self::markTestSkipped('This runtime has no usable sqlite-vec, so no vectors were written.');
        }

        $result = (new HybridSearch(embeddings: $store->semanticProvider()))
            ->search((new IndexReader())->readSections($this->map(), ['files']), $store, 'retry upload', 3);

        self::assertFalse($result['degraded']);
        self::assertSame('structural+lexical+semantic', $result['effective_mode']);
    }

    #[DataProvider('mapFormats')]
    public function testTheSearchIndexIsBuiltWithoutTheRelationsFile(string $format): void
    {
        $this->mapFile = 'other-map.' . $format;
        self::assertSame(0, $this->cli(['build', '--paths=src', '--out=' . $this->map(), '--format=' . $format, '--backend=structural'])[0]);
        $this->buildSearchIndex();
        $expected = SearchIndexStore::openReadOnly($this->database())->allChunkContents();
        self::assertNotSame([], $expected);

        // A map whose relations file is broken must not block the refresh that `search` asks for.
        unlink($this->database());
        unlink(MapArtifactPaths::relationsFileFor($this->map()));
        IndexReader::clearCache();
        $this->buildSearchIndex();

        self::assertSame($expected, SearchIndexStore::openReadOnly($this->database())->allChunkContents());
        self::assertSame(0, $this->cli(['search-index', 'refresh', '--index=' . $this->map(), '--database=' . $this->database()])[0]);
        self::assertSame(0, $this->cli(['search-index', 'doctor', '--index=' . $this->map(), '--database=' . $this->database()])[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function mapFormats(): iterable
    {
        yield 'JSON' => ['json'];
        yield 'TOON' => ['toon'];
    }

    public function testARefreshEmbedsTheChunksAnInterruptedOneLeftWithoutVectors(): void
    {
        $this->buildSearchIndex();
        $store = new SearchIndexStore($this->database());
        if (!$store->enableVectorSupport() || $store->vectorCount() === 0) {
            self::markTestSkipped('This runtime has no usable sqlite-vec, so no vectors were written.');
        }
        // The process ends after it committed the new rows and before it embedded them.
        $store->replaceChunks((new ChunkExtractor())->extract((new IndexReader())->read($this->map()), ['src/A.php']), ['src/A.php']);
        self::assertSame(['src/A.php'], $store->pathsMissingVectors());

        self::assertSame(0, $this->cli(['search-index', 'refresh', '--index=' . $this->map(), '--database=' . $this->database()])[0]);

        self::assertSame([], $store->pathsMissingVectors());
    }

    public function testDoctorDoesNotCallTwoUnknownSnapshotsAMatch(): void
    {
        // A map without a fingerprint, as versions before the fingerprint wrote it.
        $map = json_decode((string) file_get_contents($this->map()), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($map);
        unset($map['fingerprint']);
        file_put_contents($this->map(), json_encode($map, JSON_THROW_ON_ERROR));
        IndexReader::clearCache();
        $this->buildSearchIndex();
        $doctor = ['search-index', 'doctor', '--index=' . $this->map(), '--database=' . $this->database()];
        self::assertSame(0, $this->cli($doctor)[0]);

        // An interrupted prune changed the rows, and no snapshot was recorded for them.
        (new SearchIndexStore($this->database()))->pruneMissingPaths(['src/A.php', 'src/B.php']);

        [$exit, $output] = $this->cli($doctor);
        self::assertSame(1, $exit);
        self::assertStringContainsString('[FAIL] map snapshot differs from search index', $output);
    }

    private function searchIndexCommand(string $operation, string $database): string
    {
        return SearchReadinessInspector::recoveryCommand($operation, (new IndexReader())->read($this->map()), $this->map(), $database);
    }

    /** @return list<string> */
    private function rankedFiles(): array
    {
        return array_column(SearchIndexStore::openReadOnly($this->database())->searchLexical('retry upload', 3), 'file_path');
    }

    private function buildSearchIndex(): void
    {
        $this->requireFts5();
        self::assertSame(0, $this->cli(['search-index', 'build', '--index=' . $this->map(), '--database=' . $this->database()])[0]);
    }

    private function requireFts5(): void
    {
        if (!SearchIndexStore::supportsFts5()) {
            self::markTestSkipped('This PHP build has no SQLite FTS5; the derived index is optional by design.');
        }
    }

    private function writeClass(string $name, string $method = 'attempt'): void
    {
        file_put_contents(
            $this->root . '/src/' . $name . '.php',
            "<?php\n\nnamespace Demo;\n\nfinal class {$name}\n{\n    public function {$method}(): void\n    {\n        // retry the upload\n    }\n}\n",
        );
    }

    private function map(): string
    {
        return $this->root . '/' . $this->mapFile;
    }

    private function database(): string
    {
        return $this->root . '/search.sqlite';
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} exit code, output, errors
     */
    private function process(array $arguments): array
    {
        $process = proc_open(
            [\PHP_BINARY, dirname(__DIR__) . '/bin/agent-map', ...$arguments, '--root=' . $this->root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $error];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function cli(array $arguments): array
    {
        ob_start();
        try {
            $exit = (new AgentMapApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);
        } catch (RuntimeException $exception) {
            return [1, $exception->getMessage()];
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }
}
