<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\MapGraphIndex;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationService;

/**
 * An incremental refresh must publish its entries in the order a full build gives them. Otherwise
 * the first refresh after a build reorders every relation, the graph's ordered relation digest no
 * longer matches, and the graph is replaced in full although no relation changed (voku/agent-map#257).
 */
final class RefreshKeepsFullBuildOrderTest extends TestCase
{
    private string $root;

    private string $index;

    private MapArtifactPaths $artifacts;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-refresh-order-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/A.php', $this->classA('Runs'));
        file_put_contents($this->root . '/src/B.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            class B
            {
                public function base(): int
                {
                    return strlen('b');
                }
            }
            PHP);
        file_put_contents($this->root . '/src/C.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class C
            {
                public function go(): int
                {
                    $b = new B();

                    return $b->base();
                }
            }
            PHP);

        $this->index = $this->root . '/map.json';
        $this->artifacts = MapArtifactPaths::forProject($this->root, '.agent-map');
        (new IndexWriter())->write($this->fullBuild(), $this->index);
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testRefreshPublishesEntriesInTheOrderOfAFullBuild(): void
    {
        file_put_contents($this->root . '/src/A.php', $this->classA('Ran'));

        (new MapPreparationService())->refresh($this->request());

        IndexReader::clearCache();
        $refreshed = (new IndexReader())->read($this->index);
        $built = $this->fullBuild();
        self::assertGreaterThan(1, count($built->relations));
        self::assertSame($this->ids($built->relations), $this->ids($refreshed->relations));
        self::assertSame($this->ids($built->localBindings), $this->ids($refreshed->localBindings));
        self::assertSame($this->ids($built->localExits), $this->ids($refreshed->localExits));
        self::assertSame($this->ids($built->diagnostics), $this->ids($refreshed->diagnostics));
    }

    public function testFirstRefreshAfterABuildKeepsTheGraphWhenNoRelationChanged(): void
    {
        // A docblock edit of the same length changes the file's hash and nothing a relation records.
        file_put_contents($this->root . '/src/A.php', $this->classA('Rans'));
        $pdo = new PDO('sqlite:' . MapArtifactPaths::graphDatabaseFor($this->index), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // A full replacement deletes the graph rows; this trigger makes that fail the refresh.
        $pdo->exec("CREATE TRIGGER block_relation_delete BEFORE DELETE ON graph_relations BEGIN SELECT RAISE(ABORT, 'replacement blocked'); END");

        $result = (new MapPreparationService())->refresh($this->request());

        self::assertSame(1, $result->changedFiles);
        IndexReader::clearCache();
        $store = (new MapGraphIndex())->verifyCurrent($this->index);
        self::assertSame((new IndexReader())->read($this->index)->mapDigest(), $store->sourceRevision());
    }

    private function fullBuild(): AgentMapIndex
    {
        return (new AgentMapBuilder(
            semanticAnalyzer: new StructuralOnlySemanticAnalyzer(),
            artifacts: $this->artifacts,
        ))->build($this->root, ['src'], []);
    }

    private function request(): MapPreparationRequest
    {
        return new MapPreparationRequest(
            root: $this->root,
            indexPath: $this->index,
            outputPath: $this->index,
            format: 'json',
            paths: ['src'],
            pathsProvided: true,
            scanPaths: [],
            scanPathsProvided: false,
            excludes: [],
            excludesProvided: false,
            backend: 'structural',
            phpStanConfig: null,
            phpStanMemoryLimit: null,
            artifacts: $this->artifacts,
        );
    }

    /**
     * @param list<object{id: string}> $entries
     *
     * @return list<string>
     */
    private function ids(array $entries): array
    {
        return array_map(static fn (object $entry): string => $entry->id, $entries);
    }

    private function classA(string $docblockWord): string
    {
        return <<<PHP
            <?php

            declare(strict_types=1);

            final class A
            {
                /** {$docblockWord} the helper. */
                public function run(): int
                {
                    \$c = new C();
                    \$c->go();

                    return \$this->helper() + (new B())->base();
                }

                private function helper(): int
                {
                    return 1;
                }
            }
            PHP;
    }
}
