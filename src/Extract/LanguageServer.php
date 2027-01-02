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

    private const int SECONDS_TO_END = 3;

    private const float SETTLED_SECONDS = 0.3;

    /** One character of UTF-8. A byte that belongs to none is taken for one by itself. */
    private const string CHARACTER = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}|[\x80-\xFF]';

    private const int MOST_TRIES = 20;

    private const int CONTENT_MODIFIED = -32801;

    private const int SERVER_CANCELLED = -32802;

    /** Class, enum, interface and struct, as the protocol numbers them. */
    private const array TYPES = [5, 10, 11, 23];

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

    /** @var array<string, string> the other texts, as they are on the disk */
    private array $read = [];

    /** @var array<string, list<int>> where the lines of a text start, by path */
    private array $lines = [];

    /** @var array<string, true> where else the last question for the uses found some */
    private array $outside = [];

    private float $deadline;

    /** @param non-empty-list<string> $command */
    private function __construct(private readonly array $command, private readonly string $root, private readonly string $language)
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
    }

    /** @param array<string, mixed> $options what this server wants to know at its start */
    private function start(array $options): void
    {
        $uri = $this->uri('');
        $started = $this->ask('initialize', [
            'processId' => getmypid(),
            'rootUri' => $uri,
            'rootPath' => $this->root,
            'workspaceFolders' => [['uri' => $uri, 'name' => basename($this->root)]],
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
        $server = new self($command, rtrim($root, '/'), $language);
        try {
            $server->start($options);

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
        unset($this->lines[$path]);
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
            // Of several declarations with one name, such as overloads, a server can list only the last.
            $written = $try === 0 ? null : $this->byteOf($path, $firstLine, $name);
            if ($written !== null && $this->line($path, $written) === $firstLine) {
                return $written;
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
            $found = $this->outside = [];
            $answer = $this->ask('textDocument/references', [
                'textDocument' => ['uri' => $this->uri($path)],
                'position' => $this->position($path, $byte),
                'context' => ['includeDeclaration' => true],
            ]);
            if ($this->busy !== [] || $this->quiet === false) {
                $before = null;
                continue;
            }
            foreach ($answer as $one) {
                $uri = is_array($one) ? (string) ($one['uri'] ?? '') : '';
                $file = $this->path($uri);
                if ($file === null) {
                    $this->outside[$uri] = true;
                } else {
                    $found[$file][] = $this->byte($file, $one['range']['start'] ?? null);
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

    /** @return list<string> files outside of the project in which `references()` found uses */
    public function outside(): array
    {
        return array_keys($this->outside);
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
                $found[$file][] = [$this->byte($file, $edit['range']['start'] ?? null), $this->byte($file, $edit['range']['end'] ?? null), (string) ($edit['newText'] ?? '')];
            }
        }

        return $found;
    }

    /**
     * Every declaration that the name at this byte can mean: none when the server does not know it, or not this file.
     *
     * @return list<array{?string, int}> the path, which is null outside of the project, and the byte
     */
    public function definitions(string $path, int $byte): array
    {
        $answer = $this->ask('textDocument/definition', ['textDocument' => ['uri' => $this->uri($path)], 'position' => $this->position($path, $byte)], []);
        $found = [];
        foreach (array_is_list($answer) ? $answer : [$answer] as $one) {
            $file = is_array($one) ? $this->path((string) ($one['uri'] ?? '')) : null;
            $found[] = [$file, $file === null ? 0 : $this->byte($file, $one['range']['start'] ?? null)];
        }

        return $found;
    }

    /**
     * The methods for which the one at this byte can stand, or which can stand for it, such as the one of an interface. None when
     * the server cannot say it.
     *
     * @return list<array{string, ?string, int}> where it is in words, the path, which is null in a library, and the byte
     */
    public function counterparts(string $path, int $byte, string $name): array
    {
        $found = [];
        foreach ($this->ask('textDocument/implementation', ['textDocument' => ['uri' => $this->uri($path)], 'position' => $this->position($path, $byte)], []) as $one) {
            $uri = is_array($one) ? (string) ($one['uri'] ?? '') : '';
            $line = $one['range']['start']['line'] ?? null;
            $file = $this->path($uri);
            if (!str_starts_with($uri, 'file://') || !is_int($line)) {
                continue;
            }
            $absolute = rawurldecode(substr($uri, strlen('file://')));
            $lines = explode("\n", $file === null ? (string) @file_get_contents($absolute) : $this->text($file), $line + 2);
            // For a method without one, a server can name the whole type.
            if (preg_match('~(?<!\w)' . preg_quote($name, '~') . '(?!\w)~', $lines[$line] ?? '') === 1) {
                $found[] = [($file ?? basename(dirname($absolute)) . '/' . basename($absolute)) . ':' . ($line + 1), $file, $file === null ? 0 : $this->byte($file, $one['range']['start'])];
            }
        }

        return $found;
    }

    /**
     * The fields and methods of this name in the types of a file.
     *
     * @return list<array{string, int}> the type, and the byte of the name
     */
    public function members(string $path, string $name): array
    {
        $found = [];
        $open = array_map(static fn (mixed $one): array => ['', $one], $this->ask('textDocument/documentSymbol', ['textDocument' => ['uri' => $this->uri($path)]], []));
        while ($open !== []) {
            [$type, $symbol] = array_shift($open);
            if (!is_array($symbol)) {
                continue;
            }
            $itself = (string) ($symbol['name'] ?? '');
            if ($type !== '' && $itself === $name) {
                $found[] = [$type, $this->byte($path, $symbol['selectionRange']['start'] ?? null)];
            }
            foreach ((array) ($symbol['children'] ?? []) as $child) {
                $open[] = [in_array($symbol['kind'] ?? null, self::TYPES, true) ? $itself : '', $child];
            }
        }

        return $found;
    }

    public function text(string $path): string
    {
        return $this->texts[$path] ?? $this->read[$path] ??= (string) @file_get_contents($this->root . '/' . $path);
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
     * @param ?array<array-key, mixed> $otherwise the answer when the server has an error for it
     *
     * @return array<array-key, mixed>
     */
    private function ask(string $method, array $params, ?array $otherwise = null): array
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
                return $otherwise ?? throw new RuntimeException('`' . $this->command[0] . '`: ' . trim((string) preg_replace('~\s+~', ' ', (string) ($answer['error']['message'] ?? 'an error without a text'))));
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
        if (preg_match('~\A(?!Content-)[^\n]+\n~i', $this->input, $line) === 1) {
            $this->fail('writes something else than messages, such as `' . substr(trim($line[0]), 0, 200) . '`');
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
        $this->deadline = microtime(true) + self::SECONDS_TO_END;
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

    /** @return list<int> */
    private function lines(string $path): array
    {
        if (!isset($this->lines[$path])) {
            preg_match_all('~\n~', $this->text($path), $found, PREG_OFFSET_CAPTURE);
            $this->lines[$path] = [0, ...array_map(static fn (array $one): int => $one[1] + 1, $found[0])];
        }

        return $this->lines[$path];
    }

    /** Where a name stands first after the start of a line, or null. With `$after` it has to come after this text. */
    public function byteOf(string $path, int $line, string $name, string $after = ''): ?int
    {
        $start = $this->lines($path)[$line - 1] ?? null;

        return $start !== null && preg_match('~' . preg_quote($after, '~') . '.*?(?<!\w)\K' . preg_quote($name, '~') . '(?!\w)~s', $this->text($path), $match, PREG_OFFSET_CAPTURE, $start) === 1 ? $match[0][1] : null;
    }

    /** The number of the line that has this byte, from 1. */
    public function line(string $path, int $byte): int
    {
        $lines = $this->lines($path);
        for ($low = 0, $high = count($lines) - 1; $low < $high;) {
            $middle = intdiv($low + $high + 1, 2);
            $lines[$middle] <= $byte ? $low = $middle : $high = $middle - 1;
        }

        return $low + 1;
    }

    /** @return array{line: int, character: int} */
    private function position(string $path, int $byte): array
    {
        $line = $this->line($path, $byte) - 1;
        $start = $this->lines($path)[$line];

        return ['line' => $line, 'character' => $this->countsBytes ? $byte - $start : self::units(substr($this->text($path), $start, $byte - $start))];
    }

    private function byte(string $path, mixed $position): int
    {
        if (!is_array($position) || !is_int($position['line'] ?? null)) {
            $this->fail('gave an answer without a place in ' . $path);
        }
        $text = $this->text($path);
        $start = $this->lines($path)[$position['line']] ?? strlen($text);
        $character = (int) ($position['character'] ?? 0);
        if ($this->countsBytes || $character === 0) {
            return min($start + $character, strlen($text));
        }
        $line = substr($text, $start, strcspn($text, "\n", $start));
        preg_match_all('~' . self::CHARACTER . '~', $line, $characters);
        $byte = $start;
        foreach ($characters[0] as $one) {
            if ($character <= 0) {
                break;
            }
            $byte += strlen($one);
            $character -= strlen($one) === 4 ? 2 : 1;
        }

        return $byte;
    }

    /** The units of UTF-16 in a text: one for each character, and two for one that has four bytes in UTF-8. */
    private static function units(string $text): int
    {
        preg_match_all('~' . self::CHARACTER . '~', $text, $characters);

        return array_sum(array_map(static fn (string $one): int => strlen($one) === 4 ? 2 : 1, $characters[0]));
    }
}
