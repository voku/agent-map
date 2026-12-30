<?php

declare(strict_types=1);

namespace voku\AgentMap\Search;

use voku\AgentMap\Search\Embedding\CorpusEmbeddingProvider;
use voku\AgentMap\Search\Embedding\EmbeddingVector;

/**
 * Shared embedding synchronization for SearchIndexStore.
 *
 * Keeps CLI `search-index build|refresh` and `SearchMaintenanceService` on one
 * vector-channel write path so incremental map refreshes never leave stale
 * vectors behind when a fitted semantic model is already active.
 */
final readonly class SearchVectorSync
{
    /**
     * Embeds chunks for `$changedPaths` (or the entire corpus when null), using `$provider`
     * or fitting a fresh provider when none is supplied.
     *
     * @param list<string>|null $changedPaths
     */
    public static function sync(
        SearchIndexStore $store,
        ?CorpusEmbeddingProvider $provider,
        ?array $changedPaths,
    ): string {
        if (!$store->enableVectorSupport()) {
            return 'vector channel unavailable (sqlite-vec not loadable); lexical only';
        }

        if ($provider === null) {
            // A full build, or a weighting that no longer matches: refit and start the vector table
            // over. Refitting is what changes the model fingerprint, so it stays a build decision.
            $all = $store->allChunkContents();
            if ($all === []) {
                return 'vector channel ready, nothing to embed';
            }

            $provider = new CorpusEmbeddingProvider();
            $provider->fit(array_map(static fn (array $row): string => $row['content'], $all));
            $changedPaths = null;
        }

        $model = $provider->model();
        $store->prepareVectorTable($model);
        $store->storeEmbeddingState($provider);

        $documents = $store->chunkContentsForPaths($changedPaths);
        if ($documents === []) {
            return 'vector channel ready, nothing to embed';
        }

        // Keyed by the whole text the vector is made from. A row's content hash covers the body only, so a
        // changed signature would take the vector of the old one.
        $keys = array_map(static fn (array $row): string => self::cacheKey($row['content']), $documents);
        $cached = $store->cachedEmbeddings($keys, $model);

        $blobs = [];
        $fresh = [];
        foreach ($documents as $position => $row) {
            $key = $keys[$position];
            $blob = $cached[$key] ?? $fresh[$key] ?? null;
            if ($blob === null) {
                $blob = EmbeddingVector::encode($provider->embedQuery($row['content']), $model->dimensions);
                $fresh[$key] = $blob;
            }

            $blobs[$row['chunk_id']] = $blob;
        }

        $store->cacheEmbeddings($fresh, $model);
        $store->storeVectorBlobs($blobs);

        return sprintf(
            'embedded %d chunk(s), %d reused from cache, with %s/%s (%dd, sqlite-vec %s)',
            count($fresh),
            count($blobs) - count($fresh),
            $model->provider,
            $model->model,
            $model->dimensions,
            $store->vectorVersion() ?? 'unknown',
        );
    }

    /** Line endings and trailing whitespace do not count, as for CodeChunk::fingerprint(). */
    private static function cacheKey(string $input): string
    {
        return 'input:' . hash('sha256', rtrim(str_replace(["\r\n", "\r"], "\n", $input)));
    }
}
