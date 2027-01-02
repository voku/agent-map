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

    private PhpFunctionCalls $calls;

    private string $newFqn;

    public function __construct(private AgentMapIndex $index, private Declaration $function, private string $newName)
    {
        $this->locator = new FunctionNameLocator($index->root);
        $this->calls = new PhpFunctionCalls($index, $this->locator);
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
                continue;
            }
            if ($others !== []) {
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
        foreach ($this->calls->throughAValue() as $call) {
            $unclear[] = ['path' => $call->file, 'line' => $call->lineStart, 'why' => 'A dynamic function call may invoke the renamed function at runtime.'];
        }
        $fqn = ltrim($symbol->fqn, '\\');
        foreach ($this->calls->withoutATarget($fqn) as $call) {
            $unclear[] = ['path' => $call['path'], 'line' => $call['line'], 'why' => 'PHPStan did not analyse this call of ' . $symbol->name . '(), and it keeps the old name.'];
        }
        foreach ($this->index->files as $file) {
            if ($file->language !== PhpLanguage::NAME || !$this->locator->has($file->path, $symbol->name)) {
                continue;
            }
            try {
                foreach ($this->locator->namedInTexts($file->path, $fqn) as $line) {
                    $unclear[] = ['path' => $file->path, 'line' => $line, 'why' => 'This text is the name of the function and can become a call, and it does not change.'];
                }
            } catch (RuntimeException) {
                $unclear[] = ['path' => $file->path, 'line' => 1, 'why' => 'PHP cannot read this file, which has the name somewhere.'];
            }
        }
        $problems = [...$problems, ...$this->otherMeanings($places)];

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
        $other = $this->calls->functions()[strtolower($this->newFqn)] ?? null;
        if ($other !== null && $other[0] !== $symbol->id()) {
            $problems[] = 'Replacement function identity collides with indexed function ' . $other[1] . '.';
        }
        // PHPStan also knows functions of files that the map does not have.
        foreach ($other === null && !$this->isOfPhp() ? $this->index->relations : [] as $relation) {
            if ($relation->kind === 'calls' && strcasecmp($relation->targetIds[0], 'function:' . $this->newFqn) === 0) {
                $problems[] = sprintf('%s:%d calls a function %s already, which is not in the map.', $relation->file, $relation->lineStart, $this->newFqn);
            }
        }

        return $problems;
    }

    private function isOfPhp(): bool
    {
        return !str_contains($this->newFqn, '\\') && function_exists($this->newName) && (new ReflectionFunction($this->newName))->isInternal();
    }

    /**
     * Where the new name already means another function, or would take a call from one. Without this, the program can still
     * run after the rename and do something else.
     *
     * @param array<string, list<array{int, string}>> $places
     *
     * @return list<string>
     */
    private function otherMeanings(array $places): array
    {
        $problems = [];
        foreach ($places as $path => $in) {
            if ($this->locator->importsFunction($path, $this->newName, ...array_column($in, 0))) {
                $problems[] = $path . ' already imports a function as ' . $this->newName . '.';
            }
        }
        $isGlobal = !str_contains($this->newFqn, '\\');
        if ($this->isOfPhp()) {
            $problems[] = 'PHP itself has the function ' . strtolower($this->newName) . '.';
        }
        $functions = $this->calls->functions();
        foreach ($this->index->relations as $relation) {
            if ($relation->kind !== 'calls' || $relation->startFilePos === null) {
                continue;
            }
            $at = sprintf('Call at %s:%d-%d ', $relation->file, $relation->lineStart, $relation->lineEnd);
            if ($isGlobal && in_array($this->function->id(), $relation->targetIds, true)) {
                // Also when the old name is imported there, because the new one is not.
                $namespace = $this->locator->namespaceAt($relation->file, $relation->startFilePos);
                $other = $namespace === null ? null : $functions[strtolower($namespace . '\\' . $this->newName)] ?? null;
                if ($other !== null) {
                    $problems[] = $at . 'would reach ' . $other[1] . ' instead.';
                }
            } elseif (!$isGlobal && strcasecmp($relation->targetIds[0], 'function:' . $this->newName) === 0
                && strcasecmp((string) $this->locator->nameInNamespace($relation->file, $relation->startFilePos), $this->newFqn) === 0) {
                $problems[] = $at . 'means the global function ' . substr($relation->targetIds[0], strlen('function:')) . ' and would reach the renamed one.';
            }
        }

        foreach ($this->calls->withoutATarget($this->newFqn) as $call) {
            $problems[] = sprintf('Call at %s:%d-%d ', $call['path'], $call['line'], $call['line_end']) . 'has the new name already, and the map does not know which function it means.';
        }

        return $problems;
    }
}
