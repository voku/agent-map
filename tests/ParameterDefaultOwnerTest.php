<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Cli\DiscoveryCliApplication;
use voku\AgentMap\Discovery\ImpactAnalyzer;
use voku\AgentMap\Discovery\ImpactNode;
use voku\AgentMap\Discovery\TestDiscovery;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\MapArtifactPaths;

/**
 * PHPStan visits a parameter default before it enters the method, so `new Dep()` there was recorded for the file. `impact`
 * knows no file nodes and left the method out; it also followed only calls to a constructor, never the `new` that runs it.
 */
final class ParameterDefaultOwnerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Instantiation relations need phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-default-owner-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/src/Dep.php', <<<'PHP'
            <?php

            namespace App;

            class Dep
            {
                public function __construct(public string $name = 'x')
                {
                }
            }
            PHP);
        file_put_contents($this->root . '/src/Users.php', <<<'PHP'
            <?php

            namespace App;

            #[\Attribute]
            final class Tag
            {
                public function __construct(public ?object $value = null)
                {
                }
            }

            final class Promoted
            {
                public function __construct(private readonly Dep $dep = new Dep())
                {
                }

                #[Tag(new Dep('attribute'))]
                public function name(): string
                {
                    return $this->dep->name;
                }
            }

            interface Contract
            {
                public function run(Dep $dep = new Dep()): Dep;
            }

            trait Runs
            {
                public function run(Dep $dep = new Dep()): Dep
                {
                    return $dep;
                }
            }

            final class Runner implements Contract
            {
                use Runs;
            }

            function helper(Dep $dep = new Dep()): Dep
            {
                return $dep;
            }

            final class Factory
            {
                public function anonymous(): object
                {
                    return new class () {
                        public function __construct(public Dep $dep = new Dep())
                        {
                        }
                    };
                }

                public function promoted(): Promoted
                {
                    return new Promoted();
                }
            }
            PHP);
        file_put_contents($this->root . '/tests/DepTest.php', <<<'PHP'
            <?php

            namespace App\Tests;

            final class DepTest extends \PHPUnit\Framework\TestCase
            {
                public function testName(): void
                {
                    self::assertSame('y', (new \App\Dep('y'))->name);
                }
            }
            PHP);
        $this->invoke(['build', '--paths=src,tests']);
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

    public function testNewInAParameterDefaultBelongsToTheMethodOrFunction(): void
    {
        $sources = array_map(
            static fn (RelationEntry $relation): string => (string) preg_replace('/AnonymousClass\w+/', 'AnonymousClass', $relation->sourceId),
            $this->map()->incoming('class:App\Dep', 'instantiates'),
        );
        sort($sources);

        self::assertSame([
            // Reflection runs an attribute, not a call of the method that has it.
            'class:App\Promoted',
            'function:App\helper',
            'method:AnonymousClass::__construct',
            'method:App\Contract::run',
            'method:App\Promoted::__construct',
            'method:App\Runs::run',
            'method:App\Tests\DepTest::testName',
        ], $sources);
    }

    public function testImpactOfAConstructorFollowsNewAndParameterDefaults(): void
    {
        $impacts = $this->impacts((new ImpactAnalyzer())->forMethod($this->map(), 'App\Dep::__construct')->impacts);

        self::assertSame(1, $impacts['method:App\Promoted::__construct'] ?? null);
        self::assertSame(1, $impacts['function:App\helper'] ?? null);
        self::assertSame(2, $impacts['method:App\Factory::promoted'] ?? null, '`new Promoted()` runs the default that runs `new Dep()`');
        self::assertArrayNotHasKey('method:App\Promoted::name', $impacts);
    }

    public function testTheImpactCommandReadsTheSameSitesFromTheGraph(): void
    {
        ob_start();
        try {
            $exit = (new DiscoveryCliApplication(artifacts: MapArtifactPaths::forProject($this->root)))->run(['agent-map', 'impact', 'App\Dep::__construct', '--index=' . $this->indexFile(), '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit);
        $ids = array_map(static fn (array $impact): string => $impact['node']['id'], json_decode($output, true, 512, JSON_THROW_ON_ERROR)['impacts']);
        sort($ids);
        $expected = array_keys($this->impacts((new ImpactAnalyzer())->forMethod($this->map(), 'App\Dep::__construct')->impacts));
        sort($expected);
        self::assertContains('method:App\Factory::promoted', $ids);
        self::assertSame($expected, $ids);
    }

    public function testContextOfAConstructorShowsTheTestThatRunsIt(): void
    {
        [$exit, $context] = $this->invoke(['context', 'App\Dep::__construct', '--format=json']);
        self::assertSame(0, $exit);
        $reasons = [];
        foreach ($context['slices'] as $slice) {
            $reasons[$slice['path']] = array_values(array_unique([...$reasons[$slice['path']] ?? [], ...$slice['reasons']]));
        }

        self::assertSame(['direct test caller'], $reasons['tests/DepTest.php'] ?? null);
        self::assertSame(['direct caller that may need adaptation'], $reasons['src/Users.php'] ?? null);
    }

    public function testTestsOfAConstructorListsTheTestThatRunsIt(): void
    {
        $calls = (new TestDiscovery())->discover($this->map(), 'App\Dep::__construct')->testCalls;

        self::assertSame(['App\Tests\DepTest::testName'], array_column($calls, 'test_symbol'));
    }

    public function testTestsOfAClassCountsOneNewOnce(): void
    {
        $calls = (new TestDiscovery())->discover($this->map(), 'App\Dep')->testCalls;

        self::assertSame(['class:App\Dep'], array_column($calls, 'target_symbol'), '`new Dep()` reaches the class and its constructor');
    }

    public function testTestsOfAFileKeepsEveryClassThatOneNewCanCreate(): void
    {
        file_put_contents($this->root . '/src/Pair.php', "<?php\n\nnamespace App;\n\nfinal class Left\n{\n}\n\nfinal class Right\n{\n}\n");
        file_put_contents($this->root . '/tests/PairTest.php', <<<'PHP'
            <?php

            namespace App\Tests;

            use App\Left;
            use App\Right;

            final class PairTest
            {
                /** @param class-string<Left>|class-string<Right> $class */
                public function testBoth(string $class): void
                {
                    new $class();
                }
            }
            PHP);

        $map = (new AgentMapBuilder())->build($this->root, ['src', 'tests'], []);
        $calls = (new TestDiscovery())->discover($map, 'src/Pair.php')->testCalls;

        self::assertSame(['class:App\Left', 'class:App\Right'], array_column($calls, 'target_symbol'));
    }

    /** The order of the declarations does not matter, and neither does a constructor that several of the classes run. */
    public function testTestsOfAFileListsANewForItsClassesAndForAConstructorOnlyWithoutThem(): void
    {
        file_put_contents($this->root . '/src/ParentFirst.php', <<<'PHP'
            <?php

            namespace App;

            class Animal { public function __construct(public string $name) {} }
            final class Dog extends Animal {}
            PHP);
        file_put_contents($this->root . '/src/ChildFirst.php', <<<'PHP'
            <?php

            namespace App;

            final class Rose extends Plant {}
            class Plant { public function __construct(public string $name) {} }
            PHP);
        file_put_contents($this->root . '/src/Shape.php', <<<'PHP'
            <?php

            namespace App;

            abstract class Shape { abstract public function __construct(int $size); }
            PHP);
        file_put_contents($this->root . '/src/Shapes.php', <<<'PHP'
            <?php

            namespace App;

            final class Circle extends Shape { public function __construct(public int $size) {} }
            final class Square extends Shape { public function __construct(public int $size) {} }
            PHP);
        file_put_contents($this->root . '/tests/FamilyTest.php', <<<'PHP'
            <?php

            namespace App\Tests;

            use App\{Animal, Circle, Dog, Rose, Square};

            final class FamilyTest
            {
                public function testDog(): void { new Dog('rex'); }
                public function testAnonymous(): void { new class('x') extends Animal {}; }
                public function testRose(): void { new Rose('red'); }
                /** @param class-string<Circle>|class-string<Square> $class */
                public function testShapes(string $class): void { new $class(1); }
                /** @param class-string<Circle>|class-string<Dog> $class */
                public function testMixed(string $class): void { new $class(1); }
            }
            PHP);

        $map = (new AgentMapBuilder())->build($this->root, ['src', 'tests'], []);
        $listed = [];
        foreach (['src/ParentFirst.php', 'src/ChildFirst.php', 'src/Shapes.php', 'App\Shape::__construct'] as $target) {
            foreach ((new TestDiscovery())->discover($map, $target)->testCalls as $call) {
                $listed[$target][] = substr(strrchr($call['test_symbol'], ':') ?: '', 1) . ' ' . $call['target_symbol'];
            }
        }

        self::assertSame([
            'src/ParentFirst.php' => ['testAnonymous App\Animal::__construct', 'testDog class:App\Dog', 'testMixed class:App\Dog'],
            'src/ChildFirst.php' => ['testRose class:App\Rose'],
            'src/Shapes.php' => ['testMixed class:App\Circle', 'testShapes class:App\Circle', 'testShapes class:App\Square'],
            'App\Shape::__construct' => ['testMixed App\Circle::__construct', 'testShapes App\Circle::__construct', 'testShapes App\Square::__construct'],
        ], $listed);
    }

    /**
     * @param list<ImpactNode> $impacts
     * @return array<string, int> node id => depth
     */
    private function impacts(array $impacts): array
    {
        $depths = [];
        foreach ($impacts as $impact) {
            $depths[$impact->node->id] = $impact->depth;
        }

        return $depths;
    }

    private function map(): AgentMapIndex
    {
        return (new IndexReader())->read($this->indexFile());
    }

    private function indexFile(): string
    {
        return $this->root . '/.agent-map/php-symbols.json';
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function invoke(array $arguments): array
    {
        ob_start();
        try {
            $exit = (new AgentMapApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true);

        return [$exit, is_array($decoded) ? $decoded : []];
    }
}
