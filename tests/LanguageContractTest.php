<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\CliApplication;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Extract\TypeScriptSymbolExtractor;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\FindsCallers;
use voku\AgentMap\Language\Language;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\RenamesFunctions;
use voku\AgentMap\Language\ServerLanguage;
use voku\AgentMap\Language\ToolLanguage;

/**
 * The same small shop in every language, and the same questions through the same commands: whoever uses agent-map must not
 * need to know which language it is, PHP included. What only one language does is tested with that language.
 *
 * In every shop `page` calls `total` twice, nobody calls `page`, and `keep` stands beside `total`.
 */
final class LanguageContractTest extends TestCase
{
    /** @var array<string, array{program: ?string, files: array<string, string>, total: string, page: string, names: array{string, string, string}}> */
    private const array SHOPS = [
        'php' => [
            'program' => null,
            'files' => [
                'src/cart.php' => "<?php\n\nnamespace Shop;\n\nfunction total(int \$n): int\n{\n    return \$n;\n}\n\nfunction keep(): int\n{\n    return 1;\n}\n",
                'src/page.php' => "<?php\n\nnamespace Shop;\n\nfunction page(): int\n{\n    return total(1) + total(2);\n}\n",
            ],
            'total' => 'Shop\total', 'page' => 'Shop\page', 'names' => ['total', 'sum', 'keep'],
        ],
        'typescript' => [
            'program' => 'node',
            'files' => [
                'tsconfig.json' => '{"compilerOptions": {"module": "ESNext", "moduleResolution": "bundler", "types": []}}',
                'src/cart.ts' => "export function total(n: number): number {\n    return n;\n}\n\nexport function keep(): number {\n    return 1;\n}\n",
                'src/page.ts' => "import * as cart from './cart';\n\nexport function page(): number {\n    return cart.total(1) + cart.total(2);\n}\n",
            ],
            'total' => 'src/cart.ts#total', 'page' => 'src/page.ts#page', 'names' => ['total', 'sum', 'keep'],
        ],
        'blood' => [
            'program' => 'blood',
            'files' => [
                'package.blood' => "Package {\n    name: \"shop\"\n}\n",
                'src/cart.blood' => "namespace shop.cart\n\npub fn total(n: i64) -> i64 {\n    n\n}\n\npub fn keep() -> i64 {\n    1\n}\n",
                'src/page.blood' => "namespace shop.page\n\nfn page() -> i64 {\n    shop.cart.total(1) + shop.cart.total(2)\n}\n",
            ],
            'total' => 'src/cart.blood#total', 'page' => 'src/page.blood#page', 'names' => ['total', 'sum', 'keep'],
        ],
        'go' => [
            'program' => 'gopls',
            'files' => [
                'go.mod' => "module example.com/shop\n\ngo 1.21\n",
                'cart.go' => "package shop\n\nfunc total(n int) int {\n\treturn n\n}\n\nfunc keep() int {\n\treturn 1\n}\n",
                'page.go' => "package shop\n\nfunc Page() int {\n\treturn total(1) + total(2)\n}\n",
            ],
            'total' => 'cart.go#total', 'page' => 'page.go#Page', 'names' => ['total', 'sum', 'keep'],
        ],
        'python' => [
            'program' => 'pyright-langserver',
            'files' => [
                'cart.py' => "def total(n: int) -> int:\n    return n\n\n\ndef keep() -> int:\n    return 1\n",
                'page.py' => "import cart\n\n\ndef page() -> int:\n    return cart.total(1) + cart.total(2)\n",
            ],
            'total' => 'cart.py#total', 'page' => 'page.py#page', 'names' => ['total', 'amount', 'keep'],
        ],
        'rust' => [
            'program' => 'rust-analyzer',
            'files' => [
                'Cargo.toml' => "[package]\nname = \"shop\"\nversion = \"0.1.0\"\nedition = \"2021\"\n",
                'Cargo.lock' => "version = 3\n\n[[package]]\nname = \"shop\"\nversion = \"0.1.0\"\n",
                'src/lib.rs' => "mod cart;\nmod page;\n",
                'src/cart.rs' => "pub fn total(n: u32) -> u32 {\n    n\n}\n\npub fn keep() -> u32 {\n    1\n}\n",
                'src/page.rs' => "use crate::cart;\n\npub fn page() -> u32 {\n    cart::total(1) + cart::total(2)\n}\n",
            ],
            'total' => 'src/cart.rs#total', 'page' => 'src/page.rs#page', 'names' => ['total', 'sum', 'keep'],
        ],
        // A language that a project adds, with a language server.
        'zz' => [
            'program' => null,
            'files' => [
                'tags.php' => '<?php foreach (glob("*.zz") as $file) { foreach (file($file) as $i => $line) { if (preg_match("~^fn (\w+)~", $line, $m)) { echo json_encode(["_type" => "tag", "name" => $m[1], "path" => $file, "line" => $i + 1, "end" => $i + 1, "kind" => "function"]), "\n"; } } }',
                'cart.zz' => "fn total(n) { 1 }\nfn keep() { 1 }\n",
                'page.zz' => "fn page() { total(1); total(2) }\n",
            ],
            'total' => 'cart.zz#total', 'page' => 'page.zz#page', 'names' => ['total', 'sum', 'keep'],
        ],
        // A language that a project adds, with a program of its own.
        'yy' => [
            'program' => null,
            'files' => [
                'tags.php' => '<?php foreach (glob("*.yy") as $file) { foreach (file($file) as $i => $line) { if (preg_match("~^fn (\w+)~", $line, $m)) { echo json_encode(["_type" => "tag", "name" => $m[1], "path" => $file, "line" => $i + 1, "end" => $i + 1, "kind" => "function"]), "\n"; } } }',
                'cart.yy' => "fn total(n) { 1 }\nfn keep() { 1 }\n",
                'page.yy' => "fn page() { total(1); total(2) }\n",
            ],
            'total' => 'cart.yy#total', 'page' => 'page.yy#page', 'names' => ['total', 'sum', 'keep'],
        ],
    ];

    private string $root;

    private string $path;

    private string|false $compiler;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/agent-map-contract-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775);
        $this->path = (string) getenv('PATH');
        $this->compiler = getenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . ($this->compiler === false ? '' : '=' . $this->compiler));
        IndexReader::clearCache();
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{string}> */
    public static function languages(): iterable
    {
        foreach (array_keys(self::SHOPS) as $name) {
            yield $name => [$name];
        }
    }

    public function testEveryLanguageThatAnswersIsAsked(): void
    {
        $answering = array_filter(
            Languages::known()->all(),
            static fn (Language $language): bool => $language instanceof FindsCallers || $language instanceof RenamesFunctions,
        );

        self::assertSame([], array_values(array_diff(array_map(static fn (Language $language): string => $language->name(), $answering), array_keys(self::SHOPS))));
    }

    #[DataProvider('languages')]
    public function testWhoCallsIt(string $name): void
    {
        $this->shop($name);
        $shop = self::SHOPS[$name];

        [$exit, $callers] = $this->ask('callers', $shop['total']);
        self::assertSame([0, true, null], [$exit, $callers['call_edges'], $callers['call_edges_message']]);
        self::assertSame('function:' . $shop['total'], $callers['target']);
        self::assertIsArray($callers['relations']);
        self::assertSame(['function:' . $shop['page']], array_values(array_unique(array_column($callers['relations'], 'source_id'))));
        self::assertSame([['function:' . $shop['total']]], array_values(array_unique(array_column($callers['relations'], 'target_ids'), SORT_REGULAR)));

        [$exit, $nobody] = $this->ask('callers', $shop['page']);
        self::assertSame([1, true, []], [$exit, $nobody['call_edges'], $nobody['relations']]);
    }

    #[DataProvider('languages')]
    public function testANewNameStandsAtEveryPlace(string $name): void
    {
        $this->shop($name);
        ['files' => $files, 'total' => $total, 'names' => [$old, $new, $taken]] = self::SHOPS[$name];

        [$exit, $plan] = $this->ask('function-rename-plan', $total, $new);
        self::assertSame([0, 'safe', []], [$exit, $plan['status'], $plan['blockers']]);
        self::assertIsArray($plan['edits']);
        $texts = $files;
        foreach (array_reverse($plan['edits']) as $edit) {
            self::assertIsArray($edit);
            self::assertSame($old, substr($files[$edit['path']], $edit['start_file_pos'], $edit['end_file_pos'] - $edit['start_file_pos'] + 1));
            $texts[$edit['path']] = substr_replace($texts[$edit['path']], $edit['replacement'], $edit['start_file_pos'], strlen($old));
        }
        self::assertSame(array_map(static fn (string $text): string => (string) preg_replace('~\b' . $old . '\b~', $new, $text), $files), $texts);

        [$exit, $blocked] = $this->ask('function-rename-plan', $total, $taken);
        self::assertSame([1, 'blocked', []], [$exit, $blocked['status'], $blocked['edits']]);
        self::assertNotSame([], $blocked['blockers']);
    }

    /** What nobody could find out is never "nobody calls it", and never a plan. */
    #[DataProvider('languages')]
    public function testWithoutItsToolNothingIsKnown(string $name): void
    {
        $this->shop($name, $name === 'php' ? ['--backend=structural'] : []);
        ['total' => $total, 'names' => [, $new]] = self::SHOPS[$name];
        putenv('PATH=' . $this->root . '/nowhere');
        foreach (['server.php', 'tool.php'] as $program) {
            rename($this->root . '/' . $program, $this->root . '/gone.' . $program);
        }

        [$exit, $callers] = $this->ask('callers', $total);
        self::assertSame([1, false, []], [$exit, $callers['call_edges'], $callers['relations']]);
        self::assertNotNull($callers['call_edges_unknown_reason']);
        if ($name === 'typescript') {
            self::assertSame('Node.js is needed for this and was not found.', $callers['call_edges_message']);
        }
        [$exit, $plan] = $this->ask('function-rename-plan', $total, $new);
        self::assertSame([1, 'blocked', []], [$exit, $plan['status'], $plan['edits']]);
        self::assertNotSame([], $plan['blockers']);
    }

    #[DataProvider('languages')]
    public function testAnOldMapGivesNoPlan(string $name): void
    {
        $this->shop($name);
        ['files' => $files, 'total' => $total, 'names' => [, $new]] = self::SHOPS[$name];
        $changed = array_key_last($files);
        file_put_contents($this->root . '/' . $changed, "\n", FILE_APPEND);

        [$exit, $plan] = $this->ask('function-rename-plan', $total, $new);
        self::assertSame([1, 'blocked', []], [$exit, $plan['status'], $plan['edits']]);
        self::assertIsArray($plan['stale_evidence']);
        self::assertSame([$changed], array_column($plan['stale_evidence'], 'path'));
    }

    #[DataProvider('answers')]
    public function testAProgramWithoutAWholeAnswer(string $program, string $reason): void
    {
        $this->shop('yy');
        file_put_contents($this->root . '/tool.php', '<?php ' . $program);

        [$exit, $callers] = $this->ask('callers', 'cart.yy#total');
        self::assertSame([1, false, []], [$exit, $callers['call_edges'], $callers['relations']]);
        self::assertSame('`' . PHP_BINARY . '` ' . $reason, $callers['call_edges_message']);
        [, $plan] = $this->ask('function-rename-plan', 'cart.yy#total', 'sum');
        self::assertSame('blocked', $plan['status']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function answers(): iterable
    {
        yield 'it says why not' => ['fwrite(STDERR, "The index is too old."); exit(1);', 'did not answer: The index is too old.'];
        yield 'it says more than one line, and not in UTF-8' => ['fwrite(STDERR, "bad \xff\nmore"); exit(1);', "did not answer: exit code 1, bad ?\nmore"];
        yield 'it cannot start what it needs' => ['fwrite(STDERR, "sh: indexer: not found\n"); exit(127);', 'did not answer: it cannot be started. sh: indexer: not found.'];
        yield 'it says nothing' => ['', 'did not answer: exit code 0.'];
        yield 'something else' => ['echo "[]";', 'answered without "uses".'];
        yield 'a use without a line' => ['echo "{\"uses\": [{\"file\": \"page.yy\"}], \"places\": []}";', 'has a use without a place.'];
    }

    #[DataProvider('places')]
    public function testAPlaceThatDoesNotFit(string $answer, string $status, string $says): void
    {
        $this->shop('yy');
        file_put_contents($this->root . '/cart.yy', "fn total(n) { total(1) }\nfn totals() { 1 }\n");
        file_put_contents($this->root . '/tool.php', '<?php echo ' . var_export(str_replace('ROOT', $this->root, $answer), true) . ';');
        ob_start();
        (new CliApplication($this->root, languages: $this->known()))->run(['agent-map', 'build', '--root=' . $this->root, '--paths=.', '--languages=yy', '--out=' . $this->root . '/map.json']);
        ob_end_clean();

        [, $plan] = $this->ask('function-rename-plan', 'cart.yy#total', 'sum');
        self::assertIsArray($plan['blind_spots']);
        self::assertIsArray($plan['blockers']);
        self::assertSame($status, $plan['status'], json_encode($plan['blockers'], JSON_THROW_ON_ERROR));
        self::assertStringContainsString($says, implode("\n", [...$plan['blockers'], ...array_column($plan['blind_spots'], 'message')]));
        if ($status === 'safe') {
            self::assertCount(2, (array) $plan['edits']);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function places(): iterable
    {
        $answer = static fn (string $places, string $problems = '[]'): string => '{"places": [' . $places . '], "unclear": [], "problems": ' . $problems . '}';
        $at = static fn (int $at, string $file = 'cart.yy', string $text = 'sum'): string => '{"file": "' . $file . '", "at": ' . $at . ', "text": "' . $text . '"}';
        yield 'all are right' => [$answer($at(3) . ',' . $at(14)), 'safe', ''];
        yield 'the same file in three ways' => [$answer($at(3, './cart.yy') . ',' . $at(14) . ',' . $at(14, 'ROOT/cart.yy')), 'safe', ''];
        yield 'before the file' => [$answer($at(-4)), 'blocked', 'In cart.yy is no byte -4.'];
        yield 'behind the file' => [$answer($at(3) . ',' . $at(4000)), 'blocked', 'In cart.yy is no byte 4000.'];
        yield 'in a longer name' => [$answer($at(3) . ',' . $at(28)), 'blocked', 'In cart.yy:2 is a longer name with `total` in it and not total.'];
        yield 'two texts for one place' => [$answer($at(3) . ',' . $at(3, text: 'x.sum')), 'blocked', 'overlap'];
        yield 'only the call in itself' => [$answer($at(14)), 'review_required', 'its first total keeps the old name.'];
        yield 'problems that are no texts' => [$answer($at(3), '[{"text": "no"}]'), 'blocked', 'answered without "problems".'];
        yield 'no problems at all' => ['{"places": [], "unclear": []}', 'blocked', 'answered without "problems".'];
    }

    /** @param list<string> $options */
    private function shop(string $name, array $options = []): void
    {
        ['program' => $program, 'files' => $files] = self::SHOPS[$name];
        $compiler = dirname(__DIR__) . '/node_modules/typescript';
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . '=' . $compiler);
        $missing = match (true) {
            $name === 'php' => PhpStanSemanticAnalyzer::isAvailable() ? null : 'phpstan/phpstan',
            $program !== null && ToolProcess::find($program) === null => $program,
            default => $this->known()->named($name)?->missing($this->root),
        };
        if ($missing !== null) {
            $name === 'typescript' && getenv('AGENT_MAP_REQUIRE_TYPESCRIPT') === '1' ? self::fail('TypeScript is missing.') : self::markTestSkipped($missing . ' is missing.');
        }
        copy(__DIR__ . '/fixtures/language-server.php', $this->root . '/server.php');
        copy(__DIR__ . '/fixtures/language-tool.php', $this->root . '/tool.php');
        foreach ($files as $file => $text) {
            if (!is_dir(dirname($this->root . '/' . $file))) {
                mkdir(dirname($this->root . '/' . $file), 0o775, true);
            }
            file_put_contents($this->root . '/' . $file, $text);
        }
        $paths = is_dir($this->root . '/src') ? 'src' : '.';
        ob_start();
        $exit = (new CliApplication($this->root, languages: $this->known()))->run(['agent-map', 'build', '--root=' . $this->root, '--paths=' . $paths, '--languages=' . $name, '--out=' . $this->root . '/map.json', ...$options]);
        self::assertSame(0, $exit, (string) ob_get_clean());
    }

    /** @return array{int, array<string, mixed>} */
    private function ask(string ...$command): array
    {
        IndexReader::clearCache();
        ob_start();
        $exit = (new CliApplication($this->root, languages: $this->known()))->run(['agent-map', ...array_values($command), '--index=' . $this->root . '/map.json', '--format=json', ...($command[0] === 'callers' ? ['--root=' . $this->root] : [])]);
        $answer = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return [$exit, $answer];
    }

    private function known(): Languages
    {
        return Languages::known()->with(
            new ServerLanguage(new CtagsLanguage('zz', ['.zz'], [PHP_BINARY, 'tags.php']), [PHP_BINARY, $this->root . '/server.php']),
            new ToolLanguage(new CtagsLanguage('yy', ['.yy'], [PHP_BINARY, 'tags.php']), [PHP_BINARY, 'tool.php']),
        );
    }
}
