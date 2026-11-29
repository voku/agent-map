<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;

/**
 * PHPStan turns a literal backslash in a POSIX path into a directory
 * separator, so a semantic build of such a project must refuse with the
 * limitation instead of failing on a missing export (#216).
 */
final class PhpStanBackslashPathTest extends TestCase
{
    private string $base;
    private string $root;

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('A backslash is a directory separator on Windows.');
        }
        $this->base = sys_get_temp_dir() . '/agent-map-backslash-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/literal\\backslash';
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Example.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Example\n{\n}\n");
    }

    protected function tearDown(): void
    {
        if (!isset($this->base) || !is_dir($this->base)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->base, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->base);
    }

    public function testPhpStanRefusesARootWithALiteralBackslashAndNamesTheStructuralOption(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('phpstan/phpstan is not installed.');
        }

        try {
            (new PhpStanSemanticAnalyzer())->analyse($this->root, ['src/Example.php'], analyseDirectories: ['src']);
            self::fail('A backslash root must not reach PHPStan.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot address a path that contains a literal backslash', $exception->getMessage());
            self::assertStringContainsString($this->root, $exception->getMessage());
            self::assertStringContainsString('--backend=structural', $exception->getMessage());
            self::assertStringNotContainsString('semantic export was not created', $exception->getMessage());
        }
    }
}
