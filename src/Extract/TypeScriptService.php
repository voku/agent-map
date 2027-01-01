<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use RuntimeException;

/**
 * Asks the language service of the project's TypeScript who uses a declaration, or what a new name for a function changes
 * (`resources/typescript`). Unlike the extraction this needs the types of the whole project, and so some seconds.
 */
final readonly class TypeScriptService
{
    private const string HELPERS = __DIR__ . '/../../resources/typescript/';

    private const int SECONDS = 300;

    /** @param list<string> $files every file of the map that the compiler reads */
    public function __construct(private string $root, private array $files, private string $compiler)
    {
    }

    /** @return list<array{file: string, line: int, kind: null, name: null}> */
    public function callers(string $file, string $name): array
    {
        $uses = [];
        foreach (self::rows($this->ask('find-callers.mjs', ['file' => $file, 'name' => $name]), 'uses') as $use) {
            if (!is_string($use['file'] ?? null) || !is_int($use['line'] ?? null)) {
                throw new RuntimeException('TypeScript has a use without a place.');
            }
            $uses[] = ['file' => $use['file'], 'line' => $use['line'], 'kind' => null, 'name' => null];
        }

        return $uses;
    }

    /**
     * @return array{
     *     places: array<string, list<array{int, string}>>,
     *     unclear: list<array{path: string, line: int, why: string}>,
     *     problems: list<string>,
     * } the places by file, each with the byte where the old name starts and what takes its place
     */
    public function rename(string $file, string $name, string $newName): array
    {
        $answer = $this->ask('rename-function.mjs', ['file' => $file, 'name' => $name, 'newName' => $newName]);
        $places = $unclear = [];
        foreach (self::rows($answer, 'places') as $place) {
            if (!is_string($place['file'] ?? null) || !is_int($place['at'] ?? null) || !is_string($place['text'] ?? null)) {
                throw new RuntimeException('TypeScript renames something without a place.');
            }
            $places[$place['file']][] = [$place['at'], $place['text']];
        }
        foreach (self::rows($answer, 'unclear') as $place) {
            if (!is_string($place['file'] ?? null) || !is_int($place['line'] ?? null) || !is_string($place['why'] ?? null)) {
                throw new RuntimeException('TypeScript has an unclear use without a place.');
            }
            $unclear[] = ['path' => $place['file'], 'line' => $place['line'], 'why' => $place['why']];
        }

        return ['places' => $places, 'unclear' => $unclear, 'problems' => array_values(array_filter((array) ($answer['problems'] ?? null), is_string(...)))];
    }

    /**
     * @param array<string, string> $question
     *
     * @return array<array-key, mixed>
     */
    private function ask(string $helper, array $question): array
    {
        $run = ToolProcess::run(['node', self::HELPERS . $helper], json_encode([
            'root' => $this->root,
            ...$question,
            'files' => $this->files,
            'compiler' => $this->compiler,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), self::SECONDS);
        $answer = $run->exitCode === 0 ? json_decode($run->output, true) : null;
        if (!is_array($answer)) {
            $error = trim($run->error);
            throw new RuntimeException('TypeScript did not answer: ' . match (true) {
                $run->exitCode === null => 'Node.js: ' . $error . '.',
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
    private static function rows(array $answer, string $key): array
    {
        $rows = $answer[$key] ?? null;
        if (!is_array($rows) || array_filter($rows, is_array(...)) !== $rows) {
            throw new RuntimeException('TypeScript answered without "' . $key . '".');
        }

        return array_values($rows);
    }
}
