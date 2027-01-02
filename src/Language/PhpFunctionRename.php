<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use ReflectionFunction;
use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;

/** The places of a PHP function, which are those that PHPStan recorded for the map, and the rules of PHP for its new name. */
final readonly class PhpFunctionRename
{
    private const string BY = 'phpstan';

    private FunctionNameLocator $locator;

    private string $newFqn;

    public function __construct(private AgentMapIndex $index, private Declaration $function, private string $newName)
    {
        $this->locator = new FunctionNameLocator($index->root);
        $fqn = ltrim($function->symbol->fqn, '\\');
        $this->newFqn = substr($fqn, 0, strlen($fqn) - strlen($function->symbol->name)) . $newName;
    }

    public function plan(): FunctionRename
    {
        $problems = $this->forbidden();
        if ($problems !== []) {
            return FunctionRename::refused(self::BY, $problems);
        }

        $symbol = $this->function->symbol;
        $places = $unclear = [];
        try {
            $declared = $this->locator->declaration($this->function->file->path, $symbol->lineStart, $symbol->lineEnd, $symbol->name);
            $places[$this->function->file->path][] = [$declared['start_file_pos'], $this->newName];
        } catch (RuntimeException $exception) {
            $problems[] = $exception->getMessage();
        }
        foreach ($this->index->relations as $relation) {
            if ($relation->kind !== 'calls') {
                continue;
            }
            $at = sprintf('%s:%d-%d', $relation->file, $relation->lineStart, $relation->lineEnd);
            $others = array_diff($relation->targetIds, [$symbol->id()]);
            if (!in_array($symbol->id(), $relation->targetIds, true)) {
                if ($relation->resolution === 'dynamic' && $relation->targetIds === ['unresolved:calls'] && $relation->receiverType === null
                    && $this->locator->isDynamicFunctionCall($relation->file, $relation->lineStart, $relation->lineEnd)) {
                    $unclear[] = ['path' => $relation->file, 'line' => $relation->lineStart, 'why' => 'A dynamic function call may invoke the renamed function at runtime.'];
                }
            } elseif ($others !== []) {
                $problems[] = 'Call at ' . $at . ' can target both the renamed function and outside symbol(s): ' . implode(', ', $others) . '.';
            } elseif ($relation->resolution !== 'phpstan_resolved') {
                $problems[] = 'Function call at ' . $at . ' reaches the target with unsupported resolution "' . $relation->resolution . '".';
            } else {
                try {
                    $call = $this->locator->call($relation->file, $relation->lineStart, $relation->lineEnd, $symbol->name, $relation->startFilePos, $relation->endFilePos);
                    $places[$relation->file][] = [$call['start_file_pos'], $this->newName];
                } catch (RuntimeException $exception) {
                    $problems[] = $exception->getMessage();
                }
            }
        }
        $problems = [...$problems, ...$this->otherMeanings(array_keys($places))];

        return $problems !== [] ? FunctionRename::refused(self::BY, $problems) : FunctionRename::of(self::BY, $places, $unclear);
    }

    /** @return list<string> what the map alone has against it */
    private function forbidden(): array
    {
        $symbol = $this->function->symbol;
        $problems = [];
        if (!str_ends_with($this->index->backend, '+phpstan')) {
            $problems[] = 'Function rename requires a PHPStan-backed map so call identity is semantic rather than textual.';
        }
        if ($symbol->reconciliationStatus === 'conflict') {
            $problems[] = 'Cannot rename a function whose structural and semantic identity conflict: ' . $symbol->fqn;
        }
        foreach ($this->functions() as $fqn => [$id, $written]) {
            if ($id !== $symbol->id() && $fqn === strtolower($this->newFqn)) {
                $problems[] = 'Replacement function identity collides with indexed function ' . $written . '.';
            }
        }

        return $problems;
    }

    /**
     * Where the new name already means another function, or would take a call from one. Without this, the program can still
     * run after the rename and do something else.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function otherMeanings(array $paths): array
    {
        $problems = [];
        foreach ($paths as $path) {
            if ($this->locator->importsFunction($path, $this->newName)) {
                $problems[] = $path . ' already imports a function as ' . $this->newName . '.';
            }
        }
        $isGlobal = !str_contains($this->newFqn, '\\');
        if ($isGlobal && function_exists($this->newName) && (new ReflectionFunction($this->newName))->isInternal()) {
            $problems[] = 'PHP itself has the function ' . strtolower($this->newName) . '.';
        }
        $functions = $this->functions();
        foreach ($this->index->relations as $relation) {
            if ($relation->kind !== 'calls' || $relation->startFilePos === null) {
                continue;
            }
            $at = sprintf('Call at %s:%d-%d ', $relation->file, $relation->lineStart, $relation->lineEnd);
            if ($isGlobal && in_array($this->function->id(), $relation->targetIds, true)) {
                $namespaced = $this->locator->nameInNamespace($relation->file, $relation->startFilePos);
                $other = $namespaced === null ? null : $functions[strtolower(substr($namespaced, 0, (int) strrpos($namespaced, '\\')) . '\\' . $this->newName)] ?? null;
                if ($other !== null) {
                    $problems[] = $at . 'would reach ' . $other[1] . ' instead.';
                }
            } elseif (!$isGlobal && strcasecmp($relation->targetIds[0], 'function:' . $this->newName) === 0
                && strcasecmp((string) $this->locator->nameInNamespace($relation->file, $relation->startFilePos), $this->newFqn) === 0) {
                $problems[] = $at . 'means the global function ' . substr($relation->targetIds[0], strlen('function:')) . ' and would reach the renamed one.';
            }
        }

        return $problems;
    }

    /** @return array<string, array{string, string}> the id and the written name of every PHP function, by its name in small letters */
    private function functions(): array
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
