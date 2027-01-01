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
use voku\AgentMap\Cli\CliApplication;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\ServerLanguage;
use voku\AgentMap\Rename\FunctionRenamePlan;
use voku\AgentMap\Rename\FunctionRenamePlanner;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;

/** `callers` and the rename of a function for every language with a language server, tried with one made for these tests. */
final class LanguageServerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        // A directory whose name has to be written differently in the address of a file.
        $this->root = (string) realpath(sys_get_temp_dir()) . '/agent map größe ' . bin2hex(random_bytes(6));
        $this->put('tags.php', '<?php foreach (glob("*.zz") as $file) { foreach (file($file) as $i => $line) { if (preg_match("~^fn (\w+)~", $line, $m)) { echo json_encode(["_type" => "tag", "name" => $m[1], "path" => $file, "line" => $i + 1, "end" => $i + 1, "kind" => "function"]), "\n"; } } }');
        // More than fits into a pipe, so the server asks while this text is on its way.
        $this->put('cart.zz', "fn total(n) { total(n) }\nfn keep() { 1 }\n" . str_repeat("# filler\n", 20_000));
        $this->put('page.zz', "fn page() { '🩸ü'; total(1); total(2) }\n# total\nfn other() { 1 }\n");
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testEveryUseIsFoundOnceTheServerHasReadTheProject(): void
    {
        $language = $this->language();
        $index = $this->index($language);

        self::assertSame(
            [['cart.zz', 1], ['page.zz', 1], ['page.zz', 1]],
            array_map(static fn (RelationEntry $use): array => [$use->file, $use->lineStart], $language->callersOf($index, self::total($index))->relations),
        );
    }

    public function testEveryPlaceGetsTheNewName(): void
    {
        $plan = $this->plan('sum');

        self::assertSame([], $plan->blockers);
        self::assertSame('safe', $plan->status);
        self::assertSame([['cart.zz', 3, 'declaration'], ['cart.zz', 14, 'reference'], ['page.zz', 22, 'reference'], ['page.zz', 32, 'reference']], array_map(
            static fn (object $edit): array => [$edit->path, $edit->startFilePos, $edit->role],
            $plan->edits,
        ));
    }

    #[DataProvider('blocked')]
    public function testWhatCannotBeRenamedIsBlocked(string $newName, string $more, string $problem): void
    {
        $this->put('more.zz', $more);
        $plan = $this->plan($newName);

        self::assertSame('blocked', $plan->status);
        self::assertSame([], $plan->edits);
        self::assertSame($problem, $plan->blockers[0]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function blocked(): iterable
    {
        yield 'declared in the same file' => ['keep', '', 'cart.zz already declares keep.'];
        yield 'used for something else' => ['other', '', 'There is already a other in page.zz:3, which would then mean this function.'];
        yield 'a parameter' => ['sum', "fn more(sum) { total(sum) }\n", 'In more.zz:1 sum would mean something else.'];
        yield 'refused by the server' => ['refused', '', '`' . PHP_BINARY . '`: no, not this one'];
        yield 'a name that is called by itself' => ['main', '', 'The name main would make zz or its tools call this function.'];
    }

    public function testAnUnknownUseNeedsAReview(): void
    {
        $this->put('more.zz', "fn more(x) { x.total(1); x.other() }\n# x.total(2)\n");
        $plan = $this->plan('sum');

        self::assertSame('review_required', $plan->status);
        self::assertSame(
            [['more.zz', 1, 'The language server does not know what this total is, so it can be this function.']],
            array_map(static fn (object $spot): array => [$spot->path, $spot->lineStart, $spot->message], $plan->blindSpots),
        );
    }

    public function testAnImportThatTheServerCannotFollowNeedsAReview(): void
    {
        $this->put('more.zz', "from shop.cart import (\n  other,\n  x.total,\n)\n'total'\n");

        self::assertSame([['more.zz', 3]], array_map(static fn (object $spot): array => [$spot->path, $spot->lineStart], $this->plan('sum')->blindSpots));
    }

    /** A program breaks when only one of two methods gets the new name and one type stands for the other. */
    public function testAnOverriddenMethodNeedsAReview(): void
    {
        if (ToolProcess::find('pyright-langserver') === null || ToolProcess::find('ctags') === null) {
            self::markTestSkipped('pyright or ctags is not installed.');
        }
        $this->put('cart.py', "class Cart:\n    def total(self) -> int:\n        return 1\n\n\nclass Big(Cart, shop.Base[int]):\n    def total(self) -> int:\n        return 2\n");
        $index = AgentMapBuilder::forLanguages(Languages::known()->only(['python']), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
        $notes = static fn (string $target): array => array_map(static fn (object $spot): string => $spot->message, (new FunctionRenamePlanner())->plan($index, $target, 'amount')->blindSpots);

        self::assertSame(['Big.total keeps its name. When one of the two types stands for the other, its name has to change too.'], $notes('cart.py#Cart.total'));
        self::assertSame([
            'Cart.total keeps its name. When one of the two types stands for the other, its name has to change too.',
            'The map has no type shop.Base[int], from which Big inherits. When it has a total too, this one has to keep its name.',
        ], $notes('cart.py#Big.total'));
    }

    /** @param non-empty-list<string> $server */
    #[DataProvider('broken')]
    public function testWithoutAnAnswerTheCallersAreUnknown(array $server, string $reason): void
    {
        $language = $this->language($server);
        $index = $this->index($language);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);
        $language->callersOf($index, self::total($index));
    }

    /** @return iterable<string, array{non-empty-list<string>, string}> */
    public static function broken(): iterable
    {
        yield 'not installed' => [['no-such-server'], '`no-such-server` is missing'];
        yield 'ends at once' => [[PHP_BINARY, '-r', 'fwrite(STDERR, "no licence\n");'], '` has ended: no licence'];
    }

    public function testTheCommandKnowsTheLanguagesOfTheProject(): void
    {
        $language = $this->language();
        (new IndexWriter())->write($this->index($language), $this->root . '/map.json', 'json');

        ob_start();
        $exit = (new CliApplication($this->root, languages: Languages::known()->with($language)))->run(['agent-map', 'function-rename-plan', 'cart.zz#total', 'amount', '--index=' . $this->root . '/map.json', '--format=json']);
        $plan = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit);
        self::assertIsArray($plan);
        self::assertSame('safe', $plan['status']);
    }

    /** @param array<string, string> $files */
    #[DataProvider('real')]
    public function testARealServer(string $name, string $program, string $target, array $files, int $uses): void
    {
        if (ToolProcess::find($program) === null || ToolProcess::run([$program, '--version'], '', 20)->exitCode !== 0 && $program !== 'pyright-langserver' && $program !== 'gopls') {
            self::markTestSkipped($program . ' is not installed.');
        }
        foreach ($files as $file => $text) {
            $this->put($file, $text);
        }
        $known = Languages::known();
        $language = $known->only([$name])->all()[0];
        self::assertInstanceOf(ServerLanguage::class, $language);
        if ($language->missing($this->root) !== null) {
            self::markTestSkipped('ctags is not installed.');
        }
        $index = AgentMapBuilder::forLanguages($known->only([$name]), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
        $before = scandir($this->root);

        $plan = (new FunctionRenamePlanner())->plan($index, $target, 'Amount');

        self::assertSame([], $plan->blockers);
        self::assertCount($uses, $plan->edits);
        self::assertSame($before, scandir($this->root));
    }

    /** @return iterable<string, array{string, string, string, array<string, string>, int}> */
    public static function real(): iterable
    {
        yield 'gopls' => ['go', 'gopls', 'Total', ['go.mod' => "module example.com/shop\n\ngo 1.21\n", 'shop/cart.go' => "package shop\n\nfunc Total() int { return 1 }\n", 'main.go' => "package main\n\nimport \"example.com/shop/shop\"\n\nfunc main() { println(\"🩸\", shop.Total()) }\n"], 2];
        yield 'pyright' => ['python', 'pyright-langserver', 'total', ['cart.py' => "def total():\n    return 1\n", 'page.py' => "from cart import total\n\nprint('🩸', total())\n"], 3];
        yield 'rust-analyzer' => ['rust', 'rust-analyzer', 'total', ['Cargo.toml' => "[package]\nname = \"shop\"\nversion = \"0.1.0\"\nedition = \"2021\"\n", 'Cargo.lock' => "version = 3\n\n[[package]]\nname = \"shop\"\nversion = \"0.1.0\"\n", 'src/main.rs' => "mod cart;\n\nfn main() {\n    println!(\"🩸 {}\", cart::total());\n}\n", 'src/cart.rs' => "pub fn total() -> u32 {\n    1\n}\n"], 2];
    }

    private function plan(string $newName): FunctionRenamePlan
    {
        $language = $this->language();

        return (new FunctionRenamePlanner(Languages::known()->with($language)))->plan($this->index($language), 'cart.zz#total', $newName);
    }

    private static function total(AgentMapIndex $index): Declaration
    {
        $found = $index->symbolById('function:cart.zz#total');
        self::assertNotNull($found);

        return new Declaration($found['file'], $found['symbol']);
    }

    private function index(ServerLanguage $language): AgentMapIndex
    {
        return AgentMapBuilder::forLanguages(Languages::from([$language]), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
    }

    /** @param ?non-empty-list<string> $server */
    private function language(?array $server = null): ServerLanguage
    {
        return new ServerLanguage(new CtagsLanguage('zz', ['.zz'], [PHP_BINARY, 'tags.php']), $server ?? [PHP_BINARY, __DIR__ . '/fixtures/language-server.php'], called: '~\Amain\z~');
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
