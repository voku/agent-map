<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use HelgeSverre\Toon\Toon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Cli\JsonOutput;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Search\SearchIndexStore;

/**
 * Source text can have any bytes, JSON only UTF-8. An edit or a hash needs the exact bytes, so no output replaces them.
 */
final class OutputOutsideUtf8Test extends TestCase
{
    private const string HINT = ' is not valid UTF-8. Use --format=toon, which prints the bytes unchanged, or convert the text to UTF-8.';

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * @param list<string> $command
     */
    #[DataProvider('commandsThatPrintSource')]
    public function testJsonNamesTheFileAndToonKeepsTheBytes(array $command, string $file, string $source, bool $phpStan = false): void
    {
        if ($phpStan && !PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('This plan needs PHPStan.');
        }
        $this->buildMap($phpStan);

        self::assertSame(
            [1, '', 'Unable to print JSON: the text for ' . $file . self::HINT . "\n"],
            $this->agentMap([...$command, '--format=json']),
        );

        [$exit, $toon, $error] = $this->agentMap([...$command, '--format=toon']);
        self::assertSame(0, $exit, $error);
        $texts = [];
        $payload = Toon::decode($toon);
        self::assertIsArray($payload);
        array_walk_recursive($payload, static function (mixed $value) use (&$texts): void {
            $texts[] = $value;
        });
        self::assertContains($source, $texts);
    }

    /** @return iterable<string, array{0: list<string>, 1: string, 2: string, 3?: bool}> */
    public static function commandsThatPrintSource(): iterable
    {
        $method = "    private function name(): string\n    {\n        return 'M\xFCller';\n    }\n";

        yield 'context' => [['context', 'App\Customer::name'], 'src/Customer.php', $method];
        yield 'scope' => [['scope', 'App\Customer::name'], 'src/Customer.php', "return 'M\xFCller';"];
        yield 'workflow' => [['workflow', 'customer.tpl'], 'templates/customer.tpl', "stra\xDFe"];
        yield 'method-removal-plan' => [['method-removal-plan', 'App\Customer::name'], 'src/Customer.php', $method, true];
    }

    public function testJsonNamesATextThatBelongsToNoFile(): void
    {
        $this->buildMap(false);

        foreach (['query', 'tests', 'workflow'] as $command) {
            self::assertSame(
                [1, '', 'Unable to print JSON: "stra\xDFe"' . self::HINT . "\n"],
                $this->agentMap([$command, "stra\xDFe", '--format=json']),
            );
        }
    }

    public function testJsonReportsAnyOtherReason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to print JSON: Inf and NaN cannot be JSON encoded');

        JsonOutput::encode(['score' => NAN]);
    }

    private function buildMap(bool $phpStan): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-outside-utf8-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/templates');
        file_put_contents(
            $this->root . '/src/Customer.php',
            "<?php\nnamespace App;\nfinal class Customer\n{\n    private function name(): string\n    {\n        return 'M\xFCller';\n    }\n}\n",
        );
        file_put_contents($this->root . '/templates/customer.tpl', "<input name=\"stra\xDFe\">\n");

        $builder = new AgentMapBuilder(semanticAnalyzer: $phpStan ? new PhpStanSemanticAnalyzer() : new StructuralOnlySemanticAnalyzer());
        (new IndexWriter())->write($builder->build($this->root, ['src'], []), $this->root . '/map.json');
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function agentMap(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-map', ...$arguments, '--index=map.json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $error];
    }

    public function testJsonNamesTheFormatThatTheCommandHas(): void
    {
        if (!SearchIndexStore::supportsFts5()) {
            self::markTestSkipped('This PHP build has no SQLite FTS5.');
        }
        $this->buildMap(false);
        [$exit, , $error] = $this->agentMap(['search-index', 'build']);
        self::assertSame(0, $exit, $error);

        // `search` prints text for every format but JSON.
        [$exit, $output, $error] = $this->agentMap(['search', "stra\xDFe", '--format=json']);
        self::assertSame([1, ''], [$exit, $output]);
        self::assertStringContainsString('Unable to print JSON: "stra\\xDFe" is not valid UTF-8. Use --format=text, ', $error);
    }
}
