<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\AgentMap\Removal\MethodRemovalPlan;
use voku\AgentMap\Removal\MethodRemovalPlanner;
use voku\AgentMap\Removal\PropertyRemovalPlan;
use voku\AgentMap\Removal\PropertyRemovalPlanner;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;
use voku\AgentMap\Rename\ParameterRenamePlan;
use voku\AgentMap\Rename\ParameterRenamePlanner;
use voku\AgentMap\Rename\PropertyRenamePlan;
use voku\AgentMap\Rename\PropertyRenamePlanner;

/**
 * `$greeter->greet()` on an untyped `$greeter` has no target PHPStan can name. The call was recorded as dynamic with a
 * `mixed` receiver, and every planner looked for the owner's class name in that receiver type, found none, and planned
 * the rename as safe while leaving the call unchanged. The member name written at the site is now kept on the relation,
 * so such a call is reported as an unresolved-receiver blind spot instead of being treated as absent.
 */
final class UnresolvedReceiverBlindSpotTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Call relations come from the optional phpstan/phpstan capability.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-unresolved-receiver-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Probe.php', <<<'PHP'
<?php

namespace Probe;

final class Greeter
{
    public string $tag = 'tag';

    private string $label = 'hi';

    public function greet(string $name): string
    {
        return $this->label . $name;
    }

    public function sameLabel($other): bool
    {
        $mine = $this->label;

        return $other->label === $mine;
    }

    public function twice($other): string
    {
        return $this->shout() . $other->shout();
    }

    private function shout(): string
    {
        return 'HI';
    }
}

final class Caller
{
    public function typed(Greeter $greeter): string
    {
        return $greeter->greet('typed');
    }

    public function untyped($greeter): string
    {
        return $greeter->greet(name: 'untyped');
    }

    public function unrelated($anything): mixed
    {
        return $anything->other();
    }

    public function sameLine($unknown, Logger $logger): void
    {
        $unknown->greet('x'); $logger->info(name: 'log');
    }

    public function chained(?Holder $holder): ?string
    {
        return $holder?->greeter->tag;
    }
}

final class Logger
{
    public function info(string $name): void
    {
    }
}

final class Holder
{
    public Greeter $greeter;
}
PHP);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testADynamicCallKeepsTheMemberNameItWasWrittenWith(): void
    {
        $map = $this->map();
        $untyped = $this->relation($map, 'method:Probe\\Caller::untyped', 'calls');
        self::assertSame('dynamic', $untyped->resolution);
        self::assertSame(['unresolved:calls'], $untyped->targetIds);
        self::assertSame('greet', $untyped->memberName);
        self::assertSame('greet', $untyped->toArray()['member_name'] ?? null);
        self::assertSame('greet', RelationEntry::fromArray($untyped->toArray())->memberName);

        $typed = $this->relation($map, 'method:Probe\\Caller::typed', 'calls');
        self::assertSame(['method:Probe\\Greeter::greet'], $typed->targetIds);
        self::assertNull($typed->memberName, 'a resolved call needs no member name');
        self::assertArrayNotHasKey('member_name', $typed->toArray());

        $property = $this->relation($map, 'method:Probe\\Greeter::sameLabel', 'property_access', 'dynamic');
        self::assertSame('label', $property->memberName);
        self::assertNotContains(
            'property:stdClass::$label',
            array_merge(...array_map(static fn (RelationEntry $relation): array => $relation->targetIds, $map->relations)),
            'an access on an unknown receiver is not a resolved stdClass property',
        );

        // In `$holder?->greeter->tag` the receiver of `->tag` is `Greeter|null`: it still resolves to Greeter.
        $chained = array_values(array_filter(
            $map->relations,
            static fn (RelationEntry $relation): bool => $relation->sourceId === 'method:Probe\\Caller::chained'
                && $relation->kind === 'property_access' && $relation->targetIds === ['property:Probe\\Greeter::$tag'],
        ));
        self::assertCount(1, $chained);
        self::assertSame('phpstan_resolved', $chained[0]->resolution);
    }

    public function testMethodRenameReportsTheSameNameCallOnAnUnresolvedReceiver(): void
    {
        $plan = (new MethodRenamePlanner())->plan($this->map(), 'Probe\\Greeter::greet', 'salute');

        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status, json_encode($plan->toArray()) ?: '');
        self::assertSame(
            [['unresolved_receiver', $this->line('$greeter->greet(name:')], ['unresolved_receiver', $this->line("\$unknown->greet('x')")]],
            $this->spots($plan->blindSpots),
        );
    }

    public function testParameterRenameReportsANamedArgumentOnAnUnresolvedReceiver(): void
    {
        $plan = (new ParameterRenamePlanner())->plan($this->map(), 'Probe\\Greeter::greet', 'name', 'who');

        self::assertSame(ParameterRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status, json_encode($plan->toArray()) ?: '');
        self::assertContains(['dynamic_parameter_call', $this->line('$greeter->greet(name:')], $this->spots($plan->blindSpots));
    }

    public function testAnUnrelatedNamedCallOnTheSameLineDoesNotBlockTheParameterRename(): void
    {
        $plan = (new ParameterRenamePlanner())->plan($this->map(), 'Probe\\Greeter::greet', 'name', 'who');

        // `$unknown->greet('x'); $logger->info(name: 'log');` only names an argument of the unrelated `info()` call.
        self::assertSame([], $plan->blockers, json_encode($plan->toArray()) ?: '');
        self::assertNotContains(['dynamic_parameter_call', $this->line("\$unknown->greet('x')")], $this->spots($plan->blindSpots));
    }

    public function testMethodRemovalReportsTheSameNameCallOnAnUnresolvedReceiver(): void
    {
        $plan = (new MethodRemovalPlanner())->plan($this->map(), 'Probe\\Greeter::shout');

        // `$this->shout()` is a resolved call, so the removal is blocked; the untyped `$other->shout()` must still be
        // listed instead of disappearing behind that blocker.
        self::assertSame(MethodRemovalPlan::STATUS_BLOCKED, $plan->status);
        self::assertContains(['unresolved_receiver', $this->line('$other->shout()')], $this->spots($plan->blindSpots));
    }

    public function testPropertyRenameAndRemovalReportTheSameNameAccessOnAnUnresolvedReceiver(): void
    {
        $map = $this->map();
        $rename = (new PropertyRenamePlanner())->plan($map, 'Probe\\Greeter::$label', 'caption');
        self::assertSame(PropertyRenamePlan::STATUS_REVIEW_REQUIRED, $rename->status, json_encode($rename->toArray()) ?: '');
        self::assertSame([['unresolved_receiver', $this->line('$other->label')]], $this->spots($rename->blindSpots));

        $removal = (new PropertyRemovalPlanner())->plan($map, 'Probe\\Greeter::$label');
        self::assertContains(['unresolved_receiver', $this->line('$other->label')], $this->spots($removal->blindSpots));
        self::assertNotSame(PropertyRemovalPlan::STATUS_SAFE, $removal->status);
    }

    /** `$any::save()` was recorded without its name, so renaming `save()` was planned as safe and broke the call. */
    public function testAStaticMemberOnAnUnresolvedReceiverIsReportedToo(): void
    {
        file_put_contents($this->root . '/src/Probe.php', <<<'PHP'
            <?php

            namespace Probe;

            final class Holder
            {
                private static int $count = 0;

                public static function save(int $amount): void {}

                public function same(object $any): bool
                {
                    $mine = self::$count;

                    return $any::$count === $mine;
                }

                public static function of($any): int
                {
                    return $any::$count;
                }
            }

            abstract class Model
            {
                public static function create(): void { static::boot(); }
            }

            final class User extends Model
            {
                public static function boot(): void {}
            }

            final class Caller
            {
                public function typed(Holder $holder): void { $holder::save(1); }
                public function untyped(object $any): void { $any::save(2); }
                public function other(object $any): void { $any::load(3); }
                public function named(): void { \Unknown\Store::save(4); }
            }
            PHP);
        $map = $this->map();

        self::assertSame(['method:Probe\Holder::save'], $this->relation($map, 'method:Probe\Caller::typed', 'calls')->targetIds);
        self::assertSame('save', $this->relation($map, 'method:Probe\Caller::untyped', 'calls')->memberName);
        // The receiver is known here: it is another class.
        self::assertNull($this->relation($map, 'method:Probe\Caller::named', 'calls')->memberName);

        $method = (new MethodRenamePlanner())->plan($map, 'Probe\Holder::save', 'store');
        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $method->status, implode("\n", $method->blockers));
        self::assertSame([['unresolved_receiver', $this->line('$any::save(2)')]], $this->spots($method->blindSpots));
        self::assertContains($this->line('$holder::save(1)'), array_map(static fn ($edit): int => $edit->lineStart, $method->edits));

        $property = (new PropertyRenamePlanner())->plan($map, 'Probe\Holder::$count', 'total');
        self::assertSame(PropertyRenamePlan::STATUS_REVIEW_REQUIRED, $property->status, implode("\n", $property->blockers));
        self::assertEqualsCanonicalizing([
            ['unresolved_receiver', $this->line('$any::$count === $mine')],
            ['unresolved_receiver', $this->line('$any::$count;')],
        ], $this->spots($property->blindSpots));

        // Model declares no boot(), so only the class that runs knows the target of `static::boot()`.
        $late = (new MethodRenamePlanner())->plan($map, 'Probe\User::boot', 'start');
        self::assertSame([['unresolved_receiver', $this->line('static::boot()')]], $this->spots($late->blindSpots));
    }

    public function testCallersListsSameNameCallsOnUnresolvedReceiversSeparately(): void
    {
        $this->cli(['build', '--paths=src', '--out=' . $this->root . '/map.json']);

        $json = $this->cli(['callers', 'Probe\\Greeter::greet', '--format=json', '--index=' . $this->root . '/map.json']);
        $payload = json_decode($json['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(['method:Probe\\Caller::typed'], array_column($payload['relations'], 'source_id'));
        self::assertSame(['method:Probe\\Caller::untyped', 'method:Probe\\Caller::sameLine'], array_column($payload['unresolved_receiver_calls'], 'source_id'));
        self::assertSame(0, $payload['unresolved_receiver_calls_omitted']);

        $text = $this->cli(['callers', 'Probe\\Greeter::greet', '--index=' . $this->root . '/map.json']);
        self::assertSame(0, $text['exit'], $text['output']);
        self::assertStringContainsString('receiver PHPStan could not resolve', $text['output']);
        self::assertStringContainsString('src/Probe.php:' . $this->line('$greeter->greet(name:') . '  receiver: mixed', $text['output']);
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int, output: string}
     */
    private function cli(array $arguments): array
    {
        ob_start();
        $exit = (new AgentMapApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);

        return ['exit' => $exit, 'output' => (string) ob_get_clean()];
    }

    private function line(string $needle): int
    {
        $source = (string) file_get_contents($this->root . '/src/Probe.php');
        $offset = strpos($source, $needle);
        self::assertIsInt($offset, $needle);

        return substr_count($source, "\n", 0, $offset) + 1;
    }

    private function map(): AgentMapIndex
    {
        return (new AgentMapBuilder())->build($this->root, ['src'], []);
    }

    private function relation(AgentMapIndex $map, string $sourceId, string $kind, ?string $resolution = null): RelationEntry
    {
        $matches = array_values(array_filter(
            $map->relations,
            static fn (RelationEntry $relation): bool => $relation->sourceId === $sourceId && $relation->kind === $kind
                && ($resolution === null || $relation->resolution === $resolution),
        ));
        self::assertCount(1, $matches, $sourceId . ' ' . $kind);

        return $matches[0];
    }

    /**
     * @param list<PlanBlindSpot> $blindSpots
     * @return list<array{0: string, 1: int|null}>
     */
    private function spots(array $blindSpots): array
    {
        return array_map(static fn (PlanBlindSpot $spot): array => [$spot->kind, $spot->lineStart], $blindSpots);
    }
}
