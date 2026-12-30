<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Search\ChunkInputs;
use voku\AgentMap\Search\HybridSearch;
use voku\AgentMap\Search\SearchIndexStore;
use voku\AgentMap\Search\SearchMaintenanceRequest;
use voku\AgentMap\Search\SearchMaintenanceResult;
use voku\AgentMap\Search\SearchMaintenanceService;
use voku\AgentMap\Search\SearchReadiness;
use voku\AgentMap\Search\SearchReadinessInspector;
use voku\AgentMap\Search\SearchVectorSync;

/**
 * A chunk holds signatures of the map. These can change although the file does not: PHPStan resolves types from other
 * files, and another version of agent-map can describe or cut the same source differently.
 */
final class SearchIndexOfOtherInputsTest extends TestCase
{
    private string $root;

    private MapArtifactPaths $artifacts;

    protected function setUp(): void
    {
        if (!SearchIndexStore::supportsFts5()) {
            self::markTestSkipped('This PHP build has no SQLite FTS5; the derived index is optional by design.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-search-inputs-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        $this->artifacts = MapArtifactPaths::forProject($this->root, '.agent-map');
        $this->writeRowType('array{id: int}');
        file_put_contents($this->root . '/src/Reader.php', <<<'PHP'
            <?php
            namespace App;
            /** @phpstan-import-type Row from Types */
            final class Reader
            {
                /** @return Row */
                public function read() { return []; }
            }
            PHP);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testATypeFromAnotherFileReachesTheSearchIndex(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('PHPStan is not installed.');
        }
        $this->agentMap(['build', '--paths=src']);
        $this->agentMap(['search-index', 'build']);
        self::assertSame('public read(): array{id: int}', $this->indexedSignature());

        $this->writeRowType('array{id: int, name: string}');
        $this->agentMap(['refresh']);
        $this->agentMap(['search-index', 'refresh']);

        self::assertSame('public read(): array{id: int, name: string}', $this->indexedSignature());
    }

    public function testChangedSignaturesOfAnUnchangedFileMakeTheIndexStale(): void
    {
        $map = $this->map();
        $this->index($map);
        self::assertSame('ready', $this->readiness($map)->state);

        $changed = $this->withReturnType($map, 'src/Reader.php', 'list<Row>');
        self::assertSame($map->fingerprint?->sourceDigest, $changed->fingerprint?->sourceDigest, 'Fixture precondition: no source changed.');

        $readiness = $this->readiness($changed);
        self::assertSame(['stale', 'chunk_inputs_mismatch'], [$readiness->state, $readiness->reason]);
        self::assertStringContainsString('search-index refresh', (string) $readiness->recoveryCommand);
        $result = (new HybridSearch())->search($changed, SearchIndexStore::openReadOnly($this->artifacts->searchDatabase()), 'reader', 5);
        self::assertNotSame($result['map_snapshot'], $result['search_index_snapshot']);

        self::assertSame('refreshed', $this->refresh($changed)->state);
        self::assertSame('public read(): list<Row>', $this->indexedSignature());
        self::assertSame('ready', $this->readiness($changed)->state);
        self::assertSame('current', $this->refresh($changed)->state);
    }

    /** A vector is made from the signature too, so a renewed row must not take the cached vector of its body. */
    public function testAChangedSignatureIsEmbeddedAnew(): void
    {
        $store = new SearchIndexStore($this->artifacts->searchDatabase());
        if (!$store->enableVectorSupport()) {
            self::markTestSkipped('sqlite-vec is not loadable here.');
        }
        $map = $this->map();
        self::assertSame('refreshed', $this->refresh($map)->state);
        SearchVectorSync::sync($store, null, null);

        self::assertSame('refreshed', $this->refresh($this->withReturnType($map, 'src/Reader.php', 'list<Row>'))->state);

        $provider = $store->semanticProvider();
        self::assertNotNull($provider);
        $rows = $store->chunkContentsForPaths(['src/Reader.php']);
        self::assertNotSame([], $rows);
        foreach ($rows as $row) {
            $hits = $store->searchSemantic($provider->embedQuery($row['content']), $provider->model(), $store->vectorCount());
            $distances = array_column($hits, 'distance', 'chunk_id');
            self::assertArrayHasKey($row['chunk_id'], $distances);
            self::assertEqualsWithDelta(0.0, $distances[$row['chunk_id']], 0.0001, $row['chunk_id']);
        }
    }

    public function testARefreshRewritesOnlyTheFilesWhoseInputsChanged(): void
    {
        $map = $this->map();
        $this->index($map);
        $this->markRows();

        $this->refresh($this->withReturnType($map, 'src/Reader.php', 'list<Row>'));

        self::assertSame(['src/Types.php'], $this->filesWithMarkedRows());
    }

    public function testAnIndexOfOtherChunkCodeIsRewritten(): void
    {
        $map = $this->map();
        $code = new ReflectionProperty(ChunkInputs::class, 'code');
        $code->setValue(null, 'sha256:other');
        try {
            $this->index($map);
            self::assertSame('ready', $this->readiness($map)->state);
        } finally {
            $code->setValue(null, null);
        }
        $this->markRows();

        self::assertSame('chunk_inputs_mismatch', $this->readiness($map)->reason);
        self::assertSame('refreshed', $this->refresh($map)->state);
        self::assertSame('ready', $this->readiness($map)->state);
        self::assertSame([], $this->filesWithMarkedRows());
    }

    public function testAFileWithoutAChunkDoesNotKeepTheIndexFromBeingUpToDate(): void
    {
        touch($this->root . '/src/Empty.php');
        $map = $this->map();
        (new IndexWriter())->write($map, $this->artifacts->indexJson());

        $this->index($map);

        self::assertSame('current', $this->refresh($map)->state);
        self::assertStringContainsString('up to date', $this->agentMap(['search-index', 'refresh']));
    }

    /** A host refreshes the search index with the map it has just built; later commands read that map from disk. */
    public function testTheBuiltMapAndTheSameMapFromDiskMatchTheIndex(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('PHPStan is not installed.');
        }
        file_put_contents($this->root . '/src/Pair.php', "<?php\nnamespace App;\n/**\n * @template TValue\n * @template TKey\n */\nfinal class Pair\n{\n}\n");
        $built = (new AgentMapBuilder(semanticAnalyzer: new PhpStanSemanticAnalyzer(), artifacts: $this->artifacts))->build($this->root, ['src'], []);
        self::assertCount(2, $built->file('src/Pair.php')->symbols[0]->templates ?? [], 'Fixture precondition: PHPStan names the templates.');
        (new IndexWriter())->write($built, $this->artifacts->indexJson());
        $read = (new IndexReader())->read($this->artifacts->indexJson());

        $this->index($built);

        self::assertSame('ready', $this->readiness($read)->state);
        self::assertSame([], ChunkInputs::changedPaths($read, SearchIndexStore::openReadOnly($this->artifacts->searchDatabase())));
    }

    /** Before 0.26.27 an index recorded only the source: its hash per row and the digest of all sources. */
    public function testAnIndexWithoutRecordedInputsIsRewritten(): void
    {
        (new IndexWriter())->write($this->map(), $this->artifacts->indexJson());
        $map = (new IndexReader())->read($this->artifacts->indexJson());
        $this->index($map);
        $this->markRows();
        $pdo = $this->database();
        $pdo->exec("DELETE FROM search_meta WHERE key = 'chunk_inputs'");
        $update = $pdo->prepare('UPDATE code_chunks SET source_sha256 = :hash WHERE file_path = :path');
        foreach ($map->files as $file) {
            $update->execute(['hash' => $file->sha256, 'path' => $file->path]);
        }

        self::assertSame('chunk_inputs_mismatch', $this->readiness($map)->reason);
        $doctor = $this->agentMap(['search-index', 'doctor'], 1);
        self::assertStringContainsString('[FAIL] the search index was made from other signatures', $doctor);

        $this->agentMap(['search-index', 'refresh']);

        self::assertSame([], $this->filesWithMarkedRows());
        $this->agentMap(['search-index', 'doctor']);
        self::assertStringContainsString('up to date', $this->agentMap(['search-index', 'refresh']));
    }

    public function testTheChunkCodeUsesNoOtherCodeOfThisPackage(): void
    {
        $root = dirname(__DIR__) . '/';
        $covered = array_map(static fn (string $file): string => substr($file, 4, -4), ChunkInputs::SOURCES);
        $uncovered = [];
        foreach (ChunkInputs::SOURCES as $file) {
            $source = (string) file_get_contents($root . $file);
            preg_match_all('/voku\\\\AgentMap\\\\(\w+)\\\\(\w+)/', $source, $imports, PREG_SET_ORDER);
            foreach ($imports as [, $namespace, $class]) {
                if (!in_array('src/' . $namespace, BuilderDigest::SOURCES, true) && !in_array($namespace . '/' . $class, $covered, true)) {
                    $uncovered[] = $file . ' uses ' . $namespace . '/' . $class;
                }
            }
            // Classes of the same namespace need no import.
            foreach (glob(dirname($root . $file) . '/*.php') ?: [] as $neighbour) {
                $class = basename($neighbour, '.php');
                $name = basename(dirname($file)) . '/' . $class;
                if (!in_array($name, $covered, true) && $name !== 'Search/ChunkInputs' && preg_match('/\b' . $class . '(::|\(| \$)/', $source) === 1) {
                    $uncovered[] = $file . ' uses ' . $name;
                }
            }
        }

        self::assertSame([], $uncovered);
    }

    private function writeRowType(string $type): void
    {
        file_put_contents($this->root . '/src/Types.php', "<?php\nnamespace App;\n/** @phpstan-type Row {$type} */\nfinal class Types\n{\n    public function a(): int { return 1; }\n}\n");
    }

    private function map(): AgentMapIndex
    {
        return (new AgentMapBuilder(semanticAnalyzer: new StructuralOnlySemanticAnalyzer(), artifacts: $this->artifacts))
            ->build($this->root, ['src'], []);
    }

    private function withReturnType(AgentMapIndex $map, string $path, string $type): AgentMapIndex
    {
        $data = $map->toArray();
        self::assertIsArray($data['files']);
        foreach ($data['files'] as $key => $file) {
            if ($file['path'] === $path) {
                $data['files'][$key]['symbols'][0]['methods'][0]['resolved_return_type'] = $type;
            }
        }

        return AgentMapIndex::fromArray($data);
    }

    private function index(AgentMapIndex $map): void
    {
        new SearchIndexStore($this->artifacts->searchDatabase());
        self::assertSame('refreshed', $this->refresh($map)->state);
    }

    private function refresh(AgentMapIndex $map): SearchMaintenanceResult
    {
        return (new SearchMaintenanceService())->refreshIfPresent(new SearchMaintenanceRequest($map, $this->artifacts));
    }

    private function readiness(AgentMapIndex $map): SearchReadiness
    {
        return (new SearchReadinessInspector())->inspect($map, $this->artifacts->indexJson(), $this->artifacts->searchDatabase());
    }

    private function database(): PDO
    {
        return new PDO('sqlite:' . $this->artifacts->searchDatabase(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function indexedSignature(): string
    {
        $statement = $this->database()->query("SELECT signature FROM code_chunks WHERE symbol_name = 'App\\Reader::read'");
        self::assertNotFalse($statement);
        $signature = $statement->fetchColumn();
        self::assertIsString($signature);

        return $signature;
    }

    /** A row that a refresh writes again loses the mark. */
    private function markRows(): void
    {
        $this->database()->exec("UPDATE code_chunks SET symbol_id = 'marked'");
    }

    /** @return list<mixed> */
    private function filesWithMarkedRows(): array
    {
        $statement = $this->database()->query("SELECT DISTINCT file_path FROM code_chunks WHERE symbol_id = 'marked' ORDER BY file_path");
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<string> $arguments */
    private function agentMap(array $arguments, int $exitCode = 0): string
    {
        ob_start();
        try {
            $actual = (new AgentMapApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame($exitCode, $actual, $output);

        return $output;
    }
}
