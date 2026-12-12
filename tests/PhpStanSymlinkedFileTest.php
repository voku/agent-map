<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;

/**
 * The structural index stores a symlinked file under its resolved path, while PHPStan reports it under the path it
 * traversed. Its semantic facts must still attach to the indexed file (agent-map#249).
 */
final class PhpStanSymlinkedFileTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Semantic analysis needs phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-symlink-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/other', 0o775, true);
        file_put_contents($this->root . '/src/Helper.php', "<?php\n\nnamespace S;\n\nfinal class Helper\n{\n    public static function n(): int\n    {\n        return 1;\n    }\n}\n");
        file_put_contents($this->root . '/other/Real.php', "<?php\n\nnamespace S;\n\nfinal class Real\n{\n    public function go(): int\n    {\n        return Helper::n();\n    }\n}\n\nHelper::n();\n");
        if (!@symlink('../other/Real.php', $this->root . '/src/Linked.php')) {
            self::markTestSkipped('The filesystem does not support symlinks.');
        }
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
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testACallInASymlinkedFileIsRecordedForItsIndexedPath(): void
    {
        $index = (new AgentMapBuilder())->build($this->root, ['src'], []);

        $calls = [];
        foreach ($index->relations as $relation) {
            if ($relation->kind === 'calls') {
                $calls[] = [$relation->file, $relation->sourceId, $relation->targetIds[0]];
            }
        }

        sort($calls);
        self::assertSame([
            ['other/Real.php', 'file:other/Real.php', 'method:S\\Helper::n'],
            ['other/Real.php', 'method:S\\Real::go', 'method:S\\Helper::n'],
        ], $calls, 'a top-level call is owned by the indexed file id, not the symlink path');
        self::assertSame([], $this->conflicts($index));
    }

    /** @return list<string> */
    private function conflicts(AgentMapIndex $index): array
    {
        $conflicts = [];
        foreach ($index->diagnostics as $diagnostic) {
            if ($diagnostic->kind === 'symbol_conflict') {
                $conflicts[] = (string) $diagnostic->file . ': ' . $diagnostic->message;
            }
        }

        return $conflicts;
    }
}
