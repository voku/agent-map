<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Inspect\MapReadinessInspector;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationResult;
use voku\AgentMap\Prepare\MapPreparationService;
use voku\AgentMap\Rename\MethodRenamePlanner;
use voku\AgentMap\Tests\Support\AnalysedFilesRule;

/** What a map says depends on the code that built it: other mapping code makes the map stale like a changed source file. */
final class MapOfOtherBuilderTest extends TestCase
{
    private string $root;
    private string $indexPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-other-builder-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Order.php', "<?php\nnamespace App;\nclass Order extends Base { public function store(): void {} }\n");
        file_put_contents($this->root . '/src/Base.php', "<?php\nnamespace App;\nclass Base {}\n");
        $this->indexPath = MapArtifactPaths::forProject($this->root)->indexJson();
        (new IndexWriter())->write($this->build(), $this->indexPath, 'json');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAMapOfThisBuilderIsCurrent(): void
    {
        self::assertSame([], $this->read()->staleEntries());
    }

    public function testAMapThatDoesNotNameItsBuilderIsStaleInEveryFile(): void
    {
        $this->makeMapOlder();

        self::assertSame([
            ['path' => 'src/Base.php', 'reason' => 'builder'],
            ['path' => 'src/Order.php', 'reason' => 'builder'],
        ], $this->read()->staleEntries());
    }

    public function testAChangedAndAMissingFileKeepTheirOwnReason(): void
    {
        $this->makeMapOlder();
        file_put_contents($this->root . '/src/Base.php', "<?php\nnamespace App;\nclass Base { public int \$id = 0; }\n");
        unlink($this->root . '/src/Order.php');

        self::assertSame([
            ['path' => 'src/Base.php', 'reason' => 'hash'],
            ['path' => 'src/Order.php', 'reason' => 'missing'],
        ], $this->read()->staleEntries());
    }

    public function testARenameIsNotPlannedOnAMapOfAnotherBuilder(): void
    {
        $plan = static fn (AgentMapIndex $map): array => (new MethodRenamePlanner())->plan($map, 'App\Order::store', 'save')->toArray();
        self::assertSame([], $plan($this->read())['stale_evidence'], 'Fixture precondition: the current map has no stale evidence.');

        $this->makeMapOlder();

        $blocked = $plan($this->read());
        self::assertSame('blocked', $blocked['status']);
        self::assertSame([], $blocked['edits']);
        self::assertSame(['builder', 'builder'], array_column($blocked['stale_evidence'], 'reason'));
    }

    public function testReadinessReportsTheMapAsStaleForASplitAndForASingleFile(): void
    {
        $this->makeMapOlder();
        self::assertSame('stale', $this->readiness());

        $symbols = $this->decode($this->indexPath);
        $relationsFile = MapArtifactPaths::relationsFileFor($this->indexPath);
        $symbols['relations'] = $this->decode($relationsFile)['relations'];
        unset($symbols['relations_file']);
        unlink($relationsFile);
        $sections = [];
        foreach ($symbols as $key => $value) {
            $sections[] = json_encode($key, JSON_THROW_ON_ERROR) . ': ' . json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        file_put_contents($this->indexPath, "{\n" . implode(",\n", $sections) . "\n}\n");
        IndexReader::clearCache();

        self::assertSame('stale', $this->readiness());
    }

    public function testRefreshRenewsTheWholeMapOnce(): void
    {
        $current = $this->withoutRoot($this->read());
        self::assertNotSame([], $current['relations'], 'Fixture precondition: the map holds a relation.');
        $this->makeMapOlder();
        self::assertSame([], $this->read()->relations, 'Fixture precondition: the older map misses the relation.');

        $refreshed = $this->refresh();

        self::assertTrue($refreshed->mutated);
        self::assertSame(2, $refreshed->changedFiles);
        self::assertSame($current, $this->withoutRoot($this->read()));
        self::assertFalse($this->refresh()->mutated);
    }

    public function testAMapThatKeepsFilesOfAnotherBuilderStaysStale(): void
    {
        $this->makeMapOlder();

        $patched = $this->build(['src/Order.php'], $this->read());

        self::assertSame(['builder', 'builder'], array_column($patched->staleEntries(), 'reason'));
    }

    public function testAFullBuildDoesNotTakeSymbolsFromTheCacheOfAnotherBuilder(): void
    {
        $file = MapArtifactPaths::forProject($this->root)->structuralCache();
        $cache = $this->decode($file);
        self::assertIsArray($cache['files']);
        foreach (array_keys($cache['files']) as $path) {
            $cache['files'][$path]['symbols'] = [];
        }
        file_put_contents($file, json_encode($cache, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->build()->files[0]->symbols, 'Fixture precondition: the cache of this builder is used.');

        $cache['builder_digest'] = 'sha256:other';
        file_put_contents($file, json_encode($cache, JSON_THROW_ON_ERROR));

        self::assertCount(1, $this->build()->files[0]->symbols);
    }

    public function testPhpStanDoesNotReuseTheResultsOfAnotherBuilder(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('PHPStan is not installed.');
        }
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 0\nrules:\n    - " . AnalysedFilesRule::class . "\n");
        $analysed = function (): array {
            $log = $this->root . '/' . AnalysedFilesRule::LOG;
            file_put_contents($log, '');
            (new AgentMapBuilder(semanticAnalyzer: new PhpStanSemanticAnalyzer()))->build($this->root, ['src'], [], 'phpstan.neon');
            $files = file($log, FILE_IGNORE_NEW_LINES) ?: [];
            sort($files);

            return $files;
        };
        self::assertSame(['Base.php', 'Order.php'], $analysed());
        self::assertSame([], $analysed(), 'Fixture precondition: PHPStan answers from its cache.');

        $digest = BuilderDigest::current();
        $current = new \ReflectionProperty(BuilderDigest::class, 'current');
        $current->setValue(null, 'sha256:other');
        try {
            self::assertSame(['Base.php', 'Order.php'], $analysed());
        } finally {
            $current->setValue(null, $digest);
        }
    }

    public function testOnlyCodeThatBuildsMapsChangesTheDigest(): void
    {
        $package = $this->root . '/package';
        $this->copyDirectory(dirname(__DIR__) . '/src', $package . '/src');
        $this->copyDirectory(dirname(__DIR__) . '/resources', $package . '/resources');
        $digest = BuilderDigest::of($package);
        self::assertSame(BuilderDigest::current(), $digest);

        file_put_contents($package . '/src/Cli/CliOptions.php', "\n", FILE_APPEND);
        file_put_contents($package . '/src/Rename/MethodRenamePlanner.php', "\n", FILE_APPEND);
        self::assertSame($digest, BuilderDigest::of($package));

        foreach (['src/Extract/SimplePhpParserSymbolExtractor.php', 'src/PhpStan/resources/extension.neon', 'src/Reconcile/MapReconciler.php'] as $file) {
            file_put_contents($package . '/' . $file, "\n", FILE_APPEND);
            $changed = BuilderDigest::of($package);
            self::assertNotSame($digest, $changed, $file);
            $digest = $changed;
        }
    }

    public function testTheDigestCoversEveryNamespaceThatTheCoveredCodeUses(): void
    {
        $source = dirname(__DIR__) . '/src/';
        $used = [];
        foreach (BuilderDigest::SOURCES as $directory) {
            if (!str_starts_with($directory, 'src/')) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                self::assertInstanceOf(\SplFileInfo::class, $file);
                preg_match_all('/voku\\\\AgentMap\\\\(\w+)\\\\/', (string) file_get_contents($file->getPathname()), $matches);
                foreach ($matches[1] as $namespace) {
                    $used['src/' . $namespace] = is_dir($source . $namespace);
                }
            }
        }

        self::assertSame([], array_values(array_diff(array_keys(array_filter($used)), BuilderDigest::SOURCES)));
    }

    /** Rewrites the map as an agent-map that recorded no builder and did not know the relation wrote it. */
    private function makeMapOlder(): void
    {
        foreach ([$this->indexPath, MapArtifactPaths::relationsFileFor($this->indexPath)] as $file) {
            $data = $this->decode($file);
            self::assertIsArray($data['fingerprint']);
            unset($data['fingerprint']['builder_digest']);
            if (isset($data['relations'])) {
                $data['relations'] = [];
            }
            file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        IndexReader::clearCache();
    }

    /** @param list<string> $paths */
    private function build(array $paths = ['src'], ?AgentMapIndex $previous = null): AgentMapIndex
    {
        return (new AgentMapBuilder(semanticAnalyzer: new StructuralOnlySemanticAnalyzer()))->build($this->root, $paths, [], previous: $previous);
    }

    private function read(): AgentMapIndex
    {
        return (new IndexReader())->readForRoot($this->indexPath, $this->root);
    }

    private function readiness(): string
    {
        return (new MapReadinessInspector())->inspect(MapArtifactPaths::forProject($this->root))->mapState;
    }

    private function refresh(): MapPreparationResult
    {
        $result = (new MapPreparationService())->refresh(new MapPreparationRequest(
            root: $this->root,
            indexPath: $this->indexPath,
            outputPath: $this->indexPath,
            format: 'json',
            paths: ['.'],
            pathsProvided: false,
            scanPaths: [],
            scanPathsProvided: false,
            excludes: [],
            excludesProvided: false,
            backend: 'structural',
            phpStanConfig: null,
            phpStanMemoryLimit: null,
            artifacts: MapArtifactPaths::forProject($this->root),
        ));
        IndexReader::clearCache();

        return $result;
    }

    /** @return array<string, mixed> */
    private function withoutRoot(AgentMapIndex $map): array
    {
        $data = $map->toArray();
        unset($data['root']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function decode(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function copyDirectory(string $from, string $to): void
    {
        mkdir($to, 0o775, true);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $target = $to . substr($file->getPathname(), strlen($from));
            $file->isDir() ? mkdir($target) : copy($file->getPathname(), $target);
        }
    }

    private function removeDirectory(string $directory): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
