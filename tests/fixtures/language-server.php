<?php

declare(strict_types=1);

// A language server for the tests, of a language where a line `fn total(n) { ... }` declares a function. It behaves as real
// ones do: it is busy at first and then knows only half, it asks for settings, and it counts as UTF-16 does.

final class TestLanguageServer
{
    /** @var array<string, string> by path */
    private array $texts = [];

    private int $asked = 0;

    private bool $hasSettings = false;

    public function __construct(private readonly string $root)
    {
        foreach (glob($root . '/*.zz') ?: [] as $file) {
            $this->texts[basename($file)] = (string) file_get_contents($file);
        }
    }

    public function run(): void
    {
        while (($head = fgets(STDIN)) !== false) {
            fgets(STDIN);
            $message = json_decode((string) stream_get_contents(STDIN, (int) substr($head, strlen('Content-Length: '))), true, 64, JSON_THROW_ON_ERROR);
            if (!isset($message['method'])) {
                $this->hasSettings = $message['result'] === [null];
                $this->send(['method' => '$/progress', 'params' => ['token' => 1, 'value' => ['kind' => 'end']]]);
                continue;
            }
            $params = $message['params'] ?? [];
            if ($message['method'] === 'initialized') {
                $this->send(['method' => '$/progress', 'params' => ['token' => 1, 'value' => ['kind' => 'begin']]]);
                // The answer comes while the client sends a long text.
                $this->send(['id' => 'settings', 'method' => 'workspace/configuration', 'params' => ['items' => [['section' => 'zz']]]]);
            }
            if ($message['method'] === 'exit') {
                return;
            }
            $file = basename($params['textDocument']['uri'] ?? '');
            if ($message['method'] === 'textDocument/didOpen' || $message['method'] === 'textDocument/didChange') {
                $this->texts[$file] = $params['textDocument']['text'] ?? $params['contentChanges'][0]['text'];
            }
            if (isset($message['id'])) {
                try {
                    $this->send(['id' => $message['id'], 'result' => $this->answer($message['method'], $file, $params)]);
                } catch (DomainException $exception) {
                    $this->send(['id' => $message['id'], 'error' => ['code' => $exception->getCode(), 'message' => $exception->getMessage()]]);
                }
            }
        }
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return ?array<array-key, mixed>
     */
    private function answer(string $method, string $file, array $params): ?array
    {
        if ($method === 'initialize') {
            return ['capabilities' => ['textDocumentSync' => 1]];
        }
        if ($method === 'textDocument/documentSymbol') {
            preg_match_all('~^fn \K\w+~m', $this->texts[$file], $found, PREG_OFFSET_CAPTURE);

            return array_map(fn (array $one): array => ['name' => $one[0], 'selectionRange' => $this->range($file, $one[1], strlen($one[0]))], $found[0]);
        }
        if (!in_array($method, ['textDocument/references', 'textDocument/definition', 'textDocument/rename'], true)) {
            return null;
        }
        $name = $this->nameAt($file, $params['position']);
        if ($method === 'textDocument/definition') {
            $found = [];
            foreach ($this->isKnown($file, $name['at']) ? $this->texts : [] as $path => $text) {
                if (preg_match('~^fn \K' . $name['name'] . '\b~m', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                    $found[] = ['uri' => 'file://' . $this->root . '/' . $path, 'range' => $this->range($path, $match[0][1], strlen($name['name']))];
                }
            }

            return $found;
        }
        if ($method === 'textDocument/references' && ++$this->asked === 1) {
            throw new DomainException('content modified', -32801);
        }
        $places = [];
        foreach ($this->texts as $path => $text) {
            preg_match_all('~(?<!\w)' . $name['name'] . '(?!\w)~', $text, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [, $at]) {
                if ($this->isKnown($path, $at) && ($this->asked !== 2 || $path === $file)) {
                    $places[] = ['uri' => 'file://' . $this->root . '/' . $path, 'range' => $this->range($path, $at, strlen($name['name']))];
                }
            }
        }
        if (!$this->hasSettings) {
            throw new DomainException('no settings', 1);
        }
        if ($method === 'textDocument/references') {
            return $places;
        }
        if ($params['newName'] === 'refused') {
            throw new DomainException("no,\nnot this one", -32600);
        }
        $changes = [];
        foreach ($places as $place) {
            $changes[$place['uri']][] = ['range' => $place['range'], 'newText' => $params['newName']];
        }

        return ['changes' => $changes];
    }

    /** Not behind a value, in a comment, or where the function of the line has a parameter of this name. */
    private function isKnown(string $file, int $at): bool
    {
        $start = (int) strrpos("\n" . substr($this->texts[$file], 0, $at), "\n");
        $before = substr($this->texts[$file], $start, $at - $start);
        $name = [substr($this->texts[$file], $at, strspn(strtolower($this->texts[$file]), 'abcdefghijklmnopqrstuvwxyz_0123456789', $at))];

        return !str_ends_with($before, '.') && !str_contains($before, '#') && preg_match('~^fn \w+\([^)]*\b' . $name[0] . '\b~', $before) !== 1;
    }

    /**
     * @param array{line: int, character: int} $position
     *
     * @return array{name: string, at: int}
     */
    private function nameAt(string $file, array $position): array
    {
        $at = 0;
        for ($line = $position['line']; $line > 0; --$line) {
            $at = (int) strpos($this->texts[$file], "\n", $at) + 1;
        }
        $units = mb_convert_encoding(substr($this->texts[$file], $at), 'UTF-16LE', 'UTF-8');
        $at += strlen(mb_convert_encoding(substr($units, 0, $position['character'] * 2), 'UTF-8', 'UTF-16LE'));
        $name = [substr($this->texts[$file], $at, strspn(strtolower($this->texts[$file]), 'abcdefghijklmnopqrstuvwxyz_0123456789', $at))];

        return ['name' => $name[0], 'at' => $at];
    }

    /** @return array<string, array{line: int, character: int}> */
    private function range(string $file, int $at, int $length): array
    {
        $before = substr($this->texts[$file], 0, $at);
        $line = substr($before, (int) strrpos("\n" . $before, "\n"));
        $character = intdiv(strlen(mb_convert_encoding($line, 'UTF-16LE', 'UTF-8')), 2);

        return ['start' => ['line' => substr_count($before, "\n"), 'character' => $character], 'end' => ['line' => substr_count($before, "\n"), 'character' => $character + $length]];
    }

    /** @param array<string, mixed> $message */
    private function send(array $message): void
    {
        $body = json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR);
        fwrite(STDOUT, 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }
}

(new TestLanguageServer((string) getcwd()))->run();
