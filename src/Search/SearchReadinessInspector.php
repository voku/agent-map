<?php

declare(strict_types=1);

namespace voku\AgentMap\Search;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;

/**
 * Observes Search capability/currentness without creating, migrating, or repairing it.
 */
final readonly class SearchReadinessInspector
{
    public function __construct(
        private string $commandPrefix = 'agent-map',
    ) {
    }

    /**
     * @param list<array{path: string, reason: string}>|null $staleEntries what `$index->staleEntries()` just
     *                                     returned to the caller, so the indexed files are not all hashed
     *                                     again; null checks them here
     */
    public function inspect(
        AgentMapIndex $index,
        string $indexPath,
        string $databasePath,
        ?array $staleEntries = null,
    ): SearchReadiness {
        $mapSnapshot = $index->fingerprint?->sourceDigest;
        if ($mapSnapshot === '') {
            $mapSnapshot = null;
        }

        if (($staleEntries ?? $index->staleEntries()) !== []) {
            return new SearchReadiness(
                state: 'unavailable',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: null,
                reason: 'map_stale',
                message: 'Ranked Search cannot prove currentness from a stale Map.',
            );
        }

        // A persisted "sha256:none" marker is deliberately not an identity.
        // SearchMaintenanceService must fully reconcile fingerprintless Maps,
        // so a later read-only consumer cannot use equality with that marker as
        // evidence that the persisted Search projection still matches this Map.
        if ($mapSnapshot === null) {
            return new SearchReadiness(
                state: 'unavailable',
                databasePath: $databasePath,
                mapSnapshot: null,
                searchSnapshot: null,
                reason: 'map_snapshot_unverifiable',
                message: 'Ranked Search requires a reproducible Map snapshot identity.',
            );
        }

        if (!SearchIndexStore::supportsFts5()) {
            return new SearchReadiness(
                state: 'unavailable',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: null,
                reason: 'fts5_unavailable',
                message: 'SQLite FTS5 is unavailable; ranked Search is not available on this host.',
            );
        }

        if (!is_file($databasePath)) {
            return new SearchReadiness(
                state: 'missing',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: null,
                reason: 'search_index_missing',
                message: 'Search index is absent: ' . $databasePath,
                recoveryCommand: self::recoveryCommand('build', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        }

        try {
            $searchState = $this->readState($index, $databasePath);
        } catch (SearchIndexRefreshRequiredException $exception) {
            return new SearchReadiness(
                state: 'invalid',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: null,
                reason: 'search_index_refresh_required',
                message: $exception->getMessage(),
                recoveryCommand: self::recoveryCommand('refresh', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        } catch (RuntimeException $exception) {
            return new SearchReadiness(
                state: 'invalid',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: null,
                reason: 'search_index_unreadable',
                message: $exception->getMessage(),
            );
        }

        $metadata = $searchState['metadata'];
        $chunkCount = $searchState['chunk_count'];
        $searchSnapshot = $metadata['map_snapshot'] ?? null;
        if ($searchSnapshot === null || $searchSnapshot === '') {
            return new SearchReadiness(
                state: 'invalid',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: null,
                reason: 'search_snapshot_missing',
                message: 'Search index does not record the Map snapshot it was built from.',
                recoveryCommand: self::recoveryCommand('refresh', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        }

        if (($metadata['chunk_policy_version'] ?? null) !== (string) ChunkPolicy::VERSION) {
            return new SearchReadiness(
                state: 'stale',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: $searchSnapshot,
                reason: 'chunk_policy_stale',
                message: 'Search index was built with another chunk policy.',
                recoveryCommand: self::recoveryCommand('refresh', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        }

        if (!hash_equals($mapSnapshot, $searchSnapshot)) {
            return new SearchReadiness(
                state: 'stale',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: $searchSnapshot,
                reason: 'map_snapshot_mismatch',
                message: 'Search index was built from another Map snapshot.',
                recoveryCommand: self::recoveryCommand('refresh', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        }

        if ($chunkCount === 0 && $index->files !== []) {
            return new SearchReadiness(
                state: 'stale',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: $searchSnapshot,
                reason: 'search_index_empty',
                message: 'Search index contains no chunks for a non-empty Map.',
                recoveryCommand: self::recoveryCommand('refresh', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        }

        if (!$searchState['inputs_match']) {
            return new SearchReadiness(
                state: 'stale',
                databasePath: $databasePath,
                mapSnapshot: $mapSnapshot,
                searchSnapshot: $searchSnapshot,
                reason: 'chunk_inputs_mismatch',
                message: 'Search index was built from other signatures of the same source, or by other chunk code.',
                recoveryCommand: self::recoveryCommand('refresh', $index, $indexPath, $databasePath, $this->commandPrefix),
            );
        }

        return new SearchReadiness(
            state: 'ready',
            databasePath: $databasePath,
            mapSnapshot: $mapSnapshot,
            searchSnapshot: $searchSnapshot,
        );
    }

    /** @return array{metadata: array<string, string>, chunk_count: int, inputs_match: bool} */
    private function readState(AgentMapIndex $index, string $databasePath): array
    {
        $store = SearchIndexStore::openReadOnly($databasePath);
        $metadata = [];
        foreach (['map_snapshot', 'chunk_policy_version'] as $key) {
            $value = $store->meta($key);
            if ($value !== null) {
                $metadata[$key] = $value;
            }
        }

        return [
            'metadata' => $metadata,
            'chunk_count' => $store->chunkCount(),
            'inputs_match' => ChunkInputs::match($index, $store),
        ];
    }

    /** The command that repairs exactly this index, with every path a caller may have chosen. */
    public static function recoveryCommand(
        string $operation,
        AgentMapIndex $index,
        string $indexPath,
        string $databasePath,
        string $commandPrefix = 'agent-map',
    ): string {
        return $commandPrefix . ' search-index ' . $operation
            . ' --root=' . self::shellArgument($index->root)
            . ' --index=' . self::shellArgument($indexPath)
            . ' --database=' . self::shellArgument($databasePath);
    }

    private static function shellArgument(string $value): string
    {
        return preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $value) === 1
            ? $value
            : escapeshellarg($value);
    }
}
