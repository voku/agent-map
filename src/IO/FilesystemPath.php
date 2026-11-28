<?php

declare(strict_types=1);

namespace voku\AgentMap\IO;

/** Filesystem paths keep POSIX backslashes as ordinary filename bytes. */
final class FilesystemPath
{
    public static function normalize(string $path): string
    {
        if (PHP_OS_FAMILY !== 'Windows' && preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) !== 1) {
            return $path;
        }

        return str_replace('\\', '/', $path);
    }

    public static function isWithin(string $root, string $candidate): bool
    {
        $root = rtrim(self::normalize($root), '/');
        $candidate = self::normalize($candidate);
        if ($root === '') {
            return str_starts_with($candidate, '/');
        }

        return $candidate === $root || str_starts_with($candidate, $root . '/');
    }
}
