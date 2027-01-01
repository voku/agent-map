<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use RuntimeException;

/**
 * Asks the language service of the project's TypeScript who uses a declaration (`resources/typescript/find-callers.mjs`).
 * Unlike the extraction this needs the types of the whole project, and so some seconds.
 */
final readonly class TypeScriptCallers
{
    private const string HELPER = __DIR__ . '/../../resources/typescript/find-callers.mjs';

    private const int SECONDS = 300;

    /**
     * @param list<string> $files every file of the map that the compiler reads
     *
     * @return list<array{file: string, line: int, kind: null, name: null}>
     */
    public static function of(string $root, string $file, string $name, array $files, string $compiler): array
    {
        $run = ToolProcess::run(['node', self::HELPER], json_encode([
            'root' => $root,
            'file' => $file,
            'name' => $name,
            'files' => $files,
            'compiler' => $compiler,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), self::SECONDS);
        $answer = $run->exitCode === 0 ? json_decode($run->output, true) : null;
        if (!is_array($answer) || !is_array($answer['uses'] ?? null)) {
            $error = trim($run->error);
            throw new RuntimeException('TypeScript did not answer: ' . match (true) {
                $run->exitCode === null => 'Node.js: ' . $error . '.',
                $error !== '' => $run->exitCode === 1 && !str_contains($error, "\n") ? $error : 'exit code ' . $run->exitCode . ', ' . substr($error, 0, 500),
                default => 'exit code ' . $run->exitCode . '.',
            });
        }

        $uses = [];
        foreach ($answer['uses'] as $use) {
            if (!is_array($use) || !is_string($use['file'] ?? null) || !is_int($use['line'] ?? null)) {
                throw new RuntimeException('TypeScript has a use without a place.');
            }
            $uses[] = ['file' => $use['file'], 'line' => $use['line'], 'kind' => null, 'name' => null];
        }

        return $uses;
    }
}
