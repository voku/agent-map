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
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Navigate\SymbolFinder;
use voku\AgentMap\Prepare\MapPreparationException;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationService;
use voku\AgentMap\Prepare\MapWatcher;

/**
 * A map of other languages is kept current like one of PHP: what a refresh writes is what a build writes.
 */
final class RefreshOfEveryLanguageTest extends TestCase
{
    /** Declares one function for every word of a file. */
    private const string READER = <<<'PHP'
        <?php
        foreach (file('php://stdin', FILE_IGNORE_NEW_LINES) as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $number => $line) {
                echo json_encode(['_type' => 'tag', 'name' => $line, 'path' => $path, 'line' => $number + 1, 'kind' => 'function']), "\n";
            }
        }
        PHP;

    private string $root;

    private string $map;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-refresh-all-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        $this->map = $this->root . '/out/map.json';
        $this->put('tools/words.php', self::READER);
        $this->put('src/A.php', "<?php\nfinal class A {}\n");
        $this->put('src/shop.blood', "namespace shop\n\nfn total() -> u64 { 1u64 }\n");
        $this->put('src/old.blood', "namespace shop\n\nfn old() -> u64 { 1u64 }\n");
        $this->put('src/list.words', "first\n");
        $this->put('elsewhere/other.blood', "namespace other\n\nfn other() -> u64 { 1u64 }\n");
        IndexReader::clearCache();
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @param non-empty-list<string> $languages */
    #[DataProvider('maps')]
    public function testARefreshWritesWhatABuildWrites(array $languages): void
    {
        $this->build($languages, ['~generated~']);
        $service = new MapPreparationService();

        $same = $service->refresh($this->request());
        self::assertFalse($same->mutated);
        self::assertStringStartsWith('Index is up to date', $same->message);

        $this->put('src/shop.blood', "namespace shop\n\n\nfn total() -> u64 { 1u64 }\nfn tax() -> u64 { 1u64 }\n");
        $this->put('src/new/more.blood', "namespace more\n\nfn more() -> u64 { 1u64 }\n");
        $this->put('src/generated/left_out.blood', "namespace left\n\nfn left_out() -> u64 { 1u64 }\n");
        $this->put('src/list.words', "first\nsecond\n");
        unlink($this->root . '/src/old.blood');
        $changed = $service->refresh($this->request());

        self::assertTrue($changed->mutated);
        self::assertSame(1, $changed->removedFiles);
        $refreshed = $this->read();
        self::assertNotNull($refreshed->file('src/new/more.blood'), 'A new file is found.');
        self::assertNull($refreshed->file('src/generated/left_out.blood'), 'What the build left out stays out.');
        self::assertNull($refreshed->file('elsewhere/other.blood'), 'The map covers what it covered.');
        $this->build($languages, ['~generated~']);
        self::assertEquals($this->read()->toArray(), $refreshed->toArray());
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function maps(): iterable
    {
        yield 'one language' => [['blood']];
        yield 'beside PHP' => [['php', 'blood']];
        yield 'with one of the project' => [['php', 'blood', 'words']];
    }

    public function testADeletedFileAloneLeavesTheMap(): void
    {
        $this->build(['php', 'blood']);
        unlink($this->root . '/src/old.blood');

        self::assertSame(1, (new MapPreparationService())->refresh($this->request())->removedFiles);
        self::assertNull($this->read()->file('src/old.blood'));
        self::assertNotNull($this->read()->file('src/A.php'));
    }

    public function testFilesNamedLaterAreAddedAndNothingLeaves(): void
    {
        $this->build(['blood']);
        (new MapPreparationService())->prepare($this->request(paths: ['elsewhere']));

        self::assertNotNull($this->read()->file('elsewhere/other.blood'));
        self::assertNotNull($this->read()->file('src/shop.blood'));
    }

    /** What another program finds in the same files is unknown, also while no file has changed. */
    public function testAnotherReaderNeedsABuild(): void
    {
        $this->build(['php', 'words']);
        $before = (string) file_get_contents($this->map);
        $known = Languages::known()->with(new CtagsLanguage('words', ['.words'], [PHP_BINARY, 'tools/other.php']));

        foreach (['refresh', 'prepare'] as $method) {
            try {
                (new MapPreparationService())->{$method}($this->request($known));
                self::fail('Another reader must not say that the map is current.');
            } catch (MapPreparationException $exception) {
                self::assertSame('backend_mismatch', $exception->reason);
                self::assertStringContainsString(' --paths=src ', $exception->recoveryCommand);
                self::assertStringContainsString(' --languages=php,words', $exception->recoveryCommand);
                self::assertStringContainsString($exception->recoveryCommand, $exception->getMessage());
            }
        }
        self::assertSame($before, file_get_contents($this->map));
    }

    public function testALanguageTheProjectNoLongerNamesIsNamed(): void
    {
        $this->build(['php', 'words']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown language: words.');
        (new MapPreparationService())->refresh($this->request(Languages::known()));
    }

    public function testAWatchSeesFilesOfEveryLanguageOfTheMap(): void
    {
        $this->build(['php', 'blood']);
        $log = [];
        $cycle = 0;
        $refreshes = (new MapWatcher(sleepMilliseconds: function () use (&$cycle): void {
            if (++$cycle === 2) {
                $this->put('src/late.blood', "namespace late\n\nfn late() -> u64 { 1u64 }\n");
            }
        }))->watch(
            $this->request(),
            1,
            static function (string $line) use (&$log): void {
                $log[] = $line;
            },
            static fn (): bool => false,
            4,
        );

        self::assertSame(2, $refreshes, implode("\n", $log));
        self::assertStringStartsWith('Refreshed 1 changed', $log[1] ?? '');
        self::assertNotNull($this->read()->file('src/late.blood'));
    }

    public function testTheCommandKeepsTheLanguagesOfTheMap(): void
    {
        $this->build(['blood']);
        $this->put('src/shop.blood', "namespace shop\n\nfn brand_new() -> u64 { 1u64 }\n");

        self::assertStringStartsWith('Refreshed 1 changed', $this->command(['refresh', '--out=' . $this->map]));
        $found = (new SymbolFinder($this->root, $this->read()))->find('brand_new');
        self::assertSame('src/shop.blood', $found->symbols[0]['file'] ?? null);
        self::assertStringStartsWith('Index is up to date', $this->command(['refresh', '--out=' . $this->map]));
    }

    /** @param non-empty-list<string> $languages */
    #[DataProvider('maps')]
    public function testAReadRepairsTheMapFirst(array $languages): void
    {
        $this->build($languages);
        $this->put('src/shop.blood', "namespace shop\n\nfn brand_new() -> u64 { 1u64 }\n");

        $arguments = ['scope', 'src/shop.blood#brand_new', '--format=json', ...($languages === ['blood'] ? [] : ['--backend=structural'])];
        self::assertStringContainsString('brand_new', $this->command($arguments));
        $repaired = $this->read();
        $this->build($languages);
        self::assertEquals($this->read()->toArray(), $repaired->toArray());
    }

    /** @param list<string> $arguments */
    private function command(array $arguments): string
    {
        ob_start();
        $exit = (new AgentMapApplication(languages: $this->known()))->run(['agent-map', ...$arguments, '--root=' . $this->root, '--index=' . $this->map]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /**
     * @param non-empty-list<string> $languages
     * @param list<string> $excludes
     */
    private function build(array $languages, array $excludes = []): void
    {
        $builder = AgentMapBuilder::forLanguages($this->known()->only($languages), new StructuralOnlySemanticAnalyzer(), $this->artifacts());
        (new IndexWriter())->write($builder->build($this->root, ['src'], $excludes), $this->map, 'json');
        IndexReader::clearCache();
    }

    private function known(): Languages
    {
        return Languages::known()->with(new CtagsLanguage('words', ['.words'], [PHP_BINARY, 'tools/words.php']));
    }

    private function read(): AgentMapIndex
    {
        IndexReader::clearCache();

        return (new IndexReader())->read($this->map);
    }

    private function artifacts(): MapArtifactPaths
    {
        return MapArtifactPaths::forProject($this->root, dirname($this->map));
    }

    /** @param list<string> $paths */
    private function request(?Languages $known = null, array $paths = []): MapPreparationRequest
    {
        return new MapPreparationRequest(
            root: $this->root,
            indexPath: $this->map,
            outputPath: $this->map,
            format: 'json',
            paths: $paths === [] ? ['.'] : $paths,
            pathsProvided: $paths !== [],
            scanPaths: [],
            scanPathsProvided: false,
            excludes: [],
            excludesProvided: false,
            backend: 'existing',
            phpStanConfig: null,
            phpStanMemoryLimit: null,
            artifacts: $this->artifacts(),
            known: $known ?? $this->known(),
        );
    }

    private function put(string $file, string $text): void
    {
        $path = $this->root . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $text);
    }
}
