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
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Extract\TypeScriptSymbolExtractor;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Rename\FunctionRenamePlan;
use voku\AgentMap\Rename\FunctionRenamePlanner;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;

/** The compiler of the project finds the places, and is asked again whether the new name still means the function there. */
final class TypeScriptRenameTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $compiler = dirname(__DIR__) . '/node_modules/typescript';
        if (ToolProcess::find('node') === null || !is_file($compiler . '/package.json')) {
            getenv('AGENT_MAP_REQUIRE_TYPESCRIPT') === '1' ? self::fail('TypeScript is missing.') : self::markTestSkipped('Run `npm ci`.');
        }
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . '=' . $compiler);
        $this->root = sys_get_temp_dir() . '/agent-map-typescript-rename-' . bin2hex(random_bytes(6));
        $this->put('tsconfig.json', '{"compilerOptions": {"module": "ESNext", "moduleResolution": "bundler", "strict": true, "types": [], "allowJs": true}, "include": ["web"]}');
        // The mark at the start and the characters of several bytes count in the file, and not in the compiler.
        $this->put('web/cart.ts', "\u{FEFF}// Größe 🩸\nexport function total(n: number): number {\n    return n ? total(n - 1) : 0;\n}\nexport const keep = 1;\n");
        $this->put('web/index.ts', "export { total } from './cart';\n");
        $this->put('web/page.ts', "import { total as all } from './cart';\nimport { total } from './index';\n\n// total is the sum\nexport const api = { total, all };\napi.total(1);\n");
        $this->put('web/text.ts', "import { total } from './cart';\n\nconst old = 1;\nexport const text = `total is \${total(old)}`;\nexport const shop = { total };\n");
        $this->put('web/other.ts', "function total(): number {\n    return 1;\n}\nexport const other = total();\n");
    }

    protected function tearDown(): void
    {
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV);
        if (!isset($this->root)) {
            return;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testEveryPlaceOfTheFunctionGetsTheNewName(): void
    {
        $plan = $this->plan('sum');

        self::assertSame([], $plan->blockers);
        self::assertSame('safe', $plan->status);
        self::assertSame([
            'web/cart.ts' => "\u{FEFF}// Größe 🩸\nexport function sum(n: number): number {\n    return n ? sum(n - 1) : 0;\n}\nexport const keep = 1;\n",
            'web/index.ts' => "export { sum as total } from './cart';\n",
            'web/page.ts' => "import { sum as all } from './cart';\nimport { total } from './index';\n\n// total is the sum\nexport const api = { total, all };\napi.total(1);\n",
            'web/text.ts' => "import { sum } from './cart';\n\nconst old = 1;\nexport const text = `total is \${sum(old)}`;\nexport const shop = { total: sum };\n",
        ], $this->applied($plan));
        self::assertSame('declaration', $plan->edits[0]->role);
        self::assertSame(2, $plan->edits[0]->lineStart);
        self::assertSame(['web/page.ts:4', 'web/text.ts:4'], array_map(
            static fn (object $mention): string => $mention->path . ':' . $mention->line,
            $plan->nonPhpReferences->references ?? [],
        ));
    }

    #[DataProvider('taken')]
    public function testANameThatMeansSomethingElseIsBlocked(string $newName, string $file, string $source, string $problem): void
    {
        $this->put($file, $source);
        $plan = $this->plan($newName);

        self::assertSame('blocked', $plan->status);
        self::assertSame([], $plan->edits);
        self::assertSame(str_replace('%s', $this->root, $problem), $plan->blockers[0]);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function taken(): iterable
    {
        $import = "import { total } from './cart';\n";
        yield 'declared in the same file' => ['keep', 'web/more.ts', '', "The compiler then finds an error in web/cart.ts:2: Duplicate identifier 'keep'."];
        yield 'exported from there too' => ['other', 'web/more.ts', "export * from './cart';\nexport * from './other';\n", "The compiler then finds an error in web/more.ts:2: Module './cart' has already exported a member named 'other'. Consider explicitly re-exporting to resolve the ambiguity."];
        yield 'a parameter' => ['sum', 'web/more.ts', $import . "export function more(sum: number): number {\n    return total(sum);\n}\n", 'In web/more.ts:3 sum would mean something else.'];
        $cart = "import * as cart from './cart';\n";
        yield 'a type elsewhere that asks for the name' => ['sum', 'web/more.ts', $cart . "interface Shop { total(n: number): number }\nexport const shop: Shop = cart;\n", "The compiler then finds an error in web/more.ts:3: Property 'total' is missing in type 'typeof import(\"%s/web/cart\")' but required in type 'Shop'."];
        yield 'its name as a text' => ['sum', 'web/more.ts', $cart . "const pick = (key: keyof typeof cart) => cart[key];\nexport const more = pick('total');\n", "The compiler then finds an error in web/more.ts:3: Argument of type '\"total\"' is not assignable to parameter of type '\"sum\" | \"keep\"'."];
        yield 'an old error of the same kind goes away' => ['sum', 'web/more.ts', $cart . "const pick = (key: keyof typeof cart) => cart[key];\nexport const more = pick('total');\nexport const next = pick('sum');\n", "The compiler then finds an error in web/more.ts:3: Argument of type '\"total\"' is not assignable to parameter of type '\"sum\" | \"keep\"'."];
        yield 'a word of the language' => ['class', 'web/more.ts', '', 'In web/cart.ts:2 class would mean something else.'];
    }

    #[DataProvider('unclear')]
    public function testAUseThatTheCompilerCannotSeeNeedsAReview(string $file, string $source, int $line, string $why): void
    {
        $this->put($file, $source);
        $plan = $this->plan('sum');

        self::assertSame('review_required', $plan->status);
        self::assertSame([[$file, $line, $why]], array_map(static fn (object $spot): array => [$spot->path, $spot->lineStart, $spot->message], $plan->blindSpots));
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function unclear(): iterable
    {
        $why = 'The compiler does not know this total, so it can be this function.';
        yield 'a value without a type' => ['web/any.ts', "export function run(shop: any): void {\n    shop.total(1);\n}\n", 2, $why];
        yield 'taken out of a value without a type' => ['web/any.ts', "declare const shop: any;\nexport const { total } = shop;\n", 2, $why];
        yield 'taken out of a parameter' => ['web/any.ts', "export function run({ total: all }: any): void {\n    all(1);\n}\n", 1, $why];
        yield 'taken out of a module that is not known' => ['web/any.ts', "export async function run(name: string): Promise<void> {\n    const { total } = await import(name);\n    total(1);\n}\n", 2, $why];
        yield 'assigned from a value without a type' => ['web/any.ts', "declare const shop: any;\nlet total;\n[{ total }] = shop;\nexport { total };\n", 3, $why];
        yield 'a table of any names' => ['web/any.ts', "import * as cart from './cart';\nconst table: Record<string, unknown> = { ...cart };\nexport const more = table.total;\n", 3, $why];
        yield 'a table of any names, as a text' => ['web/any.ts', "declare const table: { [name: string]: any };\nexport const more = table['total'];\n", 2, $why];
        yield 'a key that is known' => ['web/any.ts', "declare const shop: any;\nconst key = 'total';\nexport const more = shop[key];\n", 3, $why];
        yield 'a module that is not found' => ['web/any.ts', "import { total } from '@/cart';\ntotal(1);\n", 1, 'The compiler does not find the module, so total can be this function.'];
        $text = 'This is the name of the function as a text, and the compiler does not rename it here.';
        yield 'its name as a text in JavaScript' => ['web/old.js', "import * as cart from './cart';\nspyOn(cart, 'total');\nspyOn({}, 'total');\n", 2, $text];
        yield 'its name as a text of any kind' => ['web/any.ts', "import * as cart from './cart';\ndeclare function get(from: object, key: string): unknown;\nexport const more = [get({ total: 1 }, 'total'), get(cart, 'total')];\n", 3, $text];
        yield 'require in JavaScript' => ['web/old.js', "const { total } = require('./cart');\ntotal(1);\n", 1, 'This is the function, and the compiler does not rename it here.'];
        $import = "import * as cart from './cart';\n";
        yield 'asked whether it is there' => ['web/any.ts', $import . "export const more = 'total' in cart;\n", 2, $text];
        yield 'asked with a key that is known' => ['web/any.ts', $import . "const key = 'total';\nexport const more = key in cart;\n", 3, $text];
        yield 'asked in one of several values' => ['web/any.ts', $import . "export const more = (shop: typeof cart | { all: 1 }) => 'total' in shop;\n", 2, $text];
        yield 'asked in a value without a type' => ['web/any.ts', "export const more = (shop: any) => 'total' in shop;\n", 1, $why];
        yield 'asked with a method' => ['web/any.ts', $import . "export const more = cart.hasOwnProperty('total');\n", 2, $text];
        $name = 'This is the name of the function at runtime, and it changes with the rename.';
        yield 'its own name' => ['web/any.ts', "import { total } from './cart';\nexport const more = total.name;\n", 2, $name];
        yield 'its own name, through the module' => ['web/any.ts', $import . "export const more = cart.total!.name;\n", 2, $name];
        yield 'its own name, as a text' => ['web/any.ts', $import . "export const more = cart.total['name'];\n", 2, $name];
        yield 'its own name, through another variable' => ['web/any.ts', $import . "const all = cart.total;\nexport const more = all?.name;\n", 3, $name];
        yield 'its own name, taken out' => ['web/any.ts', $import . "export const { name: more } = cart.total;\n", 2, $name];
        yield 'its own name, in a list' => ['web/any.ts', $import . "export const more = [cart.total].map((each) => each.name);\n", 2, $name];
        yield 'its own name, of one of several' => ['web/any.ts', $import . "export const more = (Math.random() > 1 ? cart.total : (): string => '').name;\n", 2, $name];
        yield 'its own name, put into a variable' => ['web/any.ts', $import . "export let name: string;\n({ name } = cart.total);\n", 3, $name];
        yield 'a mock' => ['web/cart.test.ts', "declare const vi: { mock(path: string, factory: () => unknown): void };\nvi.mock('./cart', () => ({ total: () => 1 }));\n", 2, 'A mock of a module has a total, which can stand for this function.'];
        yield 'a component' => ['web/Cart.vue', "<script setup>\nimport { keep, total } from './cart'\n</script>\n", 2, 'It uses a total, and the compiler does not read this file.'];
        yield 'a call in a component' => ['web/Cart.vue', "<script setup>\nimport * as cart from './cart'\ncart.total(1)\n</script>\n", 3, 'It uses a total, and the compiler does not read this file.'];
        $page = 'It uses a total, and the compiler does not read this file.';
        yield 'not called in a component' => ['web/Cart.vue', "<style>\na.total { color: red }\n</style>\n<script setup>\nimport * as cart from './cart'\nconst fn = cart.total\n</script>\n", 6, $page];
        yield 'as a text in a component' => ['web/Cart.vue', "<script setup>\nimport * as cart from './cart'\nconst fn = cart?.['total']\n</script>\n", 3, $page];
        yield 'an attribute of a component' => ['web/Cart.vue', "<template>\n<Price :format=\"cart.total\" />\n</template>\n", 2, $page];
        yield 'taken out in a component' => ['web/Cart.svelte', "<script>\nimport * as cart from './cart'\nconst { total } = cart\n</script>\n", 3, $page];
        yield 'exported from a component' => ['web/Cart.vue', "<script>\nexport { total } from './cart'\n</script>\n", 2, $page];
        yield 'a page' => ['web/index.html', "<p>total</p>\n<button onclick=\"total(1)\">\n", 2, 'It uses a total, and the compiler does not read this file.'];
    }

    /** `const total = () => ...` takes its name from the variable. */
    public function testTheNameOfAFunctionInAVariableChangesToo(): void
    {
        $this->put('web/cart.ts', "export const total = (n: number): number => n;\nexport const more = total.name;\n");

        self::assertSame([['web/cart.ts', 2]], array_map(static fn (object $spot): array => [$spot->path, $spot->lineStart], $this->plan('sum')->blindSpots));
    }

    /** Old errors, `cart['total']`, a stylesheet and the same questions about other values are no reason for a doubt. */
    public function testWhatStaysAsItWasNeedsNoReview(): void
    {
        $this->put('web/more.ts', "import * as cart from './cart';\nexport const more = [cart['total'](1), cart.total('1'), cart.missing];\n");
        $this->put('web/Cart.vue', "<style scoped>\n.total { color: red }\n</style>\n<p>The total</p>\n");
        $this->put('web/same.ts', "const total = { name: 'total' };\nfunction other(): void {}\ndeclare const order: { total: number } | { sum: number };\nexport const same = [total.name, other.name, 'total' in order, 'total' in { total }, { total }.hasOwnProperty('total')];\n");
        // The file gives the function on as `total` after the rename too.
        $this->put('web/index.ts', "export { total } from './cart';\n");
        $this->put('web/asked.ts', "import * as all from './index';\nexport const more = ['total' in all, all.hasOwnProperty('total')];\n");
        $plan = $this->plan('$größe');

        self::assertSame([], $plan->blockers);
        self::assertSame([], $plan->blindSpots);
        self::assertSame("import * as cart from './cart';\nexport const more = [cart['\$größe'](1), cart.\$größe('1'), cart.missing];\n", $this->applied($plan)['web/more.ts']);
    }

    public function testTwoNamesThatDifferInTheCaseAreTwoFunctions(): void
    {
        $this->put('web/cart.ts', "export function total(): number {\n    return 1;\n}\nexport function Total(): number {\n    return 2;\n}\n");

        self::assertSame('safe', $this->plan('sum')->status);
    }

    #[DataProvider('wrongNames')]
    public function testANameThatNoFunctionCanHaveIsRefused(string $newName): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid function name: ' . $newName);
        $this->plan($newName);
    }

    /** @return iterable<array{string}> */
    public static function wrongNames(): iterable
    {
        yield ['1st'];
        yield ['a b'];
        yield ["sum\nall"];
        yield ['sum()'];
    }

    public function testWithoutTheCompilerNothingIsPlanned(): void
    {
        $index = $this->builder()->build($this->root, ['web'], []);
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . '=' . $this->root . '/nowhere');
        $plan = (new FunctionRenamePlanner())->plan($index, 'web/cart.ts#total', 'sum');

        self::assertSame('blocked', $plan->status);
        self::assertStringContainsString('npm package is missing at ', $plan->blockers[0]);
    }

    public function testALanguageWithoutSuchAToolIsRefused(): void
    {
        $this->put('tools/words.php', '<?php echo json_encode(["_type" => "tag", "name" => "first", "path" => "web/list.words", "line" => 1, "kind" => "function"]), "\n";');
        $this->put('web/list.words', "first\n");
        $known = Languages::known()->with(new CtagsLanguage('words', ['.words'], [PHP_BINARY, 'tools/words.php']));
        $index = AgentMapBuilder::forLanguages($known->only(['words']), new StructuralOnlySemanticAnalyzer())->build($this->root, ['web'], []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Function rename supports PHP, and languages with a tool that does it: web/list.words#first is a words declaration (web/list.words). No rename plan is published for it.');
        (new FunctionRenamePlanner($known))->plan($index, 'first', 'second');
    }

    private function plan(string $newName): FunctionRenamePlan
    {
        return (new FunctionRenamePlanner())->plan($this->builder()->build($this->root, ['web'], []), 'web/cart.ts#total', $newName);
    }

    private function builder(): AgentMapBuilder
    {
        return AgentMapBuilder::forLanguages(Languages::known()->only(['typescript']), new StructuralOnlySemanticAnalyzer());
    }

    /** @return array<string, string> */
    private function applied(FunctionRenamePlan $plan): array
    {
        $sources = [];
        foreach (array_reverse($plan->edits) as $edit) {
            $source = $sources[$edit->path] ?? (string) file_get_contents($this->root . '/' . $edit->path);
            self::assertSame($edit->expected, substr($source, $edit->startFilePos, $edit->endFilePos + 1 - $edit->startFilePos));
            $sources[$edit->path] = substr_replace($source, $edit->replacement, $edit->startFilePos, $edit->endFilePos + 1 - $edit->startFilePos);
        }
        ksort($sources);

        return $sources;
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
