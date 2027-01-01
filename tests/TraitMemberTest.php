<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Discovery\ConstructorSites;
use voku\AgentMap\Discovery\ImpactAnalyzer;
use voku\AgentMap\Discovery\TestDiscovery;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Removal\MethodRemovalPlanner;
use voku\AgentMap\Rename\ClassConstantRenamePlanner;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;
use voku\AgentMap\Rename\PropertyRenamePlan;
use voku\AgentMap\Rename\PropertyRenamePlanner;

/**
 * PHP copies the members of a trait into every class that uses it, and PHPStan reports them as members of that class.
 * The source declares them once, in the trait: that is where a change happens, so relations must name it.
 */
final class TraitMemberTest extends TestCase
{
    private const FILES = [
        'src/Dep.php' => <<<'PHP'
            final class Dep
            {
                public function go(): void {}
            }
            PHP,
        'src/Nested/Inner.php' => <<<'PHP'
            trait Inner
            {
                public const DEPTH = 1;

                public function deep(): int
                {
                    return self::DEPTH;
                }
            }
            PHP,
        'src/Tool.php' => <<<'PHP'
            trait Tool
            {
                use Inner;

                public const LIMIT = 5;

                public function work(Dep $dep = new Dep()): void
                {
                    $dep->go();
                    $this->hook();
                }

                public static function make(): void {}

                abstract protected function hook(): void;
            }
            PHP,
        'src/Other.php' => <<<'PHP'
            trait Other
            {
                public function work(): void {}

                public function deep(): int
                {
                    return 0;
                }
            }
            PHP,
        'src/UserA.php' => <<<'PHP'
            class UserA
            {
                use Tool;

                protected function hook(): void {}
            }
            PHP,
        'src/ChildA.php' => <<<'PHP'
            final class ChildA extends UserA {}
            PHP,
        'src/ChildB.php' => <<<'PHP'
            final class ChildB extends UserA
            {
                public const LIMIT = 6;

                public function work(?Dep $dep = null): void {}
            }
            PHP,
        'src/UserB.php' => <<<'PHP'
            final class UserB
            {
                use Tool { work as protected toolWork; }

                public function work(): void
                {
                    $this->toolWork();
                }

                protected function hook(): void {}
            }
            PHP,
        'src/Both.php' => <<<'PHP'
            final class Both
            {
                use Tool, Other {
                    Tool::work insteadof Other;
                    Other::deep insteadof Tool;
                    Other::work as otherWork;
                    Tool::deep as toolDeep;
                }

                protected function hook(): void {}
            }
            PHP,
        'src/Unrelated.php' => <<<'PHP'
            final class Unrelated
            {
                public const LIMIT = 9;

                public function work(): void {}
            }
            PHP,
        'src/Caller.php' => <<<'PHP'
            final class Caller
            {
                public function used(UserA $a): void { $a->work(); }
                public function inherited(ChildA $a): void { $a->work(); }
                public function overridden(ChildB $b): void { $b->work(); }
                public function replaced(UserB $b): void { $b->work(); }
                public function preferred(Both $b): void { $b->work(); }
                public function aliased(Both $b): void { $b->otherWork(); }
                public function preferredNested(Both $b): void { $b->deep(); }
                public function aliasedNested(Both $b): void { $b->toolDeep(); }
                public function nested(UserB $b): void { $b->deep(); }
                public function statically(): void { ChildA::make(); }
                public function callable(UserA $a): \Closure { return $a->work(...); }
                public function staticCallable(): \Closure { return UserA::make(...); }
                public function several(UserA|Unrelated $a): void { $a->work(); }
                public function unrelated(Unrelated $u): void { $u->work(); }

                public function constant(): int { return UserA::LIMIT; }
                public function inheritedConstant(): int { return ChildA::LIMIT; }
                public function overriddenConstant(): int { return ChildB::LIMIT; }
                public function nestedConstant(): int { return ChildA::DEPTH; }
                public function unrelatedConstant(): int { return Unrelated::LIMIT; }
            }
            PHP,
        'tests/WorkTest.php' => <<<'PHP'
            final class WorkTest extends \PHPUnit\Framework\TestCase
            {
                public function testWork(): void
                {
                    (new UserA())->work();
                }
            }
            PHP,
    ];

    private static ?AgentMapIndex $map = null;

    /** @var list<string> */
    private array $roots = [];

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Member relations need phpstan/phpstan.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::remove($root);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$map !== null) {
            self::remove(self::$map->root);
            self::$map = null;
        }
    }

    public function testACallNamesTheDeclarationItReaches(): void
    {
        self::assertSame([
            'aliased' => ['method:App\Other::work'],
            'aliasedNested' => ['method:App\Inner::deep'],
            'callable' => ['method:App\Tool::work'],
            'inherited' => ['method:App\Tool::work'],
            'nested' => ['method:App\Inner::deep'],
            'overridden' => ['method:App\ChildB::work'],
            'preferred' => ['method:App\Tool::work'],
            'preferredNested' => ['method:App\Other::deep'],
            'replaced' => ['method:App\UserB::work'],
            'several' => ['method:App\Tool::work', 'method:App\Unrelated::work'],
            'staticCallable' => ['method:App\Tool::make'],
            'statically' => ['method:App\Tool::make'],
            'unrelated' => ['method:App\Unrelated::work'],
            'used' => ['method:App\Tool::work'],
        ], $this->targetsOfCaller('calls'));
        self::assertSame(['method:App\Tool::work'], $this->targets('method:App\UserB::work', 'calls'), 'the alias a class calls itself');
    }

    public function testTwoAliasedMethodsOnOneLineAreToldApart(): void
    {
        $map = $this->build([
            'src/Compact.php' => 'trait Compact { public function one(): void { $this->two(); } public function two(): void {} }',
            'src/User.php' => 'final class User { use Compact { one as uno; two as dos; } }',
            'src/Caller.php' => 'final class Caller { public function a(User $u): void { $u->uno(); } public function b(User $u): void { $u->dos(); } }',
        ]);

        $calls = [];
        foreach ($map->relations as $relation) {
            if ($relation->kind === 'calls') {
                $calls[$relation->sourceId] = $relation->targetIds;
            }
        }
        ksort($calls);
        self::assertSame([
            'method:App\Caller::a' => ['method:App\Compact::one'],
            'method:App\Caller::b' => ['method:App\Compact::two'],
            'method:App\Compact::one' => ['method:App\Compact::two'],
        ], $calls);
    }

    public function testAConstantReadNamesTheDeclarationItReaches(): void
    {
        self::assertSame([
            'constant' => ['class_constant:App\Tool::LIMIT'],
            'inheritedConstant' => ['class_constant:App\Tool::LIMIT'],
            'nestedConstant' => ['class_constant:App\Inner::DEPTH'],
            'overriddenConstant' => ['class_constant:App\ChildB::LIMIT'],
            'unrelatedConstant' => ['class_constant:App\Unrelated::LIMIT'],
        ], $this->targetsOfCaller('class_constant_access'));

        $declared = [];
        foreach ($this->map()->relations as $relation) {
            if ($relation->kind === 'declares_class_constant') {
                $declared[$relation->sourceId . ' ' . $relation->file] = $relation->targetIds;
            }
        }
        ksort($declared);
        self::assertSame([
            'type:App\ChildB src/ChildB.php' => ['class_constant:App\ChildB::LIMIT'],
            'type:App\Inner src/Nested/Inner.php' => ['class_constant:App\Inner::DEPTH'],
            'type:App\Tool src/Tool.php' => ['class_constant:App\Tool::LIMIT'],
            'type:App\Unrelated src/Unrelated.php' => ['class_constant:App\Unrelated::LIMIT'],
        ], $declared);
    }

    /** Four classes run the body of Tool::work(). It is one piece of source, in the file of the trait. */
    public function testABodyIsRecordedOnceAndInTheFileOfTheTrait(): void
    {
        $inTraits = [];
        foreach ($this->map()->relations as $relation) {
            if (in_array($relation->kind, ['calls', 'instantiates', 'class_constant_access'], true) && !in_array($relation->file, ['src/Caller.php', 'src/UserB.php', 'tests/WorkTest.php'], true)) {
                $inTraits[] = sprintf('%s:%d %s %s %s', $relation->file, $relation->lineStart, $relation->sourceId, $relation->kind, implode(' ', $relation->targetIds));
            }
        }
        sort($inTraits);

        self::assertSame([
            'src/Nested/Inner.php:11 method:App\Inner::deep class_constant_access class_constant:App\Inner::DEPTH',
            'src/Tool.php:11 method:App\Tool::work instantiates class:App\Dep',
            'src/Tool.php:13 method:App\Tool::work calls method:App\Dep::go',
            'src/Tool.php:14 method:App\Tool::work calls method:App\Both::hook method:App\UserA::hook method:App\UserB::hook',
        ], $inTraits);

        foreach ($this->map()->localExits as $exit) {
            self::assertStringContainsString('return', $this->line($exit->file, $exit->lineStart));
        }
        foreach ($this->map()->diagnostics as $diagnostic) {
            self::assertStringNotContainsString('semantic', $diagnostic->kind . $diagnostic->message, (string) $diagnostic->file);
        }
    }

    public function testAMethodThatATraitRequiresOrAChildReplacesOverridesTheTraitMethod(): void
    {
        $overrides = [];
        foreach ($this->map()->relations as $relation) {
            if ($relation->kind === 'overrides') {
                $overrides[$relation->sourceId] = $relation->targetIds;
            }
        }
        ksort($overrides);

        self::assertSame([
            'method:App\Both::hook' => ['method:App\Tool::hook'],
            'method:App\ChildB::work' => ['method:App\Tool::work'],
            'method:App\UserA::hook' => ['method:App\Tool::hook'],
            'method:App\UserB::hook' => ['method:App\Tool::hook'],
        ], $overrides);
    }

    public function testAnAnonymousClassAndWhatATraitImplementsOrLeavesOpenAreRecordedInTheTrait(): void
    {
        $map = $this->build([
            'src/Dep.php' => self::FILES['src/Dep.php'],
            'src/Lazy.php' => <<<'PHP'
                trait Lazy
                {
                    abstract public function name(): string;

                    public function label(): string { return ''; }

                    public function later(Dep $dep): object
                    {
                        return new class($dep) {
                            public function __construct(private Dep $dep) {}
                            public function run(): void { $this->dep->go(); }
                        };
                    }
                }
                PHP,
            'src/Named.php' => 'interface Named { public function label(): string; }',
            'src/Open.php' => 'abstract class Open implements Named { use Lazy; }',
            'src/Closed.php' => "final class Closed implements Named { use Lazy; public function name(): string { return ''; } }",
        ]);

        $calls = [];
        $overrides = [];
        foreach ($map->relations as $relation) {
            if ($relation->kind === 'calls') {
                $calls[] = $relation->file . ':' . $relation->lineStart;
            } elseif ($relation->kind === 'overrides') {
                $overrides[$relation->sourceId] = $relation->targetIds;
            }
        }
        self::assertSame(['src/Lazy.php:15'], $calls);
        // The abstract class leaves the method open, so the trait method does not override itself.
        ksort($overrides);
        self::assertSame(['method:App\Closed::name' => ['method:App\Lazy::name'], 'method:App\Lazy::label' => ['method:App\Named::label']], $overrides);
    }

    public function testImpactAndTestsFollowATraitToTheCallersOfItsUsers(): void
    {
        $impacts = [];
        foreach ((new ImpactAnalyzer())->forMethod($this->map(), 'App\Inner::deep')->impacts as $impact) {
            if (str_starts_with($impact->node->id, 'method:')) {
                $impacts[] = $impact->node->id;
            }
        }
        sort($impacts);
        self::assertSame(['method:App\Caller::aliasedNested', 'method:App\Caller::nested'], $impacts);

        $file = [];
        foreach ((new ImpactAnalyzer())->forFile($this->map(), 'src/Nested/Inner.php')->impacts as $impact) {
            $file[] = $impact->node->id;
        }
        self::assertContains('method:App\Caller::nestedConstant', $file);
        self::assertNotContains('method:App\Caller::unrelatedConstant', $file);
        self::assertNotContains('method:App\Caller::unrelated', $file);

        $tests = (new TestDiscovery())->discover($this->map(), 'App\Tool::work');
        self::assertStringContainsString('testWork', (string) json_encode($tests->toArray()));
    }

    public function testNewReachesAConstructorThatATraitDeclares(): void
    {
        $map = $this->build([
            'src/Boots.php' => 'trait Boots { public function __construct() {} }',
            'src/Uses.php' => 'class Uses { use Boots; }',
            'src/Inherits.php' => 'final class Inherits extends Uses {}',
            'src/Replaces.php' => 'final class Replaces { use Boots; public function __construct() {} }',
            'src/Main.php' => <<<'PHP'
                final class Main
                {
                    public function uses(): Uses { return new Uses(); }
                    public function inherits(): Inherits { return new Inherits(); }
                    public function replaces(): Replaces { return new Replaces(); }
                }
                PHP,
        ]);

        $sources = array_map(static fn (RelationEntry $relation): string => $relation->sourceId, ConstructorSites::of($map, 'method:App\Boots::__construct'));
        sort($sources);
        self::assertSame(['method:App\Main::inherits', 'method:App\Main::uses'], $sources);
    }

    /**
     * The call in the trait reaches the hook of every class that uses it. Renaming one of them is safe only when it is
     * the only one, and when the trait does not itself declare the name.
     */
    public function testAMethodThatATraitCallsIsRenamedOnlyWhenTheCallReachesNothingElse(): void
    {
        $trait = 'trait T { public function run(): void { $this->hook(); } }';
        $a = 'final class A { use T; protected function hook(): void {} }';
        $plan = fn (array $files): MethodRenamePlan => (new MethodRenamePlanner())->plan($this->build($files), 'App\A::hook', 'grip');

        $only = $plan(['src/T.php' => $trait, 'src/A.php' => $a]);
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $only->status, implode("\n", $only->blockers));
        self::assertSame(['src/A.php', 'src/T.php'], array_map(static fn ($edit): string => $edit->path, $only->edits));

        $second = $plan(['src/T.php' => $trait, 'src/A.php' => $a, 'src/B.php' => str_replace('class A', 'class B', $a)]);
        self::assertSame(MethodRenamePlan::STATUS_BLOCKED, $second->status);
        self::assertStringContainsString('outside method(s): method:App\B::hook', implode("\n", $second->blockers));

        $without = $plan(['src/T.php' => $trait, 'src/A.php' => $a, 'src/B.php' => 'final class B { use T; }']);
        self::assertSame(MethodRenamePlan::STATUS_BLOCKED, $without->status);

        // Everything in one file: the wrong file of the relation cannot stop the plan.
        $abstract = str_replace('trait T {', 'trait T { abstract protected function hook(): void;', $trait);
        $required = $plan(['src/T.php' => $abstract . "\n" . $a]);
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $required->status, implode("\n", $required->blockers));
        self::assertSame(['method:App\A::hook', 'method:App\T::hook'], $required->family);
    }

    public function testAMethodThatATraitOutsideTheMapRequiresIsNeitherRenamedNorRemoved(): void
    {
        $map = $this->build([
            'lib/T.php' => 'trait T { abstract private function hook(): int; public function run(): int { return $this->hook(); } }',
            'src/A.php' => 'final class A { use T; private function hook(): int { return 1; } }',
        ]);

        self::assertSame(MethodRenamePlan::STATUS_BLOCKED, (new MethodRenamePlanner())->plan($map, 'App\A::hook', 'grip')->status);
        self::assertSame(['Method is required by method:App\T::hook.'], (new MethodRemovalPlanner())->plan($map, 'App\A::hook')->blockers);
    }

    /** What a class promises, it can keep with a method that it gets from elsewhere. */
    public function testAMethodFromElsewhereOverridesWhatTheClassPromises(): void
    {
        $map = $this->build([
            'src/T.php' => 'trait T { public function label(): string { return "t"; } }',
            'src/Named.php' => 'interface Named { public function label(): string; }',
            'src/Titled.php' => 'interface Titled { public function title(): string; }',
            'src/Needs.php' => 'trait Needs { abstract public function title(): string; }',
            'src/Base.php' => 'class Base { public function title(): string { return "b"; } }',
            'src/Users.php' => <<<'PHP'
                class Plain { use T; }
                final class Later extends Plain implements Named {}
                final class Aliased implements Named { use T { label as other; } }
                class Printed { public function label(): string { return 'p'; } }
                final class Replaced extends Printed { use T { label as other; } }
                final class Inherited extends Base implements Titled {}
                final class Needy extends Base { use Needs; }
                final class Both implements Named, Titled { public function label(): string { return ''; } public function title(): string { return ''; } }
                enum Suit: string implements Named { use T; case Heart = 'h'; }
                final class Bag extends \ArrayObject implements Sized {}
                interface Sized { public function count(): int; }
                interface Cased { public static function cases(): array; }
                enum Mode implements Cased { case On; }
                trait NeedsLabel { abstract public function label(): string; }
                trait NeedsBoth { use NeedsLabel; abstract public function title(): string; }
                abstract class Open implements Named, Titled { use NeedsBoth; }
                final class Closed extends Open { use T; public function title(): string { return ''; } }
                final class Own extends Base implements Titled { public function title(): string { return 'o'; } }
                class Hidden { private function label(): string { return ''; } }
                final class Shown extends Hidden implements Named { public function label(): string { return ''; } }
                final class Direct { use NeedsBoth; public function label(): string { return ''; } public function title(): string { return ''; } }
                interface Parsed { public static function from(string $value): self; }
                enum Level implements Parsed {
                    case Low;
                    public static function from(string $value): self { return self::Low; }
                }
                enum Grade: string implements Parsed { case A = 'a'; }
                PHP,
        ]);

        $overrides = [];
        foreach ($map->relations as $relation) {
            if ($relation->kind === 'overrides') {
                $overrides[] = $relation->file . ':' . $relation->lineStart . ' ' . $relation->sourceId . ' ' . implode(' ', $relation->targetIds);
            }
        }
        sort($overrides, SORT_NATURAL);
        self::assertSame([
            'src/Users.php:6 method:App\T::label method:App\Named::label',
            'src/Users.php:7 method:App\T::label method:App\Named::label',
            'src/Users.php:9 method:App\T::label method:App\Printed::label',
            'src/Users.php:10 method:App\Base::title method:App\Titled::title',
            'src/Users.php:11 method:App\Base::title method:App\Needs::title',
            'src/Users.php:12 method:App\Both::label method:App\Named::label',
            'src/Users.php:12 method:App\Both::title method:App\Titled::title',
            'src/Users.php:13 method:App\T::label method:App\Named::label',
            'src/Users.php:14 method:ArrayObject::count method:App\Sized::count',
            'src/Users.php:17 method:App\Mode::cases method:App\Cased::cases',
            // The abstract parent leaves all four open. It has no method of its own that could keep them.
            'src/Users.php:21 method:App\Closed::title method:App\NeedsBoth::title',
            'src/Users.php:21 method:App\Closed::title method:App\Titled::title',
            'src/Users.php:21 method:App\T::label method:App\Named::label',
            'src/Users.php:21 method:App\T::label method:App\NeedsLabel::label',
            'src/Users.php:22 method:App\Own::title method:App\Base::title',
            'src/Users.php:22 method:App\Own::title method:App\Titled::title',
            'src/Users.php:24 method:App\Shown::label method:App\Named::label',
            'src/Users.php:25 method:App\Direct::label method:App\NeedsLabel::label',
            'src/Users.php:25 method:App\Direct::title method:App\NeedsBoth::title',
            // PHP writes the method of an enum only if the cases have values.
            'src/Users.php:29 method:App\Level::from method:App\Parsed::from',
            'src/Users.php:31 method:App\Grade::from method:App\Parsed::from',
        ], $overrides);

        foreach (['Named::label', 'Cased::cases'] as $method) {
            self::assertSame(MethodRenamePlan::STATUS_BLOCKED, (new MethodRenamePlanner())->plan($map, 'App\\' . $method, 'text')->status, $method);
        }
    }

    public function testAnAbstractMethodOfAClassOverridesEveryContractItStandsFor(): void
    {
        $map = $this->build([
            'src/Named.php' => 'interface Named { public function label(): string; }',
            'src/Shown.php' => 'interface Shown { public function label(): string; }',
            'src/Needs.php' => 'trait Needs { abstract public function label(): string; }',
            'src/Both.php' => 'abstract class Both implements Named, Shown { abstract public function label(): string; }',
            'src/Base.php' => 'abstract class Base { abstract public function label(): string; }',
            'src/Later.php' => 'abstract class Later extends Base implements Shown {}',
            'src/Same.php' => 'abstract class Same extends Later {}',
            'src/User.php' => 'abstract class User { use Needs; abstract public function label(): string; }',
            'src/Open.php' => 'abstract class Open implements Named, Shown { use Needs; }',
        ]);

        $overrides = [];
        foreach ($map->relations as $relation) {
            if ($relation->kind === 'overrides') {
                $overrides[] = $relation->file . ' ' . $relation->sourceId . ' ' . implode(' ', $relation->targetIds);
            }
        }
        sort($overrides);
        // Same adds no contract, and Open has no method of its own that could keep one.
        self::assertSame([
            'src/Both.php method:App\Both::label method:App\Named::label',
            'src/Both.php method:App\Both::label method:App\Shown::label',
            'src/Later.php method:App\Base::label method:App\Shown::label',
            'src/User.php method:App\User::label method:App\Needs::label',
        ], $overrides);

        $plan = (new MethodRenamePlanner())->plan($map, 'App\Named::label', 'text');
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status, implode("\n", $plan->blockers));
        // A class below Open has to keep the promise of the trait and those of the interfaces with one method.
        self::assertSame(['method:App\Base::label', 'method:App\Both::label', 'method:App\Named::label', 'method:App\Needs::label', 'method:App\Shown::label', 'method:App\User::label'], $plan->family);
    }

    public function testAMethodThatHidesOneOfATraitIsRenamedTogetherWithIt(): void
    {
        $map = $this->build([
            'src/Traits.php' => <<<'PHP'
                trait Inner { public function hook(): string { return 'inner'; } }
                trait Outer { use Inner; }
                trait Other { public function work(): string { return 'other'; } }
                trait Hidden { private function hook(): string { return 'hidden'; } }
                trait Requires { use Hidden; abstract public function hook(): string; }
                PHP,
            'src/Users.php' => <<<'PHP'
                class Direct { use Inner; public function hook(): string { return 'class'; } }
                class Nested { use Outer; public function Hook(): string { return 'class'; } }
                class Aliased { use Other { work as hook; } public function hook(): string { return 'class'; } }
                class Above { private function hook(): string { return 'class'; } }
                class Below extends Above { use Inner; }
                class Parented { use Inner; }
                class Free { public function hook(): string { return 'class'; } }
                class Sibling extends Free { public function hook(): string { return 'sibling'; } }
                abstract class Required { use Requires; }
                class Given extends Required { public function hook(): string { return 'class'; } }
                class Base {}
                class Left extends Base { use Inner; }
                class Right extends Base { public function hook(): string { return 'right'; } }
                interface Shape { public function area(): string; }
                trait Area { public function area(): string { return 'trait'; } }
                function shape(): Shape { return new class implements Shape { use Area; public function area(): string { return 'class'; } }; }
                interface Size { public function size(): string; }
                function size(): Size { return new class implements Size { use Other { work as size; } public function size(): string { return 'class'; } }; }
                PHP,
        ]);

        $result = [];
        foreach (['Direct::hook', 'Nested::Hook', 'Aliased::hook', 'Above::hook', 'Free::hook', 'Given::hook', 'Right::hook', 'Shape::area', 'Size::size'] as $method) {
            $plan = (new MethodRenamePlanner())->plan($map, 'App\\' . $method, 'renamed');
            self::assertSame($plan->blockers === [] ? MethodRenamePlan::STATUS_SAFE : MethodRenamePlan::STATUS_BLOCKED, $plan->status);
            $result[$method] = preg_replace(['/AnonymousClass[0-9a-f]{32}/', '/^method:App\\\\/'], ['AnonymousClass', ''], $plan->blockers ?: $plan->family);
        }
        $inner = ['Above::hook', 'Direct::hook', 'Inner::hook', 'Nested::Hook'];
        self::assertSame([
            'Direct::hook' => $inner,
            'Nested::Hook' => $inner,
            'Aliased::hook' => ['The rename would uncover a trait alias with the old name in App\Aliased.'],
            // PHP checks the methods of the traits against each other only after the private method is gone.
            'Above::hook' => $inner,
            'Free::hook' => ['Free::hook', 'Sibling::hook'],
            // PHP refuses a child without the method that the trait of its parent requires.
            'Given::hook' => ['Given::hook', 'Hidden::hook', 'Requires::hook'],
            // A class beside it is not concerned.
            'Right::hook' => ['Right::hook'],
            'Shape::area' => ['method:AnonymousClass::area', 'Area::area', 'Shape::area'],
            'Size::size' => ['The rename would uncover a trait alias with the old name in anonymous class method:AnonymousClass::size.'],
        ], $result);
    }

    public function testAMethodOfATraitIsRenamedWithItsCalls(): void
    {
        $map = $this->build([
            'src/Saves.php' => 'trait Saves { public function save(): int { return 1; } public function twice(): int { return $this->save() + self::save(); } }',
            'src/Order.php' => 'class Order { use Saves; }',
            'src/Express.php' => 'final class Express extends Order { public function save(): int { return parent::save() + 1; } }',
            'src/Status.php' => 'enum Status { use Saves; case Open; public function run(self $case): int { return self::Open->save() + $case->save(); } }',
            'src/Other.php' => 'final class Other { public function save(): int { return 2; } public function run(Order $order): int { return $order->save() + $this->save(); } }',
        ]);

        $plan = (new MethodRenamePlanner())->plan($map, 'App\Saves::save', 'store');
        self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status, implode("\n", $plan->blockers));
        self::assertSame(['method:App\Express::save', 'method:App\Saves::save'], $plan->family);
        $edits = array_count_values(array_map(static fn ($edit): string => $edit->path . ' ' . $edit->role, $plan->edits));
        ksort($edits);
        self::assertSame([
            'src/Express.php call' => 1,
            'src/Express.php declaration' => 1,
            'src/Other.php call' => 1,
            'src/Saves.php call' => 2,
            'src/Saves.php declaration' => 1,
            'src/Status.php call' => 2,
        ], $edits);

        // It does not matter which of them is named.
        self::assertSame($plan->family, (new MethodRenamePlanner())->plan($map, 'App\Express::save', 'store')->family);
    }

    public function testAMethodOfATraitIsNotRenamedIfThatWouldChangeAClass(): void
    {
        $save = '{ public function save(): int { return 2; } }';
        $store = '{ public function store(): int { return 2; } }';
        // All in one map, since each map is a run of PHPStan. The # is the number of the case.
        $cases = [
            'an alias of it' => ['class A# { use Saves# { save as keep; } }', 'src/C#.php:5 names save'],
            'an alias with the new name' => ['trait More# ' . $save . ' class A# { use Saves#, More# { More#::save as store; Saves#::save insteadof More#; } }', 'src/C#.php:5 names store'],
            'insteadof' => ['trait More# ' . $save . ' class A# { use Saves#, More# { Saves#::save insteadof More#; } }', 'src/C#.php:5 names save'],
            'another visibility' => ['class A# { use Saves# { save as protected; } }', 'src/C#.php:5 names save'],
            'the class has the new name' => ['class A# { use Saves#; public function store(): int { return 2; } }', 'method:App\A#::store'],
            'a child of the class has the new name' => ['class A# { use Saves#; } class B# extends A# ' . $store, 'method:App\B#::store'],
            'another trait of the class has the new name' => ['trait More# ' . $store . ' class A# { use Saves#, More#; }', 'method:App\More#::store'],
            'an anonymous class has the new name' => ['function a#(): object { return new class { use Saves#; public function store(): int { return 2; } }; }', 'anonymous class at src/C#.php:5'],
            'an anonymous class has its own' => ['function a#(): object { return new class { use Saves#; public function save(): int { return 2; } }; }', 'anonymous class at src/C#.php:5 has its own save'],
            'the map has the declaration of the class without the trait' => ['if (PHP_VERSION_ID > 1) { class A# {} } else { class A# { use Saves#; public function store(): int { return 2; } } }', 'App\A# is declared more than once, and the map has only one of the declarations: see src/C#.php'],
            'comments in the lines that bring the trait' => ['class A# { use /* ( */ Saves# // ; {' . "\n" . ' { save as protected; } }', 'src/C#.php:5 names save'],
            'an interface outside the map asks for it' => ['class A# implements Stores { use Saves#; }', 'method:App\Stores::save'],
            'it replaces the method of a parent class outside the map' => ['class A# extends Base { use Saves#; }', 'method:App\Base::save'],
        ];
        $files = ['lib/Stores.php' => 'interface Stores { public function save(): int; }', 'lib/Base.php' => 'class Base ' . $save];
        foreach (array_values($cases) as $number => [$code]) {
            $files['src/C' . $number . '.php'] = str_replace('#', (string) $number, 'trait Saves# { public function save(): int { return 1; } } ' . $code);
        }
        $map = $this->build($files);

        foreach (array_keys($cases) as $number => $case) {
            $plan = (new MethodRenamePlanner())->plan($map, 'App\Saves' . $number . '::save', 'store');
            self::assertSame(MethodRenamePlan::STATUS_BLOCKED, $plan->status, $case);
            self::assertStringContainsString(str_replace('#', (string) $number, $cases[$case][1]), implode("\n", $plan->blockers), $case);
        }
    }

    public function testACallInATraitThatNoClassUsesIsShown(): void
    {
        $plan = (new MethodRenamePlanner())->plan($this->build(['src/Saves.php' => 'trait Saves { public function save(): int { return 1; } public function twice(): int { return $this->save(); } }']), 'App\Saves::save', 'store');

        self::assertSame(MethodRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status);
        self::assertSame(['call_not_in_map'], array_map(static fn ($spot): string => $spot->kind, $plan->blindSpots));
    }

    public function testANewNameMustNotBeOneThatATraitBrings(): void
    {
        $map = $this->build([
            'src/Inner.php' => 'trait Inner { private int $depth = 1; public const DEEP = 1; public function deep(): int { return $this->depth; } }',
            'src/T.php' => 'trait T { use Inner; private int $label = 5; public const LIMIT = 5; public function work(): int { return $this->label; } }',
            'src/Peer.php' => 'trait Peer { public const PEER = 1; public function near(): void {} }',
            'src/Shape.php' => 'class Shape { public function area(): int { return 1; } }',
            'src/shape_of.php' => 'function shape(): Shape { return new class extends Shape { use T { work as side; } public function area(): int { return 2; } }; }',
            'src/A.php' => 'final class A { use T { work as go; } use Peer; private const MAX = 2; private int $count = 1; private function hook(): int { return $this->count + self::MAX; } } final class Far { use Peer { near as far; } }',
            'src/Heir.php' => 'interface Limits { public const BASE = 9; } class Middle implements Limits {} class Heir extends Middle { use Peer; public const OWN = 1; }',
        ]);

        $status = [];
        foreach (['label', 'depth', 'free'] as $name) {
            $status['$' . $name] = (new PropertyRenamePlanner())->plan($map, 'App\A::$count', $name)->status;
        }
        foreach (['work', 'Deep', 'GO', 'far'] as $name) {
            $status[$name . '()'] = (new MethodRenamePlanner())->plan($map, 'App\A::hook', $name)->status;
        }
        foreach (['side', 'edge'] as $name) {
            $status[$name . '()'] = (new MethodRenamePlanner())->plan($map, 'App\Shape::area', $name)->status;
        }
        foreach (['LIMIT', 'DEEP', 'FREE'] as $name) {
            $status[$name] = (new ClassConstantRenamePlanner())->plan($map, 'App\A::MAX', $name)->status;
        }
        // Seen from the trait, the class that uses it and the other traits of that class bring the name.
        foreach (['MAX', 'PEER', 'LIMIT', 'NONE'] as $name) {
            $status['Inner::' . $name] = (new ClassConstantRenamePlanner())->plan($map, 'App\Inner::DEEP', $name)->status;
        }
        // PHP refuses a trait constant that the class inherits with another value, and a constant of the class would hide it.
        $status['Peer::BASE'] = (new ClassConstantRenamePlanner())->plan($map, 'App\Peer::PEER', 'BASE')->status;
        $status['Heir::BASE'] = (new ClassConstantRenamePlanner())->plan($map, 'App\Heir::OWN', 'BASE')->status;
        self::assertSame([
            '$label' => 'blocked', '$depth' => 'blocked', '$free' => 'safe',
            'work()' => 'blocked', 'Deep()' => 'blocked', 'GO()' => 'blocked', 'far()' => 'safe',
            'side()' => 'blocked', 'edge()' => 'safe',
            'LIMIT' => 'blocked', 'DEEP' => 'blocked', 'FREE' => 'safe',
            'Inner::MAX' => 'blocked', 'Inner::PEER' => 'blocked', 'Inner::LIMIT' => 'blocked', 'Inner::NONE' => 'safe',
            'Peer::BASE' => 'blocked', 'Heir::BASE' => 'blocked',
        ], $status);
    }

    public function testAVariableInATraitHasEveryTypeThatItHasInOneOfTheClasses(): void
    {
        $map = $this->build([
            'src/T.php' => 'trait T { abstract private function dep(): object; public function run(): object { $dep = $this->dep(); return $dep; } }',
            'src/A.php' => 'final class A { use T; private function dep(): A { return $this; } }',
            'src/B.php' => 'final class B { use T; private function dep(): B { return $this; } }',
        ]);

        self::assertSame(['App\A|App\B'], array_map(static fn ($binding): string => $binding->resolvedType, $map->bindingsFor('method:App\T::run')));
        self::assertSame(['App\A|App\B'], array_map(static fn ($exit): string => $exit->expressionType, $map->exitsFor('method:App\T::run')));
    }

    public function testACallWithAVariableNameInATraitIsABlindSpotForEveryClassThatUsesIt(): void
    {
        $a = 'final class A { use T; protected function hook(): void {} }';
        $map = $this->build([
            'src/T.php' => 'trait T { public function run(string $name): void { $this->$name(); } }',
            'src/A.php' => $a,
            'src/B.php' => str_replace('class A', 'class B', $a),
        ]);

        foreach (['App\A::hook', 'App\B::hook'] as $method) {
            $plan = (new MethodRenamePlanner())->plan($map, $method, 'grip');
            self::assertSame(['dynamic_method_name src/T.php'], array_map(static fn ($spot): string => $spot->kind . ' ' . $spot->path, $plan->blindSpots), $method);
        }
    }

    /** One class says what `$this->store` is and another does not, so the call can still reach an unrelated `save()`. */
    public function testAReceiverThatIsUnknownInOneClassStaysABlindSpot(): void
    {
        $map = $this->build([
            'src/T.php' => 'trait T { public function run(): void { $this->store->save(); $this->store::make(); $this->next->label; } }',
            'src/File.php' => "final class File { public function save(): void {} public static function make(): void {} }",
            'src/Other.php' => "final class Other { public function save(): void {} public static function make(): void {} }",
            'src/A.php' => 'final class A { use T; private File $store; private A $next; private int $label = 1; }',
            'src/B.php' => 'final class B { use T; private $store; private $next; private int $label = 1; }',
        ]);

        foreach (['App\Other::save', 'App\Other::make'] as $method) {
            $plan = (new MethodRenamePlanner())->plan($map, $method, 'grip');
            self::assertSame(['unresolved_receiver'], array_map(static fn ($spot): string => $spot->kind, $plan->blindSpots), $method);
        }
        $plan = (new PropertyRenamePlanner())->plan($map, 'App\B::$label', 'title');
        self::assertSame(['unresolved_receiver'], array_map(static fn ($spot): string => $spot->kind, $plan->blindSpots));

        self::assertSame(MethodRenamePlan::STATUS_BLOCKED, (new MethodRenamePlanner())->plan($map, 'App\File::save', 'grip')->status);
        self::assertSame(PropertyRenamePlan::STATUS_BLOCKED, (new PropertyRenamePlanner())->plan($map, 'App\A::$label', 'title')->status);

        (new IndexWriter())->write($map, $map->root . '/map.json');
        foreach (['File' => [1, 0], 'Other' => [0, 1]] as $class => [$callers, $unresolved]) {
            ob_start();
            (new AgentMapApplication())->run(['agent-map', 'callers', 'App\\' . $class . '::save', '--format=json', '--root=' . $map->root, '--index=' . $map->root . '/map.json']);
            $output = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([$callers, $unresolved], [count($output['relations']), count($output['unresolved_receiver_calls'])], $class);
        }
    }

    /** `B` has no `save()`, but answers it: after a rename its magic method would be asked for another name. */
    public function testACallThatAMagicMethodCanAlsoAnswerIsNotRenamed(): void
    {
        $map = $this->build([
            'src/A.php' => 'final class A { public static function save(): void {} public function store(): void {} public function plain(): void {} }',
            'src/B.php' => 'final class B { public static function __callStatic(string $name, array $arguments): void {} public function __call(string $name, array $arguments): void {} }',
            'src/C.php' => 'final class C {}',
            'src/Caller.php' => 'final class Caller { public function run(A|B $x, A|C $y): void { $x::save(); $x->store(); $y->plain(); } }',
        ]);

        foreach (['save', 'store'] as $method) {
            self::assertSame(MethodRenamePlan::STATUS_BLOCKED, (new MethodRenamePlanner())->plan($map, 'App\A::' . $method, 'other')->status, $method);
            self::assertSame(['method:App\Caller::run'], array_map(static fn (RelationEntry $call): string => $call->sourceId, $map->incoming('method:App\A::' . $method, 'calls')), $method);
        }
        self::assertSame('phpstan_resolved', $map->incoming('method:App\A::plain', 'calls')[0]->resolution);
    }

    /** PHP gives a call from outside to the magic method if it cannot reach the private one, so the name must stay. */
    public function testACallThatCannotReachThePrivateMethodIsNotRenamedWithIt(): void
    {
        $magic = 'public static function __callStatic(string $name, array $arguments): void {} public function __call(string $name, array $arguments): void {}';
        $map = $this->build([
            'src/A.php' => 'final class A { private static function save(): void {} private function store(): void {} public function own(): void { self::save(); $this->store(); } ' . $magic . ' }',
            'src/B.php' => 'final class B { private static function named(): void {} ' . $magic . ' }',
            'src/C.php' => 'final class C { private function plain(): void {} }',
            'src/Caller.php' => 'final class Caller { public function run(A $a, C $c): void { $a::save(); $a->store(); B::named(); $c->plain(); } }',
        ]);

        $callers = static fn (string $method): array => array_map(static fn (RelationEntry $call): string => $call->sourceId, $map->incoming('method:App\\' . $method, 'calls'));
        self::assertSame([['method:App\A::own'], ['method:App\A::own'], []], [$callers('A::save'), $callers('A::store'), $callers('B::named')]);
        // No magic method answers here: the call fails before and after the rename, and stays visible.
        self::assertSame(['method:App\Caller::run'], $callers('C::plain'));

        foreach (['A::save', 'A::store', 'B::named'] as $method) {
            $plan = (new MethodRenamePlanner())->plan($map, 'App\\' . $method, 'other');
            self::assertNotContains('src/Caller.php', array_map(static fn ($edit): string => $edit->path, $plan->edits), $method);
        }
    }

    public function testParentInATraitNamesTheParentOfEveryClassThatUsesIt(): void
    {
        $map = $this->build([
            'src/T.php' => 'trait T { public function pass(parent $value): ?parent { return $value; } }',
            'src/Bases.php' => 'class BaseA {} class BaseB {}',
            'src/A.php' => 'final class A extends BaseA { use T; }',
            'src/B.php' => 'final class B extends BaseB { use T; }',
        ]);

        $types = array_merge(...array_map(static fn (RelationEntry $relation): array => $relation->targetIds, $map->outgoing('method:App\T::pass', 'references_type')));
        sort($types);
        self::assertSame(['class:App\BaseA', 'class:App\BaseB'], $types);
    }

    /** Only eight commands are suggested, so a test that may not run the trait method must not take the place of one that does. */
    public function testAClassThatReplacesTheTestOfATraitComesAfterOneThatRunsIt(): void
    {
        $test = 'final class %s extends \PHPUnit\Framework\TestCase { use Checks; %s }';
        $files = [
            'src/A.php' => 'final class A { public function go(): void {} }',
            'tests/Checks.php' => 'trait Checks { public function testWork(): void { (new A())->go(); } }',
            'tests/ZRealTest.php' => sprintf($test, 'ZRealTest', ''),
        ];
        foreach (['ATest', 'BTest', 'CTest', 'DTest'] as $class) {
            $files['tests/' . $class . '.php'] = sprintf($test, $class, 'public function testWork(): void {}');
        }

        $report = (new TestDiscovery())->discover($this->build($files), 'App\A::go');
        // Its own testWork() hides the one of the trait, which can only run under an alias that the map does not know.
        self::assertSame(['App\ZRealTest::testWork', 'App\ATest', 'App\BTest', 'App\CTest', 'App\DTest'], array_column($report->testCalls, 'test_symbol'));
        self::assertNotContains('vendor/bin/phpunit tests/ATest.php --filter testWork', $report->suggestedTestCommands);
        self::assertContains('vendor/bin/phpunit tests/ATest.php', $report->suggestedTestCommands);
        self::assertSame('vendor/bin/phpunit tests/ZRealTest.php --filter testWork', $report->suggestedTestCommands[0]);
    }

    /** `Outer` replaces the test of `Checks`, so a class that only has `Outer` does not run it under that name. */
    public function testATraitBetweenCanReplaceTheTestToo(): void
    {
        $test = 'final class %s extends \PHPUnit\Framework\TestCase { use %s }';
        $report = (new TestDiscovery())->discover($this->build([
            'src/A.php' => 'final class A { public function go(): void {} }',
            'tests/Checks.php' => 'trait Checks { public function testWork(): void { (new A())->go(); } }',
            'tests/Outer.php' => 'trait Outer { use Checks; public function testWork(): void {} }',
            'tests/Pass.php' => 'trait Pass { use Checks; }',
            'tests/AOuterTest.php' => sprintf($test, 'AOuterTest', 'Outer;'),
            'tests/BothTest.php' => sprintf($test, 'BothTest', 'Outer, Pass { Pass::testWork insteadof Outer; }'),
            'tests/PassTest.php' => sprintf($test, 'PassTest', 'Pass;'),
        ]), 'App\A::go');

        self::assertSame(['App\BothTest::testWork', 'App\PassTest::testWork', 'App\AOuterTest'], array_column($report->testCalls, 'test_symbol'));
        self::assertNotContains('vendor/bin/phpunit tests/AOuterTest.php --filter testWork', $report->suggestedTestCommands);
    }

    public function testAPropertyThatATraitReadsIsRenamedOnlyWhenTheReadReachesNothingElse(): void
    {
        $trait = 'trait T { public function run(): int { return $this->count; } }';
        $a = 'final class A { use T; private int $count = 1; }';
        $plan = fn (array $files): PropertyRenamePlan => (new PropertyRenamePlanner())->plan($this->build($files), 'App\A::$count', 'total');

        $only = $plan(['src/T.php' => $trait, 'src/A.php' => $a]);
        self::assertSame(PropertyRenamePlan::STATUS_SAFE, $only->status, implode("\n", $only->blockers));
        self::assertSame(['src/A.php', 'src/T.php'], array_map(static fn ($edit): string => $edit->path, $only->edits));

        foreach ([str_replace('class A', 'class B', $a), 'final class B { use T; }'] as $b) {
            self::assertSame(PropertyRenamePlan::STATUS_BLOCKED, $plan(['src/T.php' => $trait, 'src/A.php' => $a, 'src/B.php' => $b])->status);
        }
    }

    /** PHPStan reads a trait only through the classes that use it, so a rebuilt trait needs all of them. */
    public function testRebuildingOnlyTheTraitKeepsWhatItsUsersMakeOfIt(): void
    {
        $full = $this->map();
        foreach ([['src/Nested'], ['src/Tool.php']] as $paths) {
            $merged = (new AgentMapBuilder())->build($full->root, $paths, [], previous: $full, scanPaths: ['src']);

            self::assertSame(
                array_map(static fn (RelationEntry $relation): array => $relation->toArray(), $full->relations),
                array_map(static fn (RelationEntry $relation): array => $relation->toArray(), $merged->relations),
                implode(' ', $paths),
            );
        }
    }

    /** What the body of a trait reaches depends on all classes that use it, so they are rebuilt with each other. */
    public function testRebuildingOneClassAlsoRebuildsTheTraitThatItUses(): void
    {
        $user = static fn (string $class, string $use): string => 'final class ' . $class . ' {' . $use . ' protected function hook(): void {} }';
        $map = $this->build([
            'src/T.php' => 'trait T { abstract protected function hook(): void; public function run(): void { $this->hook(); } }',
            'src/A.php' => $user('A', ' use T;'),
        ]);
        $path = $map->root . '/src/B.php';

        $anonymous = 'final class B { public function make(): object { return new class { use T; protected function hook(): void {} }; } }';
        foreach (['unchanged' => null, 'a new user' => $user('B', ' use T;'), 'no user any more' => $user('B', ''), 'an anonymous user' => $anonymous] as $change => $code) {
            if ($code !== null) {
                file_put_contents($path, self::source($code));
            }
            $map = (new AgentMapBuilder())->build($map->root, [$code === null ? 'src/A.php' : 'src/B.php'], [], previous: $map, scanPaths: ['src']);
            $full = (new AgentMapBuilder())->build($map->root, ['src'], []);

            self::assertSame(
                array_map(static fn (RelationEntry $relation): array => $relation->toArray(), $full->relations),
                array_map(static fn (RelationEntry $relation): array => $relation->toArray(), $map->relations),
                $change,
            );
        }
    }

    public function testAMergeWithANewExcludeRuleDropsTheFilesThatItMatches(): void
    {
        $map = $this->build([
            'src/T.php' => 'trait T { public function run(): void { $this->hook(); } }',
            'src/A.php' => 'final class A { use T; protected function hook(): void {} }',
            'src/B.php' => 'final class B { use T; protected function hook(): void {} }',
        ]);

        $merged = (new AgentMapBuilder())->build($map->root, ['src/T.php'], ['~/A\.php$~'], previous: $map, scanPaths: ['src']);
        $full = (new AgentMapBuilder())->build($map->root, ['src'], ['~/A\.php$~']);

        self::assertSame($full->fingerprint?->semanticScope?->excludes, $merged->fingerprint?->semanticScope?->excludes);
        foreach (['files', 'relations'] as $part) {
            self::assertSame(
                array_map(static fn (FileEntry|RelationEntry $entry): array => $entry->toArray(), $full->{$part}),
                array_map(static fn (FileEntry|RelationEntry $entry): array => $entry->toArray(), $merged->{$part}),
                $part,
            );
        }
    }

    /** @return array<string, list<string>> target ids by name of the method in Caller */
    private function targetsOfCaller(string $kind): array
    {
        $targets = [];
        foreach ($this->map()->relations as $relation) {
            if ($relation->kind === $kind && $relation->file === 'src/Caller.php') {
                $targets[substr($relation->sourceId, strlen('method:App\Caller::'))] = $relation->targetIds;
            }
        }
        ksort($targets);

        return $targets;
    }

    /** @return list<string> */
    private function targets(string $sourceId, string $kind): array
    {
        return array_merge(...array_map(static fn (RelationEntry $relation): array => $relation->targetIds, $this->map()->outgoing($sourceId, $kind)));
    }

    private function line(string $path, int $line): string
    {
        return explode("\n", self::source(self::FILES[$path] ?? ''))[$line - 1] ?? '';
    }

    private function map(): AgentMapIndex
    {
        return self::$map ??= $this->build(self::FILES, false);
    }

    /** @param array<string, string> $files */
    private function build(array $files, bool $temporary = true): AgentMapIndex
    {
        $root = sys_get_temp_dir() . '/agent-map-trait-' . bin2hex(random_bytes(6));
        if ($temporary) {
            $this->roots[] = $root;
        }
        foreach ($files as $path => $code) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o775, true);
            }
            file_put_contents($root . '/' . $path, self::source($code));
        }

        $existing = static fn (string ...$paths): array => array_values(array_filter($paths, static fn (string $path): bool => is_dir($root . '/' . $path)));

        return (new AgentMapBuilder())->build($root, $existing('src', 'tests'), [], scanPaths: $existing('lib'));
    }

    private static function source(string $code): string
    {
        return "<?php\n\nnamespace App;\n\n" . $code . "\n";
    }

    private static function remove(string $root): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
