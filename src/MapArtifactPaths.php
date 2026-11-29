<?php

declare(strict_types=1);

namespace voku\AgentMap;

use voku\AgentMap\IO\FilesystemPath;

/** The embedder chooses the root; agent-map owns every filename below it. */
final readonly class MapArtifactPaths
{
    private function __construct(
        private string $root,
        private string $projectRoot,
    ) {
    }

    public static function forProject(string $projectRoot, ?string $artifactRoot = null): self
    {
        $windowsProjectRoot = preg_match('/\A[A-Za-z]:[\\\\\/]/', $projectRoot) === 1;
        $projectRoot = self::absolute($projectRoot);
        $root = $artifactRoot === null || trim($artifactRoot) === ''
            ? '.agent-map'
            : trim($windowsProjectRoot && PHP_OS_FAMILY !== 'Windows'
                ? str_replace('\\', '/', $artifactRoot)
                : FilesystemPath::normalize($artifactRoot));

        return new self(
            rtrim(self::isAbsolute($root) ? $root : $projectRoot . '/' . trim($root, '/'), '/'),
            $projectRoot,
        );
    }

    public function indexJson(): string
    {
        return $this->path('php-symbols.json');
    }

    public function relationsJson(): string
    {
        return $this->path('php-relations.json');
    }

    public function indexToon(): string
    {
        return $this->path('php-symbols.toon');
    }

    public function relationsToon(): string
    {
        return $this->path('php-relations.toon');
    }

    public function graphDatabase(): string
    {
        return $this->path('graph.sqlite');
    }

    public function graphGeneration(): string
    {
        return $this->path('graph-generation.json');
    }

    public static function relationsFileFor(string $indexFile): string
    {
        $dir = dirname($indexFile);
        $base = basename($indexFile);
        if ($base === 'php-symbols.json') {
            return $dir . '/php-relations.json';
        }
        if ($base === 'php-symbols.toon') {
            return $dir . '/php-relations.toon';
        }
        if (str_ends_with(strtolower($base), '.json')) {
            return $dir . '/' . substr($base, 0, -5) . '.relations.json';
        }
        if (str_ends_with(strtolower($base), '.toon')) {
            return $dir . '/' . substr($base, 0, -5) . '.relations.toon';
        }

        return $indexFile . '.relations';
    }

    public static function graphDatabaseFor(string $indexFile): string
    {
        $dir = dirname($indexFile);
        $base = basename($indexFile);
        if ($base === 'php-symbols.json' || $base === 'php-symbols.toon') {
            return $dir . '/graph.sqlite';
        }
        if (str_ends_with(strtolower($base), '.json') || str_ends_with(strtolower($base), '.toon')) {
            return $dir . '/' . substr($base, 0, -5) . '.graph.sqlite';
        }

        return $indexFile . '.graph.sqlite';
    }

    public static function graphGenerationFor(string $indexFile): string
    {
        $dir = dirname($indexFile);
        $base = basename($indexFile);
        if ($base === 'php-symbols.json' || $base === 'php-symbols.toon') {
            return $dir . '/graph-generation.json';
        }
        if (str_ends_with(strtolower($base), '.json') || str_ends_with(strtolower($base), '.toon')) {
            return $dir . '/' . substr($base, 0, -5) . '.graph-generation.json';
        }

        return $indexFile . '.graph-generation.json';
    }

    /** Build-time map digest bound to the published artifact bytes; see MapDigestMarker. */
    public static function mapDigestFor(string $indexFile): string
    {
        $dir = dirname($indexFile);
        $base = basename($indexFile);
        if ($base === 'php-symbols.json' || $base === 'php-symbols.toon') {
            return $dir . '/map-digest.json';
        }
        if (str_ends_with(strtolower($base), '.json') || str_ends_with(strtolower($base), '.toon')) {
            return $dir . '/' . substr($base, 0, -5) . '.map-digest.json';
        }

        return $indexFile . '.map-digest.json';
    }

    public static function writerLockFor(string $indexFile): string
    {
        return $indexFile . '.lock';
    }

    public function searchDatabase(): string
    {
        return $this->path('search.sqlite');
    }

    public function historyDatabase(): string
    {
        return $this->path('history.sqlite');
    }

    public function structuralCache(): string
    {
        return $this->path('structural-cache.json');
    }

    public function phpStanCache(): string
    {
        return $this->path('phpstan-cache');
    }

    public function projectRoot(): string
    {
        return $this->projectRoot;
    }

    /** Resolve one user-supplied artifact path using the public --root contract. */
    public function projectPath(string $path): string
    {
        $path = FilesystemPath::normalize($path);
        if (self::isAbsolute($path)) {
            return $path;
        }

        return $this->projectRoot . '/' . ltrim($path, '/');
    }

    private function path(string $name): string
    {
        return $this->root . '/' . $name;
    }

    private static function absolute(string $path): string
    {
        $path = FilesystemPath::normalize($path);
        if (self::isAbsolute($path)) {
            return rtrim($path, '/');
        }

        $cwd = rtrim(FilesystemPath::normalize(getcwd() ?: '.'), '/');

        return $path === '.' ? $cwd : $cwd . '/' . trim($path, '/');
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || (PHP_OS_FAMILY === 'Windows' && str_starts_with($path, '\\'))
            || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
