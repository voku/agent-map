<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentMap\Removal\MethodNodeRemover;

/**
 * Rename and removal plans ask every file of the map whether it names the method as a callable. A file whose text cannot
 * name it is not parsed. That may only save time: each way to write the name still has to be found.
 */
final class CallableReferenceSearchTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-callables-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->root . '/*.php') ?: []);
        rmdir($this->root);
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function sources(): iterable
    {
        yield 'array' => ["usort(\$a, [\$this, 'run']);", true, false];
        yield 'array, other case' => ["usort(\$a, [\$this, 'RUN']);", true, false];
        yield 'array, heredoc' => ["usort(\$a, [\$this, <<<X\n    run\n    X]);", true, false];
        yield 'array, hexadecimal escape' => ['usort($a, [$this, "\x72un"]);', true, false];
        yield 'array, octal escape' => ['usort($a, [$this, "r\165n"]);', true, false];
        yield 'array, Unicode escape' => ['usort($a, [$this, "ru\u{6e}"]);', true, false];
        yield 'string' => ["usort(\$a, 'Job::run');", true, false];
        yield 'string, escape in front of the name' => ['usort($a, "Job:\x3arun");', true, false];
        yield 'first-class callable' => ['$f = $this->run(...);', false, true];
        yield 'first-class callable, other case' => ['$f = self::Run(...);', false, true];
        yield 'ordinary call' => ['$this->run();', false, false];
        yield 'a longer name' => ["usort(\$a, [\$this, 'rerun']); usort(\$a, 'Job::runs'); \$f = \$this->run_all(...);", false, false];
        yield 'comment' => ["// [\$this, 'run']", false, false];
    }

    #[DataProvider('sources')]
    public function testEveryWayToNameTheMethodIsFound(string $source, bool $callable, bool $firstClass): void
    {
        file_put_contents($this->root . '/a.php', "<?php\n" . $source . "\n");
        $search = new MethodNodeRemover($this->root);

        self::assertSame($callable, $search->hasNonFirstClassCallableReference('a.php', 'run'));
        self::assertSame($firstClass, $search->firstClassCallableRanges('a.php', 'run') !== []);
        self::assertSame($callable || $firstClass, $search->hasCallableReference('a.php', 'run'));
    }

    /** Every single character of a callable, in every way that PHP reads an escape. */
    public function testNoEscapeHidesAName(): void
    {
        $search = new MethodNodeRemover($this->root);
        $file = 0;
        foreach (['Job::r_9Zun' => 'r_9Zun', 'Job::größe' => 'größe'] as $callable => $name) {
            for ($i = 3; $i < strlen($callable); ++$i) {
                $byte = ord($callable[$i]);
                $escapes = [sprintf('\\x%02x', $byte), sprintf('\\X%02X', $byte), sprintf('\\%o', $byte), sprintf('\\%03o', $byte), sprintf('\\%o', $byte + 256)];
                if ($byte < 128) {
                    $escapes = [...$escapes, sprintf('\\u{%x}', $byte), sprintf('\\u{00%X}', $byte)];
                }
                foreach ($escapes as $escape) {
                    $text = '"' . substr($callable, 0, $i) . $escape . substr($callable, $i + 1) . '"';
                    file_put_contents($this->root . '/' . ++$file . '.php', "<?php\nusort(\$a, " . $text . ");\n");
                    self::assertTrue($search->hasNonFirstClassCallableReference($file . '.php', $name), $text);
                }
            }
        }
    }

    public function testTheAnswerBelongsToTheFileAndTheNameThatWereAsked(): void
    {
        file_put_contents($this->root . '/a.php', "<?php\nusort(\$a, 'Job::run');\n");
        file_put_contents($this->root . '/b.php', "<?php\nusort(\$a, 'Job::stop');\n");
        $search = new MethodNodeRemover($this->root);
        $answers = [];
        foreach (['a.php', 'b.php', 'a.php'] as $path) {
            foreach (['run', 'stop', 'run'] as $name) {
                $answers[] = $search->hasCallableReference($path, $name);
            }
        }

        self::assertSame([true, false, true, false, true, false, true, false, true], $answers);
    }

    /** A file that PHP cannot read shows which files are parsed. */
    public function testOnlyAFileThatCanNameTheMethodIsParsed(): void
    {
        file_put_contents($this->root . '/a.php', "<?php\nfunction (((; // rerun, runs, \"\\0\", \"\\033[1m\", \"\\x1b\", \"\\u{2713}\"\n");
        file_put_contents($this->root . '/b.php', "<?php\nfunction (((; // run\n");
        $search = new MethodNodeRemover($this->root);

        self::assertFalse($search->hasNonFirstClassCallableReference('a.php', 'run'));
        self::assertSame([], $search->firstClassCallableRanges('a.php', 'run'));
        self::assertFalse($search->hasCallableReference('a.php', 'run'));
        self::assertFalse($search->hasClassStringStaticCall('a.php', 'run'));

        $this->expectException(RuntimeException::class);
        $search->hasNonFirstClassCallableReference('b.php', 'run');
    }
}
