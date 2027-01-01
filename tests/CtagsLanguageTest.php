<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use InvalidArgumentException;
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
use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Navigate\SymbolFinder;

final class CtagsLanguageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-ctags-' . bin2hex(random_bytes(6));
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

    /** @param list<string> $expected */
    #[DataProvider('sources')]
    public function testEveryLanguageIsReadByTheSameRules(string $language, string $file, string $source, ?string $namespace, array $expected): void
    {
        $this->needsCtags();
        $this->put($file, $source);
        $index = AgentMapBuilder::forLanguages([$language], new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);

        self::assertSame('ctags:' . $language . '+structural-only', $index->backend);
        self::assertArrayHasKey($language, $index->fingerprint->toolVersions ?? []);
        self::assertSame($language, $index->file($file)?->language);
        self::assertSame($namespace, $index->file($file)->namespace);
        self::assertSame($expected, $this->declarations($index, $file));
    }

    /** @return iterable<string, array{string, string, string, ?string, list<string>}> */
    public static function sources(): iterable
    {
        yield 'Go' => ['go', 'shop/order.go', <<<'GO'
            package shop

            const Max = 3

            type Store interface {
            	Find(id ID) (*Order, error)
            }

            type Order struct {
            	Rows []string
            }

            func (o *Order) Total(tax float64, signal <-chan int, more ...string) (float64, error) {
            	local := 1
            	return 1, nil
            }
            GO, 'shop', [
            'constant Max 3-3',
            'interface Store 5-7',
            'function Store.Find(id ID): (*Order, error) 6-6',
            'struct Order 9-11',
            'function Order.Total(tax float64, signal <-chan int, more ...string): (float64, error) 13-16',
        ]];
        yield 'Python' => ['python', 'order.py', <<<'PY'
            class Base:
                size = 2

            class Order(Base):
                def total(self, tax: float = 1.0, *rest) -> float:
                    def inner(x):
                        return x
                    class Local:
                        def hidden(self): pass
                    return inner(tax)

                async def load(self): pass
            PY, '', [
            'class Base 1-2',
            'class Order 4-12 extends order.py#Base',
            'function Order.total(self, tax: float = 1.0, *rest): float 5-10',
            'function Order.load(self) 12-12',
        ]];
        yield 'Rust' => ['rust', 'src/order.rs', <<<'RS'
            pub trait Priced {
                fn total(&self, tax: f64) -> f64;
            }

            pub struct Order {
                rows: Vec<String>,
            }

            impl Order {
                pub fn sum<T>(
                    &self,
                    with: Map<String, T>,
                ) -> Option<T>
                where
                    T: Copy,
                {
                    None
                }

                fn empty() {}
            }
            RS, 'src', [
            'interface Priced 1-3',
            'function Priced.total(&self, tax: f64): f64 2-2',
            'struct Order 5-7',
            'function Order.sum(&self, with: Map<String, T>): Option<T> 10-18',
            'function Order.empty() 20-20',
        ]];
        yield 'Java' => ['java', 'shop/Order.java', <<<'JAVA'
            package shop;

            public class Order extends Base<Map<String, Row>> implements Priced {
                static final int MAX = 3;

                public Order(String id) {
                }

                double total(Map<String, Integer> tax, int... rest) {
                    return 1;
                }

                double total() { return 1; }

                interface Row { String text(); }
            }
            JAVA, 'shop', [
            'class Order 3-16 extends Base Priced',
            'function Order.Order(String id) 6-7',
            'function Order.total(Map<String, Integer> tax, int... rest) 9-11',
            'interface Order.Row 15-15',
            'function Order.Row.text() 15-15',
        ]];
        yield 'Kotlin' => ['kotlin', 'Order.kt', <<<'KT'
            package shop.orders

            interface Priced {
                fun total(tax: Double, then: (Int) -> Unit = {}): Double
            }

            class Order(val id: String) : Priced {
                override fun total(
                    tax: Double,
                    then: (Int) -> Unit,
                ): Double {
                    return tax
                }
            }

            fun Order.show(): String = id
            KT, 'shop.orders', [
            'interface Priced 3-5',
            'function Priced.total(tax: Double, then: (Int) -> Unit = {}) 4-4',
            'class Order 7-14',
            'function Order.total(tax: Double, then: (Int) -> Unit) 8-13',
            'function show() 16-16',
        ]];
    }

    public function testAProjectAddsALanguageWithItsOwnCommand(): void
    {
        $this->put('tools/declarations.php', <<<'PHP'
            <?php
            while (($path = fgets(STDIN)) !== false) {
                $path = rtrim($path, "\n");
                foreach (file($path) as $i => $line) {
                    if (preg_match('/^def (\w+)/', $line, $m)) {
                        echo json_encode(['name' => $m[1], 'path' => $path, 'line' => $i + 1, 'kind' => 'func']), "\n";
                    }
                }
            }
            PHP);
        $this->put('a b/"one".my', "def first(x, y)\n  body\n\ndef second\n");
        $this->put('B.php', "<?php\n\nclass B {}\n");
        $mine = new CtagsLanguage('mine', ['.my'], [PHP_BINARY, 'tools/declarations.php']);
        $all = Languages::known()->with($mine);

        $index = AgentMapBuilder::forLanguages($all->only(['mine', 'php']), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
        self::assertSame(['function first(x, y) 1-2', 'function second() 4-4'], $this->declarations($index, 'a b/"one".my'));
        self::assertSame('simple-php-code-parser+' . $mine->backend() . '+structural-only', $index->backend);
        // Who reads only the map knows the name of the language, and not how to read it.
        self::assertSame(['php', 'mine'], AgentMapBuilder::languagesForBackend($index->backend));
        self::assertSame(' --languages=php,mine', AgentMapBuilder::languagesOptionForBackend($index->backend));
        self::assertSame(4, (new SymbolFinder($this->root, $index))->find('second')->symbols[0]['line']);

        // The command line knows it where its caller does.
        ob_start();
        self::assertSame(0, (new AgentMapApplication(languages: $all))->run(['agent-map', 'build', '--root=' . $this->root, '--languages=mine', '--out=' . $this->root . '/map.json']));
        self::assertStringContainsString('Wrote 1 file(s)', (string) ob_get_clean());
    }

    public function testAnotherCommandIsAnotherReader(): void
    {
        $ctags = new CtagsLanguage('mine', ['.my']);
        $one = new CtagsLanguage('mine', ['.my'], ['one']);
        $two = new CtagsLanguage('mine', ['.my'], ['two']);
        self::assertCount(3, array_unique([$ctags->backend(), $one->backend(), $two->backend()]));
    }

    /** @param non-empty-list<string> $command */
    #[DataProvider('failures')]
    public function testACommandThatFailsFailsTheBuildAndSaysWhy(array $command, string $message): void
    {
        $this->put('a.my', "one\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        AgentMapBuilder::forLanguages(Languages::from([new CtagsLanguage('mine', ['.my'], $command)]), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
    }

    /** @return iterable<string, array{non-empty-list<string>, string}> */
    public static function failures(): iterable
    {
        yield 'no such program' => [['./no-such-program', 'x'], 'Parsing failed for a.my. "./no-such-program x" did not run: it cannot be started.'];
        yield 'no such ctags' => [['ctags', '--no-such-option'], '"ctags --no-such-option" '];
        yield 'an error' => [[PHP_BINARY, '-r', 'fwrite(STDERR, "no licence"); exit(3);'], '" failed (exit 3): no licence.'];
        yield 'no JSON' => [[PHP_BINARY, '-r', 'echo "a.my 1";'], '" wrote a line that is not JSON: a.my 1'];
    }

    /** @param callable(): mixed $make */
    #[DataProvider('mistakes')]
    public function testAMistakeInADefinitionIsNamed(callable $make, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $make();
    }

    /** @return iterable<string, array{callable(): mixed, string}> */
    public static function mistakes(): iterable
    {
        yield 'name' => [static fn (): CtagsLanguage => new CtagsLanguage('C++', ['.cpp']), 'The name of a language has'];
        yield 'suffix' => [static fn (): CtagsLanguage => new CtagsLanguage('ruby', ['rb']), 'The end of a file name begins with a dot'];
        yield 'PHP' => [static fn (): Languages => Languages::known()->with(new CtagsLanguage('php', ['.php'])), 'agent-map reads PHP itself'];
        yield 'the same files' => [
            static fn (): Languages => Languages::known()->with(new CtagsLanguage('flow', ['.js.flow', '.js']))->only(['typescript', 'flow']),
            'Both typescript and flow would read the files that end with .js.',
        ];
    }

    public function testSetupCanAskWhatIsMissing(): void
    {
        $this->put('tools/read', "#!/bin/sh\n");
        self::assertSame('`tools/read`', (new CtagsLanguage('mine', ['.my'], ['tools/read']))->missing($this->root));
        chmod($this->root . '/tools/read', 0o755);
        self::assertNull((new CtagsLanguage('mine', ['.my'], ['tools/read']))->missing($this->root));
        self::assertNull((new CtagsLanguage('mine', ['.my'], ['sh', 'x']))->missing($this->root));
        $path = getenv('PATH');
        putenv('PATH=' . $this->root);
        try {
            self::assertSame('Universal Ctags on PATH as `ctags`', (new CtagsLanguage('ruby', ['.rb']))->missing($this->root));
        } finally {
            putenv('PATH=' . $path);
        }
    }

    public function testADefinitionOfTheProjectReplacesTheKnownOne(): void
    {
        $own = new CtagsLanguage('go', ['.go'], ['own-go-tags']);
        self::assertSame($own->backend(), Languages::known()->with($own)->only(['go'])->backend());
    }

    public function testTheOutputOfABuildIsLeftOutAndAPackageOfThatNameIsNot(): void
    {
        $java = Languages::known()->only(['java'])->all()[0];
        self::assertTrue($java->isGenerated('target/generated/A.java'));
        self::assertTrue($java->isGenerated('api/build/A.java'));
        self::assertFalse($java->isGenerated('src/main/java/org/shop/build/A.java'));
        self::assertFalse($java->isGenerated('api/src/main/java/target/A.java'));
    }

    /** @return list<string> */
    private function declarations(AgentMapIndex $index, string $file): array
    {
        return array_map(static function (SymbolEntry $symbol): string {
            $signature = implode(', ', array_map(static fn (ParameterEntry $parameter): string => $parameter->name, $symbol->parameters));

            return $symbol->kind . ' ' . $symbol->name . ($symbol->kind === 'function' ? '(' . $signature . ')' : '')
                . ($symbol->nativeReturnType === null ? '' : ': ' . $symbol->nativeReturnType) . ' ' . $symbol->lineStart . '-' . $symbol->lineEnd
                . ($symbol->extends === [] ? '' : ' extends ' . implode(' ', $symbol->extends));
        }, $index->file($file)->symbols ?? []);
    }

    private function put(string $file, string $text): void
    {
        if (!is_dir(dirname($this->root . '/' . $file))) {
            mkdir(dirname($this->root . '/' . $file), 0o775, true);
        }
        file_put_contents($this->root . '/' . $file, $text);
    }

    /** Skips locally; fails where the program is promised (CI sets AGENT_MAP_REQUIRE_CTAGS=1). */
    private function needsCtags(): void
    {
        if (str_contains((string) shell_exec('ctags --version 2>/dev/null'), 'Universal Ctags')) {
            return;
        }
        if (getenv('AGENT_MAP_REQUIRE_CTAGS') === '1') {
            self::fail('AGENT_MAP_REQUIRE_CTAGS=1 forbids skipping the tests with Universal Ctags.');
        }
        self::markTestSkipped('Universal Ctags is not installed.');
    }
}
