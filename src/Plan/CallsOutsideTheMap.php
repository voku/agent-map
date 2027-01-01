<?php

declare(strict_types=1);

namespace voku\AgentMap\Plan;

use voku\AgentMap\Index\AgentMapIndex;

/**
 * The calls of the source that the map does not have. PHPStan reports no call in code that it takes for unreachable, in a
 * trait that no class uses and in the second declaration of a class. Without this comparison a plan takes them for absent.
 */
final class CallsOutsideTheMap
{
    /**
     * @param array<string, list<array{start_file_pos: int, end_file_pos: int, line: int}>> $calls the calls of each file
     * @return list<array{path: string, line: int}>
     */
    public static function find(AgentMapIndex $map, array $calls): array
    {
        $calls = array_filter($calls);
        foreach ($calls === [] ? [] : $map->relations as $relation) {
            if ($relation->kind !== 'calls' || !isset($calls[$relation->file])) {
                continue;
            }
            $calls[$relation->file] = array_values(array_filter(
                $calls[$relation->file],
                // Evidence without a byte range counts for every call on its lines.
                static fn (array $call): bool => $relation->startFilePos !== null && $relation->endFilePos !== null
                    ? $call['start_file_pos'] !== $relation->startFilePos || $call['end_file_pos'] !== $relation->endFilePos
                    : $call['line'] < $relation->lineStart || $call['line'] > $relation->lineEnd,
            ));
        }

        $outside = [];
        foreach ($calls as $path => $missing) {
            foreach ($missing as $call) {
                $outside[] = ['path' => $path, 'line' => $call['line']];
            }
        }

        return $outside;
    }
}
