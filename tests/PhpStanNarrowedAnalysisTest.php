<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;

/**
 * A narrowed semantic build analyses only the map scope. Code outside it is still needed for type resolution: a
 * project configuration's own paths are scanned, Composer-autoloadable classes resolve through the project's
 * autoload metadata, and anything else needs --scan. A class that resolves through none of these is never dropped
 * silently: PHPStan's finding for it stays in the map as a diagnostic.
 */
final class PhpStanNarrowedAnalysisTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Semantic analysis needs phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-narrowed-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/App.php', "<?php\n\nnamespace App;\n\nuse Ext\\Tool;\n\nfinal class App\n{\n    public function run(): int\n    {\n        return Tool::make();\n    }\n}\n");
        // Undefined variable: PHPStan reports it for this file only if it analyses the file.
        $this->write('ext/Tool.php', "<?php\n\nnamespace Ext;\n\nfinal class Tool\n{\n    public static function make(): int\n    {\n        return \$undefinedOutsideTheMap;\n    }\n}\n");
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

    public function testAProjectConfigPathOutsideTheMapScopeIsScannedButNotAnalysed(): void
    {
        $this->write('project.neon', "parameters:\n    level: 5\n    paths:\n        - src\n        - ext\n");

        $index = (new AgentMapBuilder())->build($this->root, ['src'], [], $this->root . '/project.neon');

        self::assertSame(['method:Ext\\Tool::make'], $this->callTargets($index), 'the scanned config path still resolves types');
        self::assertSame([], $this->diagnosticsMentioning($index, 'ext/Tool.php'), 'ext/ was analysed although it is outside the map scope');
    }

    public function testAConfigPathEnclosingTheMapScopeStillResolvesItsSiblings(): void
    {
        mkdir($this->root . '/src/Sub', 0o775, true);
        rename($this->root . '/src/App.php', $this->root . '/src/Sub/App.php');
        $this->write('src/Other/Tool.php', "<?php\n\nnamespace Ext;\n\nfinal class Tool\n{\n    public static function make(): int\n    {\n        return \$undefinedOutsideTheMap;\n    }\n}\n");
        unlink($this->root . '/ext/Tool.php');
        $this->write('project.neon', "parameters:\n    level: 5\n    paths:\n        - src\n");

        $index = (new AgentMapBuilder())->build($this->root, ['src/Sub'], [], $this->root . '/project.neon');

        self::assertSame(['method:Ext\\Tool::make'], $this->callTargets($index));
        self::assertSame([], $this->diagnosticsMentioning($index, 'src/Other/Tool.php'));
    }

    public function testAComposerAutoloadableClassOutsideTheMapScopeResolvesWithoutScan(): void
    {
        // PHPStan reads Composer autoloading from the project it is installed in: in a consumer that is the consumer
        // itself, here it is agent-map. Neither the project configuration nor --scan names that class.
        $this->write('src/Paths.php', "<?php\n\nnamespace App;\n\nfinal class Paths\n{\n    public function clean(): string\n    {\n        return \\voku\\AgentMap\\IO\\FilesystemPath::normalize('a//b');\n    }\n}\n");
        unlink($this->root . '/src/App.php');
        $this->write('project.neon', "parameters:\n    level: 5\n    paths:\n        - src\n");

        $index = (new AgentMapBuilder())->build($this->root, ['src'], [], $this->root . '/project.neon');

        self::assertSame(['method:voku\\AgentMap\\IO\\FilesystemPath::normalize'], $this->callTargets($index));
        self::assertSame([], $this->diagnosticsMentioning($index, 'FilesystemPath'));
    }

    public function testANonAutoloadableClassOutsideTheMapScopeIsReportedWithoutScanAndResolvedWithIt(): void
    {
        $unresolved = (new AgentMapBuilder())->build($this->root, ['src'], []);

        self::assertNotContains('method:Ext\\Tool::make', $this->callTargets($unresolved));
        self::assertNotSame([], $this->diagnosticsMentioning($unresolved, 'Ext\\Tool'), 'an unresolvable class must surface as a diagnostic, not disappear');

        $scanned = (new AgentMapBuilder())->build($this->root, ['src'], [], scanPaths: ['ext']);

        self::assertSame(['method:Ext\\Tool::make'], $this->callTargets($scanned));
        self::assertSame([], $this->diagnosticsMentioning($scanned, 'Ext\\Tool'));
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $content);
    }

    /** @return list<string> */
    private function callTargets(AgentMapIndex $index): array
    {
        $targets = [];
        foreach ($index->relations as $relation) {
            if ($relation->kind === 'calls') {
                $targets[] = $relation->targetIds[0];
            }
        }
        sort($targets);

        return $targets;
    }

    /** @return list<string> */
    private function diagnosticsMentioning(AgentMapIndex $index, string $needle): array
    {
        $messages = [];
        foreach ($index->diagnostics as $diagnostic) {
            if (str_contains($diagnostic->message, $needle) || str_contains((string) $diagnostic->file, $needle)) {
                $messages[] = $diagnostic->message;
            }
        }

        return $messages;
    }
}
