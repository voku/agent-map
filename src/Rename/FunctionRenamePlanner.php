<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

use InvalidArgumentException;
use PhpToken;
use ReflectionFunction;
use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Language\FunctionRename;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\Language\RenamesFunctions;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\AgentMap\Plan\PlanEdit;
use voku\AgentMap\Plan\PlanProvenance;
use voku\AgentMap\Plan\PlanStaleEvidence;
use voku\AgentMap\Reference\NonPhpReference;
use voku\AgentMap\Reference\NonPhpReferenceReport;
use voku\AgentMap\Reference\NonPhpReferenceScanner;
use voku\AgentMap\Reference\ReferenceTarget;

/** Builds a read-only, fail-closed plan for one function rename: of PHP, or of a language whose own tool finds the places. */
final readonly class FunctionRenamePlanner
{
    /** @var list<string> */
    private const NOT_OBSERVABLE = [
        'String callbacks, reflection and framework configuration are not automatically rewritten.',
        'Dynamically constructed function names cannot prove which runtime function name is used.',
        'PHP source outside the indexed map scope and non-PHP configuration are outside the observable envelope.',
        'Namespace moves, imported aliases and qualified function-call spellings require separate source evidence.',
    ];

    /** @var list<string> */
    private const NOT_OBSERVABLE_BY_A_TOOL = [
        'The places are those that the tool of the language finds; agent-map reads no calls of this language itself.',
        'Code outside of this project that uses the function is not seen.',
        'The name in comments, strings and documents is not changed.',
    ];

    private Languages $languages;

    public function __construct(?Languages $languages = null)
    {
        $this->languages = $languages ?? Languages::known();
    }

    public function plan(AgentMapIndex $map, string $target, string $replacementName): FunctionRenamePlan
    {
        $target = ltrim(trim($target), '\\');
        $replacementName = trim($replacementName);
        if (str_contains($replacementName, '\\')) {
            throw new InvalidArgumentException('Function rename currently supports a replacement short name only; namespace moves require a separate evidence contract.');
        }

        [$file, $symbol] = $this->resolveFunction($map, $target);
        if ($file->language !== PhpLanguage::NAME) {
            $language = $this->languages->ofPath($file->path);
            if ($language instanceof RenamesFunctions) {
                return $this->planOfLanguage($map, $file, $symbol, $replacementName, $language);
            }

            // Every locator and relation this planner relies on is PHP evidence. A plan for a language without a tool of its
            // own would be a guess, so it is refused before any edit is computed.
            throw new InvalidArgumentException(
                'Function rename supports PHP, and languages with a tool that does it: ' . $symbol->fqn . ' is a ' . $file->language
                . ' declaration (' . $file->path . '). No rename plan is published for it.',
            );
        }
        $this->assertFunctionName($replacementName);
        if (strcasecmp($symbol->name, $replacementName) === 0) {
            throw new InvalidArgumentException('Replacement function name is semantically identical to the current name: ' . $symbol->name);
        }

        $staleEvidence = $this->staleEvidence($map);
        $blockers = [];
        $blindSpots = [];
        if (!str_ends_with($map->backend, '+phpstan')) {
            $blockers[] = 'Function rename requires a PHPStan-backed map so call identity is semantic rather than textual.';
        }
        if ($symbol->reconciliationStatus === 'conflict') {
            $blockers[] = 'Cannot rename a function whose structural and semantic identity conflict: ' . $symbol->fqn;
        }
        $replacementFqn = $this->replacementFqn($symbol->fqn, $replacementName);
        foreach ($map->files as $candidateFile) {
            foreach ($candidateFile->symbols as $candidate) {
                if ($candidate->kind !== 'function' || $candidate->id() === $symbol->id()) {
                    continue;
                }
                if (strcasecmp(ltrim($candidate->fqn, '\\'), $replacementFqn) === 0) {
                    $blockers[] = 'Replacement function identity collides with indexed function ' . $candidate->fqn . '.';
                }
            }
        }

        if ($staleEvidence !== [] || $blockers !== []) {
            return $this->result($map, $symbol, $replacementName, [], $blindSpots, $staleEvidence, $blockers);
        }

        $locator = new FunctionNameLocator($map->root);
        $edits = [];
        try {
            $position = $locator->declaration($file->path, $symbol->lineStart, $symbol->lineEnd, $symbol->name);
            $edits[] = new PlanEdit(
                path: $file->path,
                sourceSha256: $file->sha256,
                startFilePos: $position['start_file_pos'],
                endFilePos: $position['end_file_pos'],
                lineStart: $symbol->lineStart,
                lineEnd: $symbol->lineEnd,
                expected: $position['actual'],
                replacement: $replacementName,
                role: 'declaration',
                symbolId: $symbol->id(),
                resolution: 'parser_resolved',
            );
        } catch (RuntimeException $exception) {
            $blockers[] = $exception->getMessage();
        }

        foreach ($map->relations as $relation) {
            if ($relation->kind !== 'calls') {
                continue;
            }
            if (
                $relation->resolution === 'dynamic'
                && $relation->targetIds === ['unresolved:calls']
                && $relation->receiverType === null
                && $locator->isDynamicFunctionCall($relation->file, $relation->lineStart, $relation->lineEnd)
            ) {
                $blindSpots[] = new PlanBlindSpot(
                    kind: 'dynamic_function_name',
                    message: 'A dynamic function call may invoke the renamed function at runtime.',
                    path: $relation->file,
                    lineStart: $relation->lineStart,
                    lineEnd: $relation->lineEnd,
                );
                continue;
            }
            if (!in_array($symbol->id(), $relation->targetIds, true)) {
                continue;
            }

            $outsideTargets = array_values(array_filter(
                $relation->targetIds,
                static fn (string $targetId): bool => $targetId !== $symbol->id(),
            ));
            if ($outsideTargets !== []) {
                $blockers[] = sprintf(
                    'Call at %s:%d-%d can target both the renamed function and outside symbol(s): %s.',
                    $relation->file,
                    $relation->lineStart,
                    $relation->lineEnd,
                    implode(', ', $outsideTargets),
                );
                continue;
            }
            if ($relation->resolution !== 'phpstan_resolved') {
                $blockers[] = sprintf(
                    'Function call at %s:%d-%d reaches the target with unsupported resolution "%s".',
                    $relation->file,
                    $relation->lineStart,
                    $relation->lineEnd,
                    $relation->resolution,
                );
                continue;
            }

            $callFile = $map->file($relation->file);
            if ($callFile === null) {
                $blockers[] = 'Function call relation points outside the indexed source set: ' . $relation->file;
                continue;
            }
            try {
                $position = $locator->call($relation->file, $relation->lineStart, $relation->lineEnd, $symbol->name, $relation->startFilePos, $relation->endFilePos);
                $edits[] = new PlanEdit(
                    path: $relation->file,
                    sourceSha256: $callFile->sha256,
                    startFilePos: $position['start_file_pos'],
                    endFilePos: $position['end_file_pos'],
                    lineStart: $relation->lineStart,
                    lineEnd: $relation->lineEnd,
                    expected: $position['actual'],
                    replacement: $replacementName,
                    role: 'call',
                    symbolId: $symbol->id(),
                    resolution: $relation->resolution,
                );
            } catch (RuntimeException $exception) {
                $blockers[] = $exception->getMessage();
            }
        }

        $edits = $this->uniqueSortedEdits($edits);
        $blockers = [...$blockers, ...$this->overlapBlockers($edits), ...$this->otherMeaningBlockers($map, $locator, $edits, $symbol, $replacementFqn, $replacementName)];

        return $this->result($map, $symbol, $replacementName, $edits, $blindSpots, $staleEvidence, $blockers);
    }

    /** The tool finds the places; the rest of the evidence is the same as for PHP: nothing stale, known files, exact bytes. */
    private function planOfLanguage(AgentMapIndex $map, FileEntry $file, SymbolEntry $symbol, string $newName, RenamesFunctions $language): FunctionRenamePlan
    {
        $shortName = substr($symbol->name, (int) strrpos('.' . $symbol->name, '.'));
        if (!$language->isFunctionName($newName)) {
            throw new InvalidArgumentException('Invalid function name: ' . $newName);
        }
        if ($shortName === $newName) {
            throw new InvalidArgumentException('Replacement function name is the current name: ' . $newName);
        }
        $staleEvidence = $this->staleEvidence($map);
        if ($staleEvidence !== []) {
            return $this->result($map, $symbol, $newName, [], [], $staleEvidence, [], self::NOT_OBSERVABLE_BY_A_TOOL);
        }

        $rename = $language->renameFunction($map, $file, $symbol, $newName);
        $blockers = $rename->problems;
        $edits = [];
        $declared = false;
        foreach ($rename->places as $path => $places) {
            $entry = $map->file($path);
            $source = $entry === null ? false : @file_get_contents(rtrim($map->root, '/') . '/' . $path);
            if ($entry === null || $source === false) {
                $blockers[] = 'The function is used in ' . $path . ', which the map does not have. Build the map with this file too.';
                continue;
            }
            foreach ($places as [$start, $replacement]) {
                $line = substr_count($source, "\n", 0, $start) + 1;
                $isDeclaration = !$declared && $path === $file->path && $line >= $symbol->lineStart && $line <= $symbol->lineEnd;
                $declared = $declared || $isDeclaration;
                $edits[] = new PlanEdit(
                    path: $path,
                    sourceSha256: $entry->sha256,
                    startFilePos: $start,
                    endFilePos: $start + strlen($shortName) - 1,
                    lineStart: $line,
                    lineEnd: $line,
                    expected: $shortName,
                    replacement: $replacement,
                    role: $isDeclaration ? 'declaration' : 'reference',
                    symbolId: $symbol->id(),
                    resolution: $rename->by,
                );
            }
        }
        if ($blockers === [] && !$declared) {
            $blockers[] = 'The places that were found belong to another function of this name.';
        }

        $blindSpots = array_map(static fn (array $place): PlanBlindSpot => new PlanBlindSpot('unresolved_use', $place['why'], $place['path'], $place['line'], $place['line']), $rename->unclear);
        $mentions = $blockers === [] ? $this->mentions($map, $file, $symbol, $shortName, $rename, $language) : null;

        return $this->result($map, $symbol, $newName, $this->uniqueSortedEdits($edits), $blindSpots, [], $blockers, self::NOT_OBSERVABLE_BY_A_TOOL, $mentions);
    }

    /** Where the old name stays: in comments and strings of the files of this language, and as code in Markdown documents. */
    private function mentions(AgentMapIndex $map, FileEntry $declaredIn, SymbolEntry $symbol, string $shortName, FunctionRename $rename, RenamesFunctions $language): NonPhpReferenceReport
    {
        $references = [];
        $scanned = 0;
        foreach ($map->files as $file) {
            if ($file->language !== $declaredIn->language) {
                continue;
            }
            ++$scanned;
            $source = (string) @file_get_contents(rtrim($map->root, '/') . '/' . $file->path);
            $renamed = array_column($rename->places[$file->path] ?? [], 0);
            foreach (str_contains($source, $shortName) ? array_diff($language->mentions($source, $shortName), $renamed) : [] as $at) {
                $references[] = new NonPhpReference(
                    NonPhpReference::KIND_COMMENT_OR_STRING,
                    NonPhpReference::CONFIDENCE_CODE_NAME,
                    $file->path,
                    substr_count($source, "\n", 0, $at) + 1,
                    $at,
                    $at + strlen($shortName) - 1,
                    $shortName,
                    false,
                );
            }
        }
        $documents = (new NonPhpReferenceScanner())->scan($map->root, ReferenceTarget::functionOfLanguage($symbol->name));

        return new NonPhpReferenceReport([...$references, ...$documents->references], count($references) + $documents->total, $scanned + $documents->scannedFiles);
    }

    /** @return list<PlanStaleEvidence> */
    private function staleEvidence(AgentMapIndex $map): array
    {
        $staleEntries = $map->staleEntries();
        usort($staleEntries, static fn (array $left, array $right): int => $left['path'] <=> $right['path']);

        return array_map(
            static fn (array $entry): PlanStaleEvidence => new PlanStaleEvidence($entry['path'], $entry['reason']),
            $staleEntries,
        );
    }

    /** @return array{0: FileEntry, 1: SymbolEntry} */
    private function resolveFunction(AgentMapIndex $map, string $target): array
    {
        if ($target === '') {
            throw new InvalidArgumentException('Function rename target cannot be empty.');
        }
        // `path#Name` is the FQN form of non-PHP declarations; it must resolve so the refusal is explicit.
        $qualified = str_contains($target, '\\') || str_contains($target, '#');
        /** @var list<array{0: FileEntry, 1: SymbolEntry}> $matches */
        $matches = [];
        foreach ($map->files as $file) {
            foreach ($file->symbols as $symbol) {
                if ($symbol->kind !== 'function') {
                    continue;
                }
                $name = $qualified ? ltrim($symbol->fqn, '\\') : $symbol->name;
                // Only PHP takes `total` and `Total` for one function.
                if ($name === $target || ($file->language === PhpLanguage::NAME && strcasecmp($name, $target) === 0)) {
                    $matches[] = [$file, $symbol];
                }
            }
        }
        if ($matches === []) {
            throw new RuntimeException('Function target not found: ' . $target);
        }
        if (count($matches) > 1) {
            $candidates = [];
            foreach ($matches as $match) {
                $candidates[] = $match[1]->fqn;
            }
            sort($candidates, SORT_STRING);
            throw new RuntimeException('Function target is ambiguous: ' . $target . "\nUse a fully-qualified function name:\n- " . implode("\n- ", $candidates));
        }

        return $matches[0];
    }

    /**
     * Where the new name already means another function, or would take a call from one. Without this, the program can still
     * run after the rename and do something else.
     *
     * @param list<PlanEdit> $edits
     * @return list<string>
     */
    private function otherMeaningBlockers(AgentMapIndex $map, FunctionNameLocator $locator, array $edits, SymbolEntry $symbol, string $replacementFqn, string $replacementName): array
    {
        $blockers = [];
        foreach (array_unique(array_map(static fn (PlanEdit $edit): string => $edit->path, $edits)) as $path) {
            if ($locator->importsFunction($path, $replacementName)) {
                $blockers[] = $path . ' already imports a function as ' . $replacementName . '.';
            }
        }

        $isGlobal = !str_contains($replacementFqn, '\\');
        if ($isGlobal && function_exists($replacementName) && (new ReflectionFunction($replacementName))->isInternal()) {
            $blockers[] = 'PHP itself has the function ' . strtolower($replacementName) . '.';
        }
        $functions = [];
        foreach ($map->files as $file) {
            foreach ($file->symbols as $candidate) {
                if ($candidate->kind === 'function') {
                    $functions[strtolower(ltrim($candidate->fqn, '\\'))] = $candidate->fqn;
                }
            }
        }
        foreach ($map->relations as $relation) {
            if ($relation->kind !== 'calls' || $relation->startFilePos === null) {
                continue;
            }
            if ($isGlobal && in_array($symbol->id(), $relation->targetIds, true)) {
                $namespaced = $locator->nameInNamespace($relation->file, $relation->startFilePos);
                $other = $namespaced === null ? null : $functions[strtolower(substr($namespaced, 0, (int) strrpos($namespaced, '\\')) . '\\' . $replacementName)] ?? null;
                if ($other !== null) {
                    $blockers[] = sprintf('Call at %s:%d-%d would reach %s instead.', $relation->file, $relation->lineStart, $relation->lineEnd, $other);
                }
            } elseif (!$isGlobal && strcasecmp($relation->targetIds[0], 'function:' . $replacementName) === 0
                && strcasecmp((string) $locator->nameInNamespace($relation->file, $relation->startFilePos), $replacementFqn) === 0) {
                $blockers[] = sprintf(
                    'Call at %s:%d-%d means the global function %s and would reach the renamed one.',
                    $relation->file,
                    $relation->lineStart,
                    $relation->lineEnd,
                    substr($relation->targetIds[0], strlen('function:')),
                );
            }
        }

        return $blockers;
    }

    private function replacementFqn(string $originalFqn, string $replacementName): string
    {
        $originalFqn = ltrim($originalFqn, '\\');
        $separator = strrpos($originalFqn, '\\');
        if ($separator === false) {
            return $replacementName;
        }

        return substr($originalFqn, 0, $separator + 1) . $replacementName;
    }

    /**
     * @param list<PlanEdit> $edits
     * @return list<PlanEdit>
     */
    private function uniqueSortedEdits(array $edits): array
    {
        $unique = [];
        foreach ($edits as $edit) {
            $unique[$edit->path . ':' . $edit->startFilePos . ':' . $edit->endFilePos] = $edit;
        }
        $edits = array_values($unique);
        usort($edits, static fn (PlanEdit $left, PlanEdit $right): int => $left->path <=> $right->path ?: $left->startFilePos <=> $right->startFilePos);

        return $edits;
    }

    /**
     * @param list<PlanEdit> $edits
     * @return list<string>
     */
    private function overlapBlockers(array $edits): array
    {
        $blockers = [];
        $previous = null;
        foreach ($edits as $edit) {
            if ($previous instanceof PlanEdit && $previous->path === $edit->path && $edit->startFilePos <= $previous->endFilePos) {
                $blockers[] = sprintf(
                    'Function rename edits overlap in %s at byte ranges %d-%d and %d-%d.',
                    $edit->path,
                    $previous->startFilePos,
                    $previous->endFilePos,
                    $edit->startFilePos,
                    $edit->endFilePos,
                );
            }
            $previous = $edit;
        }

        return $blockers;
    }

    /**
     * @param list<PlanEdit> $edits
     * @param list<PlanBlindSpot> $blindSpots
     * @param list<PlanStaleEvidence> $staleEvidence
     * @param list<string> $blockers
     * @param list<string> $notObservable
     */
    private function result(
        AgentMapIndex $map,
        SymbolEntry $symbol,
        string $replacementName,
        array $edits,
        array $blindSpots,
        array $staleEvidence,
        array $blockers,
        array $notObservable = self::NOT_OBSERVABLE,
        ?NonPhpReferenceReport $nonPhpReferences = null,
    ): FunctionRenamePlan {
        $blockers = array_values(array_unique($blockers));
        $blindSpots = $this->uniqueBlindSpots($blindSpots);
        $status = $staleEvidence !== [] || $blockers !== []
            ? FunctionRenamePlan::STATUS_BLOCKED
            : ($blindSpots !== [] ? FunctionRenamePlan::STATUS_REVIEW_REQUIRED : FunctionRenamePlan::STATUS_SAFE);

        return new FunctionRenamePlan(
            status: $status,
            targetId: $symbol->id(),
            originalName: $symbol->name,
            replacementName: $replacementName,
            provenance: new PlanProvenance($map->mapDigest(), $map->backend, $map->fingerprint),
            edits: $status === FunctionRenamePlan::STATUS_BLOCKED ? [] : $edits,
            blindSpots: $blindSpots,
            staleEvidence: $staleEvidence,
            blockers: $blockers,
            notObservable: $notObservable,
            nonPhpReferences: $nonPhpReferences,
        );
    }

    /**
     * @param list<PlanBlindSpot> $blindSpots
     * @return list<PlanBlindSpot>
     */
    private function uniqueBlindSpots(array $blindSpots): array
    {
        $unique = [];
        foreach ($blindSpots as $blindSpot) {
            $unique[implode(':', [$blindSpot->kind, $blindSpot->path ?? '', (string) ($blindSpot->lineStart ?? 0), (string) ($blindSpot->lineEnd ?? 0)])] = $blindSpot;
        }

        return array_values($unique);
    }

    private function assertFunctionName(string $name): void
    {
        if ($name === '' || preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/D', $name) !== 1) {
            throw new InvalidArgumentException('Invalid PHP function name: ' . $name);
        }
        // `print` and `match` look like names, but are words of the language; PHP forbids an own `assert` in every namespace.
        if ((PhpToken::tokenize('<?php ' . $name)[1]->id ?? null) !== T_STRING || strcasecmp($name, 'assert') === 0) {
            throw new InvalidArgumentException('PHP does not allow a function of this name: ' . $name);
        }
    }
}
