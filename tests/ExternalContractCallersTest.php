<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;

/** A library calls the methods that implement its contracts. `callers` answered such a method with a bare "No matches". */
final class ExternalContractCallersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Override relations need phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-external-contract-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Bag.php', "<?php\n\nnamespace App;\n\ninterface Sized\n{\n    public function size(): int;\n}\n\nfinal class Bag implements \\Countable, Sized\n{\n    public function count(): int\n    {\n        return 0;\n    }\n\n    public function size(): int\n    {\n        return 0;\n    }\n}\n");
        $this->invoke(['build', '--paths=src']);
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

    public function testCallersNamesTheContractThatCodeOutsideTheMapCanCall(): void
    {
        [$exit, $text] = $this->invoke(['callers', 'App\Bag::count']);
        self::assertSame(1, $exit, 'the map still records no caller');
        self::assertStringEndsWith("No matches\n\nCode outside this map can call it through a method that it overrides or implements:\nmethod:Countable::count\n", $text);

        [, $json] = $this->invoke(['callers', 'App\Bag::count', '--format=json']);
        self::assertSame(['method:Countable::count'], json_decode($json, true, 512, JSON_THROW_ON_ERROR)['external_contracts']);
    }

    public function testAContractInTheMapIsNotExternal(): void
    {
        [, $text] = $this->invoke(['callers', 'App\Bag::size']);
        self::assertStringEndsWith("No matches\n", $text);

        [, $json] = $this->invoke(['callers', 'App\Bag::size', '--format=json']);
        self::assertSame([], json_decode($json, true, 512, JSON_THROW_ON_ERROR)['external_contracts']);
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function invoke(array $arguments): array
    {
        ob_start();
        try {
            $exit = (new AgentMapApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }
}
