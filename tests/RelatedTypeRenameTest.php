<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;

/**
 * Renames that were `safe` and broke the program, because the reason stands at a type that shares objects with the renamed
 * one: a parent, a child, an interface or an anonymous class. Each has a neighbour that looks alike and stays `safe`.
 *
 * All of them stand in one map, each with its own types, because to build a map takes the time.
 */
final class RelatedTypeRenameTest extends TestCase
{
    private const SOURCE = <<<'PHP'
<?php

namespace Shop;

// A method name from a variable, on a type that has no method of this name itself.
interface Priced {}
abstract class Item { public function ask(string $name): mixed { return $this->$name(); } }
class Book extends Item implements Priced { public function price(): int { return 1; } }
class Comic extends Book {}
function askPriced(Priced $priced, string $name): mixed { return $priced->$name(); }
function askComic(Comic $comic, string $name): mixed { return $comic->{'get' . $name}(); }
class Stone { public function price(): int { return 1; } }
function askStone(Stone $stone): int { return $stone->price(); }

// A name that is written at the call is known, although the declared class has no such method.
abstract class Record { public static function load(): mixed { return static::find() . Record::find(); } }
class Invoice extends Record { public function total(): int { return 1; } public static function find(): string { return 'x'; } }

// A closure can be bound to another class, so `self` in it is not the class around it.
class Counter { public static function current(): self { return new self(); } }
class Binder { public static function run(): mixed { $call = static function () { return self::current(); }; return \Closure::bind($call, null, Counter::class)(); } }
class Meter { public static function latest(): self { return new self(); } }
class Direct { public static function run(): mixed { return \Closure::bind(static function () { return self::latest(); }, null, Meter::class)(); } }

// An anonymous child class has the new name.
class Door { public function open(): string { return 'door'; } }
function door(): Door { return new class extends Door { public function renamed(): string { return 'other'; } }; }
class Gate { public function open(): string { return 'gate'; } }
function gate(): Gate { return new class extends Gate { public function other(): string { return 'other'; } }; }

// The new name comes in with an interface that another interface extends.
interface Named { public function renamed(int $length): string; }
interface Titled extends Named {}
abstract class Page implements Titled { public function head(): string { return 'head'; } }
interface Plain {}
interface Simple extends Plain {}
abstract class Sheet implements Simple { public function head(): string { return 'head'; } }

// PHP itself declares the new name in a parent class.
class Basket extends \ArrayObject { public function amount(): int { return 1; } }

// `static::` takes the method of the class that runs, `$this->` and `self::` the private one.
class Job { private static function name(): string { return 'job'; } public function run(): string { return static::name(); } }
class NightJob extends Job { public static function name(): string { return 'night'; } }
class Shift { private function name(): string { return 'shift'; } public function run(): string { return static::name(); } }
function lateShift(): Shift { return new class extends Shift { public function name(): string { return 'late'; } }; }
class Task { private static function name(): string { return 'task'; } public function run(): string { return self::name() . $this->name(); } }
class NightTask extends Task { public static function name(): string { return 'night'; } }

// A class that is declared twice.
if (\PHP_VERSION_ID >= 80000) {
    class Reader { public function read(): string { return 'new'; } }
} else {
    class Reader { public function read(): string { return 'old'; } }
}
if (\PHP_VERSION_ID >= 80000) {
    class Writer extends Pen {}
} else {
    class Writer extends Pen {}
}
class Pen { public function write(): string { return 'pen'; } }
PHP;

    private static ?AgentMapIndex $map = null;

    private static string $root = '';

    public static function setUpBeforeClass(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Call relations come from the optional phpstan/phpstan capability.');
        }
        self::$root = sys_get_temp_dir() . '/agent-map-related-' . bin2hex(random_bytes(6));
        mkdir(self::$root . '/src', 0o775, true);
        file_put_contents(self::$root . '/src/Shop.php', self::SOURCE);
        self::$map = (new AgentMapBuilder())->build(root: self::$root, paths: ['src'], excludes: []);
    }

    public static function tearDownAfterClass(): void
    {
        self::$map = null;
        if (self::$root !== '') {
            exec('rm -rf ' . escapeshellarg(self::$root));
        }
    }

    /** @param list<string> $calls */
    #[DataProvider('warnings')]
    public function testACallThatCanReachTheMethodIsShown(string $method, string $kind, array $calls): void
    {
        $plan = $this->plan($method);

        self::assertSame([], $plan->blockers);
        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status);
        $lines = explode("\n", self::SOURCE);
        $expected = [];
        foreach ($calls as $call) {
            foreach ($lines as $index => $line) {
                if (str_contains($line, $call)) {
                    $expected[] = [$kind, $index + 1];
                }
            }
        }
        self::assertEqualsCanonicalizing($expected, array_map(static fn (PlanBlindSpot $spot): array => [$spot->kind, $spot->lineStart], $plan->blindSpots));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function warnings(): iterable
    {
        yield 'name from a variable, on a parent, an interface and a child' => ['Book::price', 'dynamic_method_name', ['$this->$name()', '$priced->$name()', "\$comic->{'get' . \$name}()"]];
        yield 'self in a closure' => ['Counter::current', 'unresolved_receiver', ['self::current()']];
    }

    #[DataProvider('refusals')]
    public function testARenameThatBreaksARelatedTypeIsRefused(string $method, string $blocker): void
    {
        $plan = $this->plan($method);

        self::assertSame(MethodRenamePlan::STATUS_BLOCKED, $plan->status);
        self::assertSame([], $plan->edits);
        self::assertCount(1, $plan->blockers);
        self::assertStringContainsString($blocker, $plan->blockers[0]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        yield 'an anonymous child class has the new name' => ['Door::open', 'a method of the anonymous class at src/Shop.php:'];
        yield 'an interface of an interface has the new name' => ['Page::head', 'method:Shop\Named::renamed'];
        yield 'static:: and a private method' => ['Job::name', 'takes the method of the class that runs'];
        yield 'static:: and a private method, and an anonymous child class' => ['Shift::name', 'takes the method of the class that runs'];
        yield 'the same, seen from the child class' => ['NightJob::name', 'takes the method of the class that runs'];
        yield 'a class that is declared twice' => ['Reader::read', 'Reader is declared more than once, and the map has only one of the declarations: see src/Shop.php:'];
    }

    #[DataProvider('neighbours')]
    public function testANeighbourThatLooksAlikeStaysSafe(string $method): void
    {
        $plan = $this->plan($method);

        self::assertSame([], $plan->blockers);
        self::assertSame([], $plan->blindSpots);
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status);
    }

    /** @return iterable<string, array{string}> */
    public static function neighbours(): iterable
    {
        yield 'the name from a variable is asked of other types' => ['Stone::price'];
        yield 'the parent calls another name that it does not have' => ['Invoice::total'];
        yield 'self in a closure that PHPStan sees being bound' => ['Meter::latest'];
        yield 'an anonymous child class without the new name' => ['Gate::open'];
        yield 'an interface of an interface without the new name' => ['Sheet::head'];
        yield 'self:: and $this-> and a private method' => ['Task::name'];
        yield 'a child class that is declared twice and has neither name' => ['Pen::write'];
    }

    /** PHPStan knows one file for the name `Order`, and the map has only the relations of that declaration. */
    public function testASecondDeclarationIsReadForWhatItExtends(): void
    {
        $child = 'class Order# extends Base# { public function store(): void {} }';
        // All in one map, since each map is a run of PHPStan. The # is the number of the case.
        $cases = [
            'in one file, the child first' => ['if (PHP_VERSION_ID > 1) { ' . $child . ' } else { class Order# {} }', null, 'src/A#.php'],
            'in one file, the child last' => ['if (PHP_VERSION_ID > 1) { class Order# {} } else { ' . $child . ' }', null, 'src/A#.php'],
            'in one file, with a comment before the name' => ['if (PHP_VERSION_ID > 1) { class Order# {} } else { class /* a */ // b' . "\n" . ' Order# extends Base# {} }', null, 'src/A#.php'],
            'in two files, the child first' => [$child, 'class Order# {}', 'src/A#.php'],
            'in two files, the child last' => ['class Order# {}', $child, 'src/B#.php'],
            'in two files, and both are children' => ['class Order# extends Base# {}', $child, 'src/B#.php'],
            'in two files, and neither is a child' => ['class Order# {}', 'class Order# { public function store(): void {} }', null],
            'in two files, and no child has one of the names' => ['class Order# extends Base# {}', 'class Order# extends Base# { public function other(): void {} }', null],
        ];
        $root = sys_get_temp_dir() . '/agent-map-twice-' . bin2hex(random_bytes(6));
        mkdir($root . '/src', 0o775, true);
        foreach (array_values($cases) as $number => [$first, $second]) {
            $base = ' class Base# { public function save(): int { return 1; } }';
            foreach (['A' => $first . $base, 'B' => $second] as $file => $code) {
                if ($code !== null) {
                    file_put_contents($root . '/src/' . $file . $number . '.php', str_replace('#', (string) $number, "<?php\n\nnamespace Shop;\n\n" . $code . "\n"));
                }
            }
        }
        $map = (new AgentMapBuilder())->build(root: $root, paths: ['src'], excludes: []);

        try {
            foreach (array_keys($cases) as $number => $case) {
                $place = $cases[$case][2];
                $expected = $place === null ? [] : [sprintf('Shop\Order%1$d is declared more than once, and the map has only one of the declarations: see %2$s', $number, str_replace('#', (string) $number, $place))];
                $blockers = (new MethodRenamePlanner())->plan($map, 'Shop\Base' . $number . '::save', 'store')->blockers;
                self::assertSame($expected, preg_replace('/:\d+\.$/', '', $blockers), $case);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testANameThatAParentClassOfPhpHasIsRefused(): void
    {
        self::assertSame(['Replacement name would collide with ArrayObject::count() of PHP.'], $this->plan('Basket::amount', 'count')->blockers);
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $this->plan('Basket::amount')->status);
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $this->plan('Stone::price', 'count')->status);
    }

    private function plan(string $method, string $replacementName = 'renamed'): MethodRenamePlan
    {
        self::assertNotNull(self::$map);

        return (new MethodRenamePlanner())->plan(self::$map, 'Shop\\' . $method, $replacementName);
    }
}
