<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Cli\CliOptions;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapWatcher;
use voku\AgentMap\MapArtifactPaths;

final class PhpStanRefreshDependencyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('PHPStan refresh dependency regression requires phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-phpstan-refresh-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);

        file_put_contents($this->root . '/src/A.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

class A
{
    public function run(): void
    {
    }
}
PHP);
        file_put_contents($this->root . '/src/B.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

class B
{
    public function run(): void
    {
    }
}
PHP);
        $this->writeChild('A');
        file_put_contents($this->root . '/src/Caller.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

final class Caller
{
    public function call(Child $child): void
    {
        $child->run();
    }
}
PHP);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            $this->removeDirectory($this->root);
        }
    }

    public function testRefreshReanalysesUnchangedSemanticDependents(): void
    {
        $map = $this->root . '/map.json';
        $build = $this->runApp([
            'agent-map',
            'build',
            '--root=' . $this->root,
            '--paths=src',
            '--backend=phpstan',
            '--out=' . $map,
        ]);
        self::assertSame(0, $build['exit'], $build['output']);
        self::assertSame(['method:Demo\\A::run'], $this->callerTargets((new IndexReader())->read($map)));

        $this->writeChild('B');

        $refresh = $this->runApp([
            'agent-map',
            'refresh',
            '--root=' . $this->root,
            '--backend=phpstan',
            '--index=' . $map,
            '--out=' . $map,
        ]);
        self::assertSame(0, $refresh['exit'], $refresh['output']);
        self::assertSame(['method:Demo\\B::run'], $this->callerTargets((new IndexReader())->read($map)));
    }

    public function testDirectoryScopeWithExcludesWritesPhpStanResultCache(): void
    {
        mkdir($this->root . '/src/ignored', 0o775, true);
        file_put_contents($this->root . '/src/ignored/Ignored.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Ignored\n{\n}\n");
        $map = $this->root . '/excluded-map.json';

        $build = $this->runApp([
            'agent-map',
            'build',
            '--root=' . $this->root,
            '--paths=src',
            '--exclude=~(^|/)ignored(/|$)~',
            '--backend=phpstan',
            '--out=' . $map,
        ]);

        self::assertSame(0, $build['exit'], $build['output']);
        self::assertDirectoryExists($this->root . '/phpstan-cache/cache/PHPStan');
        self::assertGreaterThan(
            0,
            iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $this->root . '/phpstan-cache/cache/PHPStan',
                RecursiveDirectoryIterator::SKIP_DOTS,
            ))),
        );
        self::assertFalse($this->hasClass((new IndexReader())->read($map), 'Demo\\Ignored'));
    }

    public function testRefreshRetainsStoredExcludeScopeWhenTheCallerOmitsIt(): void
    {
        mkdir($this->root . '/src/ignored', 0o775, true);
        file_put_contents($this->root . '/src/ignored/Ignored.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Ignored\n{\n}\n");
        $map = $this->root . '/stored-scope-map.json';
        $build = $this->runApp([
            'agent-map',
            'build',
            '--root=' . $this->root,
            '--paths=src',
            '--exclude=~(^|/)ignored(/|$)~',
            '--backend=phpstan',
            '--out=' . $map,
        ]);
        self::assertSame(0, $build['exit'], $build['output']);

        file_put_contents($this->root . '/src/ignored/NewIgnored.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class NewIgnored\n{\n}\n");
        $refresh = $this->runApp([
            'agent-map',
            'refresh',
            '--root=' . $this->root,
            '--backend=phpstan',
            '--index=' . $map,
            '--out=' . $map,
        ]);

        self::assertSame(0, $refresh['exit'], $refresh['output']);
        self::assertStringContainsString('Index is up to date', $refresh['output']);
        self::assertFalse($this->hasClass((new IndexReader())->read($map), 'Demo\\NewIgnored'));
    }

    public function testRefreshRebuildsWhenAnExplicitScopeChangesWithoutSourceChanges(): void
    {
        mkdir($this->root . '/src/ignored', 0o775, true);
        file_put_contents($this->root . '/src/ignored/Ignored.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Ignored\n{\n}\n");
        $map = $this->root . '/scope-change-map.json';
        $build = $this->runApp([
            'agent-map',
            'build',
            '--root=' . $this->root,
            '--paths=src',
            '--backend=phpstan',
            '--out=' . $map,
        ]);
        self::assertSame(0, $build['exit'], $build['output']);
        self::assertTrue($this->hasClass((new IndexReader())->read($map), 'Demo\\Ignored'));

        $refresh = $this->runApp([
            'agent-map',
            'refresh',
            '--root=' . $this->root,
            '--exclude=~(^|/)ignored(/|$)~',
            '--backend=phpstan',
            '--index=' . $map,
            '--out=' . $map,
        ]);

        self::assertSame(0, $refresh['exit'], $refresh['output']);
        self::assertStringNotContainsString('Index is up to date', $refresh['output']);
        self::assertFalse($this->hasClass((new IndexReader())->read($map), 'Demo\\Ignored'));
    }

    public function testRefreshRebuildsWhenPhpStanConfigurationChangesWithoutSourceChanges(): void
    {
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 0\n");
        $map = $this->root . '/config-change-map.json';
        $build = $this->runApp([
            'agent-map',
            'build',
            '--root=' . $this->root,
            '--paths=src',
            '--backend=phpstan',
            '--phpstan-config=phpstan.neon',
            '--out=' . $map,
        ]);
        self::assertSame(0, $build['exit'], $build['output']);

        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 1\n");
        $refresh = $this->runApp([
            'agent-map',
            'refresh',
            '--root=' . $this->root,
            '--backend=phpstan',
            '--phpstan-config=phpstan.neon',
            '--index=' . $map,
            '--out=' . $map,
        ]);

        self::assertSame(0, $refresh['exit'], $refresh['output']);
        self::assertStringNotContainsString('Index is up to date', $refresh['output']);
    }

    public function testRefreshDoesNotReplaceAnExplicitConfigurationWhenItIsOmitted(): void
    {
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 0\n");
        $map = $this->root . '/config-preservation-map.json';
        $build = $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--backend=phpstan', '--phpstan-config=phpstan.neon', '--out=' . $map]);
        self::assertSame(0, $build['exit'], $build['output']);
        // A current map is confirmed as is (voku/agent-loop#1403); a change would need a rebuild.
        $this->writeChild('B');
        $before = (string) file_get_contents($map);

        $refresh = $this->runApp(['agent-map', 'refresh', '--root=' . $this->root, '--backend=existing', '--index=' . $map]);

        self::assertNotSame(0, $refresh['exit']);
        self::assertSame($before, (string) file_get_contents($map));
    }

    public function testWatchRefusesAtStartupWhenAnExplicitConfigurationIsOmitted(): void
    {
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    level: 0\n");
        $map = $this->root . '/watch-config-map.json';
        $build = $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--backend=phpstan', '--phpstan-config=phpstan.neon', '--out=' . $map]);
        self::assertSame(0, $build['exit'], $build['output']);
        $options = CliOptions::parse(['watch', '--root=' . $this->root, '--index=' . $map, '--paths=src', '--backend=existing']);
        $request = new MapPreparationRequest(
            $options->root, $map, $map, 'json', ['src'], true, [], false, [], false, 'existing', null, null, $options->artifacts,
        );
        $polls = 0;

        try {
            (new MapWatcher())->watch($request, 50, static function (): void {}, static function () use (&$polls): bool {
                ++$polls;

                return true;
            });
            self::fail('Watch must refuse before it starts polling.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('without --phpstan-config', $exception->getMessage());
        }
        self::assertSame(0, $polls);
    }

    public function testRefreshRebuildsWhenIncludedConfigurationChanges(): void
    {
        file_put_contents($this->root . '/phpstan.neon', "includes:\n    - included.neon\nparameters:\n    level: 0\n");
        file_put_contents($this->root . '/included.neon', "parameters:\n    treatPhpDocTypesAsCertain: true\n");
        $map = $this->root . '/included-config-map.json';
        $build = $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--backend=phpstan', '--phpstan-config=phpstan.neon', '--out=' . $map]);
        self::assertSame(0, $build['exit'], $build['output']);
        file_put_contents($this->root . '/included.neon', "parameters:\n    treatPhpDocTypesAsCertain: false\n");

        $refresh = $this->runApp(['agent-map', 'refresh', '--root=' . $this->root, '--backend=existing', '--phpstan-config=phpstan.neon', '--index=' . $map]);

        self::assertSame(0, $refresh['exit'], $refresh['output']);
        self::assertStringNotContainsString('Index is up to date', $refresh['output']);
    }

    /**
     * @return list<string>
     */
    private function callerTargets(AgentMapIndex $index): array
    {
        foreach ($index->relations as $relation) {
            if ($relation->kind !== 'calls' || $relation->sourceId !== 'method:Demo\\Caller::call') {
                continue;
            }

            return $relation->targetIds;
        }

        throw new RuntimeException('Caller relation missing from semantic map.');
    }

    private function hasClass(AgentMapIndex $index, string $fqn): bool
    {
        foreach ($index->files as $file) {
            foreach ($file->symbols as $symbol) {
                if ($symbol->kind === 'class' && $symbol->fqn === $fqn) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A deletion invalidates dependents too. The structural fast path that skips
     * the builder for a pure removal must therefore not apply to a PHPStan-backed
     * index, or a caller keeps a resolved target that no longer exists.
     */
    public function testDeletingAFileStillReresolvesDependentsOnAPhpStanMap(): void
    {
        $map = $this->root . '/deletion-map.json';
        file_put_contents($this->root . '/src/Helper.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Helper\n{\n    public static function run(): string\n    {\n        return 'a';\n    }\n}\n");
        file_put_contents($this->root . '/src/HelperCaller.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class HelperCaller\n{\n    public function go(): string\n    {\n        return Helper::run();\n    }\n}\n");

        $build = $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $map, '--backend=phpstan']);
        self::assertSame(0, $build['exit'], $build['output']);
        $relFile = MapArtifactPaths::relationsFileFor($map);
        self::assertStringContainsString('Demo\\\\Helper::run', (string) file_get_contents($relFile));

        unlink($this->root . '/src/Helper.php');
        $refresh = $this->runApp(['agent-map', 'refresh', '--root=' . $this->root, '--index=' . $map, '--out=' . $map, '--backend=phpstan']);

        self::assertSame(0, $refresh['exit'], $refresh['output']);
        self::assertStringNotContainsString(
            'Demo\\\\Helper::run',
            (string) file_get_contents($relFile),
            'a PHPStan-backed refresh must drop relations that resolved to the deleted declaration',
        );
    }

    /**
     * @param list<string> $argv
     * @return array{exit: int, output: string}
     */
    private function runApp(array $argv): array
    {
        ob_start();
        $exit = (new AgentMapApplication())->run($argv);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    private function writeChild(string $parent): void
    {
        file_put_contents($this->root . '/src/Child.php', <<<PHP
<?php

declare(strict_types=1);

namespace Demo;

final class Child extends {$parent}
{
}
PHP);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
