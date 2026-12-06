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
 * The registered data sets describe the running process. When agent-map runs from
 * outside the analysed project (a PHAR, a global Composer install), they never list
 * the project's PHPStan. The analysed project's own Composer metadata is therefore
 * the fallback: `vendor/composer/installed.json` is read as data, so no project PHP
 * runs to find it.
 *
 * @internal
 */
final class PhpStanInstallation
{
    private const PACKAGE = 'phpstan/phpstan';

    /**
     * @param list<array<mixed>>|null $dataSets the running process's Composer data sets
     * @param string|null $projectRoot the analysed project, consulted only when no data set
     *                                 has a PHPStan PHAR
     *
     * @return array{install_path: string, version: string|null, reference: string|null}|null
     */
    public static function locate(?array $dataSets = null, ?string $projectRoot = null): ?array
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

        if ($projectRoot !== null) {
            $project = self::projectInstallation($projectRoot);
            if ($project !== null) {
                return $project;
            }
        }

        return $fallback;
    }

    /**
     * @return array{install_path: string, version: string|null, reference: string|null}|null
     */
    private static function projectInstallation(string $projectRoot): ?array
    {
        $vendorDirectory = $projectRoot . '/' . self::vendorDirectory($projectRoot);
        $installed = self::readJson($vendorDirectory . '/composer/installed.json');
        // Composer 2 wraps the list in {"packages": [...]}; Composer 1 wrote the bare list.
        $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
        if (!is_array($packages)) {
            return null;
        }

        foreach ($packages as $package) {
            if (!is_array($package) || ($package['name'] ?? null) !== self::PACKAGE) {
                continue;
            }
            $installPath = is_string($package['install-path'] ?? null)
                ? $vendorDirectory . '/composer/' . $package['install-path']
                : $vendorDirectory . '/' . self::PACKAGE;
            $resolved = realpath($installPath);
            if ($resolved === false || !is_file($resolved . '/phpstan.phar')) {
                return null;
            }
            $version = $package['version'] ?? null;
            $reference = $package['dist']['reference'] ?? $package['source']['reference'] ?? null;

            return [
                'install_path' => $resolved,
                'version' => is_string($version) ? $version : null,
                'reference' => is_string($reference) && $reference !== '' ? $reference : null,
            ];
        }

        return null;
    }

    private static function vendorDirectory(string $projectRoot): string
    {
        $composer = self::readJson($projectRoot . '/composer.json');
        $configured = is_array($composer['config'] ?? null) ? ($composer['config']['vendor-dir'] ?? null) : null;

        // An absolute or escaping vendor-dir is not a location inside the analysed project.
        if (!is_string($configured) || $configured === '' || str_starts_with($configured, '/')
            || preg_match('~^[A-Za-z]:~', $configured) === 1
            || in_array('..', explode('/', str_replace('\\', '/', $configured)), true)) {
            return 'vendor';
        }

        return rtrim(str_replace('\\', '/', $configured), '/');
    }

    private static function readJson(string $path): mixed
    {
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            return null;
        }

        try {
            return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
