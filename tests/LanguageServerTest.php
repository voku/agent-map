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
        yield 'used for something else' => ['other', '', 'The name other is already in page.zz:3, and would then mean this function.'];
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
        $this->needs('pyright-langserver');
        $this->put('cart.py', "class Cart:\n    def total(self) -> int:\n        return 1\n\n\nclass Big(Cart, shop.Base[int]):\n    def total(self) -> int:\n        return 2\n");
        $index = AgentMapBuilder::forLanguages(Languages::known()->only(['python']), new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
        $notes = static fn (string $target): array => array_map(static fn (object $spot): string => $spot->message, (new FunctionRenamePlanner())->plan($index, $target, 'amount')->blindSpots);

        $unknown = 'The map has no type shop.Base[int], from which Big inherits. When it has a total or amount too, this is another method than it seems.';
        self::assertSame([$unknown, 'Big.total keeps its name. When one of the two types stands for the other, its name has to change too.'], $notes('cart.py#Cart.total'));
        self::assertSame([
            $unknown,
            'Cart.total keeps its name. When one of the two types stands for the other, its name has to change too.',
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
        yield 'another program' => [[PHP_BINARY, '-r', 'echo "Usage: server [options]\n"; sleep(60);'], '` writes something else than messages, such as `Usage: server [options]`'];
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
        $this->needs($program);
        foreach ($files as $file => $text) {
            $this->put($file, $text);
        }
        $known = Languages::known();
        $language = $known->only([$name])->all()[0];
        self::assertInstanceOf(ServerLanguage::class, $language);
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

    /**
     * Programs in which a server finds less than there is. Each broke after a plan that was called safe.
     *
     * @param array<string, string> $files
     */
    #[DataProvider('incomplete')]
    public function testAPlanIsNotSafeWhenTheServerMissesSomething(string $name, string $target, string $newName, array $files, string $status, string $message): void
    {
        $this->needs(['go' => 'gopls', 'python' => 'pyright-langserver', 'rust' => 'rust-analyzer'][$name]);
        foreach ($files + ($name === 'rust' ? ['Cargo.toml' => "[package]\nname = \"shop\"\nversion = \"0.1.0\"\nedition = \"2021\"\n\n[features]\njson = []\n"] : ['go.mod' => "module example.com/shop\n\ngo 1.21\n"]) as $file => $text) {
            $this->put($file, $text);
        }
        $languages = Languages::known()->only([$name]);
        $plan = (new FunctionRenamePlanner())->plan(AgentMapBuilder::forLanguages($languages, new StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []), $target, $newName);
        $messages = implode("\n", [...$plan->blockers, ...array_map(static fn (object $spot): string => $spot->path . ':' . $spot->lineStart . ' ' . $spot->message, $plan->blindSpots)]);

        self::assertSame($status, $plan->status, $messages);
        self::assertStringContainsString($message, $messages);
    }

    /** @return iterable<string, array{string, string, string, array<string, string>, string, string}> */
    public static function incomplete(): iterable
    {
        $review = 'review_required';
        $unknown = 'The language server does not know what this total is, so it can be this function.';
        $go = ['main.go' => "package main\n\nfunc total() int { return 1 }\n\nfunc main() { println(total()) }\n"];
        yield 'Go: a file for another system' => ['go', 'main.go#total', 'sum', $go + ['show_plan9.go' => "package main\n\nfunc show() { println(total()) }\n"], $review, 'show_plan9.go:3 ' . $unknown];
        yield 'Go: an interface that is only asked for at run time' => ['go', 'main.go#totals.Total', 'Sum', ['main.go' => "package main\n\ntype totals interface{ Total() int }\n\ntype Box struct{}\n\nfunc (Box) Total() int { return 1 }\n\nfunc main() {\n\tvar one any = Box{}\n\tif shop, ok := one.(totals); ok {\n\t\tprintln(shop.Total())\n\t}\n}\n"], $review, 'It can stand for the Total in main.go:7'];
        yield 'Go: the new name is in such a file' => ['go', 'main.go#total', 'sum', $go + ['sum_plan9.go' => "package main\n\nfunc sum() int { return 2 }\n"], $review, 'sum_plan9.go:3 There is already the function sum here'];
        yield 'Go: an example' => ['go', 'shop/cart.go#Total', 'Sum', ['shop/cart.go' => "package shop\n\nfunc Total() int { return 1 }\n", 'shop/cart_test.go' => "package shop\n\nfunc ExampleTotal() {}\n"], $review, 'shop/cart_test.go:3 ExampleTotal is named after this function.'];
        $color = ['main.go' => "package main\n\nimport \"fmt\"\n\ntype Color int\n\nfunc (c Color) String() string { return \"red\" }\n\nfunc (c Color) Name() string { return \"{{.Hex}}\" }\n\nfunc (c Color) Hex() string { return \"f00\" }\n\nfunc main() { fmt.Println(Color(1)) }\n"];
        yield 'Go: the library calls it' => ['go', 'main.go#Color.String', 'Text', $color, $review, 'main.go:7 It can stand for the String in fmt/print.go:'];
        yield 'Go: the library would call it' => ['go', 'main.go#Color.Name', 'String', ['main.go' => str_replace('String()', 'Text()', $color['main.go'])], $review, 'main.go:9 With the new name it can stand for the String in fmt/print.go:'];
        yield 'Go: a template calls it' => ['go', 'main.go#Color.Hex', 'Code', $color, $review, 'main.go:9 This text looks like it names Hex'];
        yield 'Go: for C' => ['go', 'main.go#total', 'sum', ['main.go' => "package main\n\nimport \"C\"\n\n//export total\nfunc total() int { return 1 }\n\nfunc main() { total() }\n"], 'blocked', ''];

        $python = ['cart.py' => "def total():\n    return 1\n"];
        yield 'Python: one of two imports' => ['python', 'cart.py#total', 'amount', $python + ['fast.py' => $python['cart.py'], 'page.py' => "try:\n    from fast import total\nexcept ImportError:\n    from cart import total\n\nprint(total())\n"], $review, 'page.py:6 This total can also be the one in fast.py:1, which keeps its name.'];
        yield 'Python: everything of a module' => ['python', 'cart.py#total', 'amount', $python + ['page.py' => "from shop import *\n\nprint(total())\n"], $review, 'page.py:3 ' . $unknown];
        yield 'Python: a file that the map does not have' => ['python', 'shop/cart.py#Cart.total', 'amount', ['shop/cart.py' => "class Cart:\n    def total(self):\n        return 1\n", 'page.py' => "def page(cart):\n    return cart.total()\n"], $review, 'page.py:2 ' . $unknown];
        yield 'Python: a field' => ['python', 'cart.py#Priced.total', 'amount', ['cart.py' => "from typing import Protocol\n\n\nclass Priced(Protocol):\n    def total(self) -> int: ...\n\n\nclass Cart:\n    def __init__(self):\n        self.total = lambda: 1\n"], $review, 'cart.py:10 Cart.total keeps its name.'];
        yield 'Python: an override that calls the one above' => ['python', 'cart.py#Cart.total', 'amount', ['cart.py' => "class Cart:\n    def total(self):\n        return 1\n\n\nclass Big(Cart):\n    def total(self):\n        return super().total() + 1\n"], $review, 'cart.py:7 Big.total keeps its name.'];
        yield 'Python: a type that inherits has the new name' => ['python', 'cart.py#Cart.total', 'amount', ['cart.py' => "class Cart:\n    def total(self):\n        return 1\n\n\nclass Big(Cart):\n    def amount(self):\n        return 2\n"], 'blocked', 'Big.amount has the new name already'];
        yield 'Python: a parent with the same name in a library' => ['python', 'cart.py#JSONEncoder.default', 'other', ['cart.py' => "import json\n\n\nclass JSONEncoder(json.JSONEncoder):\n    def default(self, o):\n        return 1\n"], $review, 'The map has no type json.JSONEncoder'];
        yield 'Python: a fixture' => ['python', 'conftest.py#total', 'amount', ['conftest.py' => "import pytest\n\n\n@pytest.fixture\ndef total():\n    return 1\n"], $review, 'lets something else find the function by its name.'];
        yield 'Python: the path in a string' => ['python', 'cart.py#total', 'amount', $python + ['test_page.py' => "from unittest import mock\n\n\n@mock.patch('cart.total')\ndef test_page(one):\n    pass\n"], $review, 'test_page.py:4 This text looks like it names total'];
        yield 'Python: a test of unittest' => ['python', 'cart.py#Cart.setUp', 'prepare', ['cart.py' => "class Cart:\n    def setUp(self):\n        pass\n"], 'blocked', 'makes python or its tools call this function'];
        yield 'Python: all of it is known' => ['python', 'cart.py#total', 'amount', ['cart.py' => "# total\ndef total():\n    \"\"\"The total.\"\"\"\n    return 1\n\n\ndef page(cart, total=2):\n    return page(cart, total=f'{total}')\n"], 'safe', ''];

        $rust = static fn (string $main): array => ['src/main.rs' => $main];
        yield 'Rust: a macro in code for a feature' => ['rust', 'src/main.rs#total', 'sum', $rust("fn total() -> u32 {\n    1\n}\n\n#[cfg(feature = \"json\")]\nfn json() {\n    println!(\"{}\", total());\n}\n\nfn main() {\n    println!(\"{}\", total());\n}\n"), $review, 'src/main.rs:7 ' . $unknown];
        yield 'Rust: a field with the function as its value' => ['rust', 'src/main.rs#total', 'sum', $rust("struct Shop {\n    total: fn() -> u32,\n}\n\nfn total() -> u32 {\n    1\n}\n\nfn main() {\n    let shop = Shop { total };\n    println!(\"{}\", (shop.total)());\n}\n"), $review, 'src/main.rs:10 This total names a field and its value'];
        yield 'Rust: a file of two programs' => ['rust', 'src/util.rs#total', 'sum', ['src/util.rs' => "pub fn total() -> u32 {\n    1\n}\n", 'src/lib.rs' => "mod util;\n\npub fn page() -> u32 {\n    util::total()\n}\n"] + $rust("mod util;\n\nfn main() {\n    println!(\"{}\", util::total());\n}\n"), $review, 'This total is the function, but the language server does not rename it here.'];
        yield 'Rust: the body of a macro' => ['rust', 'src/main.rs#total', 'sum', $rust("fn total() -> u32 {\n    1\n}\n\nmacro_rules! show {\n    () => {\n        println!(\"{}\", total())\n    };\n}\n\nfn main() {\n    show!();\n}\n"), $review, 'src/main.rs:7 ' . $unknown];
        yield 'Rust: a module of the same file has the new name' => ['rust', 'src/main.rs#total', 'sum', $rust("fn total() -> u32 {\n    1\n}\n\nfn main() {\n    println!(\"{}\", total());\n}\n\n#[cfg(test)]\nmod tests {\n    use super::total;\n\n    #[test]\n    fn sum() {\n        assert_eq!(total(), 1);\n    }\n}\n"), $review, 'src/main.rs:14 There is already the function tests.sum here'];
        yield 'Rust: two imports of everything bring the new name' => ['rust', 'src/b.rs#total', 'sum', ['src/a.rs' => "pub fn sum() -> u32 {\n    1\n}\n", 'src/b.rs' => "pub fn total() -> u32 {\n    2\n}\n\npub fn show() {}\n"] + $rust("mod a;\nmod b;\n\nuse a::*;\nuse b::*;\n\nfn main() {\n    show();\n    println!(\"{}\", sum());\n}\n"), $review, 'src/a.rs:1 There is already the function sum here'];
        yield 'Rust: for the linker' => ['rust', 'src/main.rs#total', 'sum', $rust("#[no_mangle]\npub extern \"C\" fn total() -> u32 {\n    1\n}\n\nfn main() {\n    total();\n}\n"), $review, 'lets something else find the function by its name.'];
        yield 'Python: a parent with another name' => ['python', 'cart.py#Cart.total', 'sum_up', ['cart.py' => "class Cart:\n    def total(self):\n        return 1\n\n    def show(self):\n        return self.total()\n", 'big.py' => "from cart import Cart as Base\n\n\nclass Big(Base):\n    def sum_up(self):\n        return 2\n"], 'blocked', 'Big.sum_up has the new name already'];
        yield 'Python: a field of a child' => ['python', 'cart.py#Cart.total', 'sum_up', ['cart.py' => "from dataclasses import dataclass\n\n\nclass Cart:\n    def total(self):\n        return 1\n\n    def show(self):\n        return self.total()\n\n\n@dataclass\nclass Big(Cart):\n    sum_up: int = 5\n"], 'blocked', 'Big.sum_up has the new name already'];
        yield 'Python: an entry point' => ['python', 'cli.py#total', 'sum_up', ['cli.py' => "def total():\n    print(1)\n", 'setup.py' => "from setuptools import setup\n\nsetup(entry_points={'console_scripts': ['shop=cli:total']})\n"], $review, 'setup.py:3 This text looks like it names total'];
        yield 'Python: getattr on the result of a call' => ['python', 'cart.py#Cart.total', 'sum_up', ['cart.py' => "class Cart:\n    def total(self):\n        return 1\n\n    def show(self):\n        return self.total()\n\n\ndef make() -> Cart:\n    return Cart()\n\n\nprint(getattr(make(), 'total')())\n"], $review, 'cart.py:13 This text looks like it names total'];
        yield 'Python: a fixture with a colon before it' => ['python', 'conftest.py#total', 'sum_up', ['conftest.py' => "import pytest\n\n\n@pytest.fixture(params=['sqlite://'])\ndef total(request):\n    return request.param\n"], $review, 'lets something else find the function by its name.'];
        yield 'Python: a command of click' => ['python', 'cli.py#total', 'sum_up', ['cli.py' => "import click\n\n\n@click.command()\ndef total():\n    click.echo(1)\n"], $review, 'lets something else find the function by its name.'];
        yield 'Python: an import of the new name that nobody uses' => ['python', 'b.py#total', 'sum_up', ['a.py' => "def sum_up():\n    return 1\n", 'b.py' => "def total():\n    return 2\n", 'shop.py' => "from a import sum_up\nfrom b import total\n"], $review, 'shop.py:1 There is already an import of sum_up here'];
        yield 'Rust: a function that an attribute names' => ['rust', 'src/main.rs#total', 'sum', $rust("fn total() -> u32 {\n    1\n}\n\n#[derive(serde::Deserialize)]\nstruct Shop {\n    #[serde(default = \"total\")]\n    page: u32,\n}\n\nfn main() {\n    println!(\"{}\", total());\n}\n"), $review, 'src/main.rs:7 This text looks like it names total'];
        yield 'Rust: an example in the documentation' => ['rust', 'src/main.rs#total', 'sum', $rust("/// Gives one.\n///\n/// ```\n/// assert_eq!(shop::total(), 1);\n/// ```\npub fn total() -> u32 {\n    1\n}\n\nfn main() {\n    println!(\"{}\", total());\n}\n"), $review, 'src/main.rs:4 This text looks like it names total'];
        yield 'Rust: a field behind another value' => ['rust', 'src/main.rs#total', 'sum', $rust("struct Inner {\n    a: u32,\n}\n\nstruct Shop {\n    inner: Inner,\n    total: fn() -> u32,\n}\n\nfn total() -> u32 {\n    1\n}\n\nfn main() {\n    let shop = Shop { inner: Inner { a: 1 }, total };\n    println!(\"{} {}\", shop.inner.a, (shop.total)());\n}\n"), $review, 'src/main.rs:15 This total names a field and its value'];
        yield 'Python: a base beside it has the new name' => ['python', 'cart.py#Cart.total', 'amount', ['cart.py' => "class Cart:\n    def total(self):\n        return 1\n\n\nclass Other:\n    def amount(self):\n        return 2\n\n    def run(self):\n        return self.amount()\n\n\nclass Big(Cart, Other):\n    pass\n"], 'blocked', 'Other.amount has the new name already'];
        yield 'Python: a class of the project that is called ABC' => ['python', 'cart.py#Cart.total', 'amount', ['cart.py' => "class ABC:\n    def amount(self):\n        return 2\n\n\n" . "class Cart(ABC):\n    def total(self):\n        return 1\n"], 'blocked', 'ABC.amount has the new name already'];
        yield 'Rust: a comment in a comment' => ['rust', 'src/main.rs#total', 'sum', $rust("fn total() -> u32 {\n    1\n}\n/* outer /* inner */ \" */\n#[cfg(feature = \"json\")]\nfn hidden() {\n    println!(\"{}\", total());\n}\n\nfn main() {\n    println!(\"{}\", total());\n}\n"), $review, 'src/main.rs:7 ' . $unknown];
        // And nothing is said of code in which the name only happens to stand.
        yield 'Python: a word in an f-string' => ['python', 'cart.py#name', 'label', ['cart.py' => "def name(x):\n    return str(x)\n\n\ndef page(user):\n    print(f\"user name is {user} {name(user)}\")\n\n\npage(1)\n"], 'safe', ''];
        yield 'Rust: a local value with the name' => ['rust', 'src/main.rs#total', 'sum', $rust("struct Shop {\n    total: u32,\n}\n\nfn total() -> u32 {\n    1\n}\n\nfn main() {\n    let total = total();\n    let shop = Shop { total };\n    println!(\"{}\", shop.total);\n}\n"), 'safe', ''];
    }

    public function testAReservedNameIsNoFunctionName(): void
    {
        foreach (['go' => 'func', 'python' => '__total', 'rust' => 'match'] as $name => $reserved) {
            $language = Languages::known()->only([$name])->all()[0];
            self::assertInstanceOf(ServerLanguage::class, $language);
            self::assertFalse($language->isFunctionName($reserved), $name);
            self::assertTrue($language->isFunctionName('total'), $name);
        }
    }

    private function needs(string $program): void
    {
        $missing = ToolProcess::find('ctags') === null ? 'ctags' : (ToolProcess::find($program) === null
            // rustup puts a program of this name there that only says that it is not installed.
            || ($program === 'rust-analyzer' && ToolProcess::run([$program, '--version'], '', 20)->exitCode !== 0) ? $program : null);
        if ($missing === null) {
            return;
        }
        if (getenv('AGENT_MAP_REQUIRE_LANGUAGE_SERVERS') === '1') {
            self::fail($missing . ' is not installed.');
        }
        self::markTestSkipped($missing . ' is not installed.');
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
