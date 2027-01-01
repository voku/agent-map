<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Cli\FunctionRenameCliApplication;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Rename\FunctionRenamePlan;
use voku\AgentMap\Rename\FunctionRenamePlanner;
use voku\AgentMap\Plan\PlanEdit;

/**
 * Function-call context is adapted from Rector's
 * rules-tests/Renaming/Rector/FuncCall/RenameFunctionRector/Fixture/in_for.php.inc
 * @83496b5d65035792e7b8eea3bb083e8f3b16bec0, while the expected safety behavior is
 * agent-map specific: semantic identity and exact source evidence are mandatory.
 *
 * Copyright (c) 2017-present Tomáš Votruba.
 * Licensed under the MIT License; see docs/reference/third-party-notices.md.
 */
final class FunctionRenamePlannerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-function-rename-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testPlansDeclarationAndCallInsideForExpression(): void
    {
        $this->requirePhpStan();
        $this->writeFixture(false, false, false);
        $map = $this->semanticMap();

        self::assertNotSame([], $map->incoming('function:FunctionRename\\old_size', 'calls'));
        $plan = (new FunctionRenamePlanner())->plan($map, 'FunctionRename\\old_size', 'new_size');

        self::assertSame(FunctionRenamePlan::STATUS_SAFE, $plan->status, implode("\n", $plan->blockers));
        self::assertSame(['call', 'declaration'], $this->roles($plan));
        self::assertSame(['old_size', 'old_size'], $this->expected($plan));
        self::assertSame('1.0', $plan::CONTRACT_VERSION);
        self::assertMatchesRegularExpression('/\Asha256:[a-f0-9]{64}\z/', $plan->provenance->mapDigest);
    }

    public function testDynamicFunctionCallRequiresReview(): void
    {
        $this->requirePhpStan();
        $this->writeFixture(true, false, false);
        $plan = (new FunctionRenamePlanner())->plan($this->semanticMap(), 'FunctionRename\\old_size', 'new_size');

        self::assertSame(FunctionRenamePlan::STATUS_REVIEW_REQUIRED, $plan->status, implode("\n", $plan->blockers));
        self::assertSame(['dynamic_function_name'], array_map(static fn ($blindSpot): string => $blindSpot->kind, $plan->blindSpots));
        self::assertCount(2, $plan->edits);
    }

    public function testQualifiedCallFailsClosedInsteadOfGuessingNamespaceEdits(): void
    {
        $this->requirePhpStan();
        $this->writeFixture(false, true, false);
        $plan = (new FunctionRenamePlanner())->plan($this->semanticMap(), 'FunctionRename\\old_size', 'new_size');

        self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
        self::assertSame([], $plan->edits);
        self::assertStringContainsString('exactly one unqualified', implode("\n", $plan->blockers));
    }

    public function testReplacementCollisionBlocksWithoutPublishingEdits(): void
    {
        $this->requirePhpStan();
        $this->writeFixture(false, false, true);
        $plan = (new FunctionRenamePlanner())->plan($this->semanticMap(), 'FunctionRename\\old_size', 'new_size');

        self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
        self::assertSame([], $plan->edits);
        self::assertStringContainsString('collides with indexed function', implode("\n", $plan->blockers));
    }

    public function testStructuralOnlyMapCannotClaimFunctionRenameSafety(): void
    {
        $this->writeFixture(false, false, false);
        $map = (new AgentMapBuilder(semanticAnalyzer: new StructuralOnlySemanticAnalyzer()))->build($this->root, ['src'], []);
        $plan = (new FunctionRenamePlanner())->plan($map, 'FunctionRename\\old_size', 'new_size');

        self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
        self::assertSame([], $plan->edits);
        self::assertStringContainsString('PHPStan-backed map', implode("\n", $plan->blockers));
    }

    public function testStaleEvidenceIsDistinctFromSemanticBlockers(): void
    {
        $this->requirePhpStan();
        $this->writeFixture(false, false, false);
        $map = $this->semanticMap();
        file_put_contents($this->root . '/src/Functions.php', "\n// changed after map\n", FILE_APPEND);

        $plan = (new FunctionRenamePlanner())->plan($map, 'FunctionRename\\old_size', 'new_size');

        self::assertSame(FunctionRenamePlan::STATUS_BLOCKED, $plan->status);
        self::assertSame([], $plan->edits);
        self::assertSame([], $plan->blockers);
        self::assertCount(1, $plan->staleEvidence);
        self::assertSame('hash', $plan->staleEvidence[0]->reason);
    }

    public function testCliPublishesVersionedPlanWithoutMutation(): void
    {
        $this->requirePhpStan();
        $this->writeFixture(false, false, false);
        $map = $this->semanticMap();
        $index = $this->root . '/map.json';
        (new IndexWriter())->write($map, $index);
        $before = file_get_contents($this->root . '/src/Functions.php');

        ob_start();
        $exit = (new FunctionRenameCliApplication(MapArtifactPaths::forProject($this->root)))->run([
            'agent-map',
            'function-rename-plan',
            'FunctionRename\\old_size',
            'new_size',
            '--index=' . $index,
            '--format=json',
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('function_rename_plan', $data['type']);
        self::assertSame('1.0', $data['contract_version']);
        self::assertSame('safe', $data['status']);
        self::assertSame($before, file_get_contents($this->root . '/src/Functions.php'));
    }

    /** What a plan of PHP says, word for word: agent-edit applies it, and agent-loop shows it. */
    public function testAWholePlanOfPhp(): void
    {
        $this->requirePhpStan();
        $declaration = "<?php\n\nnamespace FunctionRename;\n\nfunction old_size(int \$n): int\n{\n    return \$n;\n}\n";
        $calls = "<?php\n\nnamespace FunctionRename;\n\nfunction run(string \$any): int\n{\n    \$any(1);\n\n    return OLD_SIZE(1) + old_size(\n        2,\n    );\n}\n";
        file_put_contents($this->root . '/src/Functions.php', $declaration);
        file_put_contents($this->root . '/src/Calls.php', $calls);
        file_put_contents($this->root . '/README.md', "Call `old_size()`.\n");
        $map = $this->semanticMap();
        $edit = static fn (string $path, string $source, int $at, int $from, int $to, string $expected, string $role, string $resolution): array => [
            'path' => $path,
            'source_sha256' => 'sha256:' . hash('sha256', $source),
            'start_file_pos' => $at,
            'end_file_pos' => $at + 7,
            'line_start' => $from,
            'line_end' => $to,
            'expected' => $expected,
            'replacement' => 'new_size',
            'role' => $role,
            'symbol_id' => 'function:FunctionRename\\old_size',
            'resolution' => $resolution,
        ];
        $blindSpot = [
            'kind' => 'dynamic_function_name',
            'message' => 'A dynamic function call may invoke the renamed function at runtime.',
            'path' => 'src/Calls.php',
            'line_start' => 7,
            'line_end' => 7,
        ];

        $plan = (new FunctionRenamePlanner())->plan($map, 'old_Size', 'new_size')->toArray();
        unset($plan['provenance']);
        self::assertSame([
            'type' => 'function_rename_plan',
            'contract_version' => '1.0',
            'status' => 'review_required',
            'target_id' => 'function:FunctionRename\\old_size',
            'original_name' => 'old_size',
            'replacement_name' => 'new_size',
            'edits' => [
                $edit('src/Calls.php', $calls, (int) strpos($calls, 'OLD_SIZE'), 9, 9, 'OLD_SIZE', 'call', 'phpstan_resolved'),
                $edit('src/Calls.php', $calls, (int) strpos($calls, 'old_size'), 9, 11, 'old_size', 'call', 'phpstan_resolved'),
                $edit('src/Functions.php', $declaration, (int) strpos($declaration, 'old_size'), 5, 8, 'old_size', 'declaration', 'parser_resolved'),
            ],
            'blind_spots' => [$blindSpot],
            'stale_evidence' => [],
            'blockers' => [],
            'not_observable' => [
                'String callbacks, reflection and framework configuration are not automatically rewritten.',
                'Dynamically constructed function names cannot prove which runtime function name is used.',
                'PHP source outside the indexed map scope and non-PHP configuration are outside the observable envelope.',
                'Namespace moves, imported aliases and qualified function-call spellings require separate source evidence.',
            ],
        ], $plan);

        // A blocked plan names the doubts that were found on the way as well.
        file_put_contents($this->root . '/src/Alias.php', "<?php\n\nnamespace Other;\n\nuse function FunctionRename\\old_size as size;\n\nfunction more(): int\n{\n    return size(1);\n}\n");
        $blocked = (new FunctionRenamePlanner())->plan($this->semanticMap(), 'old_size', 'new_size')->toArray();
        self::assertSame('blocked', $blocked['status']);
        self::assertSame([], $blocked['edits']);
        self::assertSame([$blindSpot], $blocked['blind_spots']);
        self::assertSame(['Cannot map function call evidence to exactly one unqualified "old_size" token at src/Alias.php:9-9; found 0 candidate(s).'], $blocked['blockers']);
    }

    public function testStaleFilesAndWhatTheMapAloneForbidsAreNamedTogether(): void
    {
        $this->writeFixture(false, false, true);
        $map = (new AgentMapBuilder(semanticAnalyzer: new StructuralOnlySemanticAnalyzer()))->build($this->root, ['src'], []);
        file_put_contents($this->root . '/src/Functions.php', "\n// changed after map\n", FILE_APPEND);
        $plan = (new FunctionRenamePlanner())->plan($map, 'FunctionRename\\old_size', 'New_size');

        self::assertSame(['src/Functions.php'], array_column($plan->staleEvidence, 'path'));
        self::assertSame([
            'Function rename requires a PHPStan-backed map so call identity is semantic rather than textual.',
            'Replacement function identity collides with indexed function FunctionRename\\new_size.',
        ], $plan->blockers);
    }

    /** @return list<string> */
    private function roles(FunctionRenamePlan $plan): array
    {
        $roles = array_map(static fn (PlanEdit $edit): string => $edit->role, $plan->edits);
        sort($roles, SORT_STRING);

        return $roles;
    }

    /** @return list<string> */
    private function expected(FunctionRenamePlan $plan): array
    {
        return array_map(static fn (PlanEdit $edit): string => $edit->expected, $plan->edits);
    }

    private function semanticMap(): AgentMapIndex
    {
        return (new AgentMapBuilder())->build($this->root, ['src'], []);
    }

    private function requirePhpStan(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Function rename semantic tests require the optional phpstan/phpstan capability.');
        }
    }

    private function writeFixture(bool $dynamic, bool $qualified, bool $collision): void
    {
        $collisionFunction = $collision ? <<<'PHP'

function new_size(array $files): int
{
    return count($files);
}
PHP : '';
        file_put_contents($this->root . '/src/Functions.php', <<<PHP
<?php

declare(strict_types=1);

namespace FunctionRename;

function old_size(array \$files): int
{
    return count(\$files);
}
{$collisionFunction}
PHP);

        $call = $qualified ? '\\FunctionRename\\old_size($files)' : 'old_size($files)';
        $dynamicCall = $dynamic ? <<<'PHP'

        $callable = 'FunctionRename\\old_size';
        $callable($files);
PHP : '';
        file_put_contents($this->root . '/src/Caller.php', <<<PHP
<?php

declare(strict_types=1);

namespace FunctionRename;

final class Caller
{
    public function run(array \$files): void
    {
        for (\$i = 0, \$n = {$call}; \$i < \$n; ++\$i) {
        }{$dynamicCall}
    }
}
PHP);
    }
}
