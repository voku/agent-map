<?php

declare(strict_types=1);

namespace voku\AgentMap\Discovery;

use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\RelationEntry;

/** The places that can run a method: calls of it, of what it overrides or implements, and of what overrides it. */
final readonly class CallSites
{
    /** @return array{relations: list<RelationEntry>, external_contracts: list<string>} contracts are methods outside the map */
    public static function of(AgentMapIndex $index, string $methodId): array
    {
        $targetIds = [$methodId => true];
        foreach ($index->outgoing($methodId, 'overrides') as $contractRelation) {
            foreach ($contractRelation->targetIds as $targetId) {
                $targetIds[$targetId] = true;
            }
        }
        foreach ($index->incoming($methodId, 'overrides') as $overrideRelation) {
            $targetIds[$overrideRelation->sourceId] = true;
        }

        $externalContracts = [];
        $relations = [];
        foreach (array_keys($targetIds) as $targetId) {
            if (str_starts_with($targetId, 'method:') && $index->resolvedMethodById($targetId) === null) {
                $externalContracts[] = $targetId;
            }
            foreach ($index->incoming($targetId, 'calls') as $relation) {
                $relations[$relation->id] = $relation;
            }
        }
        foreach (ConstructorSites::of($index, $methodId) as $relation) {
            $relations[$relation->id] = $relation;
        }
        ksort($relations, SORT_STRING);

        return ['relations' => array_values($relations), 'external_contracts' => $externalContracts];
    }
}
