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
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Inspect\ScopeSelector;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\Rename\FunctionRenamePlan;
use voku\AgentMap\Rename\FunctionRenamePlanner;

/** Uses of a PHP function that PHPStan does not report. Without them a plan is `safe`, and the program breaks. */
final class FunctionRenameGapsTest extends TestCase
{
    private const array FILES = [
        'Dead' => "namespace Dead;\nfunction total(): int { return 1; }\nfunction run(): int { return 2; return total(); }",
        'UnusedTrait' => "namespace UnusedTrait;\nfunction total(): int { return 1; }\ntrait Sums { public function sum(): int { return total(); } }",
        'SameLine' => "namespace SameLine;\nfunction total(int \$n = 0): int { return \$n; }\nfunction run(): int { return \\SameLine\\total(total(1)); }",
        'Twice' => "namespace Twice;\nif (PHP_VERSION_ID > 80000) { function total(): int { return 1; } } else { function total(): int { return 2; } }\nfunction run(): int { return total(); }",
        'Guard' => "namespace Guard;\nfunction total(): int { return 1; }\nfunction run(): int { return function_exists('Guard\\total') ? 1 : 0; }",
        'Callback' => "namespace Callback;\nfunction total(int \$n): int { return \$n; }\n/** @return list<int> */\nfunction run(): array { return array_map('\\\\Callback\\\\total', [1]); }",
        'Texts' => "namespace Texts;\nfunction own(callable \$f): int { return count(array_map(\$f, [1])); }\nfunction first(int \$n): int { return \$n; }\nfunction second(int \$n): int { return \$n; }\nfunction third(int \$a, int \$b): int { return \$a <=> \$b; }\nfunction fourth(string \$text): string { return \$text; }\nfunction fifth(int \$n): bool { return \$n > 1; }\nfunction sixth(int \$n): int { return \$n; }\nfunction run(): void {\n own('Texts\\first');\n \$by = 'Texts\\second';\n array_udiff([1], [2], 'Texts\\third');\n ob_start('Texts\\fourth');\n new \\CallbackFilterIterator(new \\ArrayIterator([1]), 'Texts\\fifth');\n array_map(array: [1], callback: 'Texts\\sixth');\n}",
        'NoCalls' => "namespace NoCalls;\nfunction total(): int { return 1; }\n/** @param array<string, int> \$row */\nfunction run(array \$row, string \$key): int {\n if (\$key === 'NoCalls\\total' || in_array(\$key, ['NoCalls\\total'], true)) { return strlen('NoCalls\\total'); }\n return \$row['NoCalls\\total'] + count(['NoCalls\\total' => 1]) + total();\n}",
        'Hidden' => "namespace Hidden;\nfunction total(): int { return 1; }\nfunction sum(): int { return 2; }\ntrait Nobody { public function both(): int { return total() + sum(); } }",
        'Basket' => "final class Basket { public function add(): int { return 1; } }",
        'OtherBasket' => "namespace Other;\nfinal class Basket { public function add(): int { return 1; } }",
        'plain' => "function total(): int { return 5; }\nfunction run_plain(): int { return total(); }",
        'Library' => "namespace Library;\nfunction inside(): int { return \\library_total() + total(); }\nfunction total(): int { return 1; }\nfunction alone(): int { return 1; }\nfunction run(): int { return alone(); }",
        'Words' => "namespace Words;\nfunction total(): int { return 1; }\nfunction run(): string { return str_replace('Words\\total', 'x', 'text') . total(); }",
        'global' => "function shared_total(): int { return 1; }",
        'Same' => "namespace Same;\nfunction shared_total(): int { return 2; }",
        'Importer' => "namespace Importer;\nuse function shared_total;\nfunction fresh(): int { return 9; }\nfunction run(): int { return shared_total(); }",
        'Blocks' => "namespace Blocks\\One { function total(): int { return 1; } function run(): int { return total(); } }\nnamespace Blocks\\Two { use function Blocks\\Three\\fresh; function run(): int { return fresh(); } }\nnamespace Blocks\\Three { function fresh(): int { return 1; } }",
        'NewName' => "namespace NewName;\nfunction total(): int { return 1; }\nfunction run(): int { return total(); return missing(); }",
        'Nowhere' => "namespace Nowhere;\nfunction total(): int { return 1; }",
        'Cart' => "namespace Shop;\nfinal class Cart { public function __construct() {} }\nfunction run(): Cart { return new cart(); }",
    ];

    private static ?AgentMapIndex $map = null;

    private static string $root = '';

    public static function setUpBeforeClass(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            return;
        }
        self::$root = sys_get_temp_dir() . '/agent-map-function-gaps-' . bin2hex(random_bytes(6));
        mkdir(self::$root . '/src', 0o775, true);
        foreach (self::FILES as $name => $code) {
            file_put_contents(self::$root . '/src/' . $name . '.php', "<?php\n" . $code . "\n");
        }
        // Functions that PHPStan knows, and the map does not.
        mkdir(self::$root . '/vendor', 0o775);
        file_put_contents(self::$root . '/vendor/autoload.php', "<?php\nrequire_once __DIR__ . '/library.php';\n");
        file_put_contents(self::$root . '/vendor/library.php', "<?php\nfunction library_total(): int { return 9; }\n");
        // Line ends of an old Macintosh.
        file_put_contents(self::$root . '/src/OldLines.php', "<?php\rnamespace OldLines;\rfunction total(): int { return 1; }\rfunction run(): int {\r return total();\r}\r");
        self::$map = (new AgentMapBuilder())->build(self::$root, ['src'], []);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$root !== '') {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir(self::$root);
            self::$root = '';
            self::$map = null;
        }
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function renames(): iterable
    {
        yield 'a call behind a return' => ['Dead\total', 'sum', 'review_required', 'src/Dead.php:4 PHPStan did not analyse this call of total(), and it keeps the old name.'];
        yield 'a call in a trait that no class uses' => ['UnusedTrait\total', 'sum', 'review_required', 'src/UnusedTrait.php:4 PHPStan did not analyse this call of total()'];
        yield 'a qualified call on the same line' => ['SameLine\total', 'sum', 'blocked', 'exactly one unqualified "total"'];
        yield 'two declarations' => ['Twice\total', 'sum', 'blocked', 'src/Twice.php declares total more than once.'];
        yield 'a question for the name' => ['Guard\total', 'sum', 'review_required', 'src/Guard.php:4 This text is the name of the function and can become a call'];
        yield 'a callback by name' => ['Callback\total', 'sum', 'review_required', 'src/Callback.php:5 This text is the name of the function and can become a call'];
        yield 'a text that is no callback' => ['Words\total', 'sum', 'safe', ''];
        foreach (['first' => 11, 'second' => 12, 'third' => 13, 'fourth' => 14, 'fifth' => 15, 'sixth' => 16] as $name => $line) {
            yield 'a text that can become a call: ' . $name => ['Texts\\' . $name, 'sum', 'review_required', 'src/Texts.php:' . $line . ' This text is the name of the function and can become a call'];
        }
        yield 'texts that cannot' => ['NoCalls\total', 'sum', 'safe', ''];
        yield 'calls of a function of their own namespace' => ['\total', 'sum', 'safe', ''];
        yield 'a library has the new name' => ['\total', 'library_total', 'blocked', 'src/Library.php:3 calls a function library_total already, which is not in the map.'];
        yield 'the import hides a function of the caller' => ['\shared_total', 'fresh', 'blocked', 'Call at src/Importer.php:5-5 would reach Importer\fresh instead.'];
        yield 'the new name is imported in another namespace of the file' => ['Blocks\One\total', 'fresh', 'safe', ''];
        yield 'a call has the new name and no function' => ['NewName\total', 'missing', 'blocked', 'Call at src/NewName.php:4-4 has the new name already'];
        yield 'lines that end with CR' => ['OldLines\total', 'sum', 'safe', ''];
    }

    #[DataProvider('renames')]
    public function testADoubtIsNotSafe(string $function, string $newName, string $status, string $says): void
    {
        $plan = (new FunctionRenamePlanner())->plan($this->map(), $function, $newName);
        $doubts = array_map(static fn ($spot): string => $spot->path . ':' . $spot->lineStart . ' ' . $spot->message, $plan->blindSpots);

        self::assertSame($status, $plan->status, implode("\n", [...$plan->blockers, ...$doubts]));
        self::assertStringContainsString($says, implode("\n", [...$plan->blockers, ...$doubts]));
        if ($status === FunctionRenamePlan::STATUS_SAFE) {
            self::assertCount(2, $plan->edits);
        }
    }

    public function testCallersSayWhatIsNotKnown(): void
    {
        $dead = $this->callersOf('function:Dead\total');
        self::assertSame([], $dead[0]);
        self::assertSame(['src/Dead.php:4'], $dead[1]);
        self::assertSame([[], []], $this->callersOf('function:Nowhere\total'));
    }

    public function testAClassInOtherLetterCaseIsTheSame(): void
    {
        $targets = [];
        foreach ($this->map()->relations as $relation) {
            if ($relation->kind === 'instantiates') {
                $targets[] = $relation->targetIds;
            }
        }
        self::assertContains(['class:Shop\Cart'], $targets);
        self::assertNotContains(['class:Shop\cart'], $targets);
    }

    public function testABackslashNamesWhatIsInNoNamespace(): void
    {
        $selector = new ScopeSelector();
        self::assertSame(['Same\shared_total (src/Same.php #L3)', '\shared_total (src/global.php #L2)'], $selector->select($this->map(), 'shared_total')->candidates);
        self::assertSame('src/global.php', $selector->select($this->map(), '\shared_total')->target?->file);
        self::assertSame('src/Same.php', $selector->select($this->map(), '\Same\shared_total')->target?->file);

        self::assertSame('ambiguous', $selector->select($this->map(), 'Basket::add')->status);
        self::assertSame('src/Basket.php', $selector->select($this->map(), '\Basket::add')->target?->file);
        self::assertSame('src/Basket.php', $this->map()->resolveMethod('\Basket::add')->file->path);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("- Same\shared_total\n- \\shared_total");
        (new FunctionRenamePlanner())->plan($this->map(), 'shared_total', 'sum');
    }

    public function testAFileThatIsGoneIsNoError(): void
    {
        $map = $this->map();
        rename(self::$root . '/src/Words.php', self::$root . '/Words.php');
        try {
            self::assertSame([[], []], $this->callersOf('function:Nowhere\total'));
        } finally {
            rename(self::$root . '/Words.php', self::$root . '/src/Words.php');
        }
        self::assertNotSame([], $map->files);
    }

    /** @return array{list<string>, list<string>} */
    private function callersOf(string $id): array
    {
        $found = $this->map()->symbolById($id);
        self::assertNotNull($found);
        $edges = (new PhpLanguage())->callersOf($this->map(), new Declaration($found['file'], $found['symbol']));
        $at = static fn ($relation): string => $relation->file . ':' . $relation->lineStart;

        return [array_map($at, $edges->relations), array_map($at, $edges->unresolved)];
    }

    private function map(): AgentMapIndex
    {
        return self::$map ?? self::markTestSkipped('The calls of a PHP function need phpstan/phpstan.');
    }
}
