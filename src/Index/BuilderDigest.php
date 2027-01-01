<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use Composer\InstalledVersions;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The identity of the code that decides what is in a map.
 *
 * It is a digest of that code and not the package version: a release that changes only planners or commands keeps
 * every map, and a development checkout notices a change before it has a version. The parser packages count as well,
 * because a new parser version can return something else for an unchanged file.
 *
 * @internal
 */
final class BuilderDigest
{
    /** Everything below these directories. Code in here may use only namespaces that are listed here. */
    public const SOURCES = [
        'resources/typescript',
        'src/Build',
        'src/Extract',
        'src/IO',
        'src/Index',
        'src/Language',
        'src/PhpStan',
        'src/Reconcile',
        'src/Store',
    ];

    private const PARSERS = ['nikic/php-parser', 'voku/simple-php-code-parser'];

    private static ?string $current = null;

    public static function current(): string
    {
        return self::$current ??= self::of(dirname(__DIR__, 2));
    }

    public static function of(string $packageRoot): string
    {
        $parts = self::parsers();
        foreach (self::SOURCES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($packageRoot . '/' . $directory, FilesystemIterator::SKIP_DOTS));
            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                $hash = hash_file('sha256', $file->getPathname());
                if (!is_string($hash)) {
                    throw new RuntimeException('Unable to read ' . $file->getPathname());
                }
                $parts[] = str_replace('\\', '/', substr($file->getPathname(), strlen($packageRoot) + 1)) . "\0" . $hash;
            }
        }
        sort($parts, SORT_STRING);

        return 'sha256:' . hash('sha256', implode("\n", $parts));
    }

    /** @return list<string> */
    private static function parsers(): array
    {
        foreach (InstalledVersions::getAllRawData() as $dataSet) {
            // PHPStan's PHAR lists a php-parser of its own; only the data set with both packages is the one in use here.
            if (!isset($dataSet['versions'][self::PARSERS[0]], $dataSet['versions'][self::PARSERS[1]])) {
                continue;
            }

            return array_map(static fn (string $package): string => implode("\0", [
                $package,
                $dataSet['versions'][$package]['version'] ?? '',
                $dataSet['versions'][$package]['reference'] ?? '',
            ]), self::PARSERS);
        }

        return [];
    }
}
