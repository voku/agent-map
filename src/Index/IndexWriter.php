<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use RuntimeException;
use Throwable;
use voku\AgentMap\Extract\PhpStringLiteral;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Store\CanonicalArrayNormalizer;
use voku\AgentMap\Store\CanonicalToonEncoder;

final readonly class IndexWriter
{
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
            $relationsPayload = [
                'schema_version' => $index->schemaVersion,
                'root' => $index->root,
                'backend' => $index->backend,
                'relations' => $payload['relations'] ?? [],
                'local_bindings' => $payload['local_bindings'] ?? [],
                'local_exits' => $payload['local_exits'] ?? [],
            ];
            if ($index->fingerprint !== null) {
                $relationsPayload['fingerprint'] = $payload['fingerprint'] ?? null;
            }

            $payload['relations'] = [];
            $payload['local_bindings'] = [];
            $payload['local_exits'] = [];
            $payload['relations_file'] = basename($relationsFile);

            $temporary = $file . '.tmp-' . getmypid();
            $temporaryRelations = $relationsFile . '.tmp-' . getmypid();

            try {
                $this->writePayload($payload, $temporary, $format);
                $this->writePayload($relationsPayload, $temporaryRelations, $format);
            } catch (Throwable $exception) {
                @unlink($temporary);
                @unlink($temporaryRelations);
                throw $exception;
            }

            if (!rename($temporary, $file)) {
                @unlink($temporary);
                @unlink($temporaryRelations);
                throw new RuntimeException('Unable to publish index: ' . $file);
            }

            if (!rename($temporaryRelations, $relationsFile)) {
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
     * @param array<string, mixed> $payload
     */
    private function writePayload(array $payload, string $temporary, string $format): void
    {
        match ($format) {
            'json' => $this->writeJson($payload, $temporary),
            'toon' => $this->writeToon($payload, $temporary),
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

    /**
     * @param array<string, mixed> $payload
     */
    private function writeToon(array $payload, string $temporary): void
    {
        $content = $this->toonEncoder->encode($payload);
        // The TOON encoder accepts any bytes, but no reader could compute the digest of such a map.
        if (!PhpStringLiteral::isUtf8($content)) {
            throw new RuntimeException($this->invalidText($payload) ?? 'Unable to encode index TOON.');
        }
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
            $reason = json_last_error_msg();
            throw new RuntimeException($this->invalidText($value) ?? 'Unable to encode index JSON: ' . $reason);
        }

        return $json;
    }

    /**
     * Names the first text in the payload that is not UTF-8, and the file it belongs to.
     */
    private function invalidText(mixed $value, ?string $file = null): ?string
    {
        if (is_string($value)) {
            if (PhpStringLiteral::isUtf8($value)) {
                return null;
            }

            $text = PhpStringLiteral::escaped($value);

            return $file === null
                ? 'Unable to write the map: ' . $text . ' is not valid UTF-8.'
                : 'Unable to write the map: ' . $file . ' contains the name or type ' . $text
                    . ', which is not valid UTF-8. Convert the file to UTF-8, or leave it out with --exclude.';
        }
        if (!is_array($value)) {
            return null;
        }

        $path = $value['path'] ?? $value['file'] ?? null;
        if (is_string($path) && PhpStringLiteral::isUtf8($path)) {
            $file = $path;
        }
        foreach ($value as $key => $item) {
            $found = $this->invalidText($key, $file) ?? $this->invalidText($item, $file);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
