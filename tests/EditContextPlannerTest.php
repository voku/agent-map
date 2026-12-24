<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentMap\Context\ContextRole;
use voku\AgentMap\Context\EditContextPlanner;
use voku\AgentMap\Context\EditContextPolicy;
use voku\AgentMap\Index\AgentMapBuilder;

final class EditContextPlannerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-context-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Contest', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/src/Services.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

interface UserServiceInterface
{
    public function save(User $user): void;
}

final class UserService implements UserServiceInterface
{
    public function __construct(private UserRepository $repository) {}

    public function save(User $user): void
    {
        $this->repository->persist($user);
    }
}

final class UserController
{
    public function submit(UserService $service, User $user): void
    {
        $service->save($user);
    }
}

final class UserRepository
{
    public function persist(User $user): void {}
}

final class User {}
PHP);
        file_put_contents($this->root . '/src/Contest/ContestCaller.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Contest;

use Demo\User;
use Demo\UserService;

final class ContestCaller
{
    public function submit(UserService $service, User $user): void
    {
        $service->save($user);
    }
}
PHP);
        file_put_contents($this->root . '/tests/UserControllerTest.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Tests;

use Demo\User;
use Demo\UserController;
use Demo\UserService;

final class UserControllerTest
{
    public function testSubmit(UserController $controller, UserService $service, User $user): void
    {
        $controller->submit($service, $user);
    }
}
PHP);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testPlanContainsTargetContractCallerCalleeAndCallerTest(): void
    {
        $index = (new AgentMapBuilder())->build($this->root, ['src', 'tests'], []);
        $plan = (new EditContextPlanner())->plan($index, 'Demo\UserService::save');

        $roles = [];
        foreach ($plan->slices as $slice) {
            foreach ($slice->roles as $role) {
                $roles[$role] = true;
            }
        }

        self::assertArrayHasKey(ContextRole::PRIMARY, $roles);
        self::assertArrayHasKey(ContextRole::CONTRACT, $roles);
        self::assertArrayHasKey(ContextRole::CHANGE_CANDIDATE, $roles);
        self::assertArrayHasKey(ContextRole::DEPENDENCY, $roles);
        self::assertArrayHasKey(ContextRole::VERIFICATION, $roles);

        $contestSlices = array_values(array_filter(
            $plan->slices,
            static fn ($slice): bool => $slice->path === 'src/Contest/ContestCaller.php',
        ));
        self::assertCount(1, $contestSlices);
        self::assertContains(ContextRole::CHANGE_CANDIDATE, $contestSlices[0]->roles);
        self::assertNotContains(ContextRole::VERIFICATION, $contestSlices[0]->roles);
        self::assertSame('Demo\UserService::save', $plan->resolvedTarget->owner->fqn . '::' . $plan->resolvedTarget->method->name);
        self::assertNotSame('', $plan->mapDigest);
    }

    public function testTypeDefinitionIncludesTheWholeConstructorAndSaysWhenItIsShortened(): void
    {
        $properties = '';
        for ($i = 0; $i < 20; ++$i) {
            $properties .= "    /** Property {$i}. */\n    private string \$p{$i} = 'x';\n\n";
        }
        file_put_contents($this->root . '/src/Large.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace Demo;

            final class Large
            {
            {$properties}
                public function first(): void {}

                /** @param list<string> \$names */
                public function __construct(
                    private readonly array \$names,
                ) {
                    \$this->p0 = 'y';
                }

                public function names(): array
                {
                    return \$this->names;
                }
            }

            enum Status: string
            {
                case OPEN = 'open';
            }

            final class LargeUser
            {
                public function count(Large \$large, Status \$status): int
                {
                    return 1;
                }
            }
            PHP);

        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $plan = (new EditContextPlanner())->plan($index, 'Demo\LargeUser::count');

        $types = array_values(array_filter($plan->slices, static fn ($slice): bool => in_array(ContextRole::TYPE_DEFINITION, $slice->roles, true)));
        $source = implode('', array_map(static fn ($slice): string => $slice->content, $types));
        self::assertStringContainsString('final class Large', $source);
        self::assertStringContainsString("/** @param list<string> \$names */\n    public function __construct(\n        private readonly array \$names,\n    ) {\n        \$this->p0 = 'y';\n    }", $source);
        self::assertStringContainsString("case OPEN = 'open';", $source);
        self::assertStringNotContainsString('function names()', $source);
        self::assertSame(
            [
                ['type referenced by the target signature; only the first 31 of 61 lines before its first method'],
                ['constructor of a type referenced by the target signature'],
                ['type referenced by the target signature'],
            ],
            array_map(static fn ($slice): array => $slice->reasons, $types),
        );
        self::assertSame([], $plan->omitted);
    }

    public function testConstructorsOfTypesDoNotTakeThePlaceOfOtherTypes(): void
    {
        file_put_contents($this->root . '/src/Pair.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Demo;

            final class Left
            {
                public function __construct(public readonly int $left) {}
            }

            final class Right
            {
                public function __construct(public readonly int $right) {}
            }

            final class PairUser
            {
                public function add(Left $left, Right $right): int
                {
                    return 1;
                }
            }
            PHP);

        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $plan = (new EditContextPlanner())->plan($index, 'Demo\PairUser::add', new EditContextPolicy(maximumTypeDefinitions: 2));

        self::assertSame(
            [
                ['constructor of a type referenced by the target signature', 'type referenced by the target signature'],
                ['constructor of a type referenced by the target signature', 'type referenced by the target signature'],
                ['requested edit target'],
            ],
            array_map(static fn ($slice): array => $slice->reasons, $plan->slices),
            'A type and the constructor that follows it are one excerpt.',
        );
        $source = implode('', array_map(static fn ($slice): string => $slice->content, $plan->slices));
        foreach (['final class Left', 'final class Right', 'int $left) {}', 'int $right) {}'] as $expected) {
            self::assertStringContainsString($expected, $source);
        }
        self::assertSame([], $plan->omitted);

        $plan = (new EditContextPlanner())->plan($index, 'Demo\PairUser::add', new EditContextPolicy(maximumTypeDefinitions: 1));
        $source = implode('', array_map(static fn ($slice): string => $slice->content, $plan->slices));
        self::assertStringContainsString('int $left) {}', $source);
        self::assertStringNotContainsString('int $right) {}', $source);
        self::assertSame(['class:Demo\Right'], array_map(static fn ($omitted): string => $omitted->symbolId, $plan->omitted));
    }

    public function testAConstructorThatIsShownAnywayIsNotAddedOrChargedAgain(): void
    {
        $body = str_repeat("        // Long comment to use the source budget.\n", 10);
        file_put_contents($this->root . '/src/Node.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace Demo;

            interface Logger {}

            class Node
            {
                private int \$depth = 0;

                public function __construct(private ?Node \$parent)
                {
            {$body}        \$this->depth = 1;
                }
            }

            final class Decorator extends Node implements Logger
            {
                public function __construct(private Node \$inner)
                {
                    parent::__construct(\$inner);
                }
            }
            PHP);
        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);

        foreach (['Demo\Node::__construct', 'Demo\Decorator::__construct'] as $target) {
            $plan = (new EditContextPlanner())->plan($index, $target, new EditContextPolicy(maximumSourceBytes: 1000));
            self::assertSame([], $plan->omitted, $target);
            self::assertStringNotContainsString('constructor of a type', implode("\n", array_merge(...array_map(static fn ($slice): array => $slice->reasons, $plan->slices))));
            self::assertSame(1, substr_count(implode('', array_map(static fn ($slice): string => $slice->content, $plan->slices)), '$this->depth = 1;'), $target);
        }

        $plan = (new EditContextPlanner())->plan($index, 'Demo\Node::__construct', new EditContextPolicy(focusTerms: ['$this->depth = 1;'], focusContextLines: 1));
        self::assertStringNotContainsString('?Node $parent', implode('', array_map(static fn ($slice): string => $slice->content, $plan->slices)), 'The focus still limits the target.');
    }

    public function testTheCommentOfAConstructorIsChargedOnce(): void
    {
        file_put_contents($this->root . '/src/Options.php', "<?php\n\nnamespace Demo;\n\nfinal class Options\n{\n    /**\n"
            . str_repeat("     * A line that explains a parameter of the constructor.\n", 12)
            . "     */\n    public function __construct(public string \$name)\n    {\n    }\n}\n\n"
            . "final class OptionsUser\n{\n    public function name(Options \$options): string\n    {\n        return \$options->name;\n    }\n}\n");
        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $bytes = static fn (array $slices): int => array_sum(array_map(static fn ($slice): int => strlen($slice->content), $slices));

        $all = (new EditContextPlanner())->plan($index, 'Demo\OptionsUser::name', new EditContextPolicy());
        self::assertStringContainsString('public string $name', implode('', array_map(static fn ($slice): string => $slice->content, $all->slices)));

        $limited = (new EditContextPlanner())->plan($index, 'Demo\OptionsUser::name', new EditContextPolicy(maximumSourceBytes: $bytes($all->slices)));
        self::assertSame([], $limited->omitted);
        self::assertSame($bytes($all->slices), $bytes($limited->slices));
    }

    public function testADefinitionThatIsShownInFullIsNotCalledShortened(): void
    {
        $constants = static fn (int $count): string => implode('', array_map(static fn (int $i): string => "    public const C{$i} = {$i};\n", range(1, $count)));
        file_put_contents($this->root . '/src/Doc.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Doc\n{\n" . $constants(27) . <<<'PHP'

                /**
                 * Adds.
                 *
                 * All of them.
                 */
                public function __construct(public readonly int $sum) {}
            }

            final class Full
            {

            PHP . $constants(28) . <<<'PHP'

                /**
                 * Adds.
                 */
                public function sum(): int { return 1; }
            }

            final class Cut
            {

            PHP . $constants(30) . <<<'PHP'

                public function __construct(public readonly int $cut) {}
            }

            final class DocUser
            {
                public function use(Doc $doc, Full $full, Cut $cut): int
                {
                    return 1;
                }
            }
            PHP);
        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);

        $plan = (new EditContextPlanner())->plan($index, 'Demo\DocUser::use');

        $constructor = 'constructor of a type referenced by the target signature';
        $type = 'type referenced by the target signature';
        self::assertSame(
            [[$constructor, $type], [$type], [$type . '; only the first 31 of 32 lines before its first method'], [$constructor], ['requested edit target']],
            array_map(static fn ($slice): array => $slice->reasons, $plan->slices),
        );
    }

    public function testRejectsZeroMaximumFiles(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EditContextPolicy(maximumFiles: 0);
    }

    public function testPlanNarrowsPrimaryContextToTheRequestedFocus(): void
    {
        file_put_contents($this->root . '/src/FocusedService.php', <<<'PHP'
<?php

namespace Demo;

final class FocusedService
{
    public function update(): void
    {
        $before = 'before';
        $deprecated = legacy_value();
        $after = 'after';
    }
}
PHP);

        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $plan = (new EditContextPlanner())->plan(
            $index,
            'Demo\FocusedService::update',
            new EditContextPolicy(focusTerms: ['$deprecated = legacy_value()'], focusContextLines: 0),
        );

        self::assertCount(1, $plan->slices);
        self::assertSame(10, $plan->slices[0]->lineStart);
        self::assertSame(10, $plan->slices[0]->lineEnd);
        self::assertSame("        \$deprecated = legacy_value();\n", $plan->slices[0]->content);
        self::assertSame([ContextRole::PRIMARY], $plan->slices[0]->roles);
    }

    public function testPlanCanKeepFocusedContextIndependentOfRelatedSymbols(): void
    {
        $index = (new AgentMapBuilder())->build($this->root, ['src', 'tests'], []);
        $plan = (new EditContextPlanner())->plan(
            $index,
            'Demo\\UserService::save',
            new EditContextPolicy(focusTerms: ['$this->repository->persist'], includeRelatedContext: false),
        );

        self::assertCount(1, $plan->slices);
        self::assertSame([ContextRole::PRIMARY], $plan->slices[0]->roles);
    }

    public function testPlanFallsBackToTheCompleteTargetWhenFocusIsMissing(): void
    {
        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $plan = (new EditContextPlanner())->plan(
            $index,
            'Demo\\UserService::save',
            new EditContextPolicy(focusTerms: ['$missing'], includeRelatedContext: false),
        );

        self::assertCount(1, $plan->slices);
        self::assertSame([ContextRole::PRIMARY], $plan->slices[0]->roles);
        self::assertStringContainsString('$this->repository->persist($user);', $plan->slices[0]->content);
    }

    public function testManyOverridesCanBeOmittedInsteadOfMakingThePlanFail(): void
    {
        file_put_contents($this->root . '/src/ManyService.php', "<?php\nnamespace Demo;\ninterface ManyService { public function run(): void; }\n");
        foreach (['A', 'B', 'C'] as $suffix) {
            file_put_contents(
                $this->root . '/src/Many' . $suffix . '.php',
                "<?php\nnamespace Demo;\nfinal class Many{$suffix} implements ManyService { public function run(): void {} }\n",
            );
        }

        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $plan = (new EditContextPlanner())->plan(
            $index,
            'Demo\ManyService::run',
            new EditContextPolicy(maximumFiles: 1),
        );

        self::assertNotEmpty($plan->omitted);
        self::assertSame('Demo\ManyService::run', $plan->resolvedTarget->owner->fqn . '::' . $plan->resolvedTarget->method->name);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
