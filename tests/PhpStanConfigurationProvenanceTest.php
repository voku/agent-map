<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Extract\TypeScriptSymbolExtractor;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationException;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationService;
use voku\AgentMap\Prepare\MapWatcher;

/**
 * A PHPStan map built with an explicit configuration records which file was selected, and a
 * refresh that omits it refuses with a typed recovery that names it (voku/agent-loop#1403).
 */
final class PhpStanConfigurationProvenanceTest extends TestCase
{
    private const string BOOTSTRAP_MARKER = 'bootstrap-ran';

    private string $root;

    private string $map;

    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('PHPStan configuration provenance requires phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-config-provenance-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/config', 0o775, true);
        $this->cleanup[] = $this->root;
        $this->writeSource('void');
        // The bootstrap file proves which runs executed the configuration.
        file_put_contents(
            $this->root . '/config/custom.neon',
            "parameters:\n    level: 1\n    paths: [../src]\n    bootstrapFiles:\n        - bootstrap.php\n",
        );
        file_put_contents(
            $this->root . '/config/bootstrap.php',
            "<?php\nfile_put_contents(dirname(__DIR__) . '/" . self::BOOTSTRAP_MARKER . "', 'x', FILE_APPEND);\n",
        );
        $this->map = $this->root . '/.agent-loop/map/php-symbols.json';
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $directory) {
            $this->removeDirectory($directory);
        }
    }

    public function testExplicitConfigurationInsideTheRootIsRecordedByRelativePath(): void
    {
        $this->build('config/custom.neon');

        $fingerprint = (new IndexReader())->read($this->map)->fingerprint;
        self::assertNotNull($fingerprint);
        self::assertSame('config/custom.neon', $fingerprint->phpStanConfigPath);
        self::assertSame('config/custom.neon', $fingerprint->toArray()['phpstan_config_path'] ?? null);
        self::assertSame(
            'sha256:' . hash_file('sha256', $this->root . '/config/custom.neon'),
            $fingerprint->phpStanConfigSha256,
        );
    }

    public function testAnAbsoluteConfigurationInsideTheRootIsRecordedRelativeToIt(): void
    {
        $this->build($this->root . '/config/custom.neon');

        self::assertSame(
            'config/custom.neon',
            (new IndexReader())->read($this->map)->fingerprint?->phpStanConfigPath,
        );
    }

    public function testDefaultAndStructuralMapsKeepTheirFingerprintShape(): void
    {
        $expectedKeys = ['phpstan_version', 'phpstan_reference', 'phpstan_config_sha256', 'composer_lock_sha256', 'source_digest', 'builder_digest', 'semantic_scope'];

        $this->build();
        $default = (string) file_get_contents($this->map);
        self::assertSame($expectedKeys, array_keys((new IndexReader())->read($this->map)->fingerprint?->toArray() ?? []));
        self::assertStringNotContainsString('phpstan_config_path', $default);

        $this->build(backend: 'structural');
        $structural = (string) file_get_contents($this->map);
        self::assertSame($expectedKeys, array_keys((new IndexReader())->read($this->map)->fingerprint?->toArray() ?? []));
        self::assertStringNotContainsString('phpstan_config_path', $structural);
    }

    public function testAConfigurationOutsideTheRootRecordsNoPath(): void
    {
        $outside = sys_get_temp_dir() . '/agent-map-config-outside-' . bin2hex(random_bytes(6));
        mkdir($outside, 0o775, true);
        $this->cleanup[] = $outside;
        file_put_contents($outside . '/outside.neon', "parameters:\n    level: 1\n");

        $this->build($outside . '/outside.neon');

        $fingerprint = (new IndexReader())->read($this->map)->fingerprint;
        self::assertNotNull($fingerprint);
        self::assertNull($fingerprint->phpStanConfigPath);
        self::assertSame('sha256:' . hash_file('sha256', $outside . '/outside.neon'), $fingerprint->phpStanConfigSha256);
        self::assertStringNotContainsString($outside, (string) file_get_contents($this->map));
    }

    public function testRefreshWithoutTheConfigurationRefusesWithARecoveryThatNamesTheRecordedPath(): void
    {
        $this->build('config/custom.neon');
        $this->writeSource('int');
        $before = $this->mapBytes();
        $expectedRecovery = 'agent-map refresh'
            . ' --root=' . $this->root
            . ' --index=' . $this->map
            . ' --out=' . $this->map
            . ' --format=json'
            . ' --backend=phpstan'
            . ' --phpstan-config=config/custom.neon';

        foreach (['refresh', 'prepare'] as $operation) {
            try {
                $service = new MapPreparationService();
                $operation === 'refresh'
                    ? $service->refresh($this->request('existing'))
                    : $service->prepare($this->request('auto'));
                self::fail($operation . ' must refuse a map whose configuration was not selected.');
            } catch (MapPreparationException $exception) {
                self::assertSame('phpstan_config_required', $exception->reason, $operation);
                self::assertSame($expectedRecovery, $exception->recoveryCommand, $operation);
                self::assertStringContainsString('config/custom.neon', $exception->getMessage(), $operation);
            }
            self::assertSame($before, $this->mapBytes(), $operation . ' must leave the map untouched');
        }
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'no configuration may execute');
    }

    public function testCliRefreshPrintsTheTypedRecovery(): void
    {
        $this->build('config/custom.neon');
        $this->writeSource('int');
        $before = $this->mapBytes();

        $refresh = $this->runBinary(['refresh', '--root=' . $this->root, '--index=' . $this->map, '--backend=existing', '--if-exists']);

        self::assertSame(1, $refresh['exit'], $refresh['stderr']);
        self::assertStringContainsString('config/custom.neon', $refresh['stderr']);
        self::assertStringContainsString(
            "\n  agent-map refresh --root=" . $this->root . ' --index=' . $this->map . ' --out=' . $this->map
            . ' --format=json --backend=phpstan --phpstan-config=config/custom.neon',
            $refresh['stderr'],
        );
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testAMapWithoutARecordedPathAsksForTheOriginalConfigurationExplicitly(): void
    {
        $this->build('config/custom.neon');
        $this->dropRecordedPath();
        $this->writeSource('int');
        $before = $this->mapBytes();

        try {
            (new MapPreparationService())->prepare($this->request('auto'));
            self::fail('A map without a recorded configuration path must still refuse.');
        } catch (MapPreparationException $exception) {
            self::assertSame('phpstan_config_required', $exception->reason);
            self::assertStringContainsString('does not record which configuration', $exception->getMessage());
            self::assertStringContainsString('select the original configuration explicitly', $exception->getMessage());
            self::assertStringStartsWith('agent-map refresh --root=', $exception->recoveryCommand);
            self::assertStringEndsWith(" --phpstan-config='<original-phpstan-config>'", $exception->recoveryCommand);
        }
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testTheRecoveryCommandRefreshesTheMapWithTheExplicitConfiguration(): void
    {
        $this->build('config/custom.neon');
        $this->writeSource('int');
        try {
            (new MapPreparationService())->prepare($this->request('auto'));
            self::fail('Expected the configuration refusal.');
        } catch (MapPreparationException $exception) {
            $recovery = $exception->recoveryCommand;
        }
        self::assertStringStartsWith('agent-map ', $recovery);

        $run = $this->runShell($recovery);
        $exit = $run['exit'];
        $stdout = $run['stdout'];
        $stderr = $run['stderr'];
        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertStringContainsString('Refreshed 1 changed', $stdout);
        $index = (new IndexReader())->read($this->map);
        self::assertSame([], $index->staleEntries());
        $fingerprint = $index->fingerprint;
        self::assertNotNull($fingerprint);
        self::assertSame(
            'sha256:' . hash_file('sha256', $this->root . '/config/custom.neon'),
            $fingerprint->phpStanConfigSha256,
        );
        self::assertSame('config/custom.neon', $fingerprint->phpStanConfigPath);
        self::assertFileExists($this->root . '/' . self::BOOTSTRAP_MARKER, 'the selected configuration ran');
    }

    public function testAfterTheRecoveryAPrepareWithoutTheConfigurationIsUpToDate(): void
    {
        $this->build('config/custom.neon');
        $this->writeSource('int');
        try {
            (new MapPreparationService())->prepare($this->request('auto'));
            self::fail('Expected the configuration refusal.');
        } catch (MapPreparationException $exception) {
            $recovery = $exception->recoveryCommand;
        }
        self::assertSame(0, $this->runShell($recovery)['exit']);
        @unlink($this->root . '/' . self::BOOTSTRAP_MARKER);
        $before = $this->mapBytes();

        foreach (['prepare', 'refresh'] as $operation) {
            $service = new MapPreparationService();
            $result = $operation === 'prepare'
                ? $service->prepare($this->request('auto'))
                : $service->refresh($this->request('existing'));

            self::assertFalse($result->mutated, $operation);
            self::assertStringStartsWith('Index is up to date', $result->message, $operation);
        }
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'confirming currentness executes nothing');
    }

    public function testAChangedRecordedConfigurationRefusesAndSaysItChanged(): void
    {
        $this->build('config/custom.neon');
        file_put_contents($this->root . '/config/custom.neon', "# edited\n", FILE_APPEND);
        $before = $this->mapBytes();

        try {
            (new MapPreparationService())->prepare($this->request('auto'));
            self::fail('A changed configuration must refuse.');
        } catch (MapPreparationException $exception) {
            self::assertSame('phpstan_config_required', $exception->reason);
            self::assertStringContainsString('config/custom.neon, which changed since the build', $exception->getMessage());
            self::assertStringEndsWith(' --phpstan-config=config/custom.neon', $exception->recoveryCommand);
        }
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testAChangedComposerLockRefusesWithoutTheConfiguration(): void
    {
        $this->build('config/custom.neon');
        file_put_contents($this->root . '/composer.lock', "{}\n");
        $before = $this->mapBytes();

        try {
            (new MapPreparationService())->prepare($this->request('auto'));
            self::fail('A changed composer.lock must refuse.');
        } catch (MapPreparationException $exception) {
            self::assertSame('phpstan_config_required', $exception->reason);
        }
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testAReadOfACurrentExplicitMapWithoutTheConfigurationKeepsTheMap(): void
    {
        $this->build('config/custom.neon');
        $before = $this->mapBytes();

        $scope = $this->runBinary(['scope', 'Demo\\A::run', '--root=' . $this->root, '--index=' . $this->map, '--format=json']);

        self::assertSame(0, $scope['exit'], $scope['stderr']);
        self::assertStringNotContainsString('Repairing', $scope['stderr']);
        self::assertStringContainsString('Demo\\\\A::run', $scope['stdout']);
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testAReadOfAStaleExplicitMapWithoutTheConfigurationRefusesWithoutWriting(): void
    {
        $this->build('config/custom.neon');
        $this->writeSource('int');
        $before = $this->mapBytes();

        $scope = $this->runBinary(['scope', 'Demo\\A::run', '--root=' . $this->root, '--index=' . $this->map, '--format=json']);

        self::assertSame(1, $scope['exit'], $scope['stderr']);
        self::assertStringContainsString('without --phpstan-config: the map was built with the PHPStan configuration config/custom.neon', $scope['stderr']);
        self::assertStringContainsString(
            "\n  agent-map refresh --root=" . $this->root . ' --index=' . $this->map . ' --out=' . $this->map
            . ' --format=json --backend=phpstan --phpstan-config=config/custom.neon',
            $scope['stderr'],
        );
        self::assertStringNotContainsString('Repairing', $scope['stderr']);
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testAReadWithTheConfigurationStillRepairsTheMap(): void
    {
        $this->build('config/custom.neon');
        $this->writeSource('int');

        $scope = $this->runBinary(['scope', 'Demo\\A::run', '--root=' . $this->root, '--index=' . $this->map, '--format=json', '--phpstan-config=config/custom.neon']);

        self::assertSame(0, $scope['exit'], $scope['stderr']);
        self::assertStringContainsString('Repairing 1 stale file(s)', $scope['stderr']);
        $index = (new IndexReader())->read($this->map);
        self::assertSame([], $index->staleEntries());
        $fingerprint = $index->fingerprint;
        self::assertNotNull($fingerprint);
        self::assertSame('sha256:' . hash_file('sha256', $this->root . '/config/custom.neon'), $fingerprint->phpStanConfigSha256);
        self::assertSame('config/custom.neon', $fingerprint->phpStanConfigPath);
        self::assertFileExists($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testAStalePolyglotExplicitMapNamesAOneStepBuildRecovery(): void
    {
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . '=' . $this->typeScriptPath());
        try {
            file_put_contents($this->root . '/src/b.ts', "export function b(): number {\n    return 1;\n}\n");
            $build = $this->runBinary([
                'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->map, '--format=json',
                '--languages=php,typescript', '--backend=phpstan', '--phpstan-config=config/custom.neon',
            ]);
            self::assertSame(0, $build['exit'], $build['stderr']);
            self::assertSame(
                'simple-php-code-parser+typescript-compiler+phpstan',
                (new IndexReader())->read($this->map)->backend,
            );
            @unlink($this->root . '/' . self::BOOTSTRAP_MARKER);
            $this->writeSource('int');
            $before = $this->mapBytes();

            $scope = $this->runBinary(['scope', 'Demo\\A::run', '--root=' . $this->root, '--index=' . $this->map, '--format=json']);

            self::assertSame(1, $scope['exit'], $scope['stderr']);
            self::assertSame($before, $this->mapBytes());
            self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
            if (preg_match('/^  (agent-map .+)$/m', $scope['stderr'], $match) !== 1) {
                self::fail('The refusal must print its recovery command: ' . $scope['stderr']);
            }
            $recovery = $match[1];
            self::assertStringStartsWith('agent-map build ', $recovery);
            self::assertStringContainsString(' --languages=php,typescript', $recovery);
            self::assertStringContainsString(' --backend=phpstan --phpstan-config=config/custom.neon', $recovery);

            $run = $this->runShell($recovery);

            self::assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
            $index = (new IndexReader())->read($this->map);
            self::assertSame('simple-php-code-parser+typescript-compiler+phpstan', $index->backend);
            self::assertSame([], $index->staleEntries());
            $fingerprint = $index->fingerprint;
            self::assertNotNull($fingerprint);
            self::assertSame('sha256:' . hash_file('sha256', $this->root . '/config/custom.neon'), $fingerprint->phpStanConfigSha256);
            self::assertSame('config/custom.neon', $fingerprint->phpStanConfigPath);
        } finally {
            putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV);
        }
    }

    public function testRefreshAndPrepareOfAStalePolyglotExplicitMapNameTheRecordedConfiguration(): void
    {
        putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . '=' . $this->typeScriptPath());
        try {
            file_put_contents($this->root . '/src/b.ts', "export function b(): number {\n    return 1;\n}\n");
            $build = $this->runBinary([
                'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->map, '--format=json',
                '--languages=php,typescript', '--backend=phpstan', '--phpstan-config=config/custom.neon',
            ]);
            self::assertSame(0, $build['exit'], $build['stderr']);
            $this->writeSource('int');
            $before = $this->mapBytes();

            $refresh = $this->runBinary(['refresh', '--root=' . $this->root, '--index=' . $this->map, '--format=json']);
            self::assertSame(1, $refresh['exit'], $refresh['stderr']);
            self::assertStringContainsString(' --backend=phpstan --phpstan-config=config/custom.neon', $refresh['stderr']);

            try {
                (new MapPreparationService())->prepare($this->request('existing'));
                self::fail('Expected the polyglot refusal.');
            } catch (MapPreparationException $exception) {
                self::assertSame('backend_mismatch', $exception->reason);
                self::assertStringStartsWith('agent-map build ', $exception->recoveryCommand);
                self::assertStringContainsString(' --languages=php,typescript', $exception->recoveryCommand);
                self::assertStringContainsString(' --backend=phpstan --phpstan-config=config/custom.neon', $exception->recoveryCommand);
            }
            self::assertSame($before, $this->mapBytes());

            unlink($this->root . '/config/custom.neon');
            try {
                (new MapPreparationService())->prepare($this->request('existing'));
                self::fail('Expected the polyglot refusal.');
            } catch (MapPreparationException $exception) {
                self::assertStringContainsString(" --phpstan-config='<original-phpstan-config>'", $exception->recoveryCommand);
            }
        } finally {
            putenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV);
        }
    }

    public function testWatchStartUpRefusalReportsTheSameReasonAndRecovery(): void
    {
        $this->build('config/custom.neon');
        // A watch refuses even a current map: every later change would be refused the same way.
        $before = $this->mapBytes();
        $this->watchOnce($before);
        $this->writeSource('int');
        $before = $this->mapBytes();
        try {
            (new MapPreparationService())->refresh($this->request('existing'));
            self::fail('Expected the configuration refusal.');
        } catch (MapPreparationException $refresh) {
        }

        $polls = 0;
        try {
            (new MapWatcher())->watch($this->request('existing'), 50, static function (): void {}, static function () use (&$polls): bool {
                ++$polls;

                return true;
            });
            self::fail('Watch must refuse before it starts polling.');
        } catch (MapPreparationException $watch) {
            self::assertSame('phpstan_config_required', $watch->reason);
            self::assertSame($refresh->recoveryCommand, $watch->recoveryCommand);
            self::assertSame($refresh->getMessage(), $watch->getMessage());
        }
        self::assertSame(0, $polls);

        $cli = $this->runBinary(['watch', '--root=' . $this->root, '--index=' . $this->map, '--backend=existing', '--interval=50']);
        self::assertSame(1, $cli['exit'], $cli['stderr']);
        self::assertStringNotContainsString('Watching', $cli['stderr']);
        self::assertStringContainsString(' --phpstan-config=config/custom.neon', $cli['stderr']);
        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    private function build(?string $configuration = null, string $backend = 'phpstan'): void
    {
        $arguments = ['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->map, '--format=json', '--backend=' . $backend];
        if ($configuration !== null) {
            $arguments[] = '--phpstan-config=' . $configuration;
        }
        ob_start();
        $exit = (new AgentMapApplication())->run($arguments);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        @unlink($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    private function watchOnce(string $before): void
    {
        try {
            (new MapWatcher())->watch($this->request('existing'), 50, static function (): void {}, static fn (): bool => true);
            self::fail('Watch must refuse a map whose configuration was not selected.');
        } catch (MapPreparationException $exception) {
            self::assertSame('phpstan_config_required', $exception->reason);
        }
        self::assertSame($before, $this->mapBytes());
    }

    /**
     * The compiler the polyglot test runs against, guarded like TypeScriptSupportTest: skipped
     * locally without Node or `npm ci`, failing where CI sets AGENT_MAP_REQUIRE_TYPESCRIPT=1.
     */
    private function typeScriptPath(): string
    {
        $output = [];
        $exit = 1;
        @exec('node --version 2>&1', $output, $exit);
        $path = dirname(__DIR__) . '/node_modules/typescript';
        $reason = $exit !== 0
            ? 'Node.js is not available on PATH.'
            : (is_file($path . '/package.json') ? null : 'The typescript npm package is missing at ' . $path . '; run `npm ci`.');
        if ($reason !== null) {
            if (getenv('AGENT_MAP_REQUIRE_TYPESCRIPT') === '1') {
                self::fail($reason . ' AGENT_MAP_REQUIRE_TYPESCRIPT=1 forbids skipping the TypeScript tests.');
            }
            self::markTestSkipped($reason);
        }

        return $path;
    }

    /** @param 'auto'|'existing' $backend */
    private function request(string $backend): MapPreparationRequest
    {
        return new MapPreparationRequest(
            root: $this->root,
            indexPath: $this->map,
            outputPath: $this->map,
            format: 'json',
            paths: ['.'],
            pathsProvided: false,
            scanPaths: [],
            scanPathsProvided: false,
            excludes: [],
            excludesProvided: false,
            backend: $backend,
            phpStanConfig: null,
            phpStanMemoryLimit: null,
            artifacts: MapArtifactPaths::forProject($this->root, '.agent-loop/map'),
            includeRelationsInResult: false,
        );
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runBinary(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/bin/agent-map', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Runs a printed `agent-map ...` command through a real shell, as a host would paste it.
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runShell(string $agentMapCommand): array
    {
        self::assertStringStartsWith('agent-map ', $agentMapCommand);
        $command = escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off ' . escapeshellarg(dirname(__DIR__) . '/bin/agent-map')
            . substr($agentMapCommand, strlen('agent-map'));
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** An index written before the path was recorded carries only the configuration hash. */
    private function dropRecordedPath(): void
    {
        $index = (new IndexReader())->readForRoot($this->map, $this->root);
        $fingerprint = $index->fingerprint;
        self::assertNotNull($fingerprint);
        $data = $fingerprint->toArray();
        unset($data['phpstan_config_path']);
        (new IndexWriter())->write(new AgentMapIndex(
            schemaVersion: $index->schemaVersion,
            root: $index->root,
            backend: $index->backend,
            files: $index->files,
            relations: $index->relations,
            diagnostics: $index->diagnostics,
            fingerprint: AnalysisFingerprint::fromArray($data),
            localBindings: $index->localBindings,
            localExits: $index->localExits,
        ), $this->map, 'json');
        self::assertStringNotContainsString('phpstan_config_path', $this->mapBytes());
    }

    private function mapBytes(): string
    {
        return (string) file_get_contents($this->map);
    }

    private function writeSource(string $returnType): void
    {
        file_put_contents(
            $this->root . '/src/A.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class A\n{\n    public function run(): {$returnType}\n    {\n"
            . ($returnType === 'void' ? '' : "        return 1;\n") . "    }\n}\n",
        );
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
