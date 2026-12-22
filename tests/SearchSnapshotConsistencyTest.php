<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Search\ChunkExtractor;
use voku\AgentMap\Search\ChunkPolicy;
use voku\AgentMap\Search\HybridSearch;
use voku\AgentMap\Search\SearchIndexStore;
use voku\AgentMap\Search\SearchMaintenanceRequest;
use voku\AgentMap\Search\SearchMaintenanceService;

/**
 * The snapshot a search result names is the snapshot its rows were built from (ADR 0001, rule 2).
 *
 * A consumer trusts line numbers when that snapshot equals its map. Rows of one state under the
 * marker of another therefore send it to the wrong lines, with evidence that says they are right.
 */
final class SearchSnapshotConsistencyTest extends TestCase
{
    private string $root;

    private MapArtifactPaths $artifacts;

    protected function setUp(): void
    {
        if (!SearchIndexStore::supportsFts5()) {
            self::markTestSkipped('This PHP build has no SQLite FTS5; the derived index is optional by design.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-snapshot-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        $this->artifacts = MapArtifactPaths::forProject($this->root);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root)) {
            return;
        }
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

    public function testARefreshCannotCommitBetweenTheRowsAndTheSnapshotOfAResult(): void
    {
        $this->indexFrom($this->mapWithMethodOnLine(4));
        $newMap = $this->mapWithMethodOnLine(7);

        $commit = null;
        $store = SearchIndexStore::openReadOnly($this->artifacts->searchDatabase());
        $pdo = (new ReflectionProperty($store, 'pdo'))->getValue($store);
        self::assertInstanceOf(PDO::class, $pdo);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BeforeSnapshotReadStatement::class, [function () use (&$commit, $newMap): void {
            $commit = $this->commitRefresh($newMap);
        }]]);

        $result = (new HybridSearch())->search($newMap, $store, 'retry upload', 5);

        self::assertSame('refused: the query is still reading', $commit);
        self::assertSame(4, $this->methodLine($result));
        self::assertNotSame($result['map_snapshot'], $result['search_index_snapshot'], 'old rows must not carry the new snapshot');

        // Nothing holds the refresh back once the query is done.
        self::assertSame('committed', $this->commitRefresh($newMap));
    }

    public function testRowsOfAnInterruptedRefreshBelongToNoSnapshot(): void
    {
        $oldMap = $this->mapWithMethodOnLine(4);
        $this->indexFrom($oldMap);

        // The process ends after it committed the new rows and before it recorded their snapshot.
        $newMap = $this->mapWithMethodOnLine(7);
        (new SearchIndexStore($this->artifacts->searchDatabase()))
            ->replaceChunks((new ChunkExtractor())->extract($newMap, ['src/A.php']), ['src/A.php']);

        $result = $this->search($oldMap);
        self::assertSame(7, $this->methodLine($result));
        self::assertNotSame($result['map_snapshot'], $result['search_index_snapshot']);

        // Reverting the source gives the old snapshot again. The refresh must still repair the rows.
        $reverted = $this->mapWithMethodOnLine(4);
        self::assertSame($oldMap->fingerprint?->sourceDigest, $reverted->fingerprint?->sourceDigest);
        $refresh = (new SearchMaintenanceService())->refreshIfPresent(new SearchMaintenanceRequest($reverted, $this->artifacts));

        self::assertSame('refreshed', $refresh->state);
        $result = $this->search($reverted);
        self::assertSame(4, $this->methodLine($result));
        self::assertSame($result['map_snapshot'], $result['search_index_snapshot']);
    }

    public function testAnInterruptedPruneBelongsToNoSnapshot(): void
    {
        $map = $this->mapWithMethodOnLine(4);
        $this->indexFrom($map);
        $store = new SearchIndexStore($this->artifacts->searchDatabase());

        self::assertSame(0, $store->pruneMissingPaths(['src/A.php']));
        self::assertSame($map->fingerprint?->sourceDigest, $store->meta('map_snapshot'), 'an unchanged index keeps its snapshot');

        self::assertSame(1, $store->pruneMissingPaths([]));
        self::assertNull($store->meta('map_snapshot'));
    }

    private function commitRefresh(AgentMapIndex $map): string
    {
        $writer = new PDO('sqlite:' . $this->artifacts->searchDatabase(), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 0,
        ]);
        $writer->exec('BEGIN IMMEDIATE');
        $writer->exec('UPDATE code_chunks SET start_line = start_line + 3, end_line = end_line + 3');
        $writer->exec("UPDATE search_meta SET value = '" . $map->fingerprint?->sourceDigest . "' WHERE key = 'map_snapshot'");
        try {
            $writer->exec('COMMIT');

            return 'committed';
        } catch (PDOException $exception) {
            $writer->exec('ROLLBACK');
            self::assertStringContainsString('locked', $exception->getMessage());

            return 'refused: the query is still reading';
        }
    }

    private function mapWithMethodOnLine(int $line): AgentMapIndex
    {
        file_put_contents(
            $this->root . '/src/A.php',
            "<?php\n" . str_repeat("\n", $line - 4)
            . "final class A\n{\n    public function attempt(): void { /* retry the upload */ }\n}\n",
        );

        return (new AgentMapBuilder(semanticAnalyzer: new StructuralOnlySemanticAnalyzer()))->build($this->root, ['src'], []);
    }

    private function indexFrom(AgentMapIndex $map): void
    {
        $store = new SearchIndexStore($this->artifacts->searchDatabase());
        $store->replaceChunks((new ChunkExtractor())->extract($map));
        $store->setMeta('map_snapshot', (string) $map->fingerprint?->sourceDigest);
        $store->setMeta('chunk_policy_version', (string) ChunkPolicy::VERSION);
    }

    /** @return array<string, mixed> */
    private function search(AgentMapIndex $map): array
    {
        return (new HybridSearch())->search($map, SearchIndexStore::openReadOnly($this->artifacts->searchDatabase()), 'retry upload', 5);
    }

    /** @param array<string, mixed> $result */
    private function methodLine(array $result): int
    {
        /** @var list<array{symbol_id: string, start_line: int}> $hits */
        $hits = $result['results'];
        foreach ($hits as $hit) {
            if (str_ends_with($hit['symbol_id'], '::attempt')) {
                return $hit['start_line'];
            }
        }
        self::fail('The method is not in the result.');
    }
}
