<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;

/**
 * A project PHPStan configuration with its own `paths` makes PHPStan analyse files outside the map scope (NEON merges
 * the list into the overlay). Their types must still resolve, but the map must not record facts for files it does not
 * index: such a file has no source hash, so its relations could never be marked stale.
 */
final class PhpStanConfigScopeLeakTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('A project PHPStan configuration needs phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-scope-leak-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/lib', 0o775, true);
        file_put_contents($this->root . '/src/App.php', "<?php\n\nnamespace App;\n\nuse Lib\\Factory;\n\nfinal class App\n{\n    public function run(): int\n    {\n        return Factory::make()->go();\n    }\n}\n");
        file_put_contents($this->root . '/lib/Factory.php', "<?php\n\nnamespace Lib;\n\nfinal class Factory\n{\n    public static function make(): Helper\n    {\n        return new Helper();\n    }\n}\n");
        file_put_contents($this->root . '/lib/Helper.php', "<?php\n\nnamespace Lib;\n\nfinal class Helper\n{\n    public function go(): int\n    {\n        \$value = 2;\n\n        return \$value;\n    }\n}\n");
        file_put_contents($this->root . '/project.neon', "parameters:\n    level: 5\n    paths:\n        - src\n        - lib\n");
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testFactsFromConfigPathsOutsideTheMapScopeAreNotRecorded(): void
    {
        $index = (new AgentMapBuilder())->build($this->root, ['src'], [], $this->root . '/project.neon');

        self::assertSame(['src/App.php'], array_map(static fn ($file): string => $file->path, $index->files));

        $callTargets = [];
        foreach ($index->relations as $relation) {
            self::assertStringStartsWith('src/', $relation->file, $relation->kind . ' relation recorded for a file outside the map scope');
            if ($relation->kind === 'calls') {
                $callTargets[] = $relation->targetIds[0];
            }
        }
        sort($callTargets);
        self::assertSame(['method:Lib\\Factory::make', 'method:Lib\\Helper::go'], $callTargets, 'types declared in the config-only path still resolve');

        foreach ([...$index->localBindings, ...$index->localExits] as $local) {
            self::assertStringStartsWith('src/', $local->file);
        }
    }
}
