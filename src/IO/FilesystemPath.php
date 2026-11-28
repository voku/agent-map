<?php

declare(strict_types=1);

namespace voku\AgentMap\IO;

/** Filesystem paths keep POSIX backslashes as ordinary filename bytes. */
final class FilesystemPath
{
    public static function normalize(string $path): string
    {
        if (PHP_OS_FAMILY !== 'Windows' && str_starts_with($path, '/')) {
            return $path;
        }

        return str_replace('\\', '/', $path);
    }
}
