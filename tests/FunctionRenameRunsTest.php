<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Rename\FunctionRenamePlan;
use voku\AgentMap\Rename\FunctionRenamePlanner;

/** Small programs, and PHP itself as the judge: after a `safe` rename of a function each prints what it printed before. */
final class FunctionRenameRunsTest extends TestCase
{
    /** Each program is a file, and `run()` in its namespace is called. */
    private const array PROGRAMS = [
        'LetterCase' => 'function old(int $n): int { return $n; } function run(): int { return OLD(1) + old(2) + Old(3); }',
        'CallableSyntax' => 'function old(int $n): int { return $n; } function run(): int { return array_sum(array_map(old(...), [1, 2])) + array_sum(array_map(Old(...), [3])); }',
        'Imported' => 'use function Programs\Exported\imported; use function Programs\Exported\imported as all; function run(): int { return array_sum(array_map(imported(...), [1])) + array_sum(array_map(all(...), [1])); }',
        'Exported' => 'function imported(int $n): int { return $n; } function run(): int { return imported(1); }',
        'HidesBuiltIn' => 'function old(string $text): int { return 7; } function run(): int { return strlen("four") + old("x"); }',
        'NamesBuiltIn' => 'function old(string $text): int { return 7; } function run(): int { return \strlen("four") + old("x"); }',
        'ImportsBuiltIn' => 'use function strlen; function other(): int { return strlen("four"); } function run(): int { return other(); }',
        'HidesGlobal' => 'function old(): int { return 7; } function run(): int { return program_total() + old(); }',
        'TakenHere' => 'function fresh(): int { return 1; } function run(): int { return program_total() + fresh(); }',
        'ImportsTheName' => 'use function Programs\TakenHere\fresh; function run(): int { return program_sum() + fresh(); }',
    ];

    private static string $root = '';

    private static AgentMapIndex $map;

    public static function setUpBeforeClass(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            return;
        }
        self::$root = sys_get_temp_dir() . '/agent-map-function-runs-' . bin2hex(random_bytes(6));
        mkdir(self::$root . '/src', 0o775, true);
        foreach (self::PROGRAMS as $name => $code) {
            file_put_contents(self::$root . '/src/' . $name . '.php', "<?php\n\nnamespace Programs\\" . $name . ";\n\n" . $code . "\n");
        }
        file_put_contents(self::$root . '/src/global.php', "<?php\n\nfunction program_total(): int { return 20; }\nfunction program_sum(): int { return 30; }\nfunction program_old(): int { return program_total(); }\n");
        self::$map = (new AgentMapBuilder())->build(self::$root, ['src'], []);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$root === '') {
            return;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(self::$root);
        self::$root = '';
    }

    protected function setUp(): void
    {
        if (self::$root === '') {
            self::markTestSkipped('A rename of a PHP function needs phpstan/phpstan.');
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function renames(): iterable
    {
        yield 'a call in other letter case' => ['Programs\LetterCase\old', 'fresh', ''];
        yield 'a closure of the function' => ['Programs\CallableSyntax\old', 'fresh', ''];
        yield 'closures of an imported function' => ['Programs\Exported\imported', 'fresh', 'exactly one unqualified "imported"'];
        yield 'the new name hides a function of PHP' => ['Programs\HidesBuiltIn\old', 'strlen', 'Call at src/HidesBuiltIn.php:5-5 means the global function strlen and would reach the renamed one.'];
        yield 'the function of PHP is called with a backslash' => ['Programs\NamesBuiltIn\old', 'strlen', ''];
        yield 'the function of PHP is imported' => ['Programs\ImportsBuiltIn\other', 'strlen', 'src/ImportsBuiltIn.php already imports a function as strlen.'];
        yield 'the new name hides a global function' => ['Programs\HidesGlobal\old', 'Program_Total', 'Call at src/HidesGlobal.php:5-5 means the global function program_total and would reach the renamed one.'];
        yield 'a caller has a function of the new name' => ['program_total', 'fresh', 'Call at src/TakenHere.php:5-5 would reach Programs\TakenHere\fresh instead.'];
        yield 'a caller imports a function of the new name' => ['program_sum', 'fresh', 'src/ImportsTheName.php already imports a function as fresh.'];
        yield 'PHP has this function' => ['program_old', 'StrLen', 'PHP itself has the function strlen.'];
        yield 'no doubt at all' => ['program_old', 'program_new', ''];
    }

    #[DataProvider('renames')]
    public function testTheProgramPrintsTheSame(string $function, string $newName, string $blocker): void
    {
        $plan = (new FunctionRenamePlanner())->plan(self::$map, $function, $newName);

        if ($blocker !== '') {
            self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
            self::assertStringContainsString($blocker, implode("\n", $plan->blockers));

            return;
        }
        self::assertSame([], $plan->blockers);
        self::assertSame(FunctionRenamePlan::STATUS_SAFE, $plan->status);
        self::assertSame($this->printed([]), $this->printed($this->applied($plan)));
    }

    public function testAWordOfPhpIsNoName(): void
    {
        foreach (['print', 'List', 'match', 'assert'] as $word) {
            try {
                (new FunctionRenamePlanner())->plan(self::$map, 'program_old', $word);
                self::fail($word);
            } catch (InvalidArgumentException $exception) {
                self::assertSame('PHP does not allow a function of this name: ' . $word, $exception->getMessage());
            }
        }
    }

    /** @return array<string, string> */
    private function applied(FunctionRenamePlan $plan): array
    {
        $files = [];
        foreach (array_reverse($plan->edits) as $edit) {
            $files[$edit->path] ??= (string) file_get_contents(self::$root . '/' . $edit->path);
            $files[$edit->path] = substr_replace($files[$edit->path], $edit->replacement, $edit->startFilePos, $edit->endFilePos - $edit->startFilePos + 1);
        }

        return $files;
    }

    /** @param array<string, string> $changed */
    private function printed(array $changed): string
    {
        $directory = self::$root . '/run' . count($changed);
        @mkdir($directory . '/src', 0o775, true);
        $main = "<?php\n";
        foreach (array_map(static fn (FileEntry $file): string => $file->path, self::$map->files) as $path) {
            file_put_contents($directory . '/' . $path, $changed[$path] ?? (string) file_get_contents(self::$root . '/' . $path));
            $main .= 'require __DIR__ . ' . var_export('/' . $path, true) . ";\n";
        }
        foreach (array_keys(self::PROGRAMS) as $name) {
            $main .= 'echo \Programs\\' . $name . "\\run(), ' ';\n";
        }
        file_put_contents($directory . '/main.php', $main);
        $run = ToolProcess::run([PHP_BINARY, $directory . '/main.php'], '', 30);
        self::assertSame(0, $run->exitCode, $run->output . $run->error);

        return $run->output;
    }
}
