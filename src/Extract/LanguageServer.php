<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use Closure;
use RuntimeException;

/**
 * Asks a language server, a program that editors use for one language, over the Language Server Protocol on its pipes.
 *
 * A server answers before it has read the project, and then without most of it. So an answer counts only when the server
 * says that it is not busy, the answer has the declaration itself, and a second one is the same.
 *
 * @internal
 */
final class LanguageServer
{
    private const int SECONDS = 300;

    private const float SETTLED_SECONDS = 0.3;

    private const int MOST_TRIES = 20;

    private const int CONTENT_MODIFIED = -32801;

    private const int SERVER_CANCELLED = -32802;

    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $input = '';

    /** What is still to be written. The server can ask something while a long text is on its way to it. */
    private string $output = '';

    private string $error = '';

    private int $lastId = 0;

    /** @var array<int, array<array-key, mixed>> answers by the id of their question */
    private array $answers = [];

    /** @var array<array-key, true> what the server is busy with */
    private array $busy = [];

    private ?bool $quiet = null;

    private bool $countsBytes = false;

    /** @var array<string, string> the texts that the server was given, by path */
    private array $texts = [];

    private readonly float $deadline;

    /**
     * @param non-empty-list<string> $command
     * @param array<string, mixed> $options what this server wants to know at its start
     */
    private function __construct(private readonly array $command, private readonly string $root, private readonly string $language, array $options)
    {
        $this->deadline = microtime(true) + self::SECONDS;
        if (ToolProcess::find($command[0], $root) === null) {
            throw new RuntimeException('`' . $command[0] . '` is missing, which knows the uses.');
        }
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw new RuntimeException('`' . $command[0] . '` cannot be started.');
        }
        $this->process = $process;
        $this->pipes = $pipes;
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $uri = $this->uri('');
        $started = $this->ask('initialize', [
            'processId' => getmypid(),
            'rootUri' => $uri,
            'rootPath' => $root,
            'workspaceFolders' => [['uri' => $uri, 'name' => basename($root)]],
            'initializationOptions' => $options === [] ? null : $options,
            'capabilities' => [
                'general' => ['positionEncodings' => ['utf-8', 'utf-16']],
                'window' => ['workDoneProgress' => true],
                'workspace' => ['configuration' => true, 'workspaceFolders' => true, 'workspaceEdit' => ['documentChanges' => true]],
                'textDocument' => ['documentSymbol' => ['hierarchicalDocumentSymbolSupport' => true], 'rename' => ['prepareSupport' => true]],
                // rust-analyzer says with it when it has read everything.
                'experimental' => ['serverStatusNotification' => true],
            ],
        ]);
        $this->countsBytes = ($started['capabilities']['positionEncoding'] ?? null) === 'utf-8';
        $this->send(['method' => 'initialized', 'params' => (object) []]);
    }

    /**
     * @template T
     *
     * @param non-empty-list<string> $command
     * @param array<string, mixed> $options
     * @param Closure(self): T $questions
     *
     * @return T
     */
    public static function with(array $command, string $root, string $language, array $options, Closure $questions): mixed
    {
        $server = new self($command, rtrim($root, '/'), $language, $options);
        try {
            return $questions($server);
        } finally {
            $server->end();
        }
    }

    /** The text of a file instead of what it holds on the disk. */
    public function open(string $path, string $text): void
    {
        $document = ['uri' => $this->uri($path), 'version' => count($this->texts) + 1 + $this->lastId];
        $this->send(isset($this->texts[$path])
            ? ['method' => 'textDocument/didChange', 'params' => ['textDocument' => $document, 'contentChanges' => [['text' => $text]]]]
            : ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [...$document, 'languageId' => $this->language, 'text' => $text]]]);
        $this->texts[$path] = $text;
    }

    /**
     * The byte at which a declaration in these lines has its name.
     *
     * @throws RuntimeException when the server finds none
     */
    public function declaration(string $path, string $name, int $firstLine, int $lastLine): int
    {
        for ($try = 0; $try < self::MOST_TRIES; ++$try) {
            $this->settle();
            $open = $this->ask('textDocument/documentSymbol', ['textDocument' => ['uri' => $this->uri($path)]]);
            while ($open !== []) {
                $symbol = array_shift($open);
                if (!is_array($symbol)) {
                    continue;
                }
                $range = $symbol['selectionRange'] ?? $symbol['location']['range'] ?? null;
                $line = is_array($range) ? ($range['start']['line'] ?? -1) + 1 : 0;
                if ($line >= $firstLine && $line <= $lastLine) {
                    // The name of a method can have its type, and the range can be that of the whole declaration.
                    $at = $this->byte($path, $range['start']);
                    if (preg_match('~(?<![\w$])' . preg_quote($name, '~') . '(?!\w)~', $this->text($path), $match, PREG_OFFSET_CAPTURE, $at) === 1
                        && $match[0][1] < $this->byte($path, $range['end'])
                        && str_contains((string) ($symbol['name'] ?? ''), $name)) {
                        return $match[0][1];
                    }
                }
                array_push($open, ...array_values((array) ($symbol['children'] ?? [])));
            }
        }

        throw new RuntimeException('`' . $this->command[0] . '` finds no ' . $name . ' in ' . $path . '.');
    }

    /**
     * Every use in the project and the declaration itself.
     *
     * @return array<string, list<int>> the bytes by path, in their order
     */
    public function references(string $path, int $byte): array
    {
        $before = null;
        $without = 0;
        do {
            $this->settle();
            $found = [];
            $answer = $this->ask('textDocument/references', [
                'textDocument' => ['uri' => $this->uri($path)],
                'position' => $this->position($path, $byte),
                'context' => ['includeDeclaration' => true],
            ]);
            foreach ($answer as $one) {
                $file = is_array($one) ? $this->path((string) ($one['uri'] ?? '')) : null;
                if ($file !== null) {
                    $found[$file][] = $this->byte($file, $one['range']['start']);
                }
            }
            ksort($found);
            $found = array_map(static function (array $bytes): array {
                sort($bytes);

                return array_values(array_unique($bytes));
            }, $found);
            if ($found === $before && in_array($byte, $found[$path] ?? [], true)) {
                return $found;
            }
            $before = $found;
        } while (++$without < self::MOST_TRIES);

        throw new RuntimeException('`' . $this->command[0] . '` does not find the declaration in ' . $path . ' again, so its answer is not whole. It may not know which project the file belongs to.');
    }

    /**
     * What a new name changes. The caller has asked for the references before, so the server has read the project.
     *
     * @return array<string, list<array{int, int, string}>> by path: the first byte, the one after the last, and the new text
     *
     * @throws RuntimeException with what the server has against it
     */
    public function rename(string $path, int $byte, string $newName): array
    {
        $answer = $this->ask('textDocument/rename', ['textDocument' => ['uri' => $this->uri($path)], 'position' => $this->position($path, $byte), 'newName' => $newName]);
        $changes = [];
        foreach ((array) ($answer['changes'] ?? []) as $uri => $edits) {
            $changes[] = [$uri, $edits];
        }
        foreach ((array) ($answer['documentChanges'] ?? []) as $change) {
            if (!isset($change['edits'])) {
                throw new RuntimeException('The name belongs to a file, which would get another name too.');
            }
            $changes[] = [$change['textDocument']['uri'] ?? '', $change['edits']];
        }
        $found = [];
        foreach ($changes as [$uri, $edits]) {
            $file = $this->path((string) $uri);
            if ($file === null) {
                throw new RuntimeException('The name is also used in ' . $uri . ', which is not in this project.');
            }
            foreach ((array) $edits as $edit) {
                $found[$file][] = [$this->byte($file, $edit['range']['start']), $this->byte($file, $edit['range']['end']), (string) $edit['newText']];
            }
        }

        return $found;
    }

    /** Whether the server knows what the name at this byte is. */
    public function knows(string $path, int $byte): bool
    {
        return $this->ask('textDocument/definition', ['textDocument' => ['uri' => $this->uri($path)], 'position' => $this->position($path, $byte)]) !== [];
    }

    public function text(string $path): string
    {
        return $this->texts[$path] ?? (string) @file_get_contents($this->root . '/' . $path);
    }

    /** Waits until the server is not busy, and has been so for a moment. */
    private function settle(): void
    {
        $since = microtime(true);
        while (microtime(true) - $since < self::SETTLED_SECONDS) {
            $this->read(0.05);
            if ($this->busy !== [] || $this->quiet === false) {
                $since = microtime(true);
            }
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    private function ask(string $method, array $params): array
    {
        while (true) {
            $id = ++$this->lastId;
            $this->send(['id' => $id, 'method' => $method, 'params' => $params === [] ? null : $params]);
            while (!isset($this->answers[$id])) {
                $this->read(1.0);
            }
            $answer = $this->answers[$id];
            unset($this->answers[$id]);
            if (!isset($answer['error'])) {
                return is_array($answer['result'] ?? null) ? $answer['result'] : [];
            }
            if (!in_array($answer['error']['code'] ?? null, [self::CONTENT_MODIFIED, self::SERVER_CANCELLED], true)) {
                throw new RuntimeException('`' . $this->command[0] . '`: ' . trim((string) preg_replace('~\s+~', ' ', (string) ($answer['error']['message'] ?? 'an error without a text'))));
            }
            $this->settle();
        }
    }

    /** @param array<string, mixed> $message */
    private function send(array $message): void
    {
        $body = json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->output .= 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
        while ($this->output !== '') {
            $written = @fwrite($this->pipes[0], $this->output);
            if ($written === false) {
                $this->fail('has ended');
            }
            $this->output = substr($this->output, $written);
            if ($written === 0) {
                $this->read(0.02);
            }
        }
    }

    /** Takes what the server wrote, and waits for it at most this long. */
    private function read(float $seconds): void
    {
        if (microtime(true) > $this->deadline) {
            $this->fail('did not answer in ' . self::SECONDS . ' seconds');
        }
        $read = [$this->pipes[1], $this->pipes[2]];
        $write = $except = null;
        if (@stream_select($read, $write, $except, 0, (int) ($seconds * 1_000_000)) > 0) {
            $this->error = substr($this->error . fread($this->pipes[2], 65_536), -2000);
            $this->input .= fread($this->pipes[1], 1_048_576);
            if (feof($this->pipes[1])) {
                $this->fail('has ended');
            }
        }
        while (preg_match('~\A(?:[^\r\n]+\r\n)*?Content-Length: (\d+)\r\n(?:[^\r\n]+\r\n)*\r\n~i', $this->input, $head) === 1 && strlen($this->input) >= strlen($head[0]) + (int) $head[1]) {
            $message = json_decode(substr($this->input, strlen($head[0]), (int) $head[1]), true);
            $this->input = substr($this->input, strlen($head[0]) + (int) $head[1]);
            if (is_array($message)) {
                $this->take($message);
            }
        }
    }

    /** @param array<array-key, mixed> $message */
    private function take(array $message): void
    {
        $method = $message['method'] ?? null;
        $params = (array) ($message['params'] ?? []);
        if ($method === null) {
            $this->answers[(int) ($message['id'] ?? 0)] = $message;
        } elseif (isset($message['id'])) {
            // It asks for settings, or wants to change something. It gets no settings, and nothing is changed.
            $this->send(['id' => $message['id'], 'result' => match ($method) {
                'workspace/configuration' => array_fill(0, count((array) ($params['items'] ?? [])), null),
                'workspace/applyEdit' => ['applied' => false],
                default => null,
            }]);
        } elseif ($method === '$/progress') {
            $token = (string) ($params['token'] ?? '');
            match ($params['value']['kind'] ?? null) {
                'begin' => $this->busy[$token] = true,
                'end' => $this->busy = array_diff_key($this->busy, [$token => true]),
                default => null,
            };
        } elseif ($method === 'experimental/serverStatus') {
            $this->quiet = ($params['quiescent'] ?? null) === true;
        }
    }

    private function fail(string $what): never
    {
        $lines = array_filter(array_map(trim(...), explode("\n", $this->error)));
        throw new RuntimeException('`' . $this->command[0] . '` ' . $what . ($lines === [] ? '.' : ': ' . substr((string) end($lines), 0, 300)));
    }

    private function end(): void
    {
        try {
            $this->ask('shutdown', []);
            $this->send(['method' => 'exit']);
            for ($i = 0; $i < 20 && proc_get_status($this->process)['running']; ++$i) {
                usleep(50_000);
            }
        } catch (RuntimeException) {
            // It is stopped either way.
        }
        proc_terminate($this->process, 9);
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($this->process);
    }

    private function uri(string $path): string
    {
        return 'file://' . implode('/', array_map(rawurlencode(...), explode('/', $this->root . ($path === '' ? '' : '/' . $path))));
    }

    /** The path below the root, or null for a file that is somewhere else. */
    private function path(string $uri): ?string
    {
        $path = rawurldecode(substr($uri, strlen('file://')));

        return str_starts_with($path, $this->root . '/') ? substr($path, strlen($this->root) + 1) : null;
    }

    /** @return array{line: int, character: int} */
    private function position(string $path, int $byte): array
    {
        $before = substr($this->text($path), 0, $byte);
        $start = strrpos("\n" . $before, "\n");
        $line = substr($before, (int) $start);

        return ['line' => substr_count($before, "\n"), 'character' => $this->countsBytes ? strlen($line) : $this->units($line)];
    }

    /** @param array<array-key, mixed> $position */
    private function byte(string $path, array $position): int
    {
        $text = $this->text($path);
        $start = 0;
        for ($line = (int) ($position['line'] ?? 0); $line > 0; --$line) {
            $end = strpos($text, "\n", $start);
            if ($end === false) {
                return strlen($text);
            }
            $start = $end + 1;
        }
        $character = (int) ($position['character'] ?? 0);
        if ($this->countsBytes) {
            return min($start + $character, strlen($text));
        }
        for ($byte = $start; $character > 0 && $byte < strlen($text) && $text[$byte] !== "\n"; ) {
            $first = ord($text[$byte]);
            $byte += match (true) {
                $first < 0x80 => 1,
                $first < 0xE0 => 2,
                $first < 0xF0 => 3,
                default => 4,
            };
            $character -= $first < 0xF0 ? 1 : 2;
        }

        return $byte;
    }

    /** The units of UTF-16 in a text: one for each character, and two for one that has four bytes in UTF-8. */
    private function units(string $text): int
    {
        return (int) preg_match_all('~[\x00-\x7F\xC0-\xFF]~', $text) + (int) preg_match_all('~[\xF0-\xFF]~', $text);
    }
}
