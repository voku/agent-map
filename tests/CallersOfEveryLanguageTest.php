<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\Languages;

/** `callers` asks the tool of the language, and says so when that gives no whole answer. */
final class CallersOfEveryLanguageTest extends TestCase
{
    private const string ANSWER = '{"target":"shop.total","count":3,"callers":['
        . '{"name":"shop.pay","kind":"fn","file":"app/shop.blood","line":5,"depth":1},'
        . '{"name":"till.close","kind":"fn","file":"app/till.blood","line":3,"depth":1},'
        . '{"name":"shop.the sum. of all","kind":"test","file":"app/shop.blood","line":9,"depth":1}]}';

    private string $root;

    private string $path;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-callers-' . bin2hex(random_bytes(6));
        $this->path = (string) getenv('PATH');
        $this->put('app/shop.blood', "namespace shop\n\nfn total() -> u64 { 1u64 }\n\n/// Pays.\nfn pay() -> u64 { total() }\n");
        $this->put('app/till.blood', "namespace till\n\nfn close() -> u64 { shop.total() }\n");
        $this->put('app/list.words', "first\n");
        $this->put('tools/words.php', '<?php echo json_encode(["_type" => "tag", "name" => "first", "path" => "app/list.words", "line" => 1, "kind" => "function"]), "\n";');
        $known = $this->known();
        $builder = AgentMapBuilder::forLanguages($known->only(['blood', 'words']), new StructuralOnlySemanticAnalyzer());
        (new IndexWriter())->write($builder->build($this->root, ['app'], []), $this->root . '/map.json', 'json');
        IndexReader::clearCache();
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testBloodNamesEveryDeclarationThatUsesAFunction(): void
    {
        $this->blood(self::ANSWER);
        [$exit, $answer] = $this->ask('callers', 'total');

        self::assertSame(0, $exit);
        self::assertSame("show --callers shop.total --frozen --json\n" . realpath($this->root) . "\n", file_get_contents($this->root . '/asked'));
        self::assertTrue($answer['call_edges']);
        self::assertSame('function:app/shop.blood#total', $answer['target']);
        self::assertSame([
            // The place of the name, not of the comment above it.
            ['function:app/shop.blood#pay', 'app/shop.blood', 6],
            ['function:app/till.blood#close', 'app/till.blood', 3],
            // A test is no declaration of the map.
            ['test:app/shop.blood#the sum. of all', 'app/shop.blood', 9],
        ], array_map(static fn (array $one): array => [$one['source_id'], $one['file'], $one['line_start']], $answer['relations']));

        [, $one] = $this->ask('callers', 'app/shop.blood#total', '--limit=1');
        self::assertCount(1, $one['relations']);
        self::assertSame(2, $one['relations_omitted']);
    }

    public function testNobodyUsesItIsAnAnswer(): void
    {
        $this->blood('{"target":"shop.total","count":0,"callers":[]}');
        [$exit, $answer] = $this->ask('callers', 'total');

        self::assertSame(1, $exit);
        self::assertTrue($answer['call_edges']);
        self::assertNull($answer['call_edges_unknown_reason']);
    }

    #[DataProvider('failures')]
    public function testNoWholeAnswerIsNeverNobody(?string $output, string $message): void
    {
        $output === null ? putenv('PATH=' . $this->root . '/nowhere') : $this->blood($output);
        [$exit, $answer] = $this->ask('callers', 'total');

        self::assertSame(1, $exit);
        self::assertFalse($answer['call_edges']);
        self::assertSame('tool_failed', $answer['call_edges_unknown_reason']);
        self::assertSame('`blood show --callers` did not answer: ' . $message, $answer['call_edges_message']);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function failures(): iterable
    {
        yield 'no Blood' => [null, 'it cannot be started.'];
        // Blood ends with exit code 0 here.
        yield 'code that does not compile' => ['{"ok":false,"diagnostics":["[load] rejected unbound_name: x at app/shop.blood:3:5\n  | more"]}', '[load] rejected unbound_name: x at app/shop.blood:3:5'];
        yield 'a name it does not know' => ['{"ok":false,"error":"not_found","message":"no such definition"}', 'no such definition'];
        yield 'another name' => ['{"target":"shop.other","count":0,"callers":[]}', 'exit code 0.'];
        yield 'a part' => ['{"target":"shop.total","count":2,"callers":[]}', 'exit code 0.'];
        yield 'no JSON' => ['Segmentation fault', 'exit code 0.'];
    }

    public function testWhatNoToolAnswersIsUnknown(): void
    {
        $this->blood(self::ANSWER);
        foreach ([['callees', 'total'], ['callers', 'first']] as [$command, $name]) {
            [$exit, $answer] = $this->ask($command, $name);
            self::assertSame(1, $exit);
            self::assertSame('non_php_target', $answer['call_edges_unknown_reason']);
        }
        self::assertFileDoesNotExist($this->root . '/asked');
    }

    public function testANameThatSeveralDeclarationsHaveListsThem(): void
    {
        $this->blood(self::ANSWER);
        $this->put('app/till.blood', "namespace till\n\nfn total() -> u64 { 2u64 }\n");
        ob_start();
        (new AgentMapApplication(languages: $this->known()))->run(['agent-map', 'refresh', '--backend=existing', '--root=' . $this->root, '--index=' . $this->root . '/map.json', '--out=' . $this->root . '/map.json']);
        ob_end_clean();
        $stderr = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/agent-map') . ' callers total --root=' . escapeshellarg($this->root) . ' --index=' . escapeshellarg($this->root . '/map.json') . ' 2>&1');

        self::assertStringContainsString('Several declarations have the name total: app/shop.blood#total (app/shop.blood #L3), app/till.blood#total (app/till.blood #L3)', $stderr);
    }

    /** @return array{int, array<string, mixed>} */
    private function ask(string $command, string $name, string ...$more): array
    {
        ob_start();
        $exit = (new AgentMapApplication(languages: $this->known()))->run(['agent-map', $command, $name, '--root=' . $this->root, '--index=' . $this->root . '/map.json', '--format=json', ...array_values($more)]);
        $answer = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return [$exit, $answer];
    }

    /** A program that says what it was asked and prints this. */
    private function blood(string $output): void
    {
        $this->put('bin/answer', $output);
        $this->put('bin/blood', "#!/bin/sh\n{ echo \"\$*\"; pwd; } > " . escapeshellarg($this->root . '/asked') . "\ncat " . escapeshellarg($this->root . '/bin/answer') . "\n");
        chmod($this->root . '/bin/blood', 0o755);
        putenv('PATH=' . $this->root . '/bin:' . $this->path);
    }

    private function known(): Languages
    {
        return Languages::known()->with(new CtagsLanguage('words', ['.words'], [PHP_BINARY, 'tools/words.php']));
    }

    private function put(string $file, string $text): void
    {
        $path = $this->root . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $text);
    }
}
