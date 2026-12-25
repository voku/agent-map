<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use HelgeSverre\Toon\Exceptions\DecodeException;
use HelgeSverre\Toon\Toon;
use JsonException;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\MapArtifactPaths;

final class IndexReader
{
    /** Read size for the section scan; the largest section is read in pieces of this size. */
    private const CHUNK_BYTES = 65536;

    /** Maximum number of decoded index instances to keep in memory. */
    public const MAX_CACHE_ENTRIES = 4;

    /** Far longer than the two consecutive renames that publish a map. */
    private const PUBLISH_GRACE_MICROSECONDS = 50_000;

    /** @var array<string, AgentMapIndex> */
    private static array $indexCache = [];

    public static function clearCache(): void
    {
        self::$indexCache = [];
    }

    public static function cacheCount(): int
    {
        return count(self::$indexCache);
    }

    private static function getFromCache(string $key): ?AgentMapIndex
    {
        if (!isset(self::$indexCache[$key])) {
            return null;
        }

        $index = self::$indexCache[$key];
        unset(self::$indexCache[$key]);
        self::$indexCache[$key] = $index;

        return $index;
    }

    private static function cacheIndex(string $key, AgentMapIndex $index): void
    {
        if (count(self::$indexCache) >= self::MAX_CACHE_ENTRIES) {
            $oldestKey = array_key_first(self::$indexCache);
            unset(self::$indexCache[$oldestKey]);
        }
        self::$indexCache[$key] = $index;
    }

    /**
     * The serialization an existing index is actually written in.
     *
     * `read()` treats the extension as a hint and falls back to the other
     * serializer, so a renamed or extension-free file still loads. Anything that
     * rewrites an index in place has to know which serializer produced it, or a
     * TOON index living in a `.json` name is silently converted on the next write.
     *
     * @return 'json'|'toon'
     */
    public function detectFormat(string $file): string
    {
        $content = file_get_contents($file);
        if (!is_string($content)) {
            throw new RuntimeException('Unable to read index: ' . $file);
        }

        $toonFirst = str_ends_with(strtolower($file), '.toon');
        if (($toonFirst ? $this->decodeToon($content) : $this->decodeJson($content)) !== null) {
            return $toonFirst ? 'toon' : 'json';
        }

        return $toonFirst ? 'json' : 'toon';
    }

    /**
     * @param list<string>|null $sections
     */
    public function read(string $file, bool $loadRelations = true, ?array $sections = null): AgentMapIndex
    {
        // Decoding and hydrating builds a large, acyclic object graph; cycle collection only rescans it.
        $collect = gc_enabled();
        gc_disable();
        try {
            return $this->readUncollected($file, $loadRelations, $sections);
        } finally {
            if ($collect) {
                gc_enable();
            }
        }
    }

    /** @param list<string>|null $sections */
    private function readUncollected(string $file, bool $loadRelations, ?array $sections): AgentMapIndex
    {
        if (!is_file($file)) {
            throw new RuntimeException('Index file not found: ' . $file);
        }

        clearstatcache(true, $file);
        $mtime = filemtime($file) ?: 0;
        $size = filesize($file) ?: 0;
        $relationsFile = MapArtifactPaths::relationsFileFor($file);
        clearstatcache(true, $relationsFile);
        $relationsMtime = is_file($relationsFile) ? (filemtime($relationsFile) ?: 0) : 0;
        $relationsSize = is_file($relationsFile) ? (filesize($relationsFile) ?: 0) : 0;
        $sectionsKey = $sections !== null ? implode(',', $sections) : 'all';
        $cacheKey = $file . '#' . $mtime . '#' . $size . '#' . ($loadRelations ? '1' : '0') . '#' . $relationsMtime . '#' . $relationsSize . '#' . $sectionsKey;

        $cached = self::getFromCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }
        $content = file_get_contents($file);
        if (!is_string($content)) {
            throw new RuntimeException('Unable to read index: ' . $file);
        }

        $toonFirst = str_ends_with(strtolower($file), '.toon');
        $data = $toonFirst ? $this->decodeToon($content) : $this->decodeJson($content);
        if ($data === null) {
            // File extensions are useful hints, not a second map schema. Try
            // the other serializer so renamed or extension-free indexes still
            // load without making callers choose a different reader.
            $data = $toonFirst ? $this->decodeJson($content) : $this->decodeToon($content);
        }
        if ($data === null) {
            throw new RuntimeException('Invalid agent-map index: ' . $file);
        }

        $relationsBytes = null;
        if ($loadRelations) {
            $relationsFile = $this->resolveRelationsFile($file, $data);
            if ($relationsFile === null) {
                // A split index records the companion it was written with. Treating a
                // missing companion as "no relations" silently answered relation
                // questions with an empty graph: diffing a symbols file copied without
                // its companion reported every relation in the other index as added.
                throw new RuntimeException(sprintf(
                    'Index %s declares relations companion "%s", but it could not be found. '
                    . 'Copy the whole index, not just the symbols file.',
                    $file,
                    is_string($data['relations_file'] ?? null) ? $data['relations_file'] : '',
                ));
            }
            if (is_file($relationsFile)) {
                $relationsContent = file_get_contents($relationsFile);
                $relData = null;
                if (is_string($relationsContent)) {
                    $relationsBytes = $relationsContent;
                    $relToon = str_ends_with(strtolower($relationsFile), '.toon');
                    $relData = $relToon ? $this->decodeToon($relationsContent) : $this->decodeJson($relationsContent);
                    if ($relData === null) {
                        $relData = $relToon ? $this->decodeJson($relationsContent) : $this->decodeToon($relationsContent);
                    }
                }
                if (!is_array($relData) || !is_array($relData['relations'] ?? null)) {
                    throw new RuntimeException(sprintf(
                        'Relations companion %s of index %s cannot be read. Rebuild the map with agent-map build.',
                        $relationsFile,
                        $file,
                    ));
                }
                if ($this->fromDifferentBuilds($data, $relData)) {
                    // A build may have published during the reads above. It replaces the relations file right after
                    // the symbols file, so a second look shortly afterwards finds the complete pair.
                    foreach ([0, self::PUBLISH_GRACE_MICROSECONDS] as $wait) {
                        usleep($wait);
                        if (file_get_contents($file) !== $content || file_get_contents($relationsFile) !== $relationsContent) {
                            unset($data, $relData, $content, $relationsContent, $relationsBytes);

                            return $this->readUncollected($file, $loadRelations, $sections);
                        }
                    }
                    throw new RuntimeException(sprintf(
                        'Index %s and its relations companion %s come from different builds. Rebuild the map with agent-map build.',
                        $file,
                        basename($relationsFile),
                    ));
                }
                $data['relations'] = $relData['relations'];
                if (isset($relData['local_bindings']) && is_array($relData['local_bindings'])) {
                    $data['local_bindings'] = $relData['local_bindings'];
                }
                if (isset($relData['local_exits']) && is_array($relData['local_exits'])) {
                    $data['local_exits'] = $relData['local_exits'];
                }
            }
        } else {
            $data['relations'] = [];
            $data['local_bindings'] = [];
            $data['local_exits'] = [];
        }

        if ($sections !== null) {
            if (!in_array('diagnostics', $sections, true)) {
                $data['diagnostics'] = [];
            }
            if (!in_array('files', $sections, true)) {
                $data['files'] = [];
            }
            if (!in_array('local_bindings', $sections, true)) {
                $data['local_bindings'] = [];
            }
            if (!in_array('local_exits', $sections, true)) {
                $data['local_exits'] = [];
            }
        }

        $index = AgentMapIndex::fromArray($data);
        // Only a complete load is the map the writer hashed; a partial one keeps computing its own digest.
        if ($sections === null && is_string($relationsBytes)) {
            $digest = (new MapDigestMarker())->verifiedDigest($file, $content, $relationsBytes);
            if ($digest !== null) {
                AgentMapIndexLookup::for($index)->seedMapDigest($digest);
            }
        }
        self::cacheIndex($cacheKey, $index);

        return $index;
    }

    /**
     * The writer records the same backend and fingerprint in both files of one build.
     *
     * A pair from two builds would answer with missing or foreign relations while every source
     * hash still matches. The source digest alone is not enough: a structural and a PHPStan build
     * of the same sources share it. The recorded scope only says how to rebuild, so it may differ,
     * and a key that one file does not have proves nothing.
     *
     * @param array<string, mixed> $symbols
     * @param array<string, mixed> $relations
     */
    private function fromDifferentBuilds(array $symbols, array $relations): bool
    {
        foreach (['backend', 'fingerprint'] as $key) {
            $left = $symbols[$key] ?? null;
            $right = $relations[$key] ?? null;
            if (is_array($left) && is_array($right)) {
                unset($left['semantic_scope'], $right['semantic_scope']);
            }
            if ($left !== null && $right !== null && $left !== $right) {
                return true;
            }
        }

        return false;
    }

    /**
     * Locates the relations companion for a split index.
     *
     * Returns the derived path (which may not exist for a legacy single-file index),
     * or null when the index declares a companion that cannot be found anywhere.
     *
     * @param array<string, mixed> $data decoded symbols payload
     */
    private function resolveRelationsFile(string $file, array $data): ?string
    {
        $derived = MapArtifactPaths::relationsFileFor($file);
        if (is_file($derived)) {
            return $derived;
        }

        $declared = $data['relations_file'] ?? null;
        if (!is_string($declared) || $declared === '') {
            // Legacy single-file index: relations live inline, nothing to resolve.
            return $derived;
        }

        // A renamed symbols file still sits next to the companion it names.
        $beside = dirname($file) . '/' . basename($declared);

        return is_file($beside) ? $beside : null;
    }

    /**
     * Reads an index but decodes only the sections a command actually uses.
     *
     * `relations` is by far the largest section of a real map - tens of megabytes against a few for
     * `files` - so decoding it for a "show me this file" lookup dominates the runtime of every quick
     * query. When relations are split into a companion file, skipping relations takes no line-scanning
     * at all. For single-file legacy maps, IndexWriter puts each top-level section on its own line,
     * letting this skip unwanted ones with a plain line scan.
     *
     * @param list<string> $sections
     */
    public function readSections(string $file, array $sections): AgentMapIndex
    {
        if (!is_file($file)) {
            throw new RuntimeException('Index file not found: ' . $file);
        }

        $needsRelations = in_array('relations', $sections, true);
        $relationsFile = MapArtifactPaths::relationsFileFor($file);
        if (is_file($relationsFile)) {
            return $this->read($file, $needsRelations, $sections);
        }

        clearstatcache(true, $file);
        $mtime = filemtime($file) ?: 0;
        $size = filesize($file) ?: 0;
        $sectionsKey = implode(',', $sections);
        $cacheKey = $file . '#' . $mtime . '#' . $size . '#sections#' . $sectionsKey;

        $cached = self::getFromCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        if (str_ends_with(strtolower($file), '.toon')) {
            return $this->read($file, $needsRelations, $sections);
        }

        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return $this->read($file);
        }

        try {
            // An index written before the section layout is one single line, and the layout always
            // opens with a short scalar section - so no newline in the first chunk means this is not
            // a sectioned index, and scanning on would only decode the whole map twice.
            $probe = fread($handle, self::CHUNK_BYTES);
            if (!is_string($probe) || !str_contains($probe, "\n")) {
                return $this->read($file);
            }
            rewind($handle);

            $data = [];
            while (($head = fgets($handle, self::CHUNK_BYTES)) !== false) {
                $complete = $this->endsLine($head, $handle);
                $trimmed = rtrim($head, "\r\n");
                if ($complete && ($trimmed === '}' || $trimmed === '')) {
                    continue;
                }

                $entry = $this->sectionLine($trimmed, $complete);
                if ($entry === null) {
                    return $this->read($file);
                }

                [$key, $raw] = $entry;
                // Skipping a section means never holding it in memory: the relation list of a real
                // map is tens of megabytes, and building that string is most of what this avoids.
                $keep = in_array($key, $sections, true) || !str_starts_with($raw, '[');
                $rest = $complete ? '' : $this->consumeLine($handle, $keep);
                if (!$keep) {
                    $data[$key] = [];
                    continue;
                }

                $decoded = $this->decodeJson('{' . json_encode($key, JSON_THROW_ON_ERROR) . ':' . rtrim($raw . $rest, ",\r\n") . '}');
                if ($decoded === null) {
                    return $this->read($file);
                }

                $data[$key] = $decoded[$key];
            }
        } finally {
            fclose($handle);
        }

        if ($data === []) {
            return $this->read($file);
        }

        $index = AgentMapIndex::fromArray($data);
        self::cacheIndex($cacheKey, $index);

        return $index;
    }

    /**
     * Read a persisted map for the project selected by the caller.
     *
     * The root stored in an index is untrusted metadata. CLI and service
     * boundaries that read source files must bind it to their explicit project
     * root before using the index.
     *
     * @param list<string>|null $sections
     */
    public function readForRoot(
        string $file,
        string $expectedRoot,
        bool $loadRelations = true,
        ?array $sections = null,
    ): AgentMapIndex {
        $index = $sections === null
            ? $this->read($file, $loadRelations)
            : $this->readSections($file, $sections);
        $indexRoot = realpath($index->root);
        $requestedRoot = realpath($expectedRoot);
        if (is_string($requestedRoot) && $indexRoot !== $requestedRoot && $this->isRelocated($file, $index->root, $requestedRoot)) {
            // Built under another mount of this checkout (e.g. /var/www/html inside a container) and
            // read on the host: the index lives in the selected project, and the recorded root holds
            // no index at that relative path, so it is not a different checkout that owns this map.
            // Every entry is still contained against the selected root below, and changed sources
            // still surface as stale.
            $index = $index->withRoot($requestedRoot);
            $indexRoot = $requestedRoot;
        }
        if (!is_string($indexRoot) || !is_string($requestedRoot) || $indexRoot !== $requestedRoot) {
            throw new RuntimeException(
                'Agent-map index source root does not match the selected project root.'
                . ' Select the root that the index was built for, or rebuild this index for the selected root.',
            );
        }

        foreach ($index->files as $sourceFile) {
            $absolute = realpath($indexRoot . '/' . $sourceFile->path);
            if (!is_string($absolute)) {
                continue;
            }
            if (!FilesystemPath::isWithin($indexRoot, $absolute)) {
                throw new RuntimeException(
                    'Agent-map index contains a source file outside the selected project root: ' . $sourceFile->path,
                );
            }
        }

        return $index;
    }

    private function isRelocated(string $file, string $recordedRoot, string $requestedRoot): bool
    {
        $indexFile = realpath($file);
        if (!is_string($indexFile) || !FilesystemPath::isWithin($requestedRoot, $indexFile) || $indexFile === $requestedRoot) {
            return false;
        }
        $relative = substr($indexFile, strlen(rtrim($requestedRoot, '/')) + 1);

        return realpath(rtrim($recordedRoot, '/') . '/' . $relative) === false;
    }

    /** Whether the chunk just read reaches the end of its line. */
    private function endsLine(string $chunk, mixed $handle): bool
    {
        return str_ends_with($chunk, "\n") || feof($handle);
    }

    /**
     * Reads the remainder of the current line, returning it only when the caller wants to keep it.
     *
     * @param resource $handle
     */
    private function consumeLine(mixed $handle, bool $keep): string
    {
        $rest = '';
        while (($chunk = fgets($handle, self::CHUNK_BYTES)) !== false) {
            if ($keep) {
                $rest .= $chunk;
            }
            if ($this->endsLine($chunk, $handle)) {
                break;
            }
        }

        return $rest;
    }

    /**
     * Splits one `"key":<value>` section line, tolerating the leading `{` or trailing `,`.
     *
     * @param bool $complete whether `$line` is the whole line; a trailing comma may only be dropped
     *                       then, because mid-value it is part of the JSON
     *
     * @return array{0: string, 1: string}|null
     */
    private function sectionLine(string $line, bool $complete): ?array
    {
        // The writer opens the document with `{` and ends every section line but the last with `,`.
        $line = ltrim($line, '{');
        if ($complete) {
            $line = rtrim($line, ',');
        }
        if (!str_starts_with($line, '"')) {
            return null;
        }

        $closing = strpos($line, '":', 1);
        if ($closing === false) {
            return null;
        }

        $key = substr($line, 1, $closing - 1);
        $raw = substr($line, $closing + 2);
        if ($key === '' || $raw === '' || str_contains($key, '\\')) {
            return null;
        }

        return [$key, $raw];
    }

    /** @return array<string, mixed>|null */
    private function decodeJson(string $content): ?array
    {
        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /** @return array<string, mixed>|null */
    private function decodeToon(string $content): ?array
    {
        try {
            $decoded = Toon::decode($content);
        } catch (DecodeException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
