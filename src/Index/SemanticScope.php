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
     * This scope, extended by the paths, exclude rules and scan directories of a build that patched its map.
     *
     * A patched map still holds the files of its earlier builds. The scope of the last build alone would make a
     * later rebuild from the recorded scope drop all of them.
     *
     * @param list<string> $files every file of the patched map, relative to the root
     */
    public function patchedWith(self $patch, string $root, array $files): self
    {
        return new self(
            paths: $this->covering($root, $files, $patch->paths)->paths,
            excludes: array_values(array_unique([...$this->excludes, ...$patch->excludes])),
            scanDirectories: array_values(array_unique([...$this->scanDirectories, ...$patch->scanDirectories])),
        );
    }

    /**
     * This scope, extended until it covers every given file.
     *
     * A file outside of it adds the closest of `$paths` that covers the file, otherwise the file's top-level directory.
     *
     * @param list<string> $files relative to the root
     * @param list<string> $paths
     */
    public function covering(string $root, array $files, array $paths = []): self
    {
        $scope = $this->paths;
        $covered = self::byResolvedPath($root, $scope);
        $candidates = self::byResolvedPath($root, $paths);
        foreach ($files as $file) {
            if (self::coveringPath($covered, $file) !== null) {
                continue;
            }

            $separator = strpos($file, '/');
            $addition = self::coveringPath($candidates, $file) ?? ($separator === false ? '.' : substr($file, 0, $separator));
            $scope[] = $addition;
            $covered += self::byResolvedPath($root, [$addition]);
        }

        return new self($scope, $this->excludes, $this->scanDirectories);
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
     * The given path that is the file or its closest parent directory.
     *
     * @param array<array-key, string> $paths see byResolvedPath()
     */
    private static function coveringPath(array $paths, string $file): ?string
    {
        for ($path = $file; $path !== ''; $path = substr($path, 0, (int) strrpos($path, '/'))) {
            if (isset($paths[$path])) {
                return $paths[$path];
            }
        }

        return $paths[''] ?? null;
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
