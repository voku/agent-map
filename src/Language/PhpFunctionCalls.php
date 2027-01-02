<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\RelationEntry;

/**
 * What the recorded calls do not say of a PHP function. PHPStan reports no call in code that it takes for unreachable, in a
 * trait that no class uses and in a file that it skips, and none of a function that it does not know.
 */
final readonly class PhpFunctionCalls
{
    public function __construct(private AgentMapIndex $index, private FunctionNameLocator $locator)
    {
    }

    /**
     * Calls that are written with the name of this function, and for which the map has no target.
     *
     * @return list<array{path: string, line: int, line_end: int, start_file_pos: int, end_file_pos: int}>
     */
    public function withoutATarget(string $fqn): array
    {
        $short = substr($fqn, (int) strrpos('\\' . $fqn, '\\'));
        $functions = $this->functions();
        $calls = [];
        foreach ($this->index->files as $file) {
            if ($file->language !== PhpLanguage::NAME) {
                continue;
            }
            try {
                foreach ($this->locator->has($file->path, $short) ? $this->locator->callsOf($file->path, $fqn, $functions) : [] as $call) {
                    $calls[$file->path][$call['start_file_pos']] = ['path' => $file->path, ...$call];
                }
            } catch (RuntimeException) {
                // A file that is gone or that PHP cannot read has no call either.
            }
        }
        foreach ($calls === [] ? [] : $this->index->relations as $relation) {
            if ($relation->kind === 'calls' && $relation->startFilePos !== null && $relation->targetIds !== ['unresolved:calls']) {
                unset($calls[$relation->file][$relation->startFilePos]);
            }
        }

        return array_merge(...array_map(array_values(...), array_values($calls)));
    }

    /** @return list<RelationEntry> `$name()`, which can be a call of every function */
    public function throughAValue(): array
    {
        return array_values(array_filter($this->index->relations, fn (RelationEntry $relation): bool => $relation->kind === 'calls'
            && $relation->resolution === 'dynamic' && $relation->targetIds === ['unresolved:calls'] && $relation->receiverType === null
            && $this->locator->isDynamicFunctionCall($relation->file, $relation->lineStart, $relation->lineEnd)));
    }

    /** @return array<string, array{string, string}> the id and the written name of every PHP function, by its name in small letters */
    public function functions(): array
    {
        $functions = [];
        foreach ($this->index->files as $file) {
            foreach ($file->language === PhpLanguage::NAME ? $file->symbols : [] as $symbol) {
                if ($symbol->kind === 'function') {
                    $functions[strtolower(ltrim($symbol->fqn, '\\'))] = [$symbol->id(), $symbol->fqn];
                }
            }
        }

        return $functions;
    }
}
