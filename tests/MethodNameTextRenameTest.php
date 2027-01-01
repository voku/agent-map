<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;

/**
 * A mock and a reflection call name a method as a text. The rename leaves it as it is, so the plan has to show the place:
 * `$stub->method('pay')` fails as soon as the class has no `pay()` any more.
 */
final class MethodNameTextRenameTest extends TestCase
{
    private const SHOP = <<<'PHP'
<?php

namespace Shop;

interface Gateway { public function pay(): int; }
class Base {}
class Card extends Base implements Gateway { public function pay(): int { return 1; } }
final class GoldCard extends Card {}
class Invoice { public function pay(): int { return 2; } }
PHP;

    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Call relations come from the optional phpstan/phpstan capability.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-name-text-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Shop.php', self::SHOP);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testEveryMockAndReflectionCallOfTheFamilyIsShown(): void
    {
        $plan = $this->plan(<<<'PHP'
        $this->createStub(Card::class)->method('pay');
        $this->createMock(Gateway::class)->expects($this->once())->method('pay');
        $this->createStub(GoldCard::class)->method('PAY');
        $this->getMockBuilder(Card::class)->onlyMethods(['pay'])->getMock();
        $this->createPartialMock(Card::class, ['pay']);
        $this->createConfiguredMock(Card::class, ['pay' => 3]);
        new \ReflectionMethod(Card::class, 'pay');
        new \ReflectionMethod('Shop\Card', 'pay');
        (new \ReflectionClass(Card::class))->getMethod('pay');
        method_exists($anything, 'pay');
        $anything->shouldReceive('pay');
        $mock->method('pay'); // a mock of a card can be declared as one of the parent class
        self::getMethod('pay'); // a helper of the test, nothing says what it does with the name
        method_exists(\Old\Card::class, 'pay'); // the map does not have the class, and it can be an alias of the card
        $either->getMethod('pay'); // an invoice, or an object of any class
PHP);

        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status);
        self::assertSame([
            '1 method()', '2 method()', '3 method()', '4 onlyMethods()', '5 createPartialMock()', '6 createConfiguredMock()',
            '7 ReflectionMethod()', '8 ReflectionMethod()', '9 getMethod()', '10 method_exists()', '11 shouldReceive()',
            '12 method()', '13 getMethod()', '14 method_exists()', '15 getMethod()',
        ], $this->texts($plan));
        self::assertNotSame([], $plan->edits, 'the edits that are known are still published');
    }

    /** Before the rename there is no method `charge`. After it there is one, and the code behind the question runs. */
    public function testAQuestionForTheNewNameIsShown(): void
    {
        $plan = $this->plan(<<<'PHP'
        method_exists($anything, 'charge');
        (new \ReflectionClass(Card::class))->hasMethod('charge');
        method_exists(Invoice::class, 'charge'); // another class
        $mock->method('charge'); // no mock can have a method that the class does not have
PHP);

        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status);
        self::assertSame(['1 method_exists()', '2 hasMethod()'], $this->texts($plan));
        self::assertStringContainsString('asks for a method called charge', $plan->blindSpots[0]->message);
    }

    /** A file is parsed only if its text has one of the calls, and none of these is written as usual. */
    public function testACallIsFoundHoweverItIsWritten(): void
    {
        $calls = [
            'new Method($card, "pay");',
            'has($card, "pay");',
            '$card->ShouldReceive /* once */ ("pay");',
            "\$card->shouldReceive // once\n(\"pay\");",
            "\$card->shouldReceive # once\n(\"pay\");",
            "\$card\n    ->allows\n    ([\"pay\" => 1]);",
        ];
        foreach ($calls as $i => $call) {
            $use = match ($i) {
                0 => 'use ReflectionMethod as Method;',
                1 => 'use function method_exists as has;',
                default => '',
            };
            file_put_contents($this->root . '/src/file' . $i . '.php', "<?php\n{$use}\nfunction f{$i}(mixed \$card): void { {$call} }\n");
        }

        self::assertSame(
            ['src/file0.php', 'src/file1.php', 'src/file2.php', 'src/file3.php', 'src/file4.php', 'src/file5.php'],
            array_column($this->plan('')->blindSpots, 'path'),
        );
    }

    /** Another class can have a method with the same name, and a mock of that class says nothing about this one. */
    public function testACallThatIsAboutAnotherClassIsNotShown(): void
    {
        $plan = $this->plan(<<<'PHP'
        $this->createStub(Invoice::class)->method('pay');
        $this->createMock(Invoice::class)->expects($this->once())->method('pay');
        $this->getMockBuilder(Invoice::class)->onlyMethods(['pay'])->getMock();
        $this->createPartialMock(Invoice::class, ['pay']);
        new \ReflectionMethod(Invoice::class, 'pay');
        new \ReflectionMethod('Shop\Invoice', 'pay');
        method_exists(Invoice::class, 'pay');
        (new \ReflectionClass(Invoice::class))->getMethod('pay');
        $this->createStub(\PhpParser\Node::class)->method('pay');
        $maybe->getMethod('pay'); // an invoice or nothing
        $node = $this->createStub(\PhpParser\Node::class);
        $name = 'pay';
        if (method_exists($node, $name)) {
            $node->method('pay'); // PHPStan calls it Node&Stub&hasMethod(pay)
        }
PHP);

        self::assertSame([], $this->texts($plan));
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status, json_encode($plan->toArray()) ?: '');
    }

    /** The word alone is no method name: `$row['pay']` or a label would warn in every second project. */
    public function testATextInAnyOtherPlaceIsNotShown(): void
    {
        $plan = $this->plan(<<<'PHP'
        $row = ['pay' => 1];
        echo $row['pay'], 'pay', strtoupper('pay');
        $this->createStub(Card::class)->method('payAll');
        $this->createStub(Card::class)->method('id')->willReturn('pay');
        $this->createConfiguredStub(Card::class, ['id' => 'pay']);
        $anything->allows(['id' => 'pay']);
        // $this->createStub(Card::class)->method('pay');
PHP);

        self::assertSame([], $this->texts($plan));
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status, json_encode($plan->toArray()) ?: '');
    }

    private function plan(string $body): MethodRenamePlan
    {
        file_put_contents($this->root . '/src/CardTest.php', <<<PHP
<?php

namespace Shop\Tests;

use PHPUnit\Framework\MockObject\MockObject;
use Shop\{Base, Card, Gateway, GoldCard, Invoice};

final class CardTest extends \PHPUnit\Framework\TestCase
{
    private static function getMethod(string \$name): void
    {
    }

    /**
     * @param \ReflectionClass<Invoice>|\ReflectionObject<object> \$either
     * @param \ReflectionClass<Invoice>|null \$maybe
     */
    public function testCards(mixed \$anything, Base&MockObject \$mock, \ReflectionClass \$either, ?\ReflectionClass \$maybe): void
    {
{$body}
    }
}
PHP);

        return (new MethodRenamePlanner())->plan((new AgentMapBuilder())->build($this->root, ['src'], []), 'Shop\\Card::pay', 'charge');
    }

    /** @return list<string> the line in the body and the call */
    private function texts(MethodRenamePlan $plan): array
    {
        $texts = [];
        foreach ($plan->blindSpots as $spot) {
            if ($spot->kind === 'method_name_text') {
                self::assertSame('src/CardTest.php', $spot->path);
                $texts[] = ((int) $spot->lineStart - 19) . ' ' . strstr($spot->message, ' ', true);
            }
        }

        return $texts;
    }
}
