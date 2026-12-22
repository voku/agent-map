<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Temporal\GitChangeHistory;

/**
 * GH-223: `changed` must work in a linked worktree, where `.git` is a file, not a directory.
 */
final class ChangedLinkedWorktreeTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/agent-map-linked-worktree-' . bin2hex(random_bytes(8));
        mkdir($this->base . '/main/src', 0o775, true);
        file_put_contents($this->base . '/main/src/Foo.php', "<?php\n\nnamespace Demo;\n\nclass Foo\n{\n}\n");
        $this->git($this->base . '/main', 'init', '-q', '-b', 'main');
        $this->git($this->base . '/main', 'config', 'user.email', 'x@y.test');
        $this->git($this->base . '/main', 'config', 'user.name', 'X');
        $this->git($this->base . '/main', 'add', '.');
        $this->git($this->base . '/main', 'commit', '-qm', 'base');
        $this->git($this->base . '/main', 'worktree', 'add', '-q', '--detach', $this->base . '/linked');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testChangedListsAModifiedFileInALinkedWorktree(): void
    {
        $linked = $this->base . '/linked';
        self::assertTrue(is_file($linked . '/.git'), 'precondition: a linked worktree has a .git file');
        $this->cli(['build', '--root=' . $linked, '--paths=src', '--out=' . $linked . '/map.json', '--backend=structural']);
        file_put_contents($linked . '/src/Foo.php', "<?php\n\nnamespace Demo;\n\nclass Foo\n{\n    public function bar(): void\n    {\n    }\n}\n");

        [$exit, $stdout, $stderr] = $this->cli(['changed', '--root=' . $linked, '--index=' . $linked . '/map.json', '--base=main', '--format=json']);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('src/Foo.php', $stdout);
    }

    public function testChangedAndHistoryKeepUnusualFileNames(): void
    {
        $main = $this->base . '/main';
        // "Å" ends in the byte 0x85, which is a line break only outside UTF-8. The name after it must not be one of its own.
        $names = ['src/Größe.php', 'src/Åland.php', 'src/quo"te.php', "src/tab\there.php", ' lead/Größe.php', "src/two\nland.php"];
        mkdir($main . '/ lead');
        mkdir($main . '/lead');
        file_put_contents($main . '/lead/Größe.php', "<?php\nfinal class Other {}\n");
        $this->git($main, 'add', '.');
        $this->git($main, 'commit', '-qm', 'other');
        foreach ($names as $number => $name) {
            file_put_contents($main . '/' . $name, "<?php\nfinal class Name{$number} {}\n");
        }
        $this->git($main, 'add', '.');
        $this->git($main, 'commit', '-qm', 'names');
        $this->git($main, 'commit', '-q', '--allow-empty', '-m', 'empty');
        $this->cli(['build', '--root=' . $main, '--paths=src', '--out=' . $main . '/map.json', '--backend=structural']);
        foreach ($names as $name) {
            file_put_contents($main . '/' . $name, "// changed\n", FILE_APPEND);
        }
        file_put_contents($main . '/src/Übersicht.php', "<?php\nfinal class Uebersicht {}\n");

        $this->assertChanged($main, 'main', $names);

        sort($names, SORT_STRING);
        $commits = (new GitChangeHistory())->commits($main, 3);
        self::assertSame([$names, ['lead/Größe.php']], array_column($commits, 'files'));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $commits[0]['revision']);

        $this->git($main, 'add', 'src', ' lead');
        $this->assertChanged($main, 'main', $names);
        $this->git($main, 'commit', '-qm', 'changed');
        $this->assertChanged($main, 'main~1', $names);
    }

    public function testHistoryReadsSignedCommits(): void
    {
        $main = $this->base . '/main';
        // Stands in for gpg: it signs everything and accepts every signature.
        file_put_contents($this->base . '/gpg', <<<'SH'
            #!/bin/sh
            case "$*" in
                *--verify*) echo 'gpg: Good signature' >&2; echo '[GNUPG:] GOODSIG 0 Demo' ;;
                *) cat > /dev/null; printf '\n[GNUPG:] SIG_CREATED \n' >&2; printf -- '-----BEGIN PGP SIGNATURE-----\n\nx\n-----END PGP SIGNATURE-----\n' ;;
            esac
            SH);
        chmod($this->base . '/gpg', 0o755);
        $this->git($main, 'config', 'gpg.format', 'openpgp');
        $this->git($main, 'config', 'gpg.program', $this->base . '/gpg');
        $this->git($main, 'config', 'log.showSignature', 'true');
        foreach (['One', 'Two'] as $name) {
            file_put_contents($main . '/src/' . $name . '.php', "<?php\nfinal class {$name} {}\n");
            $this->git($main, 'add', 'src/' . $name . '.php');
            $this->git($main, 'commit', '-qSdemo', '-m', $name);
        }

        self::assertSame([['src/Two.php'], ['src/One.php']], array_column((new GitChangeHistory())->commits($main, 2), 'files'));
    }

    /** @param list<string> $names */
    private function assertChanged(string $root, string $base, array $names): void
    {
        [$exit, $stdout, $stderr] = $this->cli(['changed', '--root=' . $root, '--index=' . $root . '/map.json', '--base=' . $base, '--format=json']);

        self::assertSame(0, $exit, $stderr);
        $payload = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['files'] ?? null);
        self::assertEqualsCanonicalizing(array_values(array_diff($names, [' lead/Größe.php'])), array_column($payload['files'], 'path'));
        self::assertSame([' lead/Größe.php', 'src/Übersicht.php'], $payload['unindexed'] ?? null);
    }

    public function testADirectoryThatIsNotAWorkTreeRootIsStillRefused(): void
    {
        $plain = $this->base . '/plain';
        mkdir($plain . '/src', 0o775, true);
        file_put_contents($plain . '/src/Foo.php', "<?php\n\nnamespace Demo;\n\nclass Foo\n{\n}\n");
        $this->cli(['build', '--root=' . $plain, '--paths=src', '--out=' . $plain . '/map.json', '--backend=structural']);

        [$exit, , $stderr] = $this->cli(['changed', '--root=' . $plain, '--index=' . $plain . '/map.json', '--base=main']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('Changed requires a Git repository at index root', $stderr);
    }

    public function testALeakedGitDirDoesNotMakeAPlainDirectoryAWorkTree(): void
    {
        $plain = $this->base . '/plain';
        mkdir($plain . '/src', 0o775, true);
        file_put_contents($plain . '/src/A.php', "<?php\n\nnamespace Demo;\n\nclass A\n{\n}\n");
        $this->cli(['build', '--root=' . $plain, '--paths=src', '--out=' . $plain . '/map.json', '--backend=structural']);

        // A git hook or wrapper exports GIT_DIR; git would then treat any directory as its work tree.
        [$exit, $stdout, $stderr] = $this->cli(
            ['changed', '--root=' . $plain, '--index=' . $plain . '/map.json', '--base=main'],
            ['GIT_DIR' => $this->base . '/main/.git'],
        );

        self::assertSame(1, $exit, $stdout);
        self::assertStringContainsString('Changed requires a Git repository at index root', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{0: int, 1: string, 2: string}
     */
    private function cli(array $arguments, array $environment = []): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/agent-map'], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(self::isolatedEnvironment(), $environment));
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function git(string $directory, string ...$arguments): void
    {
        // Global config (commit signing, template hooks) and a repository inherited from a calling hook
        // (GIT_DIR and friends) must not change the fixture, nor receive its writes.
        $process = proc_open(array_values(['git', '-C', $directory, ...$arguments]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['GIT_CONFIG_GLOBAL' => '/dev/null', ...self::isolatedEnvironment()]);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);
    }

    /** @return array<string, string> the inherited environment without Git's repository-location variables */
    private static function isolatedEnvironment(): array
    {
        $environment = array_filter(getenv(), 'is_string');
        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY'] as $name) {
            unset($environment[$name]);
        }

        return $environment;
    }
}
