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
