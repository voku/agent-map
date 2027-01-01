<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Rename\FunctionRenamePlan;
use voku\AgentMap\Rename\FunctionRenamePlanner;

/**
 * Most of these tests have a program in place of the compiler that answers as Blood 0.0.28 does, because few machines have
 * one. `testTheCompilerItself` runs the real one where there is one.
 */
final class BloodRenameTest extends TestCase
{
    private const array PROJECT = [
        'package.blood' => "Package {\n    name: \"shop\"\n    entry: \"shop.main\"\n}\n",
        'main.blood' => "namespace shop\n\npub fn main() {}\n",
        'cart/cart.blood' => <<<'BLOOD'
            namespace shop.cart

            /// What total gives is the sum of an order.
            priv fn total(n: i64) -> i64 { n * 2 }

            pub struct Order { total: i64 }

            fn with_local(n: i64) -> i64 { let sum = n + 1; total(sum) }

            fn in_text(n: i64) -> str { "total is ${total(n)}" }

            BLOOD,
        'cart/other.blood' => "namespace shop.cart\n\nfn elsewhere(o: Order) -> i64 { total(o.total) }\n",
        'README.md' => "The total is made by `total`.\n",
    ];

    private string $root;
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) getenv('PATH');
        $this->root = sys_get_temp_dir() . '/agent-map-blood-rename-test-' . bin2hex(random_bytes(6));
        foreach (self::PROJECT as $path => $source) {
            $this->write('project/' . $path, $source);
        }
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        putenv('FAKE_BLOOD');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testThePlacesAreThoseOfBloodAlsoForAPrivateFunction(): void
    {
        $plan = $this->plan('total', 'amount');

        self::assertSame(FunctionRenamePlan::STATUS_SAFE, $plan->status, implode("\n", $plan->blockers));
        self::assertSame([
            'cart/cart.blood:4 declaration amount',
            'cart/cart.blood:8 reference amount',
            'cart/cart.blood:10 reference amount',
            'cart/other.blood:3 reference amount',
        ], $this->edits($plan));
        foreach ($plan->edits as $edit) {
            $source = self::PROJECT[$edit->path];
            self::assertSame('total', substr($source, $edit->startFilePos, $edit->endFilePos - $edit->startFilePos + 1));
            self::assertSame('sha256:' . hash('sha256', $source), $edit->sourceSha256);
            self::assertSame('blood_rewrite', $edit->resolution);
        }
    }

    public function testItSaysWhereTheOldNameStays(): void
    {
        $references = $this->plan('total', 'amount')->toArray()['non_php_references'] ?? null;

        self::assertIsArray($references);
        self::assertSame(
            [['comment_or_string', 'cart/cart.blood', 3], ['comment_or_string', 'cart/cart.blood', 10], ['markdown_reference', 'README.md', 1]],
            array_map(static fn (array $found): array => [$found['kind'], $found['path'], $found['line']], $references['references']),
        );
        self::assertSame(3, $references['total']);
    }

    public function testNothingInTheProjectChangesAndNoCopyStays(): void
    {
        $this->plan('total', 'amount');
        $copy = (string) file_get_contents($this->root . '/bin/ran-in');

        foreach (self::PROJECT as $path => $source) {
            self::assertStringEqualsFile($this->root . '/project/' . $path, $source);
        }
        self::assertStringStartsWith(sys_get_temp_dir() . '/agent-map-blood-', $copy);
        self::assertDirectoryDoesNotExist($copy);
        self::assertFileDoesNotExist($copy . '.blood');
    }

    public function testBloodWritesTheWholeNameWhereAVariableHasTheNewOne(): void
    {
        $plan = $this->plan('total', 'sum');

        self::assertSame(FunctionRenamePlan::STATUS_SAFE, $plan->status, implode("\n", $plan->blockers));
        self::assertContains('cart/cart.blood:8 reference shop.cart.sum', $this->edits($plan));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'the name is taken, which Blood only notes' => ['total', 'in_text', '', 'Blood: cannot rename declaration to `shop.cart.in_text`: target already exists (cart/cart.blood:4)'];
        yield 'Blood blocks it' => ['total', 'amount', 'blocked', 'Blood: may be a method (cart/cart.blood:8)'];
        yield 'the sources have an error' => ['total', 'amount', 'error', 'Blood: [load] rejected syntax_error'];
        yield 'no answer' => ['total', 'amount', 'crash', '`blood rewrite` gave no answer: it broke.'];
        yield 'more than the name would change' => ['total', 'if', 'raw', 'Blood would change more than the name in cart/cart.blood, for example to keep `if` apart from a word of the language. Choose another name.'];
        yield 'nothing was found' => ['total', 'amount', 'nothing', 'Blood did not find the function.'];
        yield 'another function was found' => ['total', 'amount', 'other', 'The places that were found belong to another function of this name.'];
        yield 'the entry point' => ['main', 'start', '', 'package.blood names shop.main, and Blood does not rename it there.'];
    }

    #[DataProvider('refusals')]
    public function testItIsBlocked(string $old, string $new, string $mode, string $blocker): void
    {
        $plan = $this->plan($old, $new, $mode);

        self::assertSame([$blocker], $plan->blockers);
        self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
        self::assertArrayNotHasKey('non_php_references', $plan->toArray());
    }

    public function testAUseInAFileThatTheMapDoesNotHaveBlocks(): void
    {
        $map = $this->map();
        $this->write('project/tools/late.blood', "namespace shop.cart\n\nfn late() -> i64 { total(1) }\n");

        self::assertSame(
            ['The function is used in tools/late.blood, which the map does not have. Build the map with this file too.'],
            $this->planWith($map, 'total', 'amount')->blockers,
        );
    }

    public function testAStaleMapBlocksBeforeBloodRuns(): void
    {
        $map = $this->map();
        $this->write('project/cart/other.blood', "namespace shop.cart\n");
        $plan = $this->planWith($map, 'total', 'amount', 'crash');

        self::assertSame([], $plan->blockers);
        self::assertSame(['cart/other.blood'], array_map(static fn ($stale): string => $stale->path, $plan->staleEvidence));
        self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
    }

    public function testWithoutTheCompilerItIsBlocked(): void
    {
        $map = $this->map();
        mkdir($this->root . '/empty');
        putenv('PATH=' . $this->root . '/empty');

        self::assertSame(
            ['The Blood compiler finds the places, and `blood` is not on the PATH.'],
            (new FunctionRenamePlanner())->plan($map, 'total', 'amount')->blockers,
        );
    }

    public function testThePathsAreThoseOfTheProjectWhenThePackageIsBelowIt(): void
    {
        $this->write('above/composer.json', '{}');
        foreach (self::PROJECT as $path => $source) {
            $this->write('above/native/' . $path, $source);
        }
        $map = AgentMapBuilder::forLanguages(Languages::known()->only(['blood']))->build($this->root . '/above', ['native'], []);

        self::assertSame('native/cart/cart.blood:4 declaration amount', $this->edits($this->planWith($map, 'total', 'amount'))[0]);
    }

    public function testMentionsAreInCommentsAndStringsOnly(): void
    {
        $source = "// total\nfn a() { total(1) }\nfn b() -> str { \"a total\" }\nfn totals() { 'total'; r#total }\n";

        self::assertSame([3, strpos($source, 'total"'), strpos($source, "total'")], BloodSymbolExtractor::mentions($source, 'total'));
    }

    public function testTheCompilerItself(): void
    {
        if (ToolProcess::find('blood') === null) {
            self::markTestSkipped('The Blood compiler is not installed.');
        }
        $planner = new FunctionRenamePlanner();
        $map = $this->map();

        $plan = $planner->plan($map, 'total', 'sum');
        self::assertSame([
            'cart/cart.blood:4 declaration sum',
            'cart/cart.blood:8 reference shop.cart.sum',
            'cart/cart.blood:10 reference sum',
            'cart/other.blood:3 reference sum',
        ], $this->edits($plan), implode("\n", $plan->blockers));
        self::assertStringContainsString('target already exists', $planner->plan($map, 'total', 'in_text')->blockers[0] ?? '');
        self::assertStringContainsString('Blood would change more than the name', $planner->plan($map, 'total', 'if')->blockers[0] ?? '');
    }

    private function plan(string $old, string $new, string $mode = ''): FunctionRenamePlan
    {
        return $this->planWith($this->map(), $old, $new, $mode);
    }

    private function planWith(AgentMapIndex $map, string $old, string $new, string $mode = ''): FunctionRenamePlan
    {
        $this->write('bin/blood', str_replace('PHP_BINARY', PHP_BINARY, self::COMPILER));
        chmod($this->root . '/bin/blood', 0o755);
        putenv('PATH=' . $this->root . '/bin' . PATH_SEPARATOR . $this->path);
        putenv('FAKE_BLOOD=' . $mode);

        return (new FunctionRenamePlanner())->plan($map, $old, $new);
    }

    private function map(): AgentMapIndex
    {
        return AgentMapBuilder::forLanguages(Languages::known()->only(['blood']))->build($this->root . '/project', ['.'], []);
    }

    /** @return list<string> */
    private function edits(FunctionRenamePlan $plan): array
    {
        return array_map(static fn ($edit): string => $edit->path . ':' . $edit->lineStart . ' ' . $edit->role . ' ' . $edit->replacement, $plan->edits);
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o775, true);
        }
        file_put_contents($file, $content);
    }

    /** Renames calls and the declaration in the directory it runs in, and like Blood it finds nothing for a `priv fn`. */
    private const string COMPILER = <<<'PHP'
        #!PHP_BINARY
        <?php
        $mode = getenv('FAKE_BLOOD');
        file_put_contents(__DIR__ . '/ran-in', getcwd());
        if (array_slice($argv, 1, 2) !== ['--json', 'rewrite'] || array_slice($argv, 4) !== ['--apply', '--allow-dirty'] || $mode === 'crash') {
            fwrite(STDERR, "it broke\n");
            exit(3);
        }
        preg_match('~from: "([\w.]+)\.(\w+)", to: "\1\.(\w+)", origin: \.Workspace~', file_get_contents($argv[3]), $rule);
        [, $namespace, $old, $new] = $rule;
        if ($mode === 'error') {
            echo json_encode(['ok' => false, 'error' => 'resolve_failed', 'message' => "[load] rejected syntax_error\n"]);
            exit(1);
        }
        if ($mode === 'blocked') {
            echo json_encode(['ok' => false, 'files' => [], 'blocked' => [['path' => 'cart/cart.blood', 'line' => 8, 'message' => 'may be a method']]]);
            exit(1);
        }
        $files = [];
        $notes = [];
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS));
        $sources = [];
        foreach ($all as $file) {
            $sources[substr($file->getPathname(), 2)] = file_get_contents($file->getPathname());
        }
        ksort($sources);
        $found = preg_match('~^(?!priv )[^\n]*fn ' . $old . '\(~m', implode("\n", $sources)) === 1 && $mode !== 'nothing';
        foreach ($found ? $sources : [] as $path => $source) {
            if (preg_match('~fn ' . $new . '\(~', $source, $at, PREG_OFFSET_CAPTURE) === 1) {
                $notes[] = ['path' => $path, 'line' => 4, 'message' => 'cannot rename declaration to `' . $namespace . '.' . $new . '`: target already exists'];
            }
            if ($mode === 'other' && $path === 'cart/cart.blood') {
                continue;
            }
            $lines = explode("\n", $source);
            $edits = 0;
            foreach ($lines as $number => $line) {
                $name = ($mode === 'raw' ? 'r#' : '') . (str_contains($line, 'let ' . $new) ? $namespace . '.' : '') . $new;
                $lines[$number] = preg_replace('~\b' . $old . '(?=\()~', $name, $line, -1, $count);
                $edits += $count;
            }
            if ($edits > 0) {
                file_put_contents($path, implode("\n", $lines));
                $files[] = ['path' => $path, 'edits' => $edits];
            }
        }
        echo json_encode(['ok' => true, 'files' => $files] + ($notes === [] ? [] : ['notes' => $notes]));
        PHP;
}
