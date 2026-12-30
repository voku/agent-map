<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Inspect\MapReadinessInspector;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Search\ChunkPolicy;
use voku\AgentMap\Search\SearchIndexStore;
use voku\AgentMap\Search\SearchMaintenanceRequest;
use voku\AgentMap\Search\SearchMaintenanceService;

final class MapReadinessInspectorTest extends TestCase
{
    private string $root;

    private MapArtifactPaths $artifacts;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-readiness-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $this->artifacts = MapArtifactPaths::forProject($this->root, $this->root . '/state/map');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testMissingMapLeavesSearchUnavailableAndCreatesNothing(): void
    {
        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('missing', $readiness->mapState);
        self::assertSame('unavailable', $readiness->searchState);
        self::assertNull($readiness->currentMap());
        self::assertFileDoesNotExist($this->artifacts->searchDatabase());
        // No Search recovery before the Map itself is ready.
        self::assertNull($readiness->searchRecoveryCommand);
    }

    public function testInvalidMapIsReportedWithoutInspectingSearch(): void
    {
        $this->writeRawMap('not a map');

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('invalid', $readiness->mapState);
        self::assertSame('unavailable', $readiness->searchState);
        self::assertNotNull($readiness->mapFailure);
        self::assertNull($readiness->currentMap());
    }

    public function testFreshMapIsReadyButMissingSearchIsDistinct(): void
    {
        $this->writeMap('sha256:current');

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('ready', $readiness->mapState);
        self::assertSame('sha256:current', $readiness->mapSnapshot);
        self::assertSame('missing', $readiness->searchState);
        self::assertNotNull($readiness->currentMap());
        self::assertFalse($readiness->rankedSearchReady());
        // The owner's own recovery, so hosts never compose search-index prose.
        self::assertStringStartsWith('agent-map search-index build ', (string) $readiness->searchRecoveryCommand);
    }

    /** A closing `agent-loop finish` can ask for readiness twelve times; each one hashed every file twice (#257). */
    public function testReadinessReadsEachIndexedFileOnce(): void
    {
        $bytesRead = static function (): ?int {
            $io = @file_get_contents('/proc/self/io');

            return is_string($io) && preg_match('/^rchar: (\d+)$/m', $io, $match) === 1 ? (int) $match[1] : null;
        };
        if ($bytesRead() === null) {
            self::markTestSkipped('This host does not report how many bytes a process has read.');
        }
        $size = 2_000_000;
        file_put_contents($this->root . '/src/Foo.php', "<?php\n// " . str_repeat('x', $size) . "\nfinal class Foo {}\n");
        $this->writeMap('sha256:current');

        $before = $bytesRead();
        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);
        $read = $bytesRead() - $before;

        self::assertSame('ready', $readiness->mapState);
        self::assertGreaterThanOrEqual($size, $read);
        self::assertLessThan(2 * $size, $read);
    }

    public function testChangedAndMissingSourcesMakeTheMapStale(): void
    {
        $this->writeMap('sha256:current');
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class ChangedFoo {}\n");

        $changed = (new MapReadinessInspector())->inspect($this->artifacts);
        self::assertSame('stale', $changed->mapState);
        self::assertSame([['path' => 'src/Foo.php', 'reason' => 'hash']], $changed->staleEntries);
        self::assertSame('unavailable', $changed->searchState);
        self::assertNull($changed->currentMap());

        unlink($this->root . '/src/Foo.php');
        $missing = (new MapReadinessInspector())->inspect($this->artifacts);
        self::assertSame([['path' => 'src/Foo.php', 'reason' => 'missing']], $missing->staleEntries);
    }

    public function testFreshMapWithoutFingerprintKeepsStructuralUseButNotRankedSearch(): void
    {
        $this->writeMap(null);
        $this->writeSearchDatabase('sha256:none');

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('ready', $readiness->mapState);
        self::assertNull($readiness->mapSnapshot);
        self::assertNotNull($readiness->currentMap());
        self::assertSame('unavailable', $readiness->searchState);
        self::assertFalse($readiness->rankedSearchReady());
    }

    public function testSearchWithoutSnapshotMetadataIsInvalid(): void
    {
        $this->writeMap('sha256:current');
        $this->writeSearchDatabase(null);

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('invalid', $readiness->searchState);
        self::assertNull($readiness->searchSnapshot);
        self::assertNotNull($readiness->searchFailure);
    }

    public function testSearchFromAnotherMapSnapshotIsStale(): void
    {
        $this->writeMap('sha256:current');
        $this->writeSearchDatabase('sha256:older');

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('stale', $readiness->searchState);
        self::assertSame('sha256:older', $readiness->searchSnapshot);
        self::assertFalse($readiness->rankedSearchReady());
        self::assertStringStartsWith('agent-map search-index refresh ', (string) $readiness->searchRecoveryCommand);
    }

    public function testSearchWithOldChunkPolicyIsStaleEvenWhenSnapshotMatches(): void
    {
        $this->writeMap('sha256:current');
        $this->writeSearchDatabase('sha256:current', '0');

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('stale', $readiness->searchState);
        self::assertSame('sha256:current', $readiness->searchSnapshot);
        self::assertFalse($readiness->rankedSearchReady());
    }

    public function testCurrentSearchIsReadyAndInspectionDoesNotMutateDatabase(): void
    {
        $this->writeMap('sha256:current');
        new SearchIndexStore($this->artifacts->searchDatabase());
        (new SearchMaintenanceService())->refreshIfPresent(
            new SearchMaintenanceRequest((new IndexReader())->read($this->artifacts->indexJson()), $this->artifacts),
        );
        $before = hash_file('sha256', $this->artifacts->searchDatabase());
        self::assertIsString($before);

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('ready', $readiness->searchState);
        self::assertSame('sha256:current', $readiness->searchSnapshot);
        self::assertTrue($readiness->rankedSearchReady());
        self::assertNull($readiness->searchRecoveryCommand);
        self::assertSame($before, hash_file('sha256', $this->artifacts->searchDatabase()));
    }

    public function testCorruptSearchDatabaseIsInvalidRatherThanMissing(): void
    {
        $this->writeMap('sha256:current');
        $directory = dirname($this->artifacts->searchDatabase());
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        file_put_contents($this->artifacts->searchDatabase(), 'definitely not sqlite');

        $readiness = (new MapReadinessInspector())->inspect($this->artifacts);

        self::assertSame('invalid', $readiness->searchState);
        self::assertNotNull($readiness->searchFailure);
    }

    private function writeMap(?string $snapshot): void
    {
        $hash = hash_file('sha256', $this->root . '/src/Foo.php');
        self::assertIsString($hash);
        $fingerprint = $snapshot === null
            ? null
            : new AnalysisFingerprint('2.2.0', 'sha256:config', 'sha256:lock', $snapshot);
        $index = new AgentMapIndex(
            schemaVersion: '2.0',
            root: $this->root,
            backend: 'test',
            files: [new FileEntry('src/Foo.php', 'sha256:' . $hash, '', [])],
            fingerprint: $fingerprint,
        );

        (new IndexWriter())->write($index, $this->artifacts->indexJson());
    }

    private function writeRawMap(string $contents): void
    {
        $directory = dirname($this->artifacts->indexJson());
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        file_put_contents($this->artifacts->indexJson(), $contents);
    }

    private function writeSearchDatabase(?string $snapshot, ?string $chunkPolicy = null, int $chunkCount = 1): void
    {
        $chunkPolicy ??= (string) ChunkPolicy::VERSION;
        $directory = dirname($this->artifacts->searchDatabase());
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        $pdo = new PDO(
            'sqlite:' . $this->artifacts->searchDatabase(),
            null,
            null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec('CREATE TABLE search_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE code_chunks (rowid INTEGER PRIMARY KEY)');
        for ($i = 0; $i < $chunkCount; ++$i) {
            $pdo->exec('INSERT INTO code_chunks DEFAULT VALUES');
        }
        $statement = $pdo->prepare('INSERT INTO search_meta (key, value) VALUES (:key, :value)');
        $statement->execute(['key' => 'chunk_policy_version', 'value' => $chunkPolicy]);
        if ($snapshot !== null) {
            $statement->execute(['key' => 'map_snapshot', 'value' => $snapshot]);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
