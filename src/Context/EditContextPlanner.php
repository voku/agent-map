<?php

declare(strict_types=1);

namespace voku\AgentMap\Context;

use RuntimeException;
use voku\AgentMap\Discovery\ConstructorSites;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\ResolvedMethod;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\Inspect\LocalSemanticFrameBuilder;
use voku\AgentMap\Inspect\ScopeTarget;

final readonly class EditContextPlanner
{
    /** Longest excerpt of a type definition, without its constructor. */
    private const MAXIMUM_DEFINITION_LINES = 31;

    public function __construct(private SourceMaterializer $materializer = new SourceMaterializer())
    {
    }

    public function plan(AgentMapIndex $map, string $target, ?EditContextPolicy $policy = null): EditContextPlan
    {
        $policy ??= new EditContextPolicy();
        $this->materializer->reset();
        if ($map->staleEntries() !== []) {
            throw new RuntimeException('Agent map is stale. Rebuild it before planning an edit.');
        }
        $resolved = $map->resolveMethod($target);
        $candidates = [];
        $blindSpots = [];
        $omitted = [];

        foreach ($this->primaryCandidates($map, $resolved, $policy) as $candidate) {
            $candidates[] = $candidate;
        }

        $contractIds = [];
        foreach ($map->outgoing($resolved->id, 'overrides') as $relation) {
            foreach ($relation->targetIds as $targetId) {
                $contractIds[$targetId] = true;
                $contract = $map->resolvedMethodById($targetId);
                if ($contract !== null) {
                    $candidates[] = $this->methodCandidate($contract, ContextRole::CONTRACT, 'overridden or implemented contract', [$relation->id], 10, true);
                }
            }
        }
        foreach ($map->incoming($resolved->id, 'overrides') as $relation) {
            $contractIds[$relation->sourceId] = true;
            $contract = $map->resolvedMethodById($relation->sourceId);
            if ($contract !== null) {
                $candidates[] = $this->methodCandidate($contract, ContextRole::CONTRACT, 'method overriding the requested target', [$relation->id], 10, false);
            }
        }

        $callTargetIds = [$resolved->id => true, ...$contractIds];
        $directTests = 0;
        $changeCandidateIds = [];
        foreach (array_keys($callTargetIds) as $callTargetId) {
            foreach ([...$map->incoming($callTargetId, 'calls'), ...ConstructorSites::of($map, $callTargetId)] as $relation) {
                $caller = $map->resolvedMethodById($relation->sourceId);
                if ($caller === null) {
                    continue;
                }
                if ($this->looksLikeTestPath($caller->file->path)) {
                    ++$directTests;
                    $candidates[] = $this->methodCandidate($caller, ContextRole::VERIFICATION, 'direct test caller', [$relation->id], 20, false);
                } else {
                    $changeCandidateIds[$caller->id] = true;
                    $candidates[] = $this->methodCandidate($caller, ContextRole::CHANGE_CANDIDATE, 'direct caller that may need adaptation', [$relation->id], 20, false);
                }
            }
        }

        foreach (array_keys($changeCandidateIds) as $callerId) {
            foreach ([...$map->incoming($callerId, 'calls'), ...ConstructorSites::of($map, $callerId)] as $relation) {
                $testCaller = $map->resolvedMethodById($relation->sourceId);
                if ($testCaller === null || !$this->looksLikeTestPath($testCaller->file->path)) {
                    continue;
                }
                ++$directTests;
                $candidates[] = $this->methodCandidate($testCaller, ContextRole::VERIFICATION, 'test covering a direct caller of the target', [$relation->id], 20, false);
            }
        }

        foreach ($map->outgoing($resolved->id, 'calls') as $relation) {
            if (in_array($relation->resolution, ['dynamic', 'multiple_targets'], true)) {
                $blindSpots[] = new ContextBlindSpot(
                    kind: $relation->resolution === 'dynamic' ? 'dynamic_call' : 'multiple_call_targets',
                    message: $relation->resolution === 'dynamic'
                        ? 'A call inside the target could not be resolved statically.'
                        : 'A call inside the target has multiple possible targets.',
                    path: $relation->file,
                    line: $relation->lineStart,
                    evidenceIds: [$relation->id],
                );
            }
            foreach ($relation->targetIds as $targetId) {
                $callee = $map->resolvedMethodById($targetId);
                if ($callee !== null) {
                    $candidates[] = $this->methodCandidate($callee, ContextRole::DEPENDENCY, 'direct callee used by the target', [$relation->id], 30, false);
                }
            }
        }

        foreach ($map->outgoing($resolved->id, 'references_type') as $relation) {
            foreach ($relation->targetIds as $targetId) {
                $symbolMatch = $map->symbolById($targetId);
                if ($symbolMatch === null) {
                    continue;
                }
                $symbol = $symbolMatch['symbol'];
                $definitionEnd = $symbol->methods === []
                    ? $symbol->lineEnd
                    : max($symbol->lineStart, $symbol->methods[0]->lineStart - 1);
                $end = min($definitionEnd, $symbol->lineStart + self::MAXIMUM_DEFINITION_LINES - 1);
                $candidates[] = [
                    'symbol_id' => $symbol->id(),
                    'file' => $symbolMatch['file'],
                    'line_start' => $symbol->lineStart,
                    'line_end' => $end,
                    'role' => ContextRole::TYPE_DEFINITION,
                    'reason' => 'type referenced by the target signature',
                    'evidence_ids' => [$relation->id],
                    'priority' => 40,
                    'mandatory' => false,
                    'definition' => $symbol,
                ];
                foreach ($symbol->methods as $method) {
                    if (strtolower($method->name) !== '__construct') {
                        continue;
                    }
                    // Promoted properties are part of the definition. The constructor belongs to its type: it does not
                    // count towards the maximum, and it is left out together with the type.
                    $candidates[] = [
                        ...$this->methodCandidate(
                            new ResolvedMethod($symbol->methodId($method), $symbolMatch['file'], $symbol, $method),
                            ContextRole::TYPE_DEFINITION,
                            'constructor of a type referenced by the target signature',
                            [$relation->id],
                            41,
                            false,
                        ),
                        'constructor_of' => $symbol->id(),
                    ];
                }
            }
        }

        if ($directTests === 0) {
            foreach ($map->likelyTestFiles($resolved->file, $policy->maximumTests) as $testFile) {
                foreach ($testFile->symbols as $testSymbol) {
                    foreach (array_slice($testSymbol->methods, 0, 3) as $testMethod) {
                        $testResolved = new ResolvedMethod($testSymbol->methodId($testMethod), $testFile, $testSymbol, $testMethod);
                        $candidates[] = $this->methodCandidate($testResolved, ContextRole::VERIFICATION, 'heuristic test candidate; no direct test call was resolved', [], 50, false);
                    }
                }
            }
        }
        foreach ($map->diagnostics as $diagnostic) {
            if ($diagnostic->symbolId !== $resolved->id && $diagnostic->symbolId !== $resolved->owner->id()) {
                continue;
            }
            $blindSpots[] = new ContextBlindSpot('map_conflict', $diagnostic->message, $diagnostic->file, $diagnostic->line, [$diagnostic->id]);
        }

        $candidates = $this->deduplicateCandidates($candidates);
        if (!$policy->includeRelatedContext) {
            $candidates = array_values(array_filter(
                $candidates,
                static fn (array $candidate): bool => $candidate['role'] === ContextRole::PRIMARY,
            ));
        }
        usort($candidates, static fn (array $left, array $right): int => $left['priority'] <=> $right['priority'] ?: $left['file']->path <=> $right['file']->path ?: $left['line_start'] <=> $right['line_start'] ?: $left['symbol_id'] <=> $right['symbol_id']);
        $selected = [];
        $selectedFiles = [];
        $sourceBytes = 0;
        $roleCounts = [ContextRole::CHANGE_CANDIDATE => 0, ContextRole::DEPENDENCY => 0, ContextRole::VERIFICATION => 0, ContextRole::TYPE_DEFINITION => 0];

        $selectedSymbols = [];
        foreach ($candidates as $candidate) {
            $constructorOf = $candidate['constructor_of'] ?? null;
            if ($constructorOf !== null && (!isset($selectedSymbols[$constructorOf]) || isset($selectedSymbols[$candidate['symbol_id']]))) {
                continue;
            }
            $capReason = $constructorOf === null ? $this->capReason($candidate['role'], $roleCounts, $policy) : null;
            if ($capReason !== null && !$candidate['mandatory']) {
                $omitted[] = new OmittedContext($candidate['symbol_id'], $candidate['role'], $capReason);
                continue;
            }

            /** @var FileEntry $file */
            $file = $candidate['file'];
            $source = $this->materializer->materialize($map->root, $file, $candidate['line_start'], $candidate['line_end']);
            $bytes = strlen($source['content']);
            if ($constructorOf !== null && $source['start'] <= $selectedSymbols[$constructorOf]) {
                // The excerpt of the type already holds the comment and the attributes of a constructor that follows it.
                $bytes = strlen($this->materializer->materialize($map->root, $file, $selectedSymbols[$constructorOf] + 1, $source['end'], false)['content']);
            }
            $newFile = !isset($selectedFiles[$file->path]);
            $budgetExceeded = $sourceBytes + $bytes > $policy->maximumSourceBytes || ($newFile && count($selectedFiles) + 1 > $policy->maximumFiles);
            if ($budgetExceeded) {
                if ($candidate['mandatory']) {
                    throw new RuntimeException('Context budget is too small for the requested method and its contracts.');
                }
                $omitted[] = new OmittedContext($candidate['symbol_id'], $candidate['role'], $sourceBytes + $bytes > $policy->maximumSourceBytes ? 'source byte budget exhausted' : 'maximum file count reached');
                continue;
            }

            $selected[] = [
                'file' => $file,
                'line_start' => $source['start'],
                'line_end' => $source['end'],
                'role' => $candidate['role'],
                'reason' => $candidate['reason'],
                'evidence_ids' => $candidate['evidence_ids'],
                'definition' => $candidate['definition'] ?? null,
                'constructor' => $constructorOf !== null,
            ];
            $sourceBytes += $bytes;
            $selectedFiles[$file->path] = true;
            $selectedSymbols[$candidate['symbol_id']] = $source['end'];
            if ($constructorOf === null && isset($roleCounts[$candidate['role']])) {
                ++$roleCounts[$candidate['role']];
            }
        }

        $slices = $this->mergeAndMaterialize($map, $selected);
        $sourceBytes = array_sum(array_map(static fn (CodeSlice $slice): int => strlen($slice->content), $slices));

        $localSemantics = (new LocalSemanticFrameBuilder())->build(
            $map,
            new ScopeTarget(
                kind: 'method',
                label: $resolved->owner->fqn . '::' . $resolved->method->name,
                file: $resolved->file->path,
                lineStart: $resolved->method->lineStart,
                lineEnd: $resolved->method->lineEnd,
                sourceId: $resolved->id,
            ),
        );

        return new EditContextPlan(
            requestedTarget: $target,
            resolvedTarget: $resolved,
            policy: $policy,
            slices: $slices,
            blindSpots: $this->uniqueBlindSpots($blindSpots),
            omitted: $omitted,
            mapDigest: $map->mapDigest(),
            sourceBytes: $sourceBytes,
            localSemantics: $localSemantics,
        );
    }

    /**
     * @param list<string> $evidenceIds
     * @return array<string, mixed>
     */
    private function methodCandidate(ResolvedMethod $method, string $role, string $reason, array $evidenceIds, int $priority, bool $mandatory): array
    {
        return [
            'symbol_id' => $method->id,
            'file' => $method->file,
            'line_start' => $method->method->lineStart,
            'line_end' => $method->method->lineEnd,
            'role' => $role,
            'reason' => $reason,
            'evidence_ids' => $evidenceIds,
            'priority' => $priority,
            'mandatory' => $mandatory,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function primaryCandidates(AgentMapIndex $map, ResolvedMethod $method, EditContextPolicy $policy): array
    {
        if ($policy->focusTerms === []) {
            return [$this->methodCandidate($method, ContextRole::PRIMARY, 'requested edit target', [], 0, true)];
        }

        $source = $this->materializer->materialize(
            $map->root,
            $method->file,
            $method->method->lineStart,
            $method->method->lineEnd,
            false,
        );
        $candidates = [];
        foreach (array_values(array_unique($policy->focusTerms)) as $focusTerm) {
            $offset = 0;
            $matches = 0;
            while (($match = strpos($source['content'], $focusTerm, $offset)) !== false && $matches < $policy->maximumFocusMatches) {
                $line = $source['start'] + substr_count(substr($source['content'], 0, $match), "\n");
                $endLine = $source['start'] + substr_count(substr($source['content'], 0, $match + strlen($focusTerm)), "\n");
                $candidates[] = [
                    'symbol_id' => $method->id,
                    'file' => $method->file,
                    'line_start' => max($method->method->lineStart, $line - $policy->focusContextLines),
                    'line_end' => min($method->method->lineEnd, $endLine + $policy->focusContextLines),
                    'role' => ContextRole::PRIMARY,
                    'reason' => 'requested edit target focus',
                    'evidence_ids' => [],
                    'priority' => 0,
                    'mandatory' => true,
                ];
                $offset = $match + strlen($focusTerm);
                ++$matches;
            }
        }

        return $candidates === []
            ? [$this->methodCandidate($method, ContextRole::PRIMARY, 'requested edit target; focus not found', [], 0, true)]
            : $candidates;
    }

    /** @param array<string, int> $counts */
    private function capReason(string $role, array $counts, EditContextPolicy $policy): ?string
    {
        return match ($role) {
            ContextRole::CHANGE_CANDIDATE => ($counts[$role] ?? 0) >= $policy->maximumCallers ? 'maximum caller count reached' : null,
            ContextRole::DEPENDENCY => ($counts[$role] ?? 0) >= $policy->maximumCallees ? 'maximum callee count reached' : null,
            ContextRole::VERIFICATION => ($counts[$role] ?? 0) >= $policy->maximumTests ? 'maximum test count reached' : null,
            ContextRole::TYPE_DEFINITION => ($counts[$role] ?? 0) >= $policy->maximumTypeDefinitions ? 'maximum type definition count reached' : null,
            default => null,
        };
    }

    /**
     * @param list<array{file: FileEntry, line_start: int, line_end: int, role: string, reason: string, evidence_ids: list<string>, definition: SymbolEntry|null, constructor: bool}> $selected
     * @return list<CodeSlice>
     */
    private function mergeAndMaterialize(AgentMapIndex $map, array $selected): array
    {
        usort($selected, static fn (array $left, array $right): int => $left['file']->path <=> $right['file']->path ?: $left['line_start'] <=> $right['line_start']);
        $merged = [];
        $last = null;
        foreach ($selected as $candidate) {
            $entry = [
                'file' => $candidate['file'],
                'line_start' => $candidate['line_start'],
                'line_end' => $candidate['line_end'],
                'roles' => [$candidate['role']],
                'reasons' => [[$candidate['reason'], $candidate['definition']]],
                'evidence_ids' => $candidate['evidence_ids'],
            ];
            // A constructor that directly follows the definition of its type is one excerpt with it.
            $reach = $candidate['constructor'] ? 1 : 0;
            if ($last !== null && $last['file']->path === $entry['file']->path && $entry['line_start'] <= $last['line_end'] + $reach) {
                array_pop($merged);
                $entry = [
                    'file' => $last['file'],
                    'line_start' => $last['line_start'],
                    'line_end' => max($last['line_end'], $entry['line_end']),
                    'roles' => [...$last['roles'], ...$entry['roles']],
                    'reasons' => [...$last['reasons'], ...$entry['reasons']],
                    'evidence_ids' => [...$last['evidence_ids'], ...$entry['evidence_ids']],
                ];
            }
            $merged[] = $last = $entry;
        }

        $slices = [];
        foreach ($merged as $entry) {
            $source = $this->materializer->materialize($map->root, $entry['file'], $entry['line_start'], $entry['line_end'], false);
            $roles = array_values(array_unique($entry['roles']));
            $reasons = array_values(array_unique(array_map(
                fn (array $reason): string => $reason[0] . ($reason[1] === null ? '' : $this->shortenedNote($map, $entry['file'], $reason[1], $source['end'])),
                $entry['reasons'],
            )));
            $evidenceIds = array_values(array_unique($entry['evidence_ids']));
            sort($roles, SORT_STRING);
            sort($reasons, SORT_STRING);
            sort($evidenceIds, SORT_STRING);
            $slices[] = new CodeSlice($entry['file']->path, $source['start'], $source['end'], $source['content'], $roles, $reasons, $evidenceIds, $entry['file']->sha256);
        }

        return $slices;
    }

    /** Says how much of a definition an excerpt shows that ends before the definition does. */
    private function shortenedNote(AgentMapIndex $map, FileEntry $file, SymbolEntry $symbol, int $shownTo): string
    {
        $end = $symbol->lineEnd;
        if ($symbol->methods !== []) {
            // The comment and the attributes of the first method are not part of the definition.
            $firstMethod = $symbol->methods[0]->lineStart;
            $end = max($symbol->lineStart, $this->materializer->materialize($map->root, $file, $firstMethod, $firstMethod)['start'] - 1);
        }

        return $shownTo >= $end ? '' : sprintf(
            '; only the first %d of %d lines%s',
            $shownTo - $symbol->lineStart + 1,
            $end - $symbol->lineStart + 1,
            $symbol->methods === [] ? '' : ' before its first method',
        );
    }

    /**
     * @param list<ContextBlindSpot> $blindSpots
     * @return list<ContextBlindSpot>
     */
    private function uniqueBlindSpots(array $blindSpots): array
    {
        $unique = [];
        foreach ($blindSpots as $blindSpot) {
            $key = $blindSpot->kind . "\0" . $blindSpot->message . "\0" . ($blindSpot->path ?? '') . "\0" . (string) ($blindSpot->line ?? 0);
            $unique[$key] = $blindSpot;
        }
        ksort($unique, SORT_STRING);

        return array_values($unique);
    }


    /**
     * @param list<array<string, mixed>> $candidates
     * @return list<array<string, mixed>>
     */
    private function deduplicateCandidates(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $key = (string) $candidate['symbol_id'] . "\0" . (string) $candidate['role'] . "\0" . (string) $candidate['reason'];
            if (!isset($unique[$key])) {
                $unique[$key] = $candidate;
                continue;
            }
            $evidence = [...$unique[$key]['evidence_ids'], ...$candidate['evidence_ids']];
            $evidence = array_values(array_unique(array_map('strval', $evidence)));
            sort($evidence, SORT_STRING);
            $unique[$key]['evidence_ids'] = $evidence;
            $unique[$key]['mandatory'] = (bool) $unique[$key]['mandatory'] || (bool) $candidate['mandatory'];
            $unique[$key]['priority'] = min((int) $unique[$key]['priority'], (int) $candidate['priority']);
        }

        return array_values($unique);
    }
    private function looksLikeTestPath(string $path): bool
    {
        $normalized = strtolower(str_replace('\\', '/', $path));
        $segments = explode('/', $normalized);
        $fileName = array_pop($segments);

        return in_array('tests', $segments, true)
            || in_array('test', $segments, true)
            || str_ends_with($fileName, 'test.php')
            || str_ends_with($fileName, 'cest.php');
    }
}
