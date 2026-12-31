<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;

/**
 * Bounded experiment: inserting a methodless, traitless, contractless class into an inheritance chain must not
 * change PHP method dispatch or make a previously safe method-family rename unsafe.
 *
 * Not a general small-model theorem. Reflection, parent-class identity, dynamic calls, and references to the
 * intermediate type are outside the observation boundary.
 */
final class MethodRenameTransparentAncestorTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Method rename needs PHPStan.');
        }
        if (!function_exists('proc_open')) {
            self::markTestSkipped('PHP runtime oracle needs proc_open.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-transparent-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root . '/src', 0o775, true)) {
            throw new RuntimeException('Cannot create temporary source directory.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testATransparentAncestorPreservesSafeMethodRenamesAndRuntimeDispatch(): void
    {
        /** @var list<array{visibility: 'public'|'protected', overrides: bool, contract: bool}> $cases */
        $cases = [
            ['visibility' => 'public', 'overrides' => false, 'contract' => false],
            ['visibility' => 'protected', 'overrides' => false, 'contract' => false],
            ['visibility' => 'public', 'overrides' => true, 'contract' => false],
            ['visibility' => 'protected', 'overrides' => true, 'contract' => false],
            ['visibility' => 'public', 'overrides' => false, 'contract' => true],
            ['visibility' => 'public', 'overrides' => true, 'contract' => true],
        ];

        $programs = [];
        foreach ($cases as $index => $case) {
            foreach ([false, true] as $withMiddle) {
                $namespace = 'Reduction\\Case' . $index . ($withMiddle ? 'Expanded' : 'Direct');
                $source = self::source($namespace, $withMiddle, $case['visibility'], $case['overrides'], $case['contract']);
                if (file_put_contents($this->root . '/src/' . str_replace('\\', '_', $namespace) . '.php', $source) === false) {
                    throw new RuntimeException('Unable to write test program: ' . $namespace);
                }
                $programs[$index][$withMiddle ? 'expanded' : 'direct'] = ['namespace' => $namespace, 'source' => $source];
            }
        }

        $map = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $planner = new MethodRenamePlanner();

        foreach ($programs as $index => $pair) {
            foreach ($pair as $variant => $program) {
                $namespace = $program['namespace'];
                $source = $program['source'];
                $plan = $planner->plan($map, $namespace . '\\Base::m', 'renamed');

                self::assertSame(MethodRenamePlan::STATUS_SAFE, $plan->status, sprintf(
                    'Case %d (%s): %s',
                    $index,
                    $variant,
                    implode('; ', $plan->blockers),
                ));
                self::assertNotEmpty($plan->edits, sprintf('Case %d (%s): no planned edits.', $index, $variant));

                $rewritten = $source;
                $edits = $plan->edits;
                usort($edits, static fn ($a, $b): int => $b->startFilePos <=> $a->startFilePos);
                foreach ($edits as $edit) {
                    self::assertSame($edit->expected, substr($rewritten, $edit->startFilePos, $edit->endFilePos - $edit->startFilePos + 1));
                    $rewritten = substr_replace(
                        $rewritten,
                        $edit->replacement,
                        $edit->startFilePos,
                        $edit->endFilePos - $edit->startFilePos + 1,
                    );
                }

                $programs[$index][$variant]['before'] = self::runPhp($source);
                $programs[$index][$variant]['after'] = self::runPhp($rewritten);
                self::assertSame(
                    $programs[$index][$variant]['before'],
                    $programs[$index][$variant]['after'],
                    sprintf('Case %d (%s): safe rename changed execution.', $index, $variant),
                );
            }

            self::assertSame($programs[$index]['direct']['before'], $programs[$index]['expanded']['before'], 'Direct and expanded programs differ before rename.');
            self::assertSame($programs[$index]['direct']['after'], $programs[$index]['expanded']['after'], 'Direct and expanded programs differ after rename.');
        }
    }

    public function testAnIntermediateTraitIsNotTransparent(): void
    {
        $direct = <<<'PHP'
            <?php
            class Base { public function m(): string { return 'base'; } }
            class Child extends Base { public function read(): string { return $this->m(); } }
            PHP;
        $changed = <<<'PHP'
            <?php
            class Base { public function m(): string { return 'base'; } }
            trait Replacement { public function m(): string { return 'trait'; } }
            class Middle extends Base { use Replacement; }
            class Child extends Middle { public function read(): string { return $this->m(); } }
            PHP;

        self::assertSame('base', self::runPhp($direct));
        self::assertSame('trait', self::runPhp($changed));
    }

    /** @param 'public'|'protected' $visibility */
    private static function source(string $namespace, bool $withMiddle, string $visibility, bool $overrides, bool $contract): string
    {
        $contractDefinition = $contract ? 'interface Contract { public function m(): string; }' : '';
        $implements = $contract ? ' implements Contract' : '';
        $middle = $withMiddle ? 'class Middle extends Base {}' : '';
        $parent = $withMiddle ? 'Middle' : 'Base';
        $override = $overrides
            ? $visibility . " function m(): string { return 'child:' . parent::m(); }"
            : '';

        return <<<PHP
            <?php
            namespace {$namespace};
            {$contractDefinition}
            class Base{$implements} { {$visibility} function m(): string { return 'base'; } }
            {$middle}
            class Child extends {$parent} {
                {$override}
                public function read(): string { return \$this->m(); }
            }
            PHP;
    }

    private static function runPhp(string $source): string
    {
        $command = [PHP_BINARY, '-d', 'display_errors=stderr', '-r', substr($source, 5) . "\necho (new Child())->read();"];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start PHP runtime oracle.');
        }

        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, $error === false ? 'Unable to read PHP stderr.' : $error);
        if (!is_string($output)) {
            throw new RuntimeException('Unable to read PHP runtime output.');
        }

        return $output;
    }
}
