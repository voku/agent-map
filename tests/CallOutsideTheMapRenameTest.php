<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Plan\PlanEdit;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;

/**
 * PHPStan reports no call in code that it takes for unreachable and in a trait that no class uses. The map does not have
 * such a call, so the rename leaves it as it is, and the plan has to show it.
 */
final class CallOutsideTheMapRenameTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Call relations come from the optional phpstan/phpstan capability.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-outside-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Card.php', <<<'PHP'
<?php

namespace Shop;

class Card { public function pay(): int { return 1; } public static function make(): self { return new self(); } }
PHP);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    /** An error handler decides whether the code after such a trigger_error() runs. PHPStan says that it never does. */
    public function testACallInCodeThatPhpStanTakesForUnreachableIsShown(): void
    {
        $plan = $this->plan('pay', <<<'PHP'
function buy(Card $card): int
{
    $card->pay();
    trigger_error('old', E_USER_ERROR);
    $card->PAY();
    $card?->pay();

    return 1;
}
PHP);

        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status);
        self::assertSame([9, 10], $this->lines($plan));
        self::assertSame([5, 7], array_map(static fn (PlanEdit $edit): int => $edit->lineStart, $plan->edits));
    }

    public function testACallInATraitThatNoClassUsesIsShown(): void
    {
        $plan = $this->plan('pay', <<<'PHP'
trait Pays
{
    abstract public function card(): Card;

    public function run(): int
    {
        return $this->card()
            ->pay();
    }
}
PHP);

        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status);
        self::assertSame([12], $this->lines($plan));
    }

    public function testAStaticCallIsShown(): void
    {
        self::assertSame([5], $this->lines($this->plan('make', 'trait Makes { public function run(): Card { return Card::make(); } }')));
    }

    public function testACallThatTheMapHasIsNotShown(): void
    {
        $plan = $this->plan('pay', <<<'PHP'
trait Pays { public function run(Card $card): int { return $card->pay() + (clone $card)->pay(); } }
final class Customer { use Pays; public function pay(): int { return $this->run(new Card()); } }
function other(Customer $customer): int { return $customer->pay(); }
function first(Card $card): \Closure { return $card->pay(...); }
PHP);

        self::assertSame([], $plan->blockers);
        self::assertSame([], $this->lines($plan));
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status);
    }

    /** @return list<int|null> */
    private function lines(MethodRenamePlan $plan): array
    {
        $lines = [];
        foreach ($plan->blindSpots as $spot) {
            self::assertSame('call_not_in_map', $spot->kind);
            self::assertSame('src/Use.php', $spot->path);
            $lines[] = $spot->lineStart;
        }

        return $lines;
    }

    private function plan(string $method, string $code): MethodRenamePlan
    {
        file_put_contents($this->root . '/src/Use.php', "<?php\n\nnamespace Shop;\n\n" . $code . "\n");
        $map = (new AgentMapBuilder())->build(root: $this->root, paths: ['src'], excludes: []);

        return (new MethodRenamePlanner())->plan($map, 'Shop\Card::' . $method, 'renamed');
    }
}
