<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use RuntimeException;

/**
 * Asks a program who uses a declaration, or what a new name for a function changes. agent-map's own scripts for TypeScript
 * (`resources/typescript`) are such a program, and so is the one that a project has for its language.
 *
 * It gets one JSON object on stdin and writes one to stdout:
 *
 *     {"do": "callers", "root": "/abs/project", "file": "src/a.zz", "name": "total", "files": ["src/a.zz", ...]}
 *     {"uses": [{"file": "src/b.zz", "line": 7}, ...]}
 *
 *     {"do": "rename", "root": ..., "file": ..., "name": "total", "newName": "sum", "files": [...]}
 *     {"places": [{"file": "src/b.zz", "at": 120, "text": "sum"}, ...],
 *      "unclear": [{"file": "src/c.zz", "line": 7, "why": "..."}, ...], "problems": ["..."]}
 *
 * `uses` has every use, without the declaration itself. `at` is the byte where the old name starts, and `text` what takes its
 * place; the declaration is one of the places. `unclear` are places that can mean the function and keep the old name, and
 * `problems` say why it cannot be renamed like this. It changes no file. When it has no whole answer, it ends with another
 * exit code than 0 and says why on stderr.
 */
final readonly class LanguageTool
{
    private const int SECONDS = 300;

    /**
     * @param string $who        as it is named in a message
     * @param string $root       where it runs
     * @param array<string, mixed> $facts what it is told with every question, such as every file of the map in its language
     */
    public function __construct(private string $who, private string $root, private array $facts)
    {
    }

    /**
     * @param non-empty-list<string> $command
     *
     * @return list<array{file: string, line: int, kind: null, name: null}>
     */
    public function callers(array $command, string $file, string $name): array
    {
        $uses = [];
        foreach ($this->rows($this->ask($command, ['do' => 'callers', 'file' => $file, 'name' => $name]), 'uses') as $use) {
            if (!is_string($use['file'] ?? null) || !is_int($use['line'] ?? null)) {
                throw new RuntimeException($this->who . ' has a use without a place.');
            }
            $uses[] = ['file' => $use['file'], 'line' => $use['line'], 'kind' => null, 'name' => null];
        }

        return $uses;
    }

    /**
     * @param non-empty-list<string> $command
     *
     * @return array{
     *     places: array<string, list<array{int, string}>>,
     *     unclear: list<array{path: string, line: int, why: string}>,
     *     problems: list<string>,
     * } the places by file, each with the byte where the old name starts and what takes its place
     */
    public function rename(array $command, string $file, string $name, string $newName): array
    {
        $answer = $this->ask($command, ['do' => 'rename', 'file' => $file, 'name' => $name, 'newName' => $newName]);
        $places = $unclear = [];
        foreach ($this->rows($answer, 'places') as $place) {
            if (!is_string($place['file'] ?? null) || !is_int($place['at'] ?? null) || !is_string($place['text'] ?? null)) {
                throw new RuntimeException($this->who . ' renames something without a place.');
            }
            $places[$place['file']][] = [$place['at'], $place['text']];
        }
        foreach ($this->rows($answer, 'unclear') as $place) {
            if (!is_string($place['file'] ?? null) || !is_int($place['line'] ?? null) || !is_string($place['why'] ?? null)) {
                throw new RuntimeException($this->who . ' has an unclear use without a place.');
            }
            $unclear[] = ['path' => $place['file'], 'line' => $place['line'], 'why' => $place['why']];
        }

        return ['places' => $places, 'unclear' => $unclear, 'problems' => array_values(array_filter((array) ($answer['problems'] ?? null), is_string(...)))];
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string>  $question
     *
     * @return array<array-key, mixed>
     */
    private function ask(array $command, array $question): array
    {
        $run = ToolProcess::run($command, json_encode(['root' => $this->root, ...$question, ...$this->facts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), self::SECONDS, $this->root);
        $answer = $run->exitCode === 0 ? json_decode($run->output, true) : null;
        if (!is_array($answer)) {
            $error = trim($run->error);
            throw new RuntimeException($this->who . ' did not answer: ' . match (true) {
                $run->exitCode === null => '`' . $command[0] . '`: ' . $error . '.',
                $error !== '' => $run->exitCode === 1 && !str_contains($error, "\n") ? $error : 'exit code ' . $run->exitCode . ', ' . substr($error, 0, 500),
                default => 'exit code ' . $run->exitCode . '.',
            });
        }

        return $answer;
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @return list<array<array-key, mixed>>
     */
    private function rows(array $answer, string $key): array
    {
        $rows = $answer[$key] ?? null;
        if (!is_array($rows) || array_filter($rows, is_array(...)) !== $rows) {
            throw new RuntimeException($this->who . ' answered without "' . $key . '".');
        }

        return array_values($rows);
    }
}
