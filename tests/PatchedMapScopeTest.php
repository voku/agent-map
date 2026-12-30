<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationService;

/**
 * A map that was patched records the scope of everything it holds, not of its last patch.
 *
 * Every rebuild that starts from the recorded scope (a PHPStan refresh, a read repair, the command a refusal
 * suggests) would otherwise drop all files the last patch did not touch.
 */
final class PatchedMapScopeTest extends TestCase
{
    private const GENERATED = '#^src/Gen/#';

    private string $root;

    private string $index;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-patched-scope-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src/Gen', 0o775, true);
        mkdir($this->root . '/lib', 0o775, true);
        $this->writeClass('src/A.php', 'A');
        $this->writeClass('src/B.php', 'B');
        $this->writeClass('src/Gen/G.php', 'G');
        $this->writeClass('lib/L.php', 'L');
        $this->index = $this->root . '/map.json';
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            self::assertInstanceOf(SplFileInfo::class, $item);
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testAStructuralRefreshKeepsTheRecordedPathsAndExcludeRules(): void
    {
        $this->build(['src', 'lib'], [self::GENERATED]);
        $this->writeClass('src/A.php', 'A', 'changed');

        (new MapPreparationService())->refresh($this->request());

        $map = $this->read();
        self::assertSame(['src', 'lib'], $this->scope($map)->paths);
        self::assertSame([self::GENERATED], $this->scope($map)->excludes);
        self::assertSame(['lib/L.php', 'src/A.php', 'src/B.php'], $this->files($map));
    }

    public function testAFileOutsideTheRecordedPathsIsAddedAsThePathThatNamedIt(): void
    {
        $this->build(['src'], [self::GENERATED]);

        (new MapPreparationService())->refresh($this->request(paths: ['lib/L.php']));

        $map = $this->read();
        self::assertSame(['src', 'lib/L.php'], $this->scope($map)->paths);
        self::assertSame(['lib/L.php', 'src/A.php', 'src/B.php'], $this->files($map));
    }

    public function testAnExcludedFileIsIndexedOnlyWhenItIsNamed(): void
    {
        $this->build(['src'], [self::GENERATED]);

        (new MapPreparationService())->refresh($this->request(paths: ['src']));
        self::assertSame(['src/A.php', 'src/B.php'], $this->files($this->read()));

        (new MapPreparationService())->refresh($this->request(paths: ['src/Gen/G.php']));
        self::assertSame(['src/A.php', 'src/B.php', 'src/Gen/G.php'], $this->files($this->read()));
        self::assertSame([self::GENERATED], $this->scope($this->read())->excludes);

        // The recorded rule is not a new one, so it does not take the named file out again. A new rule does.
        $merged = $this->structuralBuilder()->build($this->root, ['src/A.php'], [self::GENERATED], previous: $this->read());
        self::assertSame(['src/A.php', 'src/B.php', 'src/Gen/G.php'], $this->files($merged));
        $merged = $this->structuralBuilder()->build($this->root, ['src/A.php'], ['~/Gen/G~'], previous: $this->read());
        self::assertSame(['src/A.php', 'src/B.php'], $this->files($merged));
    }

    public function testADirectoryNamedLikeAPhpFileStaysUnderTheExcludeRules(): void
    {
        mkdir($this->root . '/src/Gen/X.php');
        $this->writeClass('src/Gen/X.php/N.php', 'N');
        $this->build(['src'], [self::GENERATED]);

        (new MapPreparationService())->refresh($this->request(paths: ['src/Gen/X.php']));

        self::assertSame(['src/A.php', 'src/B.php'], $this->files($this->read()));
    }

    public function testAMergeAppliesTheRecordedExcludeRules(): void
    {
        $this->build(['src'], [self::GENERATED]);

        $merged = $this->structuralBuilder()->build($this->root, ['src', 'lib'], [], previous: $this->read());

        self::assertSame(['src', 'lib'], $this->scope($merged)->paths);
        self::assertSame(['lib/L.php', 'src/A.php', 'src/B.php'], $this->files($merged));
    }

    public function testAMergeRecordsARequestedDirectoryThatAddsNoFileYet(): void
    {
        unlink($this->root . '/src/B.php');
        $this->build(['src/A.php']);

        $merged = $this->structuralBuilder()->build($this->root, ['src'], [self::GENERATED], previous: $this->read());

        self::assertSame(['src/A.php', 'src'], $this->scope($merged)->paths);
        self::assertSame(['src/A.php'], $this->files($merged));
    }

    public function testARefreshThatOnlyRemovesFilesRepairsANarrowScope(): void
    {
        $this->build(['src', 'lib']);
        $this->recordOnly('src/A.php');
        unlink($this->root . '/src/B.php');

        (new MapPreparationService())->refresh($this->request());

        self::assertEqualsCanonicalizing(['src/A.php', 'lib', 'src'], $this->scope($this->read())->paths);
    }

    public function testARefreshRepairsAMapThatRecordsOnlyItsLastChangedFile(): void
    {
        $this->build(['src', 'lib']);
        $this->recordOnly('src/A.php');
        $this->writeClass('src/B.php', 'B', 'changed');

        (new MapPreparationService())->refresh($this->request());

        self::assertEqualsCanonicalizing(['src/A.php', 'lib', 'src'], $this->scope($this->read())->paths);
    }

    public function testTheSuggestedFullBuildCoversTheWholeMap(): void
    {
        $this->requirePhpStan();
        $this->build(['src', 'lib'], [self::GENERATED]);
        $this->writeClass('src/A.php', 'A', 'changed');
        (new MapPreparationService())->refresh($this->request());
        $this->writeClass('src/B.php', 'B', 'changed');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("--paths=src,lib --exclude='" . self::GENERATED . "' --out=");
        (new MapPreparationService())->refresh($this->request(backend: 'phpstan'));
    }

    public function testAPhpStanRefreshAfterAMergeKeepsEveryFile(): void
    {
        $this->requirePhpStan();
        $builder = new AgentMapBuilder(semanticAnalyzer: new PhpStanSemanticAnalyzer($this->artifacts()), artifacts: $this->artifacts());
        $built = $builder->build($this->root, ['src'], []);
        $merged = $builder->build($this->root, ['lib/L.php'], [], previous: $built);
        (new IndexWriter())->write($merged, $this->index);
        self::assertSame(['src', 'lib/L.php'], $this->scope($merged)->paths);
        $this->writeClass('src/A.php', 'A', 'changed');

        (new MapPreparationService())->refresh($this->request(backend: 'phpstan'));

        self::assertSame(['lib/L.php', 'src/A.php', 'src/B.php', 'src/Gen/G.php'], $this->files($this->read()));
    }

    /** @param list<string> $recorded */
    #[DataProvider('recordedPaths')]
    public function testPathNotationDoesNotWidenTheScope(array $recorded): void
    {
        $scope = new SemanticScope($recorded, [], []);

        self::assertSame($recorded, $scope->covering($this->root, ['src/A.php', 'src/Gen/G.php'])->paths);
        self::assertSame($recorded, $scope->patchedWith(new SemanticScope(['src/A.php'], [], []), $this->root)->paths);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function recordedPaths(): iterable
    {
        yield 'root' => [['.']];
        yield 'directory' => [['src']];
        yield 'leading dot' => [['./src']];
        yield 'trailing slash' => [['src/']];
        yield 'parent step' => [['lib/../src']];
        yield 'file and directory' => [['src/A.php', 'src/Gen']];
    }

    public function testASymlinkedPathCoversTheFilesBehindIt(): void
    {
        if (!@symlink($this->root . '/src', $this->root . '/alias')) {
            self::markTestSkipped('Symlinks are not available.');
        }

        self::assertSame(['alias'], (new SemanticScope(['alias'], [], []))->covering($this->root, ['src/A.php'])->paths);
    }

    public function testAPathThatOnlySharesAPrefixDoesNotCoverAFile(): void
    {
        $scope = (new SemanticScope(['src'], [], []))->covering($this->root, ['src2/A.php', 'root.php']);

        self::assertSame(['src', 'src2', '.'], $scope->paths);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     */
    private function build(array $paths, array $excludes = []): void
    {
        (new IndexWriter())->write($this->structuralBuilder()->build($this->root, $paths, $excludes), $this->index);
    }

    private function structuralBuilder(): AgentMapBuilder
    {
        return new AgentMapBuilder(semanticAnalyzer: new StructuralOnlySemanticAnalyzer(), artifacts: $this->artifacts());
    }

    /** The scope agent-map 0.26.11 and older left behind after a structural refresh. */
    private function recordOnly(string $path): void
    {
        $map = json_decode((string) file_get_contents($this->index), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($map);
        self::assertIsArray($map['fingerprint']);
        $map['fingerprint']['semantic_scope'] = (new SemanticScope([$path], [], []))->toArray();
        file_put_contents($this->index, json_encode($map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param list<string> $paths
     * @param 'phpstan'|'structural' $backend
     */
    private function request(array $paths = ['.'], string $backend = 'structural'): MapPreparationRequest
    {
        return new MapPreparationRequest(
            root: $this->root,
            indexPath: $this->index,
            outputPath: $this->index,
            format: 'json',
            paths: $paths,
            pathsProvided: false,
            scanPaths: [],
            scanPathsProvided: false,
            excludes: [],
            excludesProvided: false,
            backend: $backend,
            phpStanConfig: null,
            phpStanMemoryLimit: null,
            artifacts: $this->artifacts(),
        );
    }

    private function artifacts(): MapArtifactPaths
    {
        return MapArtifactPaths::forProject($this->root, '.agent-map');
    }

    private function read(): AgentMapIndex
    {
        return (new IndexReader())->read($this->index);
    }

    private function scope(AgentMapIndex $map): SemanticScope
    {
        $scope = $map->fingerprint?->semanticScope;
        self::assertNotNull($scope);

        return $scope;
    }

    /** @return list<string> */
    private function files(AgentMapIndex $map): array
    {
        $files = array_map(static fn ($file): string => $file->path, $map->files);
        sort($files);

        return $files;
    }

    private function requirePhpStan(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('This case needs phpstan/phpstan.');
        }
    }

    private function writeClass(string $path, string $class, string $method = 'run'): void
    {
        file_put_contents($this->root . '/' . $path, <<<PHP
            <?php

            declare(strict_types=1);

            namespace Demo;

            final class {$class}
            {
                public function {$method}(): void
                {
                }
            }

            PHP);
    }
}
