<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Extract\SimplePhpParserSymbolExtractor;

final class SimplePhpParserSymbolExtractorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-simple-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }

        foreach (glob($this->root . '/*.php') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->root);
    }

    public function testExtractsClassSignatureWithExtendsImplementsAndTypedMethods(): void
    {
        $file = $this->write('ExampleService', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        final class ExampleService extends BaseService implements ExampleInterface
        {
            public function run(string $name, int $limit = 10): bool
            {
                return true;
            }

            private static function helper(): string
            {
                return 'ok';
            }
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertNull($result->error);

        $service = $result->symbols[0];
        self::assertSame('class', $service->kind);
        self::assertSame('ExampleService', $service->name);
        self::assertSame('Demo\Map\ExampleService', $service->fqn);
        self::assertSame(['Demo\Map\BaseService'], $service->extends);
        self::assertSame(['Demo\Map\ExampleInterface'], $service->implements);
        self::assertSame(7, $service->lineStart);
        self::assertSame(18, $service->lineEnd);

        self::assertSame('run', $service->methods[0]->name);
        self::assertSame('public', $service->methods[0]->visibility);
        self::assertFalse($service->methods[0]->static);
        self::assertSame(['string $name', 'int $limit'], $service->methods[0]->displayParameters());
        self::assertSame('bool', $service->methods[0]->nativeReturnType);
        self::assertSame(9, $service->methods[0]->lineStart);
        self::assertSame(12, $service->methods[0]->lineEnd);

        self::assertSame('helper', $service->methods[1]->name);
        self::assertSame('private', $service->methods[1]->visibility);
        self::assertTrue($service->methods[1]->static);
        self::assertSame('string', $service->methods[1]->nativeReturnType);
        self::assertSame(14, $service->methods[1]->lineStart);
        self::assertSame(17, $service->methods[1]->lineEnd);
    }

    public function testExtractsInterfaceTraitEnumAndFunctionSignature(): void
    {
        $file = $this->write('Mixed', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        interface ExampleInterface
        {
            public function run(): void;
        }

        trait ExampleTrait
        {
            protected function fromTrait(): void
            {
            }
        }

        enum ExampleEnum: string
        {
            case A = 'a';
        }

        function helper_function(string $value): int
        {
            return 1;
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);
        self::assertTrue($result->ok);

        $kinds = [];
        foreach ($result->symbols as $symbol) {
            $kinds[$symbol->fqn] = $symbol;
        }

        self::assertSame('interface', $kinds['Demo\Map\ExampleInterface']->kind);
        // Interface method has no body ('...): void;') — line_end falls back to line_start.
        self::assertSame(9, $kinds['Demo\Map\ExampleInterface']->methods[0]->lineStart);
        self::assertSame(9, $kinds['Demo\Map\ExampleInterface']->methods[0]->lineEnd);

        self::assertSame('trait', $kinds['Demo\Map\ExampleTrait']->kind);
        self::assertSame('protected', $kinds['Demo\Map\ExampleTrait']->methods[0]->visibility);
        self::assertSame(14, $kinds['Demo\Map\ExampleTrait']->methods[0]->lineStart);
        self::assertSame(16, $kinds['Demo\Map\ExampleTrait']->methods[0]->lineEnd);

        self::assertSame('enum', $kinds['Demo\Map\ExampleEnum']->kind);

        $function = $kinds['Demo\Map\helper_function'];
        self::assertSame('function', $function->kind);
        self::assertSame(24, $function->lineStart);
        self::assertSame(27, $function->lineEnd);
        self::assertSame(['string $value'], $function->displayParameters());
        self::assertSame('int', $function->nativeReturnType);
    }

    public function testKeepsDeclaredTypesAndPhpDocTypesApart(): void
    {
        $file = $this->write('DocTypes', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        final class DocTypes
        {
            /**
             * @param int|string $untyped
             * @param list<string> $names
             * @return static
             */
            public function onlyDocumented($untyped, array $names, ?int $limit)
            {
                return $this;
            }

            /** @return array<string, int> */
            public function both(): array
            {
                return [];
            }
        }

        /**
         * @param string $value
         * @return bool
         */
        function documented_function($value)
        {
            return true;
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);
        self::assertTrue($result->ok);
        [$class, $function] = $result->symbols;
        [$onlyDocumented, $both] = $class->methods;

        self::assertNull($onlyDocumented->nativeReturnType);
        self::assertSame('static', $onlyDocumented->phpDocReturnType);
        self::assertSame([null, 'array', 'null|int'], array_column($onlyDocumented->parameters, 'nativeType'));
        self::assertSame(['int|string', 'list<string>', null], array_column($onlyDocumented->parameters, 'phpDocType'));
        self::assertSame(['int|string $untyped', 'list<string> $names', 'null|int $limit'], $onlyDocumented->displayParameters());

        self::assertSame('array', $both->nativeReturnType);
        self::assertSame('array<string, int>', $both->phpDocReturnType);

        self::assertNull($function->nativeReturnType);
        self::assertSame('bool', $function->phpDocReturnType);
        self::assertNull($function->parameters[0]->nativeType);
        self::assertSame('string', $function->parameters[0]->phpDocType);
    }

    public function testSkipsAnonymousClassAndKeepsLineEndAlignedForClassesAfterIt(): void
    {
        $file = $this->write('WithAnonymous', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        $migration = new class() implements Migration {
            public function up(): void
            {
            }
        };

        final class RealService
        {
            public function run(): void
            {
            }
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);
        self::assertTrue($result->ok);

        self::assertCount(1, $result->symbols);
        $service = $result->symbols[0];
        self::assertSame('Demo\Map\RealService', $service->fqn);
        self::assertGreaterThanOrEqual($service->lineStart, $service->lineEnd);
    }

    public function testExtractsTraitUsesFromClassAndTrait(): void
    {
        $file = $this->write('WithTraits', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        trait ComposedTrait
        {
            use LoggableTrait;
        }

        final class Widget
        {
            use LoggableTrait, \Demo\Shared\CacheableTrait;

            public function run(): void
            {
            }
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);
        self::assertTrue($result->ok);

        $byFqn = [];
        foreach ($result->symbols as $symbol) {
            $byFqn[$symbol->fqn] = $symbol;
        }

        self::assertSame(['Demo\Map\LoggableTrait'], $byFqn['Demo\Map\ComposedTrait']->uses);
        self::assertSame(['Demo\Map\LoggableTrait', 'Demo\Shared\CacheableTrait'], $byFqn['Demo\Map\Widget']->uses);
        self::assertSame('run', $byFqn['Demo\Map\Widget']->methods[0]->name);
    }

    public function testExtractsClassAndMethodAttributes(): void
    {
        $file = $this->write('Attributed', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Entity]
        #[Table(name: 'widgets', schema: 'public')]
        final class Widget
        {
            #[Route('/widgets', priority: 5)]
            public function index(): void
            {
            }

            public function plain(): void
            {
            }
        }

        #[Deprecated]
        function legacy_helper(): void
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);
        self::assertTrue($result->ok);

        $widget = $result->symbols[0];
        self::assertSame(['Demo\Map\Entity', "Demo\Map\Table(name: 'widgets', schema: 'public')"], $widget->attributes);

        self::assertSame('index', $widget->methods[0]->name);
        self::assertSame(["Demo\Map\Route('/widgets', priority: 5)"], $widget->methods[0]->attributes);

        self::assertSame('plain', $widget->methods[1]->name);
        self::assertSame([], $widget->methods[1]->attributes);

        $function = $result->symbols[1];
        self::assertSame('legacy_helper', $function->name);
        self::assertSame(['Demo\Map\Deprecated'], $function->attributes);
    }

    public function testDistinguishesAttributeExpressionsFromStringLiterals(): void
    {
        $file = $this->write('AttributeExpressions', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Rule('Foo', ArchitectureRules::Foo)]
        final class Example
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ["Demo\\Map\\Rule('Foo', \\Demo\\Map\\ArchitectureRules::Foo)"],
            $result->symbols[0]->attributes,
        );
    }

    public function testPreservesCompositeAttributeExpressionsWithUnresolvedOperands(): void
    {
        $file = $this->write('CompositeAttributeExpressions', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Rule(
            !ArchitectureRules::Foo,
            ArchitectureRules::Foo ? 'yes' : 'no',
        )]
        final class Example
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ["Demo\\Map\\Rule(!\\Demo\\Map\\ArchitectureRules::Foo, \\Demo\\Map\\ArchitectureRules::Foo ? 'yes' : 'no')"],
            $result->symbols[0]->attributes,
        );
    }

    public function testAstOnlyKeepsProcessGlobalConstantsAsSourceExpressions(): void
    {
        if (!defined('AGENT_MAP_ATTRIBUTE_RUNTIME_VALUE')) {
            define('AGENT_MAP_ATTRIBUTE_RUNTIME_VALUE', 'runtime-value');
        }

        $file = $this->write('ProcessGlobalAttributeConstant', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Rule(\AGENT_MAP_ATTRIBUTE_RUNTIME_VALUE)]
        final class Example
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ['Demo\\Map\\Rule(\\AGENT_MAP_ATTRIBUTE_RUNTIME_VALUE)'],
            $result->symbols[0]->attributes,
        );
    }

    public function testPreservesResolvedAttributeArrayKeys(): void
    {
        $file = $this->write('ResolvedAttributeArrayKeys', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Rule([
            true => 'bool',
            null => 'null',
            2.9 => 'float',
        ])]
        final class Example
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ["Demo\\Map\\Rule([1 => 'bool', '' => 'null', 2 => 'float'])"],
            $result->symbols[0]->attributes,
        );
    }

    public function testPreservesDoubleQuoteInAssociativeAttributeArrayKey(): void
    {
        $file = $this->write('DoubleQuoteAttributeArrayKey', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Rule([
            'a"b' => 1,
        ])]
        final class Example
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ["Demo\\Map\\Rule(['a\"b' => 1])"],
            $result->symbols[0]->attributes,
        );
    }

    public function testPreservesUnresolvedAttributeArrayKeyExpression(): void
    {
        $file = $this->write('UnresolvedAttributeArrayKey', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        #[Rule([
            ArchitectureRules::Foo => 'value',
        ])]
        final class Example
        {
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ["Demo\\Map\\Rule([\\Demo\\Map\\ArchitectureRules::Foo => 'value'])"],
            $result->symbols[0]->attributes,
        );
    }

    public function testRendersAttributeTextOutsideUtf8AsPhpEscapes(): void
    {
        // Pure ASCII source: only the values hold bytes that JSON and TOON cannot carry.
        $file = $this->write('EscapedBytes', <<<'PHP'
        <?php

        #[Rule(['single', "\x82\n"], ["\xFF" => "\$a \"\\ ö \xF6"], "ö\n")]
        #[Rule("\xED\xA0\x80" . Example::NAME . 'plain')]
        final class Example
        {
            public const string NAME = 'name';
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            [
                'Rule([\'single\', "\x82\n"], ["\xFF" => "\$a \"\\\\ ö \xF6"], \'ö' . "\n" . '\')',
                'Rule("\xED\xA0\x80" . \Example::NAME . \'plain\')',
            ],
            $result->symbols[0]->attributes,
        );
    }

    public function testRendersAttributeTextOfALatin1FileAsPhpEscapes(): void
    {
        $file = $this->write('Latin1Attribute', "<?php\n#[Rule('Gr\xF6\xDFe', 'it\\'s \xF6' . Example::NAME . 'x')]\n"
            . "final class Example { public const string NAME = 'name'; }\n");

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            ['Rule("Gr\xF6\xDFe", "it\'s \xF6" . \Example::NAME . \'x\')'],
            $result->symbols[0]->attributes,
        );
    }

    public function testRendersHeredocAndNowdocAttributeTextOutsideUtf8AsPhpEscapes(): void
    {
        $file = $this->write('Latin1Nowdoc', "<?php\n"
            . "#[Rule(<<<'TEXT'\n  Gr\xF6\xDFe \$a \\n\n  \"b\"\n  TEXT . Example::NAME . <<<'TEXT'\nplain\nTEXT)]\n"
            . "#[Rule(<<<TEXT\n\\xED\\xA0\\x80 \\\$a\nTEXT . Example::NAME)]\n"
            . "#[Rule(<<<GR\xD6SSE\nplain\nGR\xD6SSE . Example::NAME)]\n"
            . "final class Example { public const string NAME = 'name'; }\n");

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertTrue($result->ok);
        self::assertSame(
            [
                'Rule("Gr\xF6\xDFe \$a \\\\n\n\"b\"" . \Example::NAME . <<<\'TEXT\'' . "\nplain\nTEXT)",
                'Rule("\xED\xA0\x80 \$a" . \Example::NAME)',
                'Rule("plain" . \Example::NAME)',
            ],
            $result->symbols[0]->attributes,
        );
    }

    public function testExtractsAbstractFinalByReferenceAndVariadicMetadata(): void
    {
        $file = $this->write('Metadata', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Map;

        abstract class Handler
        {
            abstract public function collect(array &$out, string ...$rest): void;

            final public function finish(): void
            {
            }
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);
        self::assertTrue($result->ok);

        $handler = $result->symbols[0];
        self::assertTrue($handler->methods[0]->abstract);
        self::assertFalse($handler->methods[0]->final);
        self::assertTrue($handler->methods[0]->parameters[0]->byReference);
        self::assertFalse($handler->methods[0]->parameters[0]->variadic);
        self::assertFalse($handler->methods[0]->parameters[1]->byReference);
        self::assertTrue($handler->methods[0]->parameters[1]->variadic);
        self::assertFalse($handler->methods[1]->abstract);
        self::assertTrue($handler->methods[1]->final);
    }

    public function testReportsFailureForInvalidSyntax(): void
    {
        $file = $this->root . '/Broken.php';
        file_put_contents($file, '<?php class Broken {');

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertFalse($result->ok);
        self::assertNotNull($result->error);
    }

    public function testReportsFailureForASyntaxErrorThatTheParserRecoversFrom(): void
    {
        // php-parser skips the broken statement and still returns the class, so without the error
        // the file would look complete.
        $file = $this->write('Recovered', <<<'PHP'
        <?php

        class Recovered
        {
            public function run(): void
            {
                $value = ;
            }
        }
        PHP);

        $result = (new SimplePhpParserSymbolExtractor())->extract($file);

        self::assertFalse($result->ok);
        self::assertSame([], $result->symbols);
        self::assertStringContainsString('Syntax error', (string) $result->error);
    }

    private function write(string $className, string $code): string
    {
        $file = $this->root . '/' . $className . '.php';
        file_put_contents($file, $code);

        return $file;
    }
}
