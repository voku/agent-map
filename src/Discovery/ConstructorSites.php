<?php

declare(strict_types=1);

namespace voku\AgentMap\Discovery;

use voku\AgentGraph\Graph\GraphRelation;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Index\SymbolEntry;

/**
 * The `new` sites that run a constructor.
 *
 * `new Foo()` is recorded as `instantiates -> class`, not as a call to `Foo::__construct`. A reader that follows only
 * calls would take every constructor for one that nothing uses.
 */
final readonly class ConstructorSites
{
    /** @return list<RelationEntry> */
    public static function of(AgentMapIndex $map, string $methodId): array
    {
        return self::from($map, $methodId, $map->incoming(...));
    }

    /**
     * A subclass without its own constructor runs the inherited one, and a class that uses a trait runs the one of the
     * trait, so their sites count as well.
     *
     * @template TRelation of RelationEntry|GraphRelation
     * @param callable(string): list<TRelation> $incoming the relations of the map, or of its graph when the map was read without them
     * @return list<TRelation> empty for a method that is no constructor
     */
    public static function from(AgentMapIndex $map, string $methodId, callable $incoming): array
    {
        if (strcasecmp(substr($methodId, -13), '::__construct') !== 0) {
            return [];
        }
        $method = $map->resolvedMethodById($methodId);
        if ($method === null) {
            return [];
        }

        $sites = [];
        $classIds = [$method->owner->id() => true];
        for ($queue = [$method->owner->id()]; $queue !== [];) {
            foreach ($incoming((string) array_shift($queue)) as $relation) {
                if ($relation->kind === 'instantiates') {
                    $sites[$relation->id] = $relation;
                    continue;
                }
                if (!in_array($relation->kind, ['extends', 'uses_trait'], true) || isset($classIds[$relation->sourceId])) {
                    continue;
                }
                $heir = $map->symbolById($relation->sourceId);
                if ($heir === null || ($relation->kind === 'extends' ? self::replacesConstructor($map, $heir['symbol']) : self::declaresConstructor($heir['symbol']))) {
                    continue;
                }
                $classIds[$relation->sourceId] = true;
                $queue[] = $relation->sourceId;
            }
        }

        return array_values($sites);
    }

    /**
     * Whether `new` on this class runs a constructor other than the inherited one: its own, or one composed from a
     * trait it uses (traits of traits included). A trait the map does not index cannot be proven to leave the
     * inherited constructor in place, so it counts as a replacement.
     *
     * @param array<string, true> $seen
     */
    private static function replacesConstructor(AgentMapIndex $map, SymbolEntry $symbol, array $seen = []): bool
    {
        if (self::declaresConstructor($symbol)) {
            return true;
        }
        foreach ($symbol->uses as $traitFqn) {
            $key = strtolower(ltrim($traitFqn, '\\'));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $trait = $map->symbolById('type:' . ltrim($traitFqn, '\\'));
            if ($trait === null || self::replacesConstructor($map, $trait['symbol'], $seen)) {
                return true;
            }
        }

        return false;
    }

    private static function declaresConstructor(SymbolEntry $symbol): bool
    {
        foreach ($symbol->methods as $declared) {
            if (strcasecmp($declared->name, '__construct') === 0) {
                return true;
            }
        }

        return false;
    }
}
