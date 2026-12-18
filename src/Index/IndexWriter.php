<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use RuntimeException;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Store\CanonicalArrayNormalizer;
use voku\AgentMap\Store\CanonicalToonEncoder;

final readonly class IndexWriter
{
    private const COMPARE_BYTES = 1048576;

    public function __construct(
        private CanonicalArrayNormalizer $normalizer = new CanonicalArrayNormalizer(),
        private CanonicalToonEncoder $toonEncoder = new CanonicalToonEncoder(),
        private MapGraphIndex $graphIndex = new MapGraphIndex(),
        private MapDigestMarker $digestMarker = new MapDigestMarker(),
    ) {
    }

    public function write(AgentMapIndex $index, string $file, ?string $format = null): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create index directory: ' . $directory);
        }

        $lockFile = MapArtifactPaths::writerLockFor($file);
        $lock = fopen($lockFile, 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to open index writer lock: ' . $lockFile);
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException('Unable to acquire index writer lock: ' . $lockFile);
        }

        try {
            $format ??= str_ends_with(strtolower($file), '.toon') ? 'toon' : 'json';
            // A torn publish below must not leave the previous build's digest marker in place.
            $this->digestMarker->discard($file);
            $payload = $index->toArray();

            $relationsFile = MapArtifactPaths::relationsFileFor($file);
            // Snapshot old provenance while canonical bytes still match it.
            // A stale/corrupt previous graph never qualifies for reuse.
            $previousGraphIdentity = $this->graphIndex->captureCurrentIdentity($file);
            // The companion carries no analysis fingerprint: no reader uses it there, and its source
            // digest changes with every source edit. Without it a refresh that leaves every relation
            // as it was produces the same companion bytes, which publish() then keeps.
            $relationsPayload = [
                'schema_version' => $index->schemaVersion,
                'root' => $index->root,
                'backend' => $index->backend,
                'relations' => $payload['relations'] ?? [],
                'local_bindings' => $payload['local_bindings'] ?? [],
                'local_exits' => $payload['local_exits'] ?? [],
            ];

            $payload['relations'] = [];
            $payload['local_bindings'] = [];
            $payload['local_exits'] = [];
            $payload['relations_file'] = basename($relationsFile);

            $temporary = $file . '.tmp-' . getmypid();
            $temporaryRelations = $relationsFile . '.tmp-' . getmypid();

            $this->writePayload($payload, $temporary, $format);
            $this->writePayload($relationsPayload, $temporaryRelations, $format);

            if (!$this->publish($temporary, $file)) {
                @unlink($temporary);
                @unlink($temporaryRelations);
                throw new RuntimeException('Unable to publish index: ' . $file);
            }

            if (!$this->publish($temporaryRelations, $relationsFile)) {
                @unlink($temporaryRelations);
                throw new RuntimeException('Unable to publish relations index: ' . $relationsFile);
            }

            // Record the digest a reader computes from the bytes just published. The canonical
            // writer normalises nested maps (for example it sorts template keys), so the in-memory
            // index can hash differently from the map every later reader decodes. Release the
            // serialised payloads first: the read-back holds a second full copy of the map.
            unset($payload, $relationsPayload);
            IndexReader::clearCache();
            $publishedDigest = (new IndexReader())->read($file)->mapDigest();
            $this->digestMarker->publish($file, $publishedDigest);

            // SQLite is a disposable acceleration index. Canonical JSON/TOON publishes first; the
            // graph store records their byte fingerprint and readers reject an older generation.
            // Keep the writer lock through rebuild so the in-memory index, canonical artifacts and
            // graph provenance cannot be mixed with another writer's generation.
            // The graph revision is the same published digest, so it agrees with what readers compute.
            $this->graphIndex->rebuild($index, $file, $previousGraphIdentity, $publishedDigest);
            clearstatcache(true, $file);
            clearstatcache(true, $relationsFile);
            IndexReader::clearCache();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Moves the temporary artifact into place, unless the published one already has exactly its
     * bytes: a refresh that changes one file's hash must not rewrite a companion of tens of
     * megabytes that stayed the same. Keeping it leaves its mtime, and every byte, as it was.
     */
    private function publish(string $temporary, string $file): bool
    {
        if (self::sameBytes($temporary, $file)) {
            return unlink($temporary);
        }

        return rename($temporary, $file);
    }

    private static function sameBytes(string $left, string $right): bool
    {
        clearstatcache(true, $right);
        if (!is_file($right) || is_link($right) || filesize($left) !== filesize($right)) {
            return false;
        }
        $leftHandle = fopen($left, 'rb');
        $rightHandle = fopen($right, 'rb');
        try {
            if ($leftHandle === false || $rightHandle === false) {
                return false;
            }
            while (!feof($leftHandle)) {
                if (fread($leftHandle, self::COMPARE_BYTES) !== fread($rightHandle, self::COMPARE_BYTES)) {
                    return false;
                }
            }

            return feof($rightHandle) || fread($rightHandle, 1) === '';
        } finally {
            if (is_resource($leftHandle)) {
                fclose($leftHandle);
            }
            if (is_resource($rightHandle)) {
                fclose($rightHandle);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writePayload(array $payload, string $temporary, string $format): void
    {
        match ($format) {
            'json' => $this->writeJson($payload, $temporary),
            'toon' => $this->writeString($this->toonEncoder->encode($payload), $temporary),
            default => throw new RuntimeException('Unsupported index format: ' . $format),
        };
    }

    /**
     * Encodes one list element at a time: a whole-map JSON string doubles the peak memory of a
     * large index, which is exactly where builds used to die.
     *
     * Every top-level section starts on its own line, and the closing brace gets one too. The result
     * is still ordinary JSON, but a reader that only needs `files` can skip the relation list - by
     * far the largest section - without decoding it. See IndexReader::readSections().
     *
     * @param array<string, mixed> $payload
     */
    private function writeJson(array $payload, string $temporary): void
    {
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write temporary index: ' . $temporary);
        }

        try {
            /** @var array<string, mixed> $normalized */
            $normalized = $this->normalizer->normalize($payload);

            $this->put($handle, '{', $temporary);
            $first = true;
            foreach ($normalized as $key => $value) {
                $this->put($handle, ($first ? '' : ",\n") . $this->encode($key) . ':', $temporary);
                $first = false;

                if (!is_array($value) || !array_is_list($value)) {
                    $this->put($handle, $this->encode($value), $temporary);
                    continue;
                }

                $this->put($handle, '[', $temporary);
                $firstItem = true;
                foreach ($value as $item) {
                    $this->put($handle, ($firstItem ? '' : ',') . $this->encode($item), $temporary);
                    $firstItem = false;
                }
                $this->put($handle, ']', $temporary);
            }
            $this->put($handle, "\n}\n", $temporary);
        } finally {
            fclose($handle);
        }
    }

    private function writeString(string $content, string $temporary): void
    {
        if (file_put_contents($temporary, $content) === false) {
            throw new RuntimeException('Unable to write temporary index: ' . $temporary);
        }
    }

    /** @param resource $handle */
    private function put($handle, string $content, string $temporary): void
    {
        if (fwrite($handle, $content) === false) {
            throw new RuntimeException('Unable to write temporary index: ' . $temporary);
        }
    }

    private function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode index JSON.');
        }

        return $json;
    }
}
