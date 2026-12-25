<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use voku\AgentMap\IO\FilesystemPath;

/**
 * The source scope a map was built from: the paths PHPStan received, or the paths a structural build indexed.
 *
 * This deliberately records the user-facing paths and exclude rules instead of
 * the expanded PHP file list. PHPStan can then retain its own dependency-aware
 * result cache on a later refresh.
 */
final readonly class SemanticScope
{
    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $scanDirectories
     */
    public function __construct(
        public array $paths,
        public array $excludes,
        public array $scanDirectories,
    ) {
    }

    /** @return array{paths: list<string>, excludes: list<string>, scan_directories: list<string>, identity_sha256: string} */
    public function toArray(): array
    {
        return [
            'paths' => $this->paths,
            'excludes' => $this->excludes,
            'scan_directories' => $this->scanDirectories,
            'identity_sha256' => $this->identitySha256(),
        ];
    }

    /** @param array{paths?: mixed, excludes?: mixed, scan_directories?: mixed} $data */
    public static function fromArray(array $data): self
    {
        return new self(
            paths: self::stringList($data['paths'] ?? []),
            excludes: self::stringList($data['excludes'] ?? []),
            scanDirectories: self::stringList($data['scan_directories'] ?? []),
        );
    }

    /**
     * The scope a map covers: the recorded one, extended to every file the map holds.
     *
     * Up to agent-map 0.26.11 a patched map recorded only the paths of its last patch.
     */
    public static function ofMap(AgentMapIndex $map): self
    {
        return ($map->fingerprint->semanticScope ?? new self([], [], []))->covering(
            $map->root,
            array_map(static fn (FileEntry $file): string => $file->path, $map->files),
        );
    }

    /**
     * This scope, extended by the scope of a build that patched its map.
     *
     * A patched map still holds the files of its earlier builds. The scope of the last build alone would make a
     * later rebuild from the recorded scope drop all of them.
     */
    public function patchedWith(self $patch, string $root): self
    {
        $covered = self::byResolvedPath($root, $this->paths);
        $added = array_filter(
            self::byResolvedPath($root, $patch->paths),
            static fn (int|string $resolved): bool => !self::covers($covered, (string) $resolved),
            ARRAY_FILTER_USE_KEY,
        );

        return new self(
            paths: [...$this->paths, ...array_values($added)],
            excludes: array_values(array_unique([...$this->excludes, ...$patch->excludes])),
            scanDirectories: array_values(array_unique([...$this->scanDirectories, ...$patch->scanDirectories])),
        );
    }

    /**
     * This scope, extended by the top-level directory of every given file it does not cover.
     *
     * @param list<string> $files relative to the root
     */
    public function covering(string $root, array $files): self
    {
        $scope = $this->paths;
        $covered = self::byResolvedPath($root, $scope);
        foreach ($files as $file) {
            if (self::covers($covered, $file)) {
                continue;
            }

            $separator = strpos($file, '/');
            $directory = $separator === false ? '.' : substr($file, 0, $separator);
            $scope[] = $directory;
            $covered += self::byResolvedPath($root, [$directory]);
        }

        return new self($scope, $this->excludes, $this->scanDirectories);
    }

    /** Whether the paths include the root itself, so the scope leaves out no directory. */
    public function coversRoot(string $root): bool
    {
        return isset(self::byResolvedPath($root, $this->paths)['']);
    }

    public function identitySha256(): string
    {
        return 'sha256:' . hash('sha256', (string) json_encode([
            'paths' => $this->paths,
            'excludes' => $this->excludes,
            'scan_directories' => $this->scanDirectories,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Whether one of the paths is the given path or a parent directory of it.
     *
     * @param array<array-key, string> $paths see byResolvedPath()
     */
    private static function covers(array $paths, string $relative): bool
    {
        for ($path = $relative; $path !== ''; $path = substr($path, 0, (int) strrpos($path, '/'))) {
            if (isset($paths[$path])) {
                return true;
            }
        }

        return isset($paths['']);
    }

    /**
     * The paths keyed as the map records its files: relative to the root (the root itself is empty), symlinks resolved.
     *
     * @param list<string> $paths
     *
     * @return array<array-key, string>
     */
    private static function byResolvedPath(string $root, array $paths): array
    {
        $root = rtrim(FilesystemPath::normalize($root), '/');
        $resolved = [];
        foreach ($paths as $path) {
            $relative = trim(FilesystemPath::normalize($path), '/');
            $real = realpath($root . '/' . $relative);
            $real = is_string($real) ? FilesystemPath::normalize($real) : '';
            $resolved[FilesystemPath::isWithin($root, $real) ? ltrim(substr($real, strlen($root)), '/') : $relative] ??= $path;
        }

        return $resolved;
    }

    /**
     * @param list<string>|array<mixed> $values
     * @return list<string>
     */
    private static function stringList(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $result[] = $value;
            }
        }

        return $result;
    }
}
