<?php

declare(strict_types=1);

namespace voku\AgentMap\Search;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\Index\FileEntry;

/**
 * What the rows of the search index were made from, and whether a map still gives the same rows.
 *
 * The source of a file is not enough: a row holds signatures, and PHPStan resolves their types from other files. So the
 * identity of a file here covers its whole map entry (source hash, declarations, types) and the code that cuts chunks.
 *
 * @internal
 */
final class ChunkInputs
{
    /** The code that makes chunks, besides the mapping code that `BuilderDigest` covers. It may use nothing else of this package. */
    public const SOURCES = [
        'src/Context/SourceMaterializer.php',
        'src/Search/ChunkExtractor.php',
        'src/Search/ChunkPolicy.php',
        'src/Search/CodeChunk.php',
    ];

    private const META_KEY = 'chunk_inputs';

    private static ?string $code = null;

    public static function ofFile(FileEntry $file): string
    {
        return 'sha256:' . hash('sha256', self::code() . json_encode($file->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Whether the signatures of every row come from this map. For the source alone, compare `map_snapshot`. */
    public static function match(AgentMapIndex $index, SearchIndexStore $store): bool
    {
        return $store->meta(self::META_KEY) === self::ofMap($index);
    }

    /**
     * The files whose rows have to be made again.
     *
     * Per file and not per map: one edited file changes the identity of the map, and re-extracting every file because of
     * it turns a refresh into a rebuild.
     *
     * @return list<string>
     */
    public static function changedPaths(AgentMapIndex $index, SearchIndexStore $store): array
    {
        // A file without a chunk leaves no row to compare, so what was recorded for the whole map comes first.
        if ($store->meta('map_snapshot') === self::snapshot($index) && $store->chunkCount() > 0 && self::match($index, $store)) {
            return [];
        }

        $recorded = $store->sourceHashesByPath();
        $paths = [];
        foreach ($index->files as $file) {
            if (($recorded[$file->path] ?? null) !== self::ofFile($file)) {
                $paths[] = $file->path;
            }
        }

        return $paths;
    }

    /** States that every row was made from this map. */
    public static function record(AgentMapIndex $index, SearchIndexStore $store): void
    {
        $store->setMeta(self::META_KEY, self::ofMap($index));
        $store->setMeta('chunk_policy_version', (string) ChunkPolicy::VERSION);
        $store->setMeta('map_snapshot', self::snapshot($index));
    }

    private static function snapshot(AgentMapIndex $index): string
    {
        return $index->fingerprint === null ? 'sha256:none' : $index->fingerprint->sourceDigest;
    }

    private static function ofMap(AgentMapIndex $index): string
    {
        $hash = hash_init('sha256');
        foreach ($index->files as $file) {
            hash_update($hash, self::ofFile($file));
        }

        return 'sha256:' . hash_final($hash);
    }

    private static function code(): string
    {
        if (self::$code !== null) {
            return self::$code;
        }
        $parts = [BuilderDigest::current()];
        foreach (self::SOURCES as $file) {
            $hash = hash_file('sha256', dirname(__DIR__, 2) . '/' . $file);
            if (!is_string($hash)) {
                throw new RuntimeException('Unable to read ' . $file);
            }
            $parts[] = $hash;
        }

        return self::$code = 'sha256:' . hash('sha256', implode("\n", $parts));
    }
}
