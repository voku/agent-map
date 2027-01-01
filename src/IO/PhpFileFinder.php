<?php

declare(strict_types=1);

namespace voku\AgentMap\IO;

use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Language\Languages;

final readonly class PhpFileFinder
{
    /**
     * File name suffixes indexed as PHP source. `.phtml` holds plain PHP templates (Laminas, Magento, Plates, hand-rolled
     * views): their calls into application code are real call sites, so a rename or removal that ignored them would
     * miss usages.
     *
     * @var list<string>
     */
    public const EXTENSIONS = ['.php', '.phtml'];

    /** @var list<string> */
    private const DEFAULT_EXCLUDES = [
        '~(^|/)vendor(/|$)~',
        '~(^|/)\.git(/|$)~',
        '~(^|/)node_modules(/|$)~',
        '~(^|/)var/cache(/|$)~',
        // MapArtifactPaths::phpStanCache(): agent-map's own cache, below whichever folder holds the map.
        '~(^|/)phpstan-cache(/|$)~',
        // agent-edit keeps the files as they were before an edit, and agent-loop keeps such receipts below its own folder.
        '~(^|/)\.agent-(?:edit|loop)(/|$)~',
    ];

    private Languages $languages;

    /** @var list<string> */
    private array $suffixes;

    /** @param Languages|list<string> $files whose files to find, or the ends of their names; those of PHP by default */
    public function __construct(Languages|array $files = self::EXTENSIONS)
    {
        $this->languages = $files instanceof Languages ? $files : Languages::known();
        $this->suffixes = $files instanceof Languages ? $files->suffixes() : $files;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $directoryExcludes rules for files found in a directory; a file that `$paths` names itself is
     *                                        exempt from them
     *
     * @return list<string>
     */
    public function find(string $root, array $paths, array $excludes = [], array $directoryExcludes = []): array
    {
        $root = $this->normalizeAbsoluteRoot($root);
        $patterns = [...self::DEFAULT_EXCLUDES, ...$excludes];
        $directoryPatterns = [...$patterns, ...$directoryExcludes];
        $this->validateRegexes($directoryPatterns);

        $files = [];
        foreach ($paths === [] ? ['.'] : $paths as $path) {
            $absolutePath = $this->resolvePathWithinRoot($root, $path);
            if ($absolutePath === null) {
                continue;
            }

            // Explicit scopes can themselves resolve to an ignored subtree,
            // or lexically start inside one while pointing elsewhere via symlink.
            // Reject either side before traversing a potentially enormous tree.
            $requestedScope = $this->normalizeRelativeScope($path);
            $resolvedScope = ltrim(substr($absolutePath, strlen($root)), '/');
            if ($this->isExcluded($requestedScope, $resolvedScope, self::DEFAULT_EXCLUDES)) {
                continue;
            }

            if (is_file($absolutePath)) {
                $this->addPhpFile($files, $root, $absolutePath, $patterns, [$requestedScope, $resolvedScope]);
                continue;
            }

            if (!is_dir($absolutePath)) {
                continue;
            }

            // Default exclusions are prefix-closed: any PHP file inside one of
            // these directories is excluded. Do not descend into the subtree.
            // Arbitrary caller regexes are NOT safe to prune: a pattern may
            // match a directory but intentionally not match its children.
            $iterator = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($absolutePath, RecursiveDirectoryIterator::SKIP_DOTS),
                    static fn (SplFileInfo $entry): bool => !$entry->isDir() || !self::isDefaultExcludedDirectory($entry),
                ),
            );

            foreach ($iterator as $item) {
                if (!$item->isFile()) {
                    continue;
                }

                $this->addPhpFile($files, $root, $item->getPathname(), $directoryPatterns, [$requestedScope, $resolvedScope]);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $patterns
     * @param list<string> $scopes the directory or file that was asked for, as written and as resolved
     */
    private function addPhpFile(array &$files, string $root, string $path, array $patterns, array $scopes): void
    {
        $real = realpath($path);
        if (!is_string($real)) {
            return;
        }

        $absolute = $this->normalizePath($real);
        if (!$this->isWithinRoot($root, $absolute)) {
            return;
        }

        if (!$this->isIndexedSource($absolute)) {
            return;
        }

        $relative = ltrim(substr($absolute, strlen($root)), '/');
        $language = $this->languages->ofPath($relative);
        if ($language !== null && $language->isGenerated($relative)) {
            // A scope that names such a directory, or anything inside, asks for these files.
            $asked = array_filter($scopes, static fn (string $scope): bool => $language->isGenerated($scope . '/' . basename($relative)));
            if ($asked === []) {
                return;
            }
        }
        if ($this->isExcluded($relative, $absolute, $patterns)) {
            return;
        }

        $files[$relative] = $relative;
    }

    /** Whether a path names a file this finder indexes as PHP source (see EXTENSIONS). */
    public static function isPhpSource(string $path): bool
    {
        foreach (self::EXTENSIONS as $extension) {
            if (str_ends_with($path, $extension)) {
                return true;
            }
        }

        return false;
    }

    private function isIndexedSource(string $path): bool
    {
        $suffixes = array_filter($this->suffixes, static fn (string $suffix): bool => str_ends_with($path, $suffix));
        foreach ($suffixes === [] ? [] : $this->languages->all() as $language) {
            if (array_intersect($suffixes, $language->suffixes()) !== [] && !$language->reads($path)) {
                return false;
            }
        }

        return $suffixes !== [];
    }

    private static function isDefaultExcludedDirectory(SplFileInfo $directory): bool
    {
        $name = $directory->getFilename();
        if ($name === 'vendor' || $name === '.git' || $name === 'node_modules' || $name === 'phpstan-cache' || $name === '.agent-edit' || $name === '.agent-loop') {
            return true;
        }

        return $name === 'cache'
            && basename($directory->getPath()) === 'var';
    }

    private function normalizeRelativeScope(string $path): string
    {
        $segments = [];
        foreach (explode('/', trim($this->normalizePath($path), '/')) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($segments !== [] && $segments[array_key_last($segments)] !== '..') {
                    array_pop($segments);
                } else {
                    $segments[] = $part;
                }
                continue;
            }
            $segments[] = $part;
        }

        return implode('/', $segments);
    }

    private function resolvePathWithinRoot(string $root, string $path): ?string
    {
        $candidate = $path === '.'
            ? $root
            : $root . '/' . trim(FilesystemPath::normalize($path), '/');
        $real = realpath($candidate);
        if (!is_string($real)) {
            return null;
        }

        $absolute = $this->normalizePath($real);

        return $this->isWithinRoot($root, $absolute) ? $absolute : null;
    }

    private function isWithinRoot(string $root, string $absolute): bool
    {
        return FilesystemPath::isWithin($root, $absolute);
    }

    /**
     * @param list<string> $patterns
     */
    private function validateRegexes(array $patterns): void
    {
        foreach ($patterns as $pattern) {
            set_error_handler(static fn (): bool => true);
            $valid = preg_match($pattern, '') !== false;
            restore_error_handler();
            if (!$valid) {
                throw new InvalidArgumentException('Invalid exclude regex: ' . $pattern);
            }
        }
    }

    /**
     * @param list<string> $patterns
     */
    public function isExcluded(string $relative, string $absolute, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $relative) === 1 || preg_match($pattern, $absolute) === 1) {
                return true;
            }
        }

        return false;
    }

    private function normalizeAbsoluteRoot(string $root): string
    {
        $real = realpath($root);
        if (!is_string($real) || !is_dir($real)) {
            throw new InvalidArgumentException('Root directory not found: ' . $root);
        }

        return $this->normalizePath($real);
    }

    private function normalizePath(string $path): string
    {
        return FilesystemPath::normalize($path);
    }
}
