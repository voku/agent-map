<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;

final readonly class BloodLanguage implements Language, FindsCallers, FindsDeclarations, RenamesFunctions
{
    private const int SECONDS = 120;

    public function name(): string
    {
        return 'blood';
    }

    public function backend(): string
    {
        return 'blood-declarations';
    }

    public function suffixes(): array
    {
        return ['.blood'];
    }

    public function reads(string $path): bool
    {
        return true;
    }

    public function isGenerated(string $relativePath): bool
    {
        return false;
    }

    public function extractor(): SymbolExtractor
    {
        return new BloodSymbolExtractor();
    }

    public function isCacheable(): bool
    {
        return true;
    }

    public function missing(string $root): ?string
    {
        return null;
    }

    public function declarationsIn(string $source): DeclarationLines
    {
        return new BloodDeclarations($source);
    }

    public function callersOf(AgentMapIndex $index, Declaration $declaration): CallEdges
    {
        $namespace = (string) $declaration->file->namespace;
        $target = ($namespace === '' ? '' : $namespace . '.') . $declaration->name();
        $run = ToolProcess::run(['blood', 'show', '--callers', $target, '--frozen', '--json'], '', self::SECONDS, $index->root);
        if ($run->exitCode === null) {
            throw new RuntimeException('`blood show --callers` did not answer: ' . $run->error . '.');
        }
        // For code that does not compile the exit code is 0 as well, so only the list itself is an answer.
        $answer = json_decode($run->output, true);
        $callers = is_array($answer) && ($answer['target'] ?? null) === $target ? $answer['callers'] ?? null : null;
        if (!is_array($callers) || count($callers) !== ($answer['count'] ?? null)) {
            $reason = is_array($answer) ? $answer['message'] ?? (is_array($answer['diagnostics'] ?? null) ? $answer['diagnostics'][0] ?? null : null) : null;
            throw new RuntimeException('`blood show --callers` did not answer: '
                . (is_string($reason) ? strtok($reason, "\n") : 'exit code ' . $run->exitCode . '.'));
        }

        $found = [];
        foreach ($callers as $caller) {
            if (!is_array($caller) || !is_string($caller['name'] ?? null) || !is_string($caller['file'] ?? null) || !is_int($caller['line'] ?? null)) {
                throw new RuntimeException('`blood show --callers` has a caller without a name or a place.');
            }
            $found[] = [
                'kind' => is_string($caller['kind'] ?? null) ? $caller['kind'] : 'function',
                'name' => $caller['name'],
                'file' => $caller['file'],
                'line' => $caller['line'],
            ];
        }

        return CallEdges::usedAt($index, $declaration, $this->name(), $found);
    }

    public function isFunctionName(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
    }

    public function renameFunction(AgentMapIndex $index, Declaration $function, string $newName): FunctionRename
    {
        return (new BloodRewrite())->rename($index->root, $function->file, $function->symbol, $newName);
    }

    public function isSameName(string $one, string $other): bool
    {
        return $one === $other;
    }

    public function mentions(string $source, string $name): array
    {
        return BloodSymbolExtractor::mentions($source, $name);
    }
}
