<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;

final class AgentMapApplicationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-app-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/src/EvidenceValidator.php', $this->source('EvidenceValidator'));
        file_put_contents($this->root . '/tests/EvidenceValidatorTest.php', $this->source('EvidenceValidatorTest', 'Demo\Tests'));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testSummaryStatsRelatedAndFormats(): void
    {
        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src,tests', '--out=' . $this->root . '/map.json']);

        $summary = $this->runApp(['agent-map', 'summary', '--index=' . $this->root . '/map.json']);
        self::assertStringContainsString('Agent Map Summary', $summary['output']);
        self::assertStringContainsString('Files indexed: 2', $summary['output']);

        $stats = $this->runApp(['agent-map', 'stats', '--index=' . $this->root . '/map.json']);
        self::assertStringContainsString('Methods:', $stats['output']);

        $related = $this->runApp(['agent-map', 'related', 'EvidenceValidator', '--index=' . $this->root . '/map.json', '--method-limit=1']);
        self::assertStringContainsString('Likely tests:', $related['output']);
        self::assertStringContainsString('tests/EvidenceValidatorTest.php', $related['output']);

        $json = $this->runApp(['agent-map', 'query', 'EvidenceValidator', '--index=' . $this->root . '/map.json', '--format=json']);
        self::assertJson($json['output']);

        $toon = $this->runApp(['agent-map', 'query', 'EvidenceValidator', '--index=' . $this->root . '/map.json', '--format=toon']);
        self::assertStringContainsString('query: EvidenceValidator', $toon['output']);
    }

    public function testCallersIncludesConcreteOverrideCallersForInterfaceTarget(): void
    {
        file_put_contents($this->root . '/src/Contracts.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

interface Contract
{
    public function run(): void;
}

final class Implementation implements Contract
{
    public function run(): void
    {
    }
}

final class Caller
{
    public function call(Implementation $implementation): void
    {
        $implementation->run();
    }
}
PHP);
        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->root . '/map.json']);

        $callers = $this->runApp(['agent-map', 'callers', 'Demo\Contract::run', '--index=' . $this->root . '/map.json']);

        self::assertSame(0, $callers['exit']);
        self::assertStringContainsString('method:Demo\Caller::call', $callers['output']);
    }

    public function testCallersReportHowManyRelationsTheLimitLeftOut(): void
    {
        file_put_contents($this->root . '/src/Callers.php', <<<'PHP'
<?php
namespace Demo;

final class Target
{
    public function run(): void
    {
    }
}

final class FirstCaller
{
    public function call(Target $target): void
    {
        $target->run();
    }
}

final class SecondCaller
{
    public function call(Target $target): void
    {
        $target->run();
    }
}

final class ThirdCaller
{
    public function call(Target $target): void
    {
        $target->run();
    }
}
PHP);
        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->root . '/map.json']);

        $limited = $this->runApp(['agent-map', 'callers', 'Demo\Target::run', '--limit=2', '--index=' . $this->root . '/map.json']);
        self::assertSame(0, $limited['exit'], $limited['output']);
        self::assertSame(2, substr_count($limited['output'], '--calls--> method:Demo\Target::run'));
        self::assertStringContainsString('... 1 more not shown; raise --limit to list them', $limited['output']);

        $json = $this->runApp(['agent-map', 'callers', 'Demo\Target::run', '--limit=2', '--format=json', '--index=' . $this->root . '/map.json']);
        $payload = json_decode($json['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(1, $payload['relations_omitted']);
        self::assertSame(2, $payload['limit'], 'a JSON reader learns which cap omitted the rest');

        $complete = $this->runApp(['agent-map', 'callers', 'Demo\Target::run', '--index=' . $this->root . '/map.json']);
        self::assertSame(3, substr_count($complete['output'], '--calls--> method:Demo\Target::run'));
        self::assertStringNotContainsString('not shown', $complete['output']);
    }

    public function testCallersWithNoMatchesPrintsEmptyState(): void
    {
        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->root . '/map.json']);

        $callers = $this->runApp(['agent-map', 'callers', 'Demo\EvidenceValidator::run', '--index=' . $this->root . '/map.json']);

        self::assertSame(1, $callers['exit']);
        // Without PHPStan the auto backend builds a structural-only map, which records no call
        // edges; the empty state must then say so rather than claim there are no callers.
        self::assertStringContainsString(
            PhpStanSemanticAnalyzer::isAvailable() ? 'No matches' : 'No call edges: this map was built structural-only',
            $callers['output'],
        );
    }

    public function testChangedUsesGitDiffAgainstBase(): void
    {
        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'agent-map@example.test']);
        $this->git(['config', 'user.name', 'Agent Map']);
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'initial']);
        $this->git(['checkout', '-b', 'work']);
        file_put_contents($this->root . '/src/EvidenceValidator.php', $this->source('EvidenceValidator') . "\n// changed\n");

        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src,tests', '--out=' . $this->root . '/map.json']);
        $changed = $this->runApp(['agent-map', 'changed', '--index=' . $this->root . '/map.json', '--base=main']);

        self::assertSame(0, $changed['exit']);
        self::assertStringContainsString('Changed PHP files:', $changed['output']);
        self::assertStringContainsString('src/EvidenceValidator.php', $changed['output']);
    }

    public function testChangedIncludesUntrackedPhpFiles(): void
    {
        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'agent-map@example.test']);
        $this->git(['config', 'user.name', 'Agent Map']);
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'initial']);
        file_put_contents($this->root . '/src/NewService.php', $this->source('NewService'));

        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src,tests', '--out=' . $this->root . '/map.json']);
        $changed = $this->runApp(['agent-map', 'changed', '--index=' . $this->root . '/map.json', '--base=main']);

        self::assertSame(0, $changed['exit']);
        self::assertStringContainsString('src/NewService.php', $changed['output']);
    }

    public function testChangedListsTheFilesOfEveryLanguageOfTheMap(): void
    {
        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'agent-map@example.test']);
        $this->git(['config', 'user.name', 'Agent Map']);
        file_put_contents($this->root . '/src/shop.blood', "namespace shop\nfn total() -> u64 { 1u64 }\n");
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'initial']);
        file_put_contents($this->root . '/src/shop.blood', "namespace shop\nfn total() -> u64 { 2u64 }\n");
        file_put_contents($this->root . '/src/EvidenceValidator.php', $this->source('EvidenceValidator') . "\n// changed\n");
        file_put_contents($this->root . '/notes.md', "# Notes\n");
        $changed = function (string $languages): string {
            $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src,tests', '--languages=' . $languages, '--out=' . $this->root . '/map.json']);
            file_put_contents($this->root . '/src/new.blood', "namespace till\nfn close() -> u64 { 1u64 }\n");

            return $this->runApp(['agent-map', 'changed', '--index=' . $this->root . '/map.json', '--base=main'])['output'];
        };

        $both = $changed('php,blood');
        self::assertStringStartsWith('Changed files:', $both);
        self::assertStringContainsString('function src/shop.blood#total', $both);
        self::assertStringContainsString('src/EvidenceValidator.php', $both);
        self::assertStringContainsString("src/new.blood\n  not indexed", $both);
        self::assertStringNotContainsString('notes.md', $both);
        self::assertStringNotContainsString('.blood', $changed('php'));

        // Git calls this a rename, and would name only a file that no language reads.
        $this->git(['checkout', '--', 'src/EvidenceValidator.php']);
        $this->git(['mv', 'src/EvidenceValidator.php', 'src/EvidenceValidator.txt']);
        $renamed = $this->runApp(['agent-map', 'changed', '--index=' . $this->root . '/map.json', '--base=main'])['output'];
        self::assertStringContainsString('src/EvidenceValidator.php', $renamed);
        self::assertStringNotContainsString('.txt', $renamed);
    }

    public function testRelatedSkipsSymbolLessMentionFiles(): void
    {
        file_put_contents($this->root . '/src/NoSymbols.php', "<?php\n// EvidenceValidator\n");
        file_put_contents($this->root . '/src/Reference.php', $this->source('Reference') . "\n// EvidenceValidator\n");

        $this->runApp(['agent-map', 'build', '--root=' . $this->root, '--paths=src,tests', '--out=' . $this->root . '/map.json']);
        $related = $this->runApp(['agent-map', 'related', 'EvidenceValidator', '--index=' . $this->root . '/map.json']);

        self::assertStringContainsString('src/Reference.php', $related['output']);
        self::assertStringNotContainsString('src/NoSymbols.php', $related['output']);
    }

    /**
     * @param list<string> $argv
     * @return array{exit: int, output: string}
     */
    private function runApp(array $argv): array
    {
        $argv[] = '--root=' . $this->root;
        ob_start();
        $exit = (new AgentMapApplication())->run($argv);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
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

    private function source(string $class, string $namespace = 'Demo'): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace};

        final class {$class}
        {
            public function run(): void
            {
            }
        }
        PHP;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
