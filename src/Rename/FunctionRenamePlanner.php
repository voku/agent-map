<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Language\FunctionRename;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\RenamesFunctions;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\AgentMap\Plan\PlanEdit;
use voku\AgentMap\Plan\PlanProvenance;
use voku\AgentMap\Plan\PlanStaleEvidence;
use voku\AgentMap\Reference\NonPhpReference;
use voku\AgentMap\Reference\NonPhpReferenceReport;
use voku\AgentMap\Reference\NonPhpReferenceScanner;
use voku\AgentMap\Reference\ReferenceTarget;

/** Builds a read-only, fail-closed plan for one function rename. The language of the function finds the places. */
final readonly class FunctionRenamePlanner
{
    /** @var list<string> */
    private const NOT_OBSERVABLE = [
        'A use that is not written as a name is not seen, such as one by reflection, by configuration or with a name that is put together.',
        'Code outside of this project or of the map that uses the function is not seen.',
        'The name in comments, strings and documents is not changed.',
    ];

    private Languages $languages;

    public function __construct(?Languages $languages = null)
    {
        $this->languages = $languages ?? Languages::known();
    }

    public function plan(AgentMapIndex $map, string $target, string $replacementName): FunctionRenamePlan
    {
        $target = trim($target);
        $replacementName = trim($replacementName);
        if (str_contains($replacementName, '\\')) {
            throw new InvalidArgumentException('Function rename currently supports a replacement short name only; namespace moves require a separate evidence contract.');
        }

        $function = $this->resolveFunction($map, $target);
        [$file, $symbol] = [$function->file, $function->symbol];
        $language = $this->languages->ofPath($file->path);
        if (!$language instanceof RenamesFunctions) {
            // Without a tool that knows the language, a plan would be a guess, so there is none.
            throw new InvalidArgumentException(
                'No function of ' . $file->language . ' can be renamed: ' . $symbol->fqn . ' (' . $file->path . '). It needs a tool that knows every use.',
            );
        }
        $shortName = substr($symbol->name, (int) strrpos('.' . $symbol->name, '.'));
        if (!$language->isFunctionName($replacementName)) {
            throw new InvalidArgumentException('Invalid function name: ' . $replacementName);
        }
        if ($language->isSameName($shortName, $replacementName)) {
            throw new InvalidArgumentException('Replacement function name is the current name: ' . $shortName);
        }
        $staleEvidence = $this->staleEvidence($map);
        if ($staleEvidence !== []) {
            return $this->result($map, $symbol, $replacementName, [], [], $staleEvidence, []);
        }

        $rename = $language->renameFunction($map, $function, $replacementName);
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
                if ($start < 0 || $start >= strlen($source)) {
                    $blockers[] = 'In ' . $path . ' is no byte ' . $start . '.';
                    continue;
                }
                $line = self::line($source, $start);
                $written = substr($source, $start, strlen($shortName));
                // `total` in `totals` is another name.
                $around = substr($source, max(0, $start - 1), min(1, $start)) . ' ' . substr($source, $start + strlen($shortName), 1);
                $isPart = preg_match('/[A-Za-z0-9_]/', $around) === 1;
                if (!$language->isSameName($written, $shortName) || $isPart) {
                    $blockers[] = 'In ' . $path . ':' . $line . ' is ' . ($isPart ? 'a longer name with `' . $written . '` in it' : '`' . $written . '`') . ' and not ' . $shortName . '.';
                    continue;
                }
                $isDeclaration = !$declared && $path === $file->path && $line >= $symbol->lineStart && $line <= $symbol->lineEnd;
                $declared = $declared || $isDeclaration;
                $edits[] = new PlanEdit(
                    path: $path,
                    sourceSha256: $entry->sha256,
                    startFilePos: $start,
                    endFilePos: $start + strlen($written) - 1,
                    lineStart: $line,
                    lineEnd: $line,
                    expected: $written,
                    replacement: $replacement,
                    role: $isDeclaration ? 'declaration' : 'reference',
                    symbolId: $symbol->id(),
                    resolution: $rename->by,
                );
            }
        }
        $edits = $this->uniqueSortedEdits($edits);
        $blockers = [...$blockers, ...$this->overlapBlockers($edits)];
        if ($blockers === [] && !$declared) {
            $blockers[] = 'The places that were found belong to another function of this name.';
        }

        $blindSpots = array_map(static fn (array $place): PlanBlindSpot => new PlanBlindSpot('unresolved_use', $place['why'], $place['path'], $place['line'], $place['line']), $rename->unclear);
        $mentions = $blockers === [] ? $this->mentions($map, $file, $symbol, $shortName, $rename, $language) : null;

        return $this->result($map, $symbol, $replacementName, $edits, $blindSpots, [], $blockers, $mentions);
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
            foreach (stripos($source, $shortName) !== false ? array_diff($language->mentions($source, $shortName), $renamed) : [] as $at) {
                $references[] = new NonPhpReference(
                    NonPhpReference::KIND_COMMENT_OR_STRING,
                    NonPhpReference::CONFIDENCE_CODE_NAME,
                    $file->path,
                    self::line($source, $at),
                    $at,
                    $at + strlen($shortName) - 1,
                    substr($source, $at, strlen($shortName)),
                    false,
                );
            }
        }
        $documents = (new NonPhpReferenceScanner())->scan($map->root, ReferenceTarget::functionOfLanguage($symbol->name));

        return new NonPhpReferenceReport([...$references, ...$documents->references], count($references) + $documents->total, $scanned + $documents->scannedFiles);
    }

    /** PHP and the other tools take a lone CR for the end of a line too. */
    private static function line(string $source, int $byte): int
    {
        return (int) preg_match_all('~\r\n|\r|\n~', substr($source, 0, $byte)) + 1;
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

    private function resolveFunction(AgentMapIndex $map, string $target): Declaration
    {
        if ($target === '') {
            throw new InvalidArgumentException('Function rename target cannot be empty.');
        }
        // `path#Name` is the FQN form of non-PHP declarations; it must resolve so the refusal is explicit.
        // And `\total` is the function of PHP in no namespace.
        $qualified = str_contains($target, '\\') || str_contains($target, '#');
        $target = ltrim($target, '\\');
        $matches = [];
        foreach ($map->files as $file) {
            $language = $this->languages->named($file->language);
            foreach ($file->symbols as $symbol) {
                $name = $qualified ? ltrim($symbol->fqn, '\\') : $symbol->name;
                if ($symbol->kind === 'function' && ($name === $target || ($language instanceof RenamesFunctions && $language->isSameName($name, $target)))) {
                    $matches[] = new Declaration($file, $symbol);
                }
            }
        }
        if ($matches === []) {
            throw new RuntimeException('Function target not found: ' . $target);
        }
        if (count($matches) > 1) {
            $candidates = array_map(static fn (Declaration $match): string => str_contains($match->symbol->fqn, '#') ? $match->symbol->fqn : '\\' . ltrim($match->symbol->fqn, '\\'), $matches);
            sort($candidates, SORT_STRING);
            throw new RuntimeException('Function target is ambiguous: ' . $target . "\nUse a fully-qualified function name:\n- " . implode("\n- ", $candidates));
        }

        return $matches[0];
    }

    /**
     * @param list<PlanEdit> $edits
     * @return list<PlanEdit>
     */
    private function uniqueSortedEdits(array $edits): array
    {
        $unique = [];
        foreach ($edits as $edit) {
            $unique[$edit->path . ':' . $edit->startFilePos . ':' . $edit->endFilePos . ':' . $edit->replacement] = $edit;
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
     */
    private function result(
        AgentMapIndex $map,
        SymbolEntry $symbol,
        string $replacementName,
        array $edits,
        array $blindSpots,
        array $staleEvidence,
        array $blockers,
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
            notObservable: self::NOT_OBSERVABLE,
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
}
