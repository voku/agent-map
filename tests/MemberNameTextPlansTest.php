<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\AgentMap\Removal\ClassConstantRemovalPlan;
use voku\AgentMap\Removal\ClassConstantRemovalPlanner;
use voku\AgentMap\Removal\MethodRemovalPlan;
use voku\AgentMap\Removal\MethodRemovalPlanner;
use voku\AgentMap\Removal\PropertyRemovalPlan;
use voku\AgentMap\Removal\PropertyRemovalPlanner;
use voku\AgentMap\Rename\ClassConstantRenamePlan;
use voku\AgentMap\Rename\ClassConstantRenamePlanner;
use voku\AgentMap\Rename\PropertyRenamePlan;
use voku\AgentMap\Rename\PropertyRenamePlanner;

/**
 * A test often reaches a private member by its name: `new ReflectionProperty(Order::class, 'total')`. Such a text does not
 * change with a plan, so a plan that says `safe` would break the test.
 */
final class MemberNameTextPlansTest extends TestCase
{
    private const SHOP = <<<'PHP'
<?php

namespace Shop;

class Order
{
    private const OPEN = 1;
    private int $total = 1;
    private function close(): void
    {
    }
}
final class WebOrder extends Order {}
final class Invoice
{
    private const OPEN = 1;
    private int $total = 1;
    private function close(): void
    {
    }
}
final class Settings
{
    public function getProperty(string $name): string { return $name; }
    public function getMethod(string $name): string { return $name; }
    public function getConstant(string $name): string { return $name; }
}
PHP;

    private const PROPERTY = [
        "new \\ReflectionProperty(Order::class, 'total')",
        "new \\ReflectionProperty('Shop\\Order', 'total')",
        "property_exists(new WebOrder(), 'total')",
        "(new \\ReflectionClass(Order::class))->getProperty('total')",
        "(new \\ReflectionObject(new Order()))->hasProperty('total')",
    ];

    private const CONSTANT = [
        "constant('Shop\\Order::OPEN')",
        "\\defined(Order::class . '::OPEN')",
        "new \\ReflectionClassConstant(Order::class, 'OPEN')",
        "(new \\ReflectionClass(Order::class))->getConstant('OPEN')",
        "(new \\ReflectionClass(WebOrder::class))->hasConstant('OPEN')",
    ];

    private const METHOD = [
        "new \\ReflectionMethod(Order::class, 'close')",
        "method_exists(new WebOrder(), 'CLOSE')",
        "(new \\ReflectionClass(Order::class))->getMethod('close')",
    ];

    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('These plans need the optional phpstan/phpstan capability.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-member-text-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Shop.php', self::SHOP);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testACallThatLooksForTheMemberByItsNameNeedsReview(): void
    {
        $calls = [...self::PROPERTY, ...self::CONSTANT, ...self::METHOD];
        $lines = array_flip($calls);

        foreach ($this->plans($this->mapWith($calls)) as $name => [$plan, $kind, $own, $message]) {
            self::assertSame('review_required', $plan->status, $name . ': ' . implode("\n", $plan->blockers));
            self::assertNotSame([], $plan->edits, $name);
            self::assertSame(
                array_map(static fn (string $call): array => [$kind, 'src/Test.php', 8 + $lines[$call]], $own),
                array_map(static fn (PlanBlindSpot $spot): array => [$spot->kind, $spot->path, $spot->lineStart], $plan->blindSpots),
                $name,
            );
            self::assertSame($message, $plan->blindSpots[0]->message, $name);
        }
    }

    public function testACallAboutSomethingElseIsNotShown(): void
    {
        $map = $this->mapWith([
            ...str_replace(['WebOrder', 'Order'], 'Invoice', [...self::PROPERTY, ...self::CONSTANT, ...self::METHOD]),
            "\$settings->getProperty('total')", "\$settings->getMethod('close')", "\$settings->getConstant('OPEN')",
            "property_exists(Order::class, 'Total')", "\\defined('Shop\\Order::open')", "\\defined('OPEN')", "\\defined('Shop\\Order::OPENED')",
            "['total', 'close', 'OPEN']",
        ]);

        foreach ($this->plans($map) as $name => [$plan]) {
            self::assertSame([], $plan->blindSpots, $name);
            self::assertSame('safe', $plan->status, $name . ': ' . implode("\n", $plan->blockers));
        }
    }

    /** What the object is can stand next to the call. Where it does not, the plan shows the call. */
    public function testTheObjectOfACallCanBeKnown(): void
    {
        $ask = "echo property_exists(\$it, 'total');";
        $shown = [
            'a new object of the class' => "function f1(): void { \$it = new Order(); {$ask} }",
            'a new object of its heir' => "function f2(): void { \$it = new WebOrder(); {$ask} }",
            'one of two' => "function f3(): void { \$it = new Invoice(); if (rand() > 1) { \$it = new Order(); } {$ask} }",
            'a parameter' => "function f4(object \$it): void { {$ask} \$it = new Invoice(); }",
            'a loop' => "function f5(): void { \$it = new Invoice(); foreach ([new Order()] as \$it) { {$ask} } }",
            'a list' => "function f6(): void { \$it = new Invoice(); [\$it] = [new Order()]; {$ask} }",
            'a reference' => "function f7(): void { \$it = new Invoice(); \$other = &\$it; \$other = new Order(); {$ask} }",
            'another function' => "function f8(object \$it): void { {$ask} } function f9(): void { \$it = new Invoice(); }",
            'a closure' => "function f10(): void { \$it = new Order(); (function () use (\$it): void { {$ask} })(); }",
            'outside a function' => "\$it = new Order(); {$ask}",
            'this, in a trait of an heir' => "trait Sums { public function f(): bool { return property_exists(\$this, 'total'); } } final class Receipt extends Order { use Sums; }",
        ];
        $quiet = [
            'a new object of another class' => "function f11(): void { \$it = new Invoice(); {$ask} }",
            'this, in another class' => "class Foo { public function f(): bool { return property_exists(\$this, 'total'); } }",
        ];
        file_put_contents($this->root . '/src/Test.php', "<?php\nnamespace Shop;\n" . implode("\n", [...$shown, ...$quiet]) . "\n");

        $plan = (new PropertyRenamePlanner())->plan((new AgentMapBuilder())->build($this->root, ['src'], []), 'Shop\Order::$total', 'sum');

        $names = [...array_keys($shown), ...array_keys($quiet)];
        self::assertSame(array_keys($shown), array_map(static fn (PlanBlindSpot $spot): string => $names[(int) $spot->lineStart - 3], $plan->blindSpots));
    }

    /** @return array<string, array{PropertyRenamePlan|PropertyRemovalPlan|ClassConstantRenamePlan|ClassConstantRemovalPlan|MethodRemovalPlan, string, list<string>, string}> */
    private function plans(AgentMapIndex $map): array
    {
        $removed = '%s() looks for the %s by its name, and after the removal there is none.';
        $renamed = '%s() gets the %s as a text, which the rename does not change.';

        return [
            'property rename' => [
                (new PropertyRenamePlanner())->plan($map, 'Shop\Order::$total', 'sum'),
                'property_name_text', self::PROPERTY, sprintf($renamed, 'ReflectionProperty', 'property name total'),
            ],
            'property removal' => [
                (new PropertyRemovalPlanner())->plan($map, 'Shop\Order::$total'),
                'property_name_text', self::PROPERTY, sprintf($removed, 'ReflectionProperty', 'property total'),
            ],
            'class constant rename' => [
                (new ClassConstantRenamePlanner())->plan($map, 'Shop\Order::OPEN', 'IS_OPEN'),
                'class_constant_name_text', self::CONSTANT, sprintf($renamed, 'constant', 'class constant name OPEN'),
            ],
            'class constant removal' => [
                (new ClassConstantRemovalPlanner())->plan($map, 'Shop\Order::OPEN'),
                'class_constant_name_text', self::CONSTANT, sprintf($removed, 'constant', 'class constant OPEN'),
            ],
            'method removal' => [
                (new MethodRemovalPlanner())->plan($map, 'Shop\Order::close'),
                'method_name_text', self::METHOD, sprintf($removed, 'ReflectionMethod', 'method close'),
            ],
        ];
    }

    /** @param list<string> $calls each on a line of its own, from line 8 on */
    private function mapWith(array $calls): AgentMapIndex
    {
        file_put_contents(
            $this->root . '/src/Test.php',
            "<?php\n\nnamespace Shop;\n\n/** @return list<mixed> */\nfunction all(Settings \$settings): array\n{ return [\n" . implode(",\n", $calls) . ",\n]; }\n",
        );

        return (new AgentMapBuilder())->build($this->root, ['src'], []);
    }
}
