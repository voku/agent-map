<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Search\SearchIndexStore;

final class CliErgonomicsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-cli-ergonomics-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Alpha.php', $this->source('Alpha'));
        file_put_contents($this->root . '/src/Beta.php', $this->source('Beta'));
        file_put_contents($this->root . '/src/Gamma.php', $this->source('Gamma'));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testPerCommandHelpCoversCoreReadCommands(): void
    {
        foreach (['query', 'scope', 'context', 'callers', 'callees', 'search', 'changed', 'related', 'stale'] as $command) {
            $viaFlag = $this->cli(['agent-map', $command, '--help']);
            $viaHelp = $this->cli(['agent-map', 'help', $command]);

            self::assertSame(0, $viaFlag['exit'], $viaFlag['error'] . $viaFlag['output']);
            self::assertSame(0, $viaHelp['exit'], $viaHelp['error'] . $viaHelp['output']);
            self::assertSame($viaFlag['output'], $viaHelp['output'], $command);
            self::assertStringContainsString('Usage: agent-map ' . $command, $viaFlag['output']);
            self::assertStringContainsString('Example:', $viaFlag['output']);
            self::assertStringContainsString('Defaults:', $viaFlag['output']);
            self::assertStringContainsString('--index=.agent-map/php-symbols.json', $viaFlag['output']);
            self::assertStringNotContainsString('Architecture discovery:', $viaFlag['output']);
            self::assertDoesNotMatchRegularExpression('/Example:\n  agent-map ' . preg_quote($command, '/') . ' .*--index=/', $viaFlag['output']);
        }
    }

    public function testTopLevelHelpDocumentsDefaultsAndOmitsRedundantIndexFlags(): void
    {
        $help = $this->cli(['agent-map', '--help']);

        self::assertSame(0, $help['exit'], $help['error']);
        self::assertStringContainsString('Defaults:', $help['output']);
        self::assertStringContainsString('--root=.', $help['output']);
        self::assertStringContainsString('--paths=.', $help['output']);
        self::assertStringContainsString('--out/--index=.agent-map/php-symbols.json', $help['output']);
        self::assertStringContainsString('--database=.agent-map/search.sqlite', $help['output']);
        self::assertStringContainsString('--limit=20', $help['output']);
        self::assertStringContainsString('--base=main', $help['output']);
        self::assertStringContainsString('--json is an alias for --format=json', $help['output']);
        self::assertStringContainsString('agent-map query EvidenceValidator', $help['output']);
        self::assertStringNotContainsString('agent-map query EvidenceValidator --index=.agent-map/php-symbols.json', $help['output']);
        self::assertStringContainsString('Artifact paths:', $help['output']);
    }

    public function testHelpBuildStillDocumentsArtifactPathBase(): void
    {
        $help = $this->cli(['agent-map', 'help', 'build']);

        self::assertSame(0, $help['exit'], $help['error']);
        self::assertStringContainsString('Usage:', $help['output']);
        self::assertStringContainsString('agent-map build', $help['output']);
        self::assertStringContainsString(
            '--out, --index, and --database are relative to --root unless an absolute path is given.',
            $help['output'],
        );
        self::assertStringNotContainsString('Architecture discovery:', $help['output']);
    }

    public function testMissingIndexErrorIncludesBuildRecoveryHint(): void
    {
        $missing = $this->root . '/missing.json';
        $result = $this->cli(['agent-map', 'query', 'Alpha', '--index=' . $missing, '--root=' . $this->root]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Index file not found: ' . $missing, $result['error']);
        self::assertStringContainsString('agent-map build --root=' . $this->root . ' --out=' . $missing, $result['error']);
    }

    public function testEmbeddedInvocationUsesCommandPrefixAndConfiguredIndexPath(): void
    {
        $help = $this->embedded(['query', '--help']);
        self::assertSame(0, $help['exit'], $help['error']);
        self::assertStringContainsString('Usage: agent-loop map query', $help['output']);
        self::assertStringContainsString('--index=.agent-loop/map/php-symbols.json', $help['output']);
        self::assertStringContainsString('agent-loop map query EvidenceValidator', $help['output']);

        $overview = $this->embedded(['--help']);
        self::assertSame(0, $overview['exit'], $overview['error']);
        self::assertStringContainsString('agent-loop map help history', $overview['output']);
        self::assertStringContainsString('agent-loop map help rename-plan', $overview['output']);
        self::assertStringNotContainsString('agent-map help ', $overview['output']);

        $planHelp = $this->embedded(['help', 'rename-plan']);
        self::assertSame(0, $planHelp['exit'], $planHelp['error']);
        self::assertStringContainsString('Usage: agent-loop map rename-plan', $planHelp['output']);

        $missing = $this->embedded(['query', 'Alpha']);
        self::assertSame(1, $missing['exit']);
        self::assertStringContainsString('Index file not found:', $missing['error']);
        self::assertStringContainsString('.agent-loop/map/php-symbols.json', $missing['error']);
        self::assertStringContainsString('agent-loop map build --root=' . $this->root, $missing['error']);
        self::assertStringContainsString('.agent-loop/map/php-symbols.json', $missing['error']);
    }

    public function testQueryReportsFilesOmittedWhenLimitSlicesMatches(): void
    {
        $this->buildMap();

        $text = $this->cli(['agent-map', 'query', 'Demo', '--limit=1', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $text['exit'], $text['error']);
        self::assertStringContainsString('... 2 more not shown (limit 1); raise --limit to list them', $text['output']);

        $json = $this->cli(['agent-map', 'query', 'Demo', '--limit=1', '--json', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $json['exit'], $json['error']);
        $payload = json_decode($json['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(2, $payload['files_omitted']);
        self::assertSame(1, $payload['limit']);
        self::assertCount(1, $payload['files']);
    }

    public function testRelatedReportsPrimaryFilesOmittedWhenLimitSlicesMatches(): void
    {
        $this->buildMap();

        $json = $this->cli(['agent-map', 'related', 'Demo', '--limit=1', '--format=json', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $json['exit'], $json['error'] . $json['output']);
        $payload = json_decode($json['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(2, $payload['files_omitted']);
        self::assertSame(1, $payload['limit']);
        self::assertCount(1, $payload['primary']);

        $text = $this->cli(['agent-map', 'related', 'Demo', '--limit=1', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $text['exit'], $text['error'] . $text['output']);
        self::assertStringContainsString('... 2 more primary match(es) not shown (limit 1); raise --limit to list them', $text['output']);
    }

    public function testChangedReportsFilesOmittedAndKeepsEmptyExitStatus(): void
    {
        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'agent-map@example.test']);
        $this->git(['config', 'user.name', 'Agent Map']);
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'initial']);
        $this->buildMap();

        $empty = $this->cli(['agent-map', 'changed', '--index=' . $this->map(), '--root=' . $this->root, '--base=main']);
        self::assertSame(1, $empty['exit'], 'zero Git changes keep the documented empty-result exit');
        $help = $this->cli(['agent-map', 'changed', '--help']);
        self::assertStringContainsString('Exit 1 when Git reports zero changed PHP files', $help['output']);

        file_put_contents($this->root . '/src/Alpha.php', $this->source('Alpha') . "\n// changed\n");
        file_put_contents($this->root . '/src/Beta.php', $this->source('Beta') . "\n// changed\n");
        file_put_contents($this->root . '/src/Gamma.php', $this->source('Gamma') . "\n// changed\n");

        $json = $this->cli(['agent-map', 'changed', '--limit=1', '--format=json', '--index=' . $this->map(), '--root=' . $this->root, '--base=main']);
        self::assertSame(0, $json['exit'], $json['error'] . $json['output']);
        $payload = json_decode($json['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(2, $payload['files_omitted']);
        self::assertSame(1, $payload['limit']);
        self::assertCount(1, $payload['files']);
    }

    public function testSearchRejectsUndocumentedFormats(): void
    {
        $this->buildMap();

        foreach (['toon', 'markdown'] as $format) {
            $result = $this->cli(['agent-map', 'search', 'Alpha', '--format=' . $format, '--index=' . $this->map(), '--root=' . $this->root]);
            self::assertSame(1, $result['exit']);
            self::assertStringContainsString('Unknown format for search: ' . $format . '. Use text or json.', $result['error']);
        }
    }

    public function testStaleHonoursJsonFormat(): void
    {
        $this->buildMap();

        $fresh = $this->cli(['agent-map', 'stale', '--json', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $fresh['exit'], $fresh['error']);
        $payload = json_decode($fresh['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('stale', $payload['type']);
        self::assertTrue($payload['ok']);
        self::assertSame([], $payload['stale']);

        file_put_contents($this->root . '/src/Alpha.php', $this->source('Alpha') . "\n// stale\n");
        $stale = $this->cli(['agent-map', 'stale', '--format=json', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(1, $stale['exit'], $stale['error']);
        $stalePayload = json_decode($stale['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($stalePayload);
        self::assertFalse($stalePayload['ok']);
        self::assertSame('src/Alpha.php', $stalePayload['stale'][0]['path'] ?? null);

        $text = $this->cli(['agent-map', 'stale', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(1, $text['exit']);
        self::assertStringContainsString('STALE src/Alpha.php hash', $text['output']);

        $markdown = $this->cli(['agent-map', 'stale', '--format=markdown', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(1, $markdown['exit'], $markdown['error']);
        self::assertStringContainsString('## Stale indexed files', $markdown['output']);
        self::assertStringContainsString('- STALE src/Alpha.php hash', $markdown['output']);
        self::assertStringNotContainsString('"ok"', $markdown['output']);
    }

    public function testStaleWarningNamesConfiguredRootAndIndex(): void
    {
        $this->buildMap();
        file_put_contents($this->root . '/src/Alpha.php', $this->source('Alpha') . "\n// stale\n");

        $result = $this->cli(['agent-map', 'query', 'Alpha', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $result['exit'], $result['error'] . $result['output']);
        self::assertStringContainsString(
            'WARNING: index is stale. Renew it with agent-map refresh --backend=existing --root=' . $this->root . ' --index=' . $this->map() . ' --out=' . $this->map() . '.',
            $result['error'],
        );
    }

    public function testDiscoveryRecoveryHintsNameRootAndQuotePaths(): void
    {
        $missing = $this->cli(['agent-map', 'discover']);
        self::assertSame(1, $missing['exit']);
        self::assertStringContainsString('Index file not found:', $missing['error']);
        self::assertStringContainsString('agent-map build --root=' . $this->root, $missing['error']);

        $spaced = $this->root . '/my map.json';
        $quoted = $this->cli(['agent-map', 'discover', '--index=' . $spaced]);
        self::assertSame(1, $quoted['exit']);
        self::assertStringContainsString("--out='" . $spaced . "'", $quoted['error']);

        $impact = $this->cli(['agent-map', 'impact', 'Demo\\Alpha::run']);
        self::assertSame(1, $impact['exit']);
        self::assertStringContainsString('Index file not found:', $impact['error']);
        self::assertStringContainsString('agent-map build --root=' . $this->root, $impact['error']);
        self::assertStringNotContainsString('Unable to open index reader lock', $impact['error']);

        $this->buildMap();
        $json = $this->cli(['agent-map', 'discover', '--json', '--index=' . $this->map()]);
        self::assertSame(0, $json['exit'], $json['error'] . $json['output']);
        self::assertJson($json['output']);
    }

    public function testSearchJsonAliasStillWorksWhenIndexExists(): void
    {
        if (!SearchIndexStore::supportsFts5()) {
            self::markTestSkipped('This PHP build has no SQLite FTS5.');
        }
        $this->buildMap();
        $built = $this->cli(['agent-map', 'search-index', 'build', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $built['exit'], $built['error'] . $built['output']);

        $json = $this->cli(['agent-map', 'search', 'Alpha', '--json', '--index=' . $this->map(), '--root=' . $this->root]);
        self::assertSame(0, $json['exit'], $json['error']);
        self::assertJson($json['output']);
    }

    private function buildMap(): void
    {
        $built = $this->cli([
            'agent-map',
            'build',
            '--root=' . $this->root,
            '--paths=src',
            '--out=' . $this->map(),
            '--backend=structural',
        ]);
        self::assertSame(0, $built['exit'], $built['error'] . $built['output']);
    }

    private function map(): string
    {
        return $this->root . '/map.json';
    }

    /**
     * @param list<string> $argv
     * @return array{exit: int, output: string, error: string}
     */
    private function cli(array $argv): array
    {
        return $this->execute([PHP_BINARY, dirname(__DIR__) . '/bin/agent-map', ...array_slice($argv, 1)]);
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int, output: string, error: string}
     */
    private function embedded(array $arguments): array
    {
        $code = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$app = new \\voku\\AgentMap\\Cli\\CliApplication(projectRoot: ' . var_export($this->root, true)
            . ', mapRoot: ".agent-loop/map", commandPrefix: "agent-loop map");'
            . 'exit($app->run(' . var_export(['agent-loop', ...$arguments], true) . '));';

        return $this->execute([PHP_BINARY, '-r', $code]);
    }

    /**
     * @param list<string> $command
     * @return array{exit: int, output: string, error: string}
     */
    private function execute(array $command): array
    {
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start agent-map.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'output' => is_string($stdout) ? $stdout : '',
            'error' => is_string($stderr) ? $stderr : '',
        ];
    }

    /**
     * @param list<string> $args
     */
    private function git(array $args): void
    {
        $process = proc_open(['git', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start git.');
        }

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new RuntimeException(trim((string) $stderr) ?: 'git failed');
        }
    }

    private function source(string $class): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace Demo;

        final class {$class}
        {
        }
        PHP;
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
