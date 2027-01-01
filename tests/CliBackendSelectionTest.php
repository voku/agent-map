<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Cli\CliApplication;
use voku\AgentMap\Cli\CliOptions;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\MethodEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Navigate\SymbolFinder;

final class CliBackendSelectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-cli-backend-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/src/Foo.php',
            "<?php\n\ndeclare(strict_types=1);\n\nfinal class Foo {}\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testDefaultBackendRemainsAuto(): void
    {
        $options = CliOptions::parse(['build', '--root=' . $this->root]);

        self::assertSame('auto', $options->backend);
    }

    public function testExplicitStructuralBackendDoesNotTouchProjectPhpStanConfig(): void
    {
        file_put_contents(
            $this->root . '/phpstan.neon',
            "includes:\n    - definitely-missing-bootstrap.neon\n",
        );
        $out = $this->root . '/map.json';

        ob_start();
        try {
            $exit = (new AgentMapApplication())->run([
                'agent-map',
                'build',
                '--root=' . $this->root,
                '--paths=src',
                '--out=' . $out,
                '--backend=structural',
            ]);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertFileExists($out);
        $map = json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($map);
        self::assertSame('simple-php-code-parser+structural-only', $map['backend'] ?? null);
    }

    public function testAProjectWithoutAFileOfTheLanguagesIsToldThatItsMapIsEmpty(): void
    {
        unlink($this->root . '/src/Foo.php');
        file_put_contents($this->root . '/src/main.go', "package main\n");
        $index = $this->root . '/map.json';

        ob_start();
        $exit = (new AgentMapApplication())->run(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $index]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString("The map is empty: no php file was found in src. agent-map reads php, typescript, blood, go, python, rust, java, kotlin.\n", $output);
        $matches = (new SymbolFinder($this->root, (new IndexReader())->read($index)))->find('main');
        self::assertSame('empty_map', $matches->reason);
    }

    public function testCallersOnAStructuralOnlyMapSayCallEdgesAreUnknown(): void
    {
        file_put_contents(
            $this->root . '/src/Bar.php',
            "<?php\n\ndeclare(strict_types=1);\n\nfinal class Bar\n{\n    public function run(): void\n    {\n    }\n\n    public function go(): void\n    {\n        \$this->run();\n    }\n}\n",
        );
        $out = $this->root . '/map.json';
        $app = new AgentMapApplication();

        ob_start();
        try {
            $app->run(['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $out, '--backend=structural']);
        } finally {
            ob_end_clean();
        }

        ob_start();
        try {
            $exit = $app->run(['agent-map', 'callers', 'Bar::run', '--root=' . $this->root, '--index=' . $out]);
        } finally {
            $text = (string) ob_get_clean();
        }

        ob_start();
        try {
            $app->run(['agent-map', 'callees', 'Bar::go', '--root=' . $this->root, '--index=' . $out, '--format=json']);
        } finally {
            $json = (string) ob_get_clean();
        }

        self::assertSame(1, $exit);
        self::assertStringContainsString('No call edges: this map was built structural-only', $text);
        self::assertStringNotContainsString('No matches', $text);
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertFalse($payload['call_edges']);
        self::assertSame('structural_only', $payload['call_edges_unknown_reason']);
        self::assertSame([], $payload['relations']);
    }

    public function testAQueryWithoutAMatchNamesThePathsOfASmallMap(): void
    {
        file_put_contents($this->root . '/src/Bar.php', "<?php\n\nfinal class Bar\n{\n}\n");
        $small = $this->root . '/small.json';
        $whole = $this->root . '/whole.json';
        $this->runCli(['build', '--paths=src/Bar.php', '--out=' . $small, '--backend=structural']);
        $this->runCli(['build', '--out=' . $whole, '--backend=structural']);

        $note = "This map covers only src/Bar.php. Files outside these paths were not searched.\n";
        self::assertSame("No matches\n" . $note, $this->runCli(['query', 'Foo', '--index=' . $small]));
        self::assertStringEndsWith("No matches\n" . $note, $this->runCli(['query', 'Foo', '--index=' . $small, '--format=markdown']));
        self::assertStringNotContainsString('This map covers only', $this->runCli(['query', 'Bar', '--index=' . $small]));
        self::assertSame("No matches\n", $this->runCli(['query', 'Invented', '--index=' . $whole]));

        $payload = json_decode($this->runCli(['query', 'Foo', '--index=' . $small, '--format=json']), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(['type', 'title', 'query', 'match_type', 'files', 'include_namespace', 'files_omitted', 'limit'], array_keys($payload));
        self::assertSame(0, $payload['files_omitted']);
        self::assertSame(20, $payload['limit']);
    }

    public function testTestsOnAStructuralOnlyMapSayThatCallsAreUnknown(): void
    {
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n\nfinal class FooTest\n{\n}\n");
        $small = $this->root . '/small.json';
        $whole = $this->root . '/whole.json';
        $this->runCli(['build', '--paths=src/Foo.php', '--out=' . $small, '--backend=structural']);
        $this->runCli(['build', '--out=' . $whole, '--backend=structural']);

        $unknown = 'This map was built structural-only (without PHPStan), so calls from tests are not recorded.';
        self::assertStringContainsString("Tested: Unknown\n" . $unknown, $this->runCli(['tests', 'Foo', '--index=' . $small]));
        self::assertStringContainsString("**Tested:** Unknown\n\n" . $unknown, $this->runCli(['tests', 'Foo', '--index=' . $small, '--format=markdown']));
        self::assertStringContainsString(
            "Tested: Yes (direct test callers unknown, 1 companion file(s))\n" . $unknown,
            $this->runCli(['tests', 'Foo', '--index=' . $whole]),
        );
    }

    public function testAMapWithCallDataStillSaysThatNoTestsWereFound(): void
    {
        $out = $this->root . '/map.json';
        $hash = 'sha256:' . hash_file('sha256', $this->root . '/src/Foo.php');
        (new IndexWriter())->write(new AgentMapIndex(
            schemaVersion: '2.0',
            root: $this->root,
            backend: 'simple-php-code-parser+phpstan',
            files: [new FileEntry('src/Foo.php', $hash, '', [new SymbolEntry('class', 'Foo', 'Foo', 5, 5)], 'confirmed')],
        ), $out, 'json');

        self::assertStringContainsString("Tested: No tests found\n\n", $this->runCli(['tests', 'Foo', '--index=' . $out]));
    }

    public function testCalleesOfANonPhpTargetSayCallEdgesAreUnknown(): void
    {
        // PHPStan records call edges for PHP only, so a TypeScript method has none whatever the
        // backend; the empty state must name that cause, not the structural-only remedy.
        $source = "export class Widget {\n    render(): void {}\n}\n";
        file_put_contents($this->root . '/src/widget.ts', $source);
        $out = $this->root . '/map.json';
        $index = new AgentMapIndex(
            schemaVersion: '2.1',
            root: $this->root,
            backend: 'simple-php-code-parser+typescript-compiler+structural-only',
            files: [new FileEntry(
                'src/widget.ts',
                'sha256:' . hash('sha256', $source),
                'src',
                [new SymbolEntry('class', 'Widget', 'src/widget.ts#Widget', 1, 3, [new MethodEntry('render', 'public', 2, 2)])],
                'structural_only',
                'typescript',
            )],
        );
        (new IndexWriter())->write($index, $out, 'json');
        $app = new AgentMapApplication();

        ob_start();
        try {
            $exit = $app->run(['agent-map', 'callees', 'Widget::render', '--root=' . $this->root, '--index=' . $out]);
        } finally {
            $text = (string) ob_get_clean();
        }

        ob_start();
        try {
            $app->run(['agent-map', 'callees', 'Widget::render', '--root=' . $this->root, '--index=' . $out, '--format=json']);
        } finally {
            $json = (string) ob_get_clean();
        }

        self::assertSame(1, $exit);
        self::assertStringContainsString('No call edges: the map records call edges for PHP code only', $text);
        self::assertStringNotContainsString('structural-only', $text);
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertFalse($payload['call_edges']);
        self::assertSame('non_php_target', $payload['call_edges_unknown_reason']);
        self::assertSame([], $payload['relations']);
    }

    public function testExplicitPhpStanBackendIsRepresentedInParsedOptions(): void
    {
        $options = CliOptions::parse([
            'build',
            '--root=' . $this->root,
            '--backend=phpstan',
        ]);

        self::assertSame('phpstan', $options->backend);
    }

    public function testStructuralBackendAcceptsPhpStanSpecificOptionsButKeepsThemInert(): void
    {
        $marker = $this->root . '/phpstan-bootstrap-ran';
        file_put_contents(
            $this->root . '/phpstan-bootstrap.php',
            '<?php file_put_contents(' . var_export($marker, true) . ", 'ran');\n",
        );
        file_put_contents(
            $this->root . '/phpstan-security.neon',
            "parameters:\n    bootstrapFiles:\n        - phpstan-bootstrap.php\n",
        );

        $options = CliOptions::parse([
            'build',
            '--root=' . $this->root,
            '--backend=structural',
            '--phpstan-config=phpstan-security.neon',
            '--phpstan-memory-limit=64M',
        ]);

        self::assertSame('structural', $options->backend);
        self::assertSame('phpstan-security.neon', $options->phpStanConfig);
        self::assertSame('64M', $options->phpStanMemoryLimit);

        $out = $this->root . '/map-with-inert-phpstan-options.json';
        ob_start();
        try {
            $exit = (new AgentMapApplication())->run([
                'agent-map',
                'build',
                '--root=' . $this->root,
                '--paths=src',
                '--out=' . $out,
                '--backend=structural',
                '--phpstan-config=phpstan-security.neon',
                '--phpstan-memory-limit=64M',
            ]);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertFileDoesNotExist($marker, 'Structural mode must not execute PHPStan bootstrap files.');
        self::assertFileExists($out);
        $map = json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($map);
        self::assertSame('simple-php-code-parser+structural-only', $map['backend'] ?? null);
    }

    /** @param list<string> $arguments */
    private function runCli(array $arguments): string
    {
        ob_start();
        try {
            $exit = (new CliApplication($this->root))->run(['agent-map', ...$arguments]);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    private function removeDirectory(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeDirectory($path . '/' . $entry);
        }
        rmdir($path);
    }
}
