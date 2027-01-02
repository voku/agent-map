<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Extract\ExtractResult;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Navigate\SymbolFinder;
use voku\AgentMap\Tests\Support\NamedTestLanguage;

final class LanguagesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-languages-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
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

    public function testALanguageNeedsNothingButItsImplementation(): void
    {
        file_put_contents($this->root . '/a.words', "one\ntwo\n");
        file_put_contents($this->root . '/B.php', "<?php\n\nclass B {}\n");

        $index = $this->build();
        self::assertSame('simple-php-code-parser+words-test+structural-only', $index->backend);
        self::assertSame(['B.php' => 'php', 'a.words' => 'words'], array_column(array_map(static fn ($file): array => [$file->path, $file->language], $index->files), 1, 0));
        self::assertSame(['a.words 2'], $this->places($index, 'two'));

        // Nobody read the changed text, so the nearest line with the word is the answer.
        file_put_contents($this->root . '/a.words', "two-fold\none\n\ntwo\nthree\n\n\n\n\n\ntwo\n");
        self::assertSame(['a.words 1'], $this->places($index, 'two'));
        file_put_contents($this->root . '/a.words', "one\ntwos\n");
        self::assertSame([], $this->places($index, 'two'));
    }

    public function testAMapIsReadByTheLanguagesItWasBuiltWith(): void
    {
        $all = Languages::known();
        self::assertSame($all->names(), AgentMapBuilder::languagesForBackend($all->backend() . '+phpstan'));
        self::assertSame(' --languages=' . implode(',', $all->names()), AgentMapBuilder::languagesOptionForBackend($all->backend()));
        self::assertSame(['php'], AgentMapBuilder::languagesForBackend('a very old map'));
        self::assertSame('', AgentMapBuilder::languagesOptionForBackend('simple-php-code-parser+phpstan'));
    }

    public function testNoTwoLanguagesClaimTheSameFile(): void
    {
        $suffixes = Languages::known()->suffixes();
        self::assertSame($suffixes, array_values(array_unique($suffixes)));
    }

    public function testAnUnknownLanguageIsNamedWithTheKnownOnes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown language: cobol. Supported: ' . implode(', ', Languages::known()->names()) . '.');
        Languages::known()->only(['php', 'cobol']);
    }

    /** What is special about a language stands in its own class. `Evidence` is the experiment with SCIP. */
    public function testNothingElseAsksWhichLanguageItIs(): void
    {
        $own = ['Extract/BloodSymbolExtractor.php', 'Extract/TypeScriptSymbolExtractor.php', 'IO/SourceLanguage.php'];
        $names = implode('|', array_diff(Languages::known()->names(), ['php']));
        self::assertSame([], array_values(array_diff(self::sourcesWith('~[\'"](?:' . $names . ')[\'"]|(?:' . $names . ')(?:Language|SymbolExtractor)\b~i'), $own)));
    }

    /** PHP has more than the other languages: PHPStan, and its refactorings. A new place that asks for it needs a reason. */
    public function testWherePhpIsStillSomethingElse(): void
    {
        self::assertSame([
            // Whether PHPStan is asked.
            'Cli/AgentMapApplication.php',
            'Cli/CliOptions.php',
            'Index/AgentMapBuilder.php',
            'Index/AgentMapIndex.php',
            // A map that names no language is one of PHP.
            'Index/FileEntry.php',
            'Navigate/SymbolFinder.php',
            'Prepare/MapPreparationService.php',
            // PHPStan's answers belong to the PHP files only.
            'Reconcile/MapReconciler.php',
            'Rename/MethodRenameRelatives.php',
        ], self::sourcesWith('~PhpLanguage::|new PhpLanguage|language [!=]== \'php\'~'));
    }

    /** @return list<string> the files outside of `src/Language` in which the pattern is found */
    private static function sourcesWith(string $pattern): array
    {
        $source = dirname(__DIR__) . '/src';
        $found = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($source) + 1);
            if (preg_match('~\A(?:Language|Evidence)/~', $path) !== 1 && preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }

    private function build(): AgentMapIndex
    {
        $words = new NamedTestLanguage('words', ['.words'], new class () implements SymbolExtractor {
            public function extract(string $file): ExtractResult
            {
                $symbols = [];
                foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line => $word) {
                    $symbols[] = new SymbolEntry('function', $word, basename($file) . '#' . $word, $line + 1, $line + 1);
                }

                return new ExtractResult($file, true, $symbols);
            }

            public function extractMany(array $files): array
            {
                return array_combine($files, array_map($this->extract(...), $files));
            }
        });

        return AgentMapBuilder::forLanguages(Languages::from([...Languages::php()->all(), $words]), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
    }

    /** @return list<string> */
    private function places(AgentMapIndex $index, string $name): array
    {
        return array_map(static fn (array $symbol): string => $symbol['file'] . ' ' . $symbol['line'], (new SymbolFinder($this->root, $index))->find($name)->symbols);
    }
}
