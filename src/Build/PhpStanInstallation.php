<?php

declare(strict_types=1);

namespace voku\AgentMap\Build;

use Composer\InstalledVersions;

/**
 * Locates the phpstan/phpstan package across every registered Composer data set.
 *
 * InstalledVersions::getInstallPath() returns the first data set that lists the
 * package. Once PHPStan's own PHAR autoloader is registered (for example by
 * PHPStan\Testing\RuleTestCase), that is the PHAR's root package, which lists
 * phpstan/phpstan without an install_path, so the lookup yields null even though
 * the project's vendor directory has the real installation.
 *
 * @internal
 */
final class PhpStanInstallation
{
    private const PACKAGE = 'phpstan/phpstan';

    /**
     * @param list<array<string, mixed>>|null $dataSets defaults to InstalledVersions::getAllRawData()
     * @return array{install_path: string, version: string|null, reference: string|null}|null
     */
    public static function locate(?array $dataSets = null): ?array
    {
        $dataSets ??= InstalledVersions::getAllRawData();
        $fallback = null;
        foreach ($dataSets as $dataSet) {
            $versions = $dataSet['versions'] ?? null;
            $package = is_array($versions) ? ($versions[self::PACKAGE] ?? null) : null;
            if (!is_array($package) || !is_string($package['install_path'] ?? null)) {
                continue;
            }
            $version = $package['pretty_version'] ?? $package['version'] ?? null;
            $reference = $package['reference'] ?? null;
            $candidate = [
                'install_path' => $package['install_path'],
                'version' => is_string($version) ? $version : null,
                'reference' => is_string($reference) && $reference !== '' ? $reference : null,
            ];
            if (is_file($candidate['install_path'] . '/phpstan.phar')) {
                return $candidate;
            }
            $fallback ??= $candidate;
        }

        return $fallback;
    }
}
