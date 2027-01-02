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
        yield 'a question for the name' => ['Guard\total', 'sum', 'review_required', 'src/Guard.php:4 This text names the function for PHP'];
        yield 'a callback by name' => ['Callback\total', 'sum', 'review_required', 'src/Callback.php:5 This text names the function for PHP'];
        yield 'a text that is no callback' => ['Words\total', 'sum', 'safe', ''];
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
        self::assertSame([['class:Shop\Cart']], $targets);
    }

    public function testABackslashNamesTheFunctionInNoNamespace(): void
    {
        $selector = new ScopeSelector();
        self::assertSame(['\Same\shared_total (src/Same.php #L3)', '\shared_total (src/global.php #L2)'], $selector->select($this->map(), 'shared_total')->candidates);
        self::assertSame('src/global.php', $selector->select($this->map(), '\shared_total')->target?->file);
        self::assertSame('src/Same.php', $selector->select($this->map(), '\Same\shared_total')->target?->file);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("- \\Same\shared_total\n- \\shared_total");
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
