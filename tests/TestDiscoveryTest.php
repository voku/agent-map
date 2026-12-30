<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Cli\CliApplication;
use voku\AgentMap\Discovery\TestDiscovery;
use voku\AgentMap\Index\AgentMapBuilder;

final class TestDiscoveryTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/agent-map-test-discovery-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0o775, true);
        mkdir($this->tempDir . '/tests', 0o775, true);

        file_put_contents($this->tempDir . '/src/OrderService.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo;

        final class OrderService
        {
            public function process(): void
            {
            }

            public function cancel(): void
            {
            }
        }
        PHP);

        file_put_contents($this->tempDir . '/tests/OrderServiceTest.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Tests;

        use Demo\OrderService;

        final class OrderServiceTest
        {
            public function testProcessWorks(): void
            {
                $service = new OrderService();
                $service->process();
            }
        }
        PHP);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempDir);
    }

    public function testDiscoverByExactMethod(): void
    {
        $builder = new AgentMapBuilder();
        $map = $builder->build($this->tempDir, ['src', 'tests'], []);

        $discovery = new TestDiscovery();
        $report = $discovery->discover($map, 'Demo\OrderService::process');

        self::assertSame('symbol', $report->targetKind);
        self::assertCount(1, $report->targets);
        self::assertSame('Demo\OrderService::process', $report->targets[0]['symbol']);

        // Check direct callers
        self::assertNotEmpty($report->testCalls);
        self::assertSame('Demo\Tests\OrderServiceTest::testProcessWorks', $report->testCalls[0]['test_symbol']);
        self::assertSame('tests/OrderServiceTest.php', $report->testCalls[0]['test_file']);

        // Check companion test files
        self::assertNotEmpty($report->companionTestFiles);
        self::assertSame('tests/OrderServiceTest.php', $report->companionTestFiles[0]['path']);

        // Check suggested commands
        self::assertNotEmpty($report->suggestedTestCommands);
        self::assertStringContainsString('phpunit', $report->suggestedTestCommands[0]);

        $arr = $report->toArray();
        self::assertTrue($arr['tested']);
        self::assertSame(1, $arr['direct_test_count']);
    }

    public function testATestThatCallsAFunctionIsFound(): void
    {
        file_put_contents($this->tempDir . '/src/functions.php', "<?php\n\nnamespace Demo;\n\nfunction total(): int\n{\n    return 1;\n}\n");
        file_put_contents($this->tempDir . '/tests/TotalTest.php', "<?php\n\nnamespace Demo\\Tests;\n\nuse function Demo\\total;\n\nfinal class TotalTest\n{\n    public function testTotal(): void\n    {\n        total();\n    }\n}\n");
        $map = (new AgentMapBuilder())->build($this->tempDir, ['src', 'tests'], []);

        $calls = (new TestDiscovery())->discover($map, 'Demo\total')->testCalls;

        self::assertSame(['Demo\Tests\TotalTest::testTotal'], array_column($calls, 'test_symbol'));
        self::assertSame(['Demo\total'], array_column($calls, 'target_symbol'));
    }

    /** `--filter` with a provider or a helper runs no test, and up to version 11 PHPUnit still exits 0. */
    public function testSuggestsAFilterOnlyForMethodsThatPhpUnitRuns(): void
    {
        file_put_contents($this->tempDir . '/tests/ProcessesOrders.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Tests;

        use Demo\OrderService;

        trait ProcessesOrders
        {
            public function testInTrait(): void
            {
                (new OrderService())->process();
            }

            protected function testHelperInTrait(): void
            {
                (new OrderService())->process();
            }
        }
        PHP);
        file_put_contents($this->tempDir . '/tests/OrderTests.php', "<?php\n\nnamespace Demo\\Tests;\n\ntrait OrderTests\n{\n    use ProcessesOrders;\n}\n");
        file_put_contents($this->tempDir . '/tests/OrderServiceTest.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Tests;

        use Demo\OrderService;
        use PHPUnit\Framework\Attributes\DataProvider;
        use PHPUnit\Framework\Attributes\Test;
        use PHPUnit\Framework\TestCase;

        final class OrderServiceTest extends TestCase
        {
            use OrderTests;

            /** @testdox This provider is no test. */
            public static function orderProvider(): iterable
            {
                yield [static fn () => (new OrderService())->process()];
            }

            #[DataProvider('orderProvider')]
            public function testNamed(callable $order): void
            {
                (new OrderService())->process();
            }

            #[Test]
            public function markedWithAttribute(): void
            {
                (new OrderService())->process();
            }

            /**
             * @test
             */
            #[DataProvider('orderProvider')]
            public function markedInDocComment(callable $order): void
            {
                (new OrderService())->process();
            }

            private function testHelper(): void
            {
                (new OrderService())->process();
            }
        }
        PHP);
        $map = (new AgentMapBuilder())->build($this->tempDir, ['src', 'tests'], []);

        $report = (new TestDiscovery())->discover($map, 'Demo\OrderService::process');

        foreach (['orderProvider', 'testHelper', 'testHelperInTrait', 'markedInDocComment'] as $caller) {
            self::assertContains('Demo\Tests\OrderServiceTest::' . $caller, array_column($report->testCalls, 'test_symbol'));
        }
        $commands = $report->suggestedTestCommands;
        sort($commands, SORT_STRING);
        self::assertSame([
            'vendor/bin/phpunit tests/OrderServiceTest.php',
            'vendor/bin/phpunit tests/OrderServiceTest.php --filter markedWithAttribute',
            'vendor/bin/phpunit tests/OrderServiceTest.php --filter testInTrait',
            'vendor/bin/phpunit tests/OrderServiceTest.php --filter testNamed',
        ], $commands);
    }

    /** The commands run as real processes, because PHPUnit up to version 11 exits 0 with "No tests executed!". */
    public function testEverySuggestedCommandRunsATest(): void
    {
        file_put_contents($this->tempDir . '/tests/ProcessesOrders.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Tests;

        use Demo\OrderService;

        trait ProcessesOrders
        {
            public function testInTrait(): void
            {
                self::assertNull((new OrderService())->process());
            }
        }
        PHP);
        file_put_contents($this->tempDir . '/tests/OrderServiceTest.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo\Tests;

        use Demo\OrderService;
        use PHPUnit\Framework\Attributes\DataProvider;
        use PHPUnit\Framework\Attributes\Test;
        use PHPUnit\Framework\TestCase;

        require_once __DIR__ . '/../src/OrderService.php';
        require_once __DIR__ . '/ProcessesOrders.php';

        final class OrderServiceTest extends TestCase
        {
            use ProcessesOrders;

            public static function orderProvider(): iterable
            {
                yield [(new OrderService())->process()];
            }

            #[DataProvider('orderProvider')]
            public function testNamed(mixed $result): void
            {
                self::assertSame($result, (new OrderService())->process());
            }

            #[Test]
            public function markedWithAttribute(): void
            {
                $this->processOrder();
                self::assertNull((new OrderService())->process());
            }

            /** @test */
            public function markedInDocComment(): void
            {
                self::assertNull((new OrderService())->process());
            }

            private function processOrder(): void
            {
                (new OrderService())->process();
            }
        }
        PHP);
        $map = (new AgentMapBuilder())->build($this->tempDir, ['src', 'tests'], []);

        $report = (new TestDiscovery())->discover($map, 'Demo\OrderService::process');

        self::assertCount(6, array_unique(array_column($report->testCalls, 'test_symbol')));
        self::assertNotEmpty($report->suggestedTestCommands);
        foreach ($report->suggestedTestCommands as $command) {
            self::assertGreaterThan(0, $this->executedTests($command), $command);
        }
        // The check sees a command that runs no test.
        self::assertSame(0, $this->executedTests('vendor/bin/phpunit tests/OrderServiceTest.php --filter orderProvider'));
    }

    public function testDiscoverByClass(): void
    {
        $builder = new AgentMapBuilder();
        $map = $builder->build($this->tempDir, ['src', 'tests'], []);

        $discovery = new TestDiscovery();
        $report = $discovery->discover($map, 'Demo\OrderService');

        self::assertSame('symbol', $report->targetKind);
        self::assertNotEmpty($report->targets);
        self::assertNotEmpty($report->testCalls);
        self::assertNotEmpty($report->companionTestFiles);
    }

    public function testDiscoverByFilePath(): void
    {
        $builder = new AgentMapBuilder();
        $map = $builder->build($this->tempDir, ['src', 'tests'], []);

        $discovery = new TestDiscovery();
        $report = $discovery->discover($map, 'src/OrderService.php');

        self::assertSame('file', $report->targetKind);
        self::assertNotEmpty($report->targets);
        self::assertNotEmpty($report->companionTestFiles);
    }

    public function testCliRoutingAndFormats(): void
    {
        $builder = new AgentMapBuilder();
        $indexFile = $this->tempDir . '/index.json';
        $map = $builder->build($this->tempDir, ['src', 'tests'], []);
        file_put_contents($indexFile, json_encode($map->toArray(), JSON_THROW_ON_ERROR));

        $cli = new CliApplication($this->tempDir);

        // Test text format
        ob_start();
        $status = $cli->run(['agent-map', 'tests', 'Demo\OrderService::process', '--index=' . $indexFile]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $status);
        self::assertStringContainsString('Test Discovery: Demo\OrderService::process', $output);
        self::assertStringContainsString('Direct Test Callers:', $output);
        self::assertStringContainsString('Demo\Tests\OrderServiceTest::testProcessWorks', $output);

        // Test markdown format
        ob_start();
        $status = $cli->run(['agent-map', 'tests', 'Demo\OrderService::process', '--index=' . $indexFile, '--format=markdown']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $status);
        self::assertStringContainsString('# Test Discovery: `Demo\OrderService::process`', $output);
        self::assertStringContainsString('## Direct Test Callers', $output);

        // Test json format
        ob_start();
        $status = $cli->run(['agent-map', 'tests', 'Demo\OrderService::process', '--index=' . $indexFile, '--format=json']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $status);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['tested']);
    }

    /** Runs a suggested command with the PHPUnit of this repository and reads the number of tests from its output. */
    private function executedTests(string $command): int
    {
        self::assertStringStartsWith('vendor/bin/phpunit ', $command);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/vendor/bin/phpunit', ...array_slice(explode(' ', $command), 1)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tempDir,
        );
        if (!is_resource($process)) {
            self::fail('Unable to start PHPUnit.');
        }
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        if (str_contains($output, 'No tests executed!')) {
            return 0;
        }
        if (preg_match('/^(?:OK \(|Tests: )(\d+)/m', $output, $match) !== 1) {
            self::fail('PHPUnit printed no number of tests: ' . $output);
        }

        return (int) $match[1];
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->deleteDirectory($full);
            } else {
                unlink($full);
            }
        }

        rmdir($path);
    }
}
