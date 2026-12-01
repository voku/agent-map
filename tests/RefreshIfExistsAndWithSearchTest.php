<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Search\SearchIndexStore;

final class RefreshIfExistsAndWithSearchTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-refresh-opts-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/src/Sample.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Sample\n{\n    public function alpha(): string\n    {\n        return 'alpha';\n    }\n}\n",
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testIfExistsSkipsMissingIndexWithoutBuildingAndRefreshesExisting(): void
    {
        $index = $this->root . '/.agent-map/php-symbols.json';

        [$exit, $stdout, $stderr] = $this->runCli([
            'refresh', '--root=' . $this->root, '--index=' . $index, '--if-exists', '--with-search',
        ]);
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('Index is absent', $stdout);
        self::assertFileDoesNotExist($index);

        [$buildExit, , $buildStderr] = $this->runCli([
            'build', '--root=' . $this->root, '--paths=src', '--out=' . $index, '--backend=structural',
        ]);
        self::assertSame(0, $buildExit, $buildStderr);

        file_put_contents(
            $this->root . '/src/Sample.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Sample\n{\n    public function beta(): string\n    {\n        return 'beta';\n    }\n}\n",
        );

        [$refreshExit, $refreshStdout, $refreshStderr] = $this->runCli([
            'refresh', '--root=' . $this->root, '--index=' . $index, '--backend=existing', '--if-exists', '--with-search',
        ]);
        self::assertSame(0, $refreshExit, $refreshStderr);
        self::assertStringContainsString('Refreshed 1 changed', $refreshStdout);
        self::assertStringContainsString('beta', (string) file_get_contents($index));
        self::assertStringContainsString('simple-php-code-parser+structural-only', (string) file_get_contents($index));
        self::assertFileDoesNotExist($this->root . '/.agent-map/search.sqlite');
    }

    public function testWithSearchReconcilesExistingCustomSearchDatabaseAndVectors(): void
    {
        if (!SearchIndexStore::supportsFts5()) {
            self::markTestSkipped('SQLite FTS5 required.');
        }

        $index = $this->root . '/custom/map.json';
        $database = $this->root . '/elsewhere/search.sqlite';

        [$buildExit, , $buildStderr] = $this->runCli([
            'build', '--root=' . $this->root, '--paths=src', '--out=' . $index, '--backend=structural',
        ]);
        self::assertSame(0, $buildExit, $buildStderr);

        [$searchBuildExit, , $searchBuildStderr] = $this->runCli([
            'search-index', 'build', '--root=' . $this->root, '--index=' . $index, '--database=' . $database,
        ]);
        self::assertSame(0, $searchBuildExit, $searchBuildStderr);

        file_put_contents(
            $this->root . '/src/Extra.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Extra\n{\n    public function uniqueTokenGamma(): void\n    {\n    }\n}\n",
        );

        [$refreshExit, $refreshStdout, $refreshStderr] = $this->runCli([
            'refresh', '--root=' . $this->root, '--index=' . $index, '--database=' . $database, '--backend=structural', '--with-search',
        ]);
        self::assertSame(0, $refreshExit, $refreshStderr);
        self::assertStringContainsString('Search index reconciled:', $refreshStdout);

        [$doctorExit, $doctorStdout, $doctorStderr] = $this->runCli([
            'search-index', 'doctor', '--root=' . $this->root, '--index=' . $index, '--database=' . $database,
        ]);
        self::assertSame(0, $doctorExit, $doctorStderr . $doctorStdout);

        $store = new SearchIndexStore($database);
        $hits = $store->searchLexical('uniqueTokenGamma', 5);
        self::assertNotSame([], $hits);
        self::assertSame('src/Extra.php', $hits[0]['file_path']);

        if ($store->enableVectorSupport() && $store->vectorCount() > 0) {
            $provider = $store->semanticProvider();
            self::assertNotNull($provider);
            $semanticHits = $store->searchSemantic($provider->embedQuery('uniqueTokenGamma'), $provider->model(), 5);
            self::assertNotSame([], $semanticHits);
            self::assertSame('src/Extra.php', $semanticHits[0]['file_path']);
        }
    }

    public function testBinPreservesHigherMemoryLimitAndRaisesLowMemoryLimit(): void
    {
        $bin = dirname(__DIR__) . '/bin/agent-map';

        [$highExit, $highOut, $highErr] = $this->runPhp(['-d', 'memory_limit=8G', $bin, 'help']);
        self::assertSame(0, $highExit, $highErr);
        self::assertStringContainsString('agent-map', $highOut);

        [$lowExit, $lowOut, $lowErr] = $this->runPhp(['-d', 'memory_limit=256M', $bin, 'help']);
        self::assertSame(0, $lowExit, $lowErr);
        self::assertStringContainsString('agent-map', $lowOut);

        // Verify the exact ini value after bin/agent-map's floor logic runs.
        $check = <<<'PHP'
        $code = (string) file_get_contents($argv[1]);
        $code = preg_replace('/^#!.*\n/', '', $code);
        $code = preg_replace('/^<\?php\s*/', '', (string) $code);
        $code = preg_replace('/^declare\(strict_types=1\);\s*/', '', (string) $code);
        $code = str_replace('__DIR__', var_export(dirname($argv[1]), true), (string) $code);
        $code = preg_replace('/exit\(\(new CliApplication\(\)\)->run\(\$argv\)\);\s*$/', '', $code);
        eval((string) $code);
        echo ini_get('memory_limit');
        PHP;

        [$checkHighExit, $checkHighOut, $checkHighErr] = $this->runPhp(['-d', 'memory_limit=8G', '-r', $check, $bin]);
        self::assertSame(0, $checkHighExit, $checkHighErr);
        self::assertSame('8G', trim($checkHighOut));

        [$checkLowExit, $checkLowOut, $checkLowErr] = $this->runPhp(['-d', 'memory_limit=256M', '-r', $check, $bin]);
        self::assertSame(0, $checkLowExit, $checkLowErr);
        self::assertSame('4G', trim($checkLowOut));
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runCli(array $arguments): array
    {
        return $this->runPhp(['-d', 'xdebug.mode=off', dirname(__DIR__) . '/bin/agent-map', ...$arguments]);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runPhp(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to launch PHP.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [$exit, (string) $stdout, (string) $stderr];
    }
}
