<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Discovery\ImpactAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\RelationEntry;

/** A method that only reads a class constant or an enum case had no relation at all to the class that declares it. */
final class ClassConstantAccessTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Class-constant relations need phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-class-constant-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Limits.php', <<<'PHP'
            <?php

            namespace App;

            interface HasLimit
            {
                public const LIMIT = 5;
            }

            final class Limits implements HasLimit
            {
                public const FIRST = 1, SECOND = ['large' => ['value']];
            }
            PHP);
        file_put_contents($this->root . '/src/Mode.php', <<<'PHP'
            <?php

            namespace App;

            enum Mode: string
            {
                public const DEFAULT = self::On;

                case On = 'on';
                case Off = 'off';
            }
            PHP);
        file_put_contents($this->root . '/src/Reader.php', <<<'PHP'
            <?php

            namespace App;

            final class Reader
            {
                public const COPY = Limits::FIRST;

                public function inherited(): int
                {
                    return Limits::LIMIT;
                }

                public function value(): array
                {
                    return Limits::SECOND;
                }

                public function mode(string $mode = Mode::DEFAULT->value): bool
                {
                    return $mode === Mode::Off->value;
                }

                public function name(): string
                {
                    return Limits::class;
                }

                public function unknown(object $any): mixed
                {
                    return $any::LABEL;
                }
            }

            final class ReaderOfCopy
            {
                public function copy(): int
                {
                    return Reader::COPY;
                }
            }
            PHP);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testEveryReadNamesTheClassThatDeclaresTheConstant(): void
    {
        $reads = [];
        foreach ($this->map()->relations as $relation) {
            if ($relation->kind === 'class_constant_access') {
                $reads[] = $relation->sourceId . ' -> ' . implode(',', $relation->targetIds);
                self::assertNull($relation->resultType, 'the type of a constant is its whole value');
            }
        }
        sort($reads);

        self::assertSame([
            'class:App\Reader -> class_constant:App\Limits::FIRST',
            'enum:App\Mode -> class_constant:App\Mode::On',
            'method:App\Reader::inherited -> class_constant:App\HasLimit::LIMIT',
            'method:App\Reader::mode -> class_constant:App\Mode::DEFAULT',
            'method:App\Reader::mode -> class_constant:App\Mode::Off',
            'method:App\Reader::unknown -> unresolved:class_constant_access',
            'method:App\Reader::value -> class_constant:App\Limits::SECOND',
            'method:App\ReaderOfCopy::copy -> class_constant:App\Reader::COPY',
        ], $reads, '`Limits::class` reads no constant');
    }

    /**
     * The class that runs decides what `static::NAME` and `$object::NAME` read, and a subclass can declare its own
     * constant. The read is certain only where PHP itself rules that out.
     */
    public function testALateBoundReadIsNotCertain(): void
    {
        file_put_contents($this->root . '/src/Late.php', <<<'PHP'
            <?php

            namespace App;

            interface Named { public const TITLE = 'title'; final public const KIND = 'kind'; }

            class Base implements Named
            {
                public const NAME = 'base';
                final public const FIXED = 'fixed';
                /** @final */
                public const SOFT = 'soft';
                private const SECRET = 'secret';

                public function late(): string { return static::NAME; }
                public function upperCase(): string { return STATIC::NAME; }
                public function ofThis(): string { return $this::NAME; }
                public function ofNewStatic(): string { return (new static())::NAME; }
                public function ofAnother(self $other): string { return $other::NAME; }
                public function inClosure(): \Closure { return static fn (): string => static::NAME; }
                public function ofInterface(): string { return static::TITLE; }
                public function ofPrivate(): string { return static::SECRET; }
                public function softConstant(): string { return static::SOFT; }

                public function own(): string { return self::NAME; }
                public function named(): string { return Base::NAME; }
                public function fixed(): string { return static::FIXED; }
                public function fixedOfInterface(): string { return static::KIND; }
            }

            /** @final */
            class Soft extends Base
            {
                public function inherited(): string { return static::NAME; }
                public function ofParent(): string { return parent::NAME; }
            }

            trait Reads
            {
                public function inTrait(): string { return static::NAME; }
            }

            class Open extends Base { use Reads; }

            final class Leaf extends Base
            {
                public function leaf(self $other): string { return static::NAME . $this::NAME . $other::NAME; }
                public function ofFinalUnion(Leaf|Twig $any): string { return $any::NAME; }
                public function ofUnion(Leaf|Open $any): string { return $any::NAME; }
                public function ofUnionWithFinalLast(Open|Zoned $any): string { return $any::NAME; }
                public function ofUnionWithoutIt(Leaf|\stdClass $any): string { return $any::NAME; }
            }

            final class Twig extends Base {}

            final class Zoned extends Base {}

            enum Suit
            {
                case Heart;
                public const WILD = self::Heart;
                public function wild(): self { return static::WILD; }
            }
            PHP);

        $reads = [];
        $map = $this->map();
        foreach ($map->relations as $relation) {
            if ($relation->kind === 'class_constant_access' && $relation->file === 'src/Late.php') {
                $reads[str_replace(['method:App\\', 'enum:App\\'], '', $relation->sourceId)][] = str_replace('class_constant:App\\', '', implode(' ', $relation->targetIds)) . ' ' . $relation->resolution;
            }
        }
        ksort($reads);

        self::assertSame([
            'Base::fixed' => ['Base::FIXED phpstan_resolved'],
            'Base::fixedOfInterface' => ['Named::KIND phpstan_resolved'],
            'Base::inClosure' => ['Base::NAME dynamic'],
            'Base::late' => ['Base::NAME dynamic'],
            'Base::named' => ['Base::NAME phpstan_resolved'],
            'Base::ofAnother' => ['Base::NAME dynamic'],
            'Base::ofInterface' => ['Named::TITLE dynamic'],
            'Base::ofNewStatic' => ['Base::NAME dynamic'],
            'Base::ofPrivate' => ['Base::SECRET dynamic'],
            'Base::ofThis' => ['Base::NAME dynamic'],
            'Base::own' => ['Base::NAME phpstan_resolved'],
            'Base::softConstant' => ['Base::SOFT dynamic'],
            'Base::upperCase' => ['Base::NAME dynamic'],
            'Leaf::leaf' => ['Base::NAME phpstan_resolved', 'Base::NAME phpstan_resolved', 'Base::NAME phpstan_resolved'],
            'Leaf::ofFinalUnion' => ['Base::NAME phpstan_resolved'],
            'Leaf::ofUnion' => ['Base::NAME dynamic'],
            'Leaf::ofUnionWithFinalLast' => ['Base::NAME dynamic'],
            'Leaf::ofUnionWithoutIt' => ['Base::NAME dynamic'],
            'Reads::inTrait' => ['Base::NAME dynamic'],
            'Soft::inherited' => ['Base::NAME dynamic'],
            'Soft::ofParent' => ['Base::NAME phpstan_resolved'],
            'Suit' => ['Suit::Heart phpstan_resolved'],
            'Suit::wild' => ['Suit::WILD phpstan_resolved'],
        ], $reads);
    }

    public function testImpactSaysWhichReadsAreUncertain(): void
    {
        file_put_contents($this->root . '/src/Parent.php', "<?php\n\nnamespace App;\n\nclass Root { public const NAME = 'root'; }\n");
        file_put_contents($this->root . '/src/Child.php', <<<'PHP'
            <?php

            namespace App;

            class Child extends Root
            {
                public function late(): string { return static::NAME; }
                public function own(): string { return self::NAME; }
            }
            PHP);

        $uncertain = [];
        foreach ((new ImpactAnalyzer())->forFile($this->map(), 'src/Parent.php')->impacts as $impact) {
            $uncertain[$impact->node->id] = $impact->uncertain;
        }
        self::assertTrue($uncertain['method:App\Child::late'] ?? null);
        self::assertFalse($uncertain['method:App\Child::own'] ?? null);
    }

    public function testAReadThatCannotBeResolvedKeepsItsName(): void
    {
        $dynamic = array_values(array_filter(
            $this->map()->relations,
            static fn (RelationEntry $relation): bool => $relation->kind === 'class_constant_access' && $relation->resolution === 'dynamic',
        ));

        self::assertSame(['LABEL'], array_map(static fn (RelationEntry $relation): ?string => $relation->memberName, $dynamic));
    }

    public function testDeclarationsListConstantsAndEnumCases(): void
    {
        $map = $this->map();
        $declared = static fn (string $type): array => array_merge(...array_map(
            static fn (RelationEntry $relation): array => $relation->targetIds,
            $map->outgoing('type:' . $type, 'declares_class_constant'),
        ));

        self::assertSame(['class_constant:App\Limits::FIRST', 'class_constant:App\Limits::SECOND'], $declared('App\Limits'));
        self::assertSame(['class_constant:App\Mode::DEFAULT', 'class_constant:App\Mode::Off', 'class_constant:App\Mode::On'], $declared('App\Mode'));
    }

    public function testImpactOfAFileReachesTheReadersOfItsConstants(): void
    {
        $map = $this->map();

        self::assertSame(['method:App\Reader::mode' => 1], $this->impact($map, 'src/Mode.php'));
        self::assertSame([
            'class:App\Reader' => 1,
            'method:App\Reader::inherited' => 1,
            'method:App\Reader::value' => 1,
            // `Reader::COPY` takes its value from `Limits::FIRST`.
            'method:App\ReaderOfCopy::copy' => 2,
        ], $this->impact($map, 'src/Limits.php'));
    }

    /** @return array<string, int> node id => depth */
    private function impact(AgentMapIndex $map, string $path): array
    {
        $depths = [];
        foreach ((new ImpactAnalyzer())->forFile($map, $path)->impacts as $impact) {
            $depths[$impact->node->id] = $impact->depth;
        }

        return $depths;
    }

    private function map(): AgentMapIndex
    {
        return (new AgentMapBuilder())->build($this->root, ['src'], []);
    }
}
