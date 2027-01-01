<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentMap\Cli\CliApplication;
use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Navigate\SymbolFinder;

/**
 * Declarations of Blood sources, read by agent-map itself. What the reader was compared with is described in
 * `tools/blood-evidence/compare.php`.
 */
final class BloodSupportTest extends TestCase
{
    private const FIELD = <<<'BLOOD'
        namespace shop.form

        /// A field with one line of text.
        @derive(Clone, Show)
        pub struct Field {
            text: str,
            at: u64 = 0,
        }

        pub trait Draws {
            fn draw(f: Self, width: f32) -> bool
        }

        impl Draws for Field {
            fn draw(f: Self, width: f32) -> bool { width > 0.0 }
        }

        impl std.Show for Field {
            fn show(f: Self) -> str { f.text.clone() }
        }

        // pub fn not_here() {}
        priv fn Field.insert(mut f: Field, text: str, move rest: Vec<(u64, str)>) -> bool {
            let shown = "${if text.is_empty() { "}" } else { "{" }} fn neither() {"
            f.text.push(shown)
            true
        }

        @track_caller priv fn measure<T: Show>(
            x: T, // the first, and { not an opening bracket
            f: T -> Vec<u8> from { to_bytes },
            size: f32 = 2.0,
        ) -> Result<Vec<u8>, str>
            needs { std.sys.Fs } fails { Error }
        {
            let brace = b'{'
            f(x)
        }

        test "fn is a word in the name of a test" {
            assert true
        }

        BLOOD;

    private const REST = <<<'BLOOD'
        namespace shop.form

        priv const FIRST: u8 = 1; priv const SECOND: u8 = 2
        pub const LONG: str = r#"
        pub struct Inside { a: "quoted" }
        "#
        priv linear enum State { Open, Closed { at: u64 } }
        pub type Percent = u64 where self <= 100
        priv shareable extern service Host { fn now() -> u64 }
        priv layer FixedHost: Host {
            fn now() -> u64 { 7 }
        }
        pub bundle Live { FixedHost }
        pub fn shop.form.run(f: Field) {
            let fn_like = [1, 2]
        }
        pub fn r#type() -> () { }
        BLOOD;

    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/agent-map-blood-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/app', 0o775, true);
        file_put_contents($this->root . '/app/field.blood', self::FIELD);
        file_put_contents($this->root . '/app/rest.blood', self::REST);
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->root . '/{app,src,.agent-map}/*', GLOB_BRACE) ?: [])] as $file) {
            unlink($file);
        }
        foreach ([...(glob($this->root . '/{app,src,.agent-map}', GLOB_BRACE) ?: []), $this->root] as $directory) {
            rmdir($directory);
        }
    }

    public function testReadsEveryDeclarationWithItsLinesAndItsSignature(): void
    {
        $symbols = BloodSymbolExtractor::symbols(self::FIELD, 'app/field.blood');

        self::assertSame([
            'struct:app/field.blood#Field' => [5, 8],
            'trait:app/field.blood#Draws' => [10, 12],
            'function:app/field.blood#Field.insert' => [23, 27],
            'function:app/field.blood#measure' => [29, 38],
        ], $this->lines($symbols));
        self::assertSame(['app/field.blood#Draws', 'std.Show'], $symbols[0]->implements);
        self::assertSame(
            [['f', 'mut Field'], ['text', 'str'], ['rest', 'move Vec<(u64, str)>']],
            array_map(static fn (ParameterEntry $parameter): array => [$parameter->name, $parameter->nativeType], $symbols[2]->parameters),
        );
        self::assertSame(['bool', ['priv']], [$symbols[2]->nativeReturnType, $symbols[2]->attributes]);
        self::assertSame(
            [['x', 'T'], ['f', 'T -> Vec<u8>'], ['size', 'f32']],
            array_map(static fn (ParameterEntry $parameter): array => [$parameter->name, $parameter->nativeType], $symbols[3]->parameters),
        );
        self::assertSame('Result<Vec<u8>, str>', $symbols[3]->nativeReturnType);
    }

    public function testReadsEveryKindAndNothingInsideOfAString(): void
    {
        $symbols = BloodSymbolExtractor::symbols(self::REST, 'app/rest.blood');

        self::assertSame([
            'constant:app/rest.blood#FIRST' => [3, 3],
            'constant:app/rest.blood#SECOND' => [3, 3],
            'constant:app/rest.blood#LONG' => [4, 6],
            'enum:app/rest.blood#State' => [7, 7],
            'type_alias:app/rest.blood#Percent' => [8, 8],
            'service:app/rest.blood#Host' => [9, 9],
            'layer:app/rest.blood#FixedHost' => [10, 12],
            'layer:app/rest.blood#Live' => [13, 13],
            // Written with the namespace it is in already.
            'function:app/rest.blood#run' => [14, 16],
            'function:app/rest.blood#r#type' => [17, 17],
        ], $this->lines($symbols));
        self::assertSame(['priv', 'shareable', 'extern'], $symbols[5]->attributes);
        self::assertSame([], BloodSymbolExtractor::symbols('', 'app/empty.blood'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function broken(): iterable
    {
        yield 'not closed' => ["fn a() {\n    b(\n}\n", 'The `}` on line 3 closes nothing.'];
        yield 'open at the end' => ["\nfn a() {\n", 'The `{` on line 2 is not closed.'];
        yield 'closed once too often' => ["fn a() { }\n}\n", 'The `}` on line 2 closes nothing.'];
        yield 'open string' => ["const A: str =\n    \"a\nfn b() { }\n", 'The text that starts on line 2 is not closed.'];
        // None of them is an empty string, a letter or a string of another kind, with the code after it.
        yield 'open raw string' => ["const A = r#\"text\"\nfn phantom() {}\n", 'The text that starts on line 1 is not closed.'];
        yield 'open long string' => ["const A = \"\"\"text\"\nfn phantom() {}\n", 'The text that starts on line 1 is not closed.'];
        yield 'open bytes' => ["fn a() {\n    b\"text\n}\n", 'The text that starts on line 2 is not closed.'];
    }

    #[DataProvider('broken')]
    public function testAnUnreadableFileIsNamedAndNeverHalfAnAnswer(string $source, string $reason): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);

        BloodSymbolExtractor::symbols($source, 'app/a.blood');
    }

    public function testCommentsStandWhereverSpaceDoes(): void
    {
        $symbols = BloodSymbolExtractor::symbols("fn live // with { a bracket\n(x: u8) // and here\n-> bool { true }\n", 'app/a.blood');

        self::assertSame(['x', 'u8', 'bool'], [$symbols[0]->parameters[0]->name, $symbols[0]->parameters[0]->nativeType, $symbols[0]->nativeReturnType]);
    }

    public function testReadsABodyWithMoreTextsThanPcreTakesAtOnce(): void
    {
        $source = "fn long() {\n" . str_repeat("    let x = r#\"abc {}\"#\n", 100_000) . "}\nfn next() { }\n";

        self::assertSame(
            ['function:app/a.blood#long' => [1, 100_002], 'function:app/a.blood#next' => [100_003, 100_003]],
            $this->lines(BloodSymbolExtractor::symbols($source, 'app/a.blood')),
        );
    }

    public function testTheNamespaceIsWhatTheFileBeginsWith(): void
    {
        self::assertSame('shop.form', BloodSymbolExtractor::namespaceOf("// A file.\n\n  namespace shop.form\n"));
        self::assertSame('', BloodSymbolExtractor::namespaceOf("const A = r#\"\nnamespace bogus\n\"#\n"));
    }

    public function testBuildsAMapOfBloodAlone(): void
    {
        $index = $this->build(['blood']);

        self::assertSame('blood-declarations+structural-only', $index->backend);
        self::assertSame(AgentMapIndex::POLYGLOT_SCHEMA_VERSION, $index->schemaVersion);
        $file = $index->file('app/field.blood');
        self::assertSame(['blood', 'shop.form', 'structural_only'], [$file?->language, $file?->namespace, $file?->semanticStatus]);
        $implements = array_values(array_filter($index->relations, static fn ($relation): bool => $relation->kind === 'implements'));
        self::assertSame(
            [['trait:app/field.blood#Draws'], ['unresolved:implements']],
            array_map(static fn ($relation): array => $relation->targetIds, $implements),
        );
        self::assertSame('std.Show', $implements[1]->receiverType);
        self::assertSame(' --languages=blood', AgentMapBuilder::languagesOptionForBackend($index->backend));
        // The second build takes the file from the cache and says the same.
        self::assertEquals($index->files, $this->build(['blood'])->files);
    }

    public function testBuildsAMapOfBloodBesidePhp(): void
    {
        mkdir($this->root . '/src');
        file_put_contents($this->root . '/src/Field.php', "<?php\n\nfinal class Field\n{\n}\n");

        $index = $this->build(['php', 'blood']);

        self::assertSame('simple-php-code-parser+blood-declarations+structural-only', $index->backend);
        self::assertSame(
            ['app/field.blood' => 'blood', 'app/rest.blood' => 'blood', 'src/Field.php' => 'php'],
            array_column(array_map(static fn ($file): array => [$file->path, $file->language], $index->files), 1, 0),
        );
        self::assertSame(['php', 'typescript', 'blood'], Languages::known()->only(['blood', 'typescript', 'php'])->names());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function queries(): iterable
    {
        yield 'a type' => ['Field', ['Field']];
        yield 'a function of a type, by its own name' => ['insert', ['Field.insert']];
        yield 'with its type' => ['Field.insert', ['Field.insert']];
        yield 'as in PHP' => ['Field::ins', ['Field.insert']];
        yield 'on its way' => ['Field.', ['Field.insert']];
        yield 'with its namespace' => ['form.measure', ['measure']];
        yield 'with its whole namespace' => ['shop.form.measure', ['measure']];
        yield 'of another namespace' => ['view.measure', []];
        yield 'with its file' => ['app/field.blood#measure', ['measure']];
    }

    /** @param list<string> $names */
    #[DataProvider('queries')]
    public function testFindsANameAsBloodWritesIt(string $query, array $names): void
    {
        $matches = (new SymbolFinder($this->root, $this->build(['blood'])))->find($query);

        self::assertNull($matches->reason);
        self::assertSame($names, array_map(static fn (array $symbol): string => substr($symbol['id'], (int) strpos($symbol['id'], '#') + 1), $matches->symbols));
    }

    public function testFindsTheLineInTheTextOfNow(): void
    {
        $index = $this->build(['blood']);
        file_put_contents($this->root . '/app/field.blood', "// one more\n// and another\n" . str_replace('priv fn measure', 'priv fn weigh', self::FIELD));
        $finder = new SymbolFinder($this->root, $index);

        self::assertSame(25, $finder->find('Field.insert')->symbols[0]['line']);
        self::assertSame([], $finder->find('measure')->symbols);
    }

    public function testALookupEndsWhenManyFilesHaveChanged(): void
    {
        for ($i = 0; $i < 45; ++$i) {
            file_put_contents($this->root . '/app/many' . $i . '.blood', "fn gone() { }\n");
        }
        $index = $this->build(['blood']);
        for ($i = 0; $i < 45; ++$i) {
            file_put_contents($this->root . '/app/many' . $i . '.blood', "fn other() { }\n");
        }

        self::assertSame('too_many_files', (new SymbolFinder($this->root, $index))->find('gone')->reason);
    }

    public function testTheCommandBuildsAndFinds(): void
    {
        $map = $this->root . '/.agent-map/map.json';
        ob_start();
        $built = (new CliApplication())->run(['agent-map', 'build', '--root=' . $this->root, '--paths=app', '--languages=blood', '--out=' . $map]);
        $found = (new CliApplication())->run(['agent-map', 'symbols', 'insert', '--root=' . $this->root, '--index=' . $map]);
        $output = (string) ob_get_clean();

        self::assertSame([0, 0], [$built, $found]);
        self::assertStringEndsWith("app/field.blood:23  function:app/field.blood#Field.insert\n", $output);
        self::assertSame('blood', (new IndexReader())->read($map)->file('app/rest.blood')?->language);
    }

    /** @param list<string> $languages */
    private function build(array $languages): AgentMapIndex
    {
        return AgentMapBuilder::forLanguages($languages, new \voku\AgentMap\Build\StructuralOnlySemanticAnalyzer())->build($this->root, ['.'], []);
    }

    /**
     * @param list<SymbolEntry> $symbols
     * @return array<string, array{int, int}>
     */
    private function lines(array $symbols): array
    {
        $lines = [];
        foreach ($symbols as $symbol) {
            $lines[$symbol->id()] = [$symbol->lineStart, $symbol->lineEnd];
        }

        return $lines;
    }
}
