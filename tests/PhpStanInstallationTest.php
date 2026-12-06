<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanInstallation;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;

final class PhpStanInstallationTest extends TestCase
{
    public function testSkipsDataSetsWithoutInstallPath(): void
    {
        $directory = sys_get_temp_dir() . '/agent-map-phpstan-install-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o775, true);
        touch($directory . '/phpstan.phar');

        try {
            $installation = PhpStanInstallation::locate([
                ['versions' => ['phpstan/phpstan' => ['pretty_version' => '2.3.1', 'dev_requirement' => false]]],
                ['versions' => ['phpstan/phpstan' => ['pretty_version' => '2.3.1', 'install_path' => $directory, 'reference' => 'abc123']]],
            ]);
        } finally {
            unlink($directory . '/phpstan.phar');
            rmdir($directory);
        }

        self::assertSame(['install_path' => $directory, 'version' => '2.3.1', 'reference' => 'abc123'], $installation);
    }

    public function testPrefersDataSetWhosePharExists(): void
    {
        $directory = sys_get_temp_dir() . '/agent-map-phpstan-install-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o775, true);
        touch($directory . '/phpstan.phar');

        try {
            $installation = PhpStanInstallation::locate([
                ['versions' => ['phpstan/phpstan' => ['version' => '1.0.0.0', 'install_path' => $directory . '/missing']]],
                ['versions' => ['phpstan/phpstan' => ['version' => '2.3.1.0', 'install_path' => $directory]]],
            ]);
        } finally {
            unlink($directory . '/phpstan.phar');
            rmdir($directory);
        }

        self::assertSame(['install_path' => $directory, 'version' => '2.3.1.0', 'reference' => null], $installation);
    }

    public function testReturnsNullWhenNoDataSetHasAnInstallPath(): void
    {
        self::assertNull(PhpStanInstallation::locate([
            ['versions' => ['phpstan/phpstan' => ['pretty_version' => '2.3.1']]],
            ['versions' => ['other/package' => ['install_path' => '/tmp']]],
        ]));
    }

    #[RunInSeparateProcess]
    public function testLocatesPhpStanAfterThePharAutoloaderIsRegistered(): void
    {
        $vendor = dirname(__DIR__) . '/vendor';
        $phar = $vendor . '/phpstan/phpstan/phpstan.phar';
        if (!is_file($phar)) {
            self::markTestSkipped('phpstan/phpstan PHAR is not installed.');
        }

        // PHPStan\Testing\RuleTestCase and PHPStan extensions register this loader first.
        require_once 'phar://' . $phar . '/vendor/autoload.php';

        self::assertTrue(PhpStanSemanticAnalyzer::isAvailable());
        $installation = PhpStanInstallation::locate();
        self::assertNotNull($installation);
        self::assertFileExists($installation['install_path'] . '/phpstan.phar');
        self::assertNotNull($installation['version']);
        self::assertNotNull($installation['reference']);
        // Composer's own single-package lookup is what this resolver works around.
        self::assertNull(InstalledVersions::getInstallPath('phpstan/phpstan'));
    }
    public function testFallsBackToTheAnalysedProjectsComposerMetadata(): void
    {
        // A PHAR or global install: the running process lists no PHPStan, the project does.
        $project = $this->projectWithPhpStan('vendor', withPhar: true);

        try {
            $installation = PhpStanInstallation::locate([
                ['versions' => ['other/package' => ['install_path' => '/tmp']]],
            ], $project);
            $withoutRoot = PhpStanInstallation::locate([
                ['versions' => ['other/package' => ['install_path' => '/tmp']]],
            ]);
            self::assertFileExists(($installation['install_path'] ?? '') . '/phpstan.phar');
        } finally {
            $this->remove($project);
        }

        self::assertNull($withoutRoot);
        self::assertNotNull($installation);
        self::assertSame('2.1.33', $installation['version']);
        self::assertSame('ref-from-project', $installation['reference']);
        self::assertStringEndsWith('/vendor/phpstan/phpstan', $installation['install_path']);
    }

    public function testProcessInstallationWinsOverTheProjectFallback(): void
    {
        $project = $this->projectWithPhpStan('vendor', withPhar: true);
        $process = sys_get_temp_dir() . '/agent-map-phpstan-process-' . bin2hex(random_bytes(6));
        mkdir($process, 0o775, true);
        touch($process . '/phpstan.phar');

        try {
            $installation = PhpStanInstallation::locate([
                ['versions' => ['phpstan/phpstan' => ['pretty_version' => '2.4.0', 'install_path' => $process]]],
            ], $project);
        } finally {
            $this->remove($project);
            $this->remove($process);
        }

        self::assertSame(['install_path' => $process, 'version' => '2.4.0', 'reference' => null], $installation);
    }

    public function testHonoursTheProjectsVendorDirectory(): void
    {
        $project = $this->projectWithPhpStan('lib/deps', withPhar: true);

        try {
            $installation = PhpStanInstallation::locate([], $project);
        } finally {
            $this->remove($project);
        }

        self::assertNotNull($installation);
        self::assertStringEndsWith('/lib/deps/phpstan/phpstan', $installation['install_path']);
    }

    public function testIgnoresAVendorDirectoryOutsideTheProject(): void
    {
        $project = $this->projectWithPhpStan('vendor', withPhar: true);
        file_put_contents($project . '/composer.json', json_encode(['config' => ['vendor-dir' => '../elsewhere']]));

        try {
            $installation = PhpStanInstallation::locate([], $project);
        } finally {
            $this->remove($project);
        }

        // Falls back to the default vendor directory inside the project, never ../elsewhere.
        self::assertNotNull($installation);
        self::assertStringEndsWith('/vendor/phpstan/phpstan', $installation['install_path']);
    }

    public function testProjectMetadataWithoutAPharIsNotAnInstallation(): void
    {
        $project = $this->projectWithPhpStan('vendor', withPhar: false);

        try {
            $installation = PhpStanInstallation::locate([], $project);
            $available = $this->availableFor($project);
        } finally {
            $this->remove($project);
        }

        self::assertNull($installation);
        self::assertFalse($available);
    }

    public function testUnreadableProjectMetadataIsNotAnInstallation(): void
    {
        $project = $this->projectWithPhpStan('vendor', withPhar: true);
        file_put_contents($project . '/vendor/composer/installed.json', '{not json');

        try {
            $installation = PhpStanInstallation::locate([], $project);
        } finally {
            $this->remove($project);
        }

        self::assertNull($installation);
    }

    private function availableFor(string $project): bool
    {
        $installation = PhpStanInstallation::locate([], $project);

        return $installation !== null && is_file($installation['install_path'] . '/phpstan.phar');
    }

    private function projectWithPhpStan(string $vendorDirectory, bool $withPhar): string
    {
        $project = sys_get_temp_dir() . '/agent-map-phpstan-project-' . bin2hex(random_bytes(6));
        $vendor = $project . '/' . $vendorDirectory;
        mkdir($vendor . '/composer', 0o775, true);
        mkdir($vendor . '/phpstan/phpstan', 0o775, true);
        if ($withPhar) {
            touch($vendor . '/phpstan/phpstan/phpstan.phar');
        }
        file_put_contents($project . '/composer.json', json_encode(
            $vendorDirectory === 'vendor' ? ['name' => 'demo/project'] : ['config' => ['vendor-dir' => $vendorDirectory]],
        ));
        file_put_contents($vendor . '/composer/installed.json', json_encode([
            'packages' => [
                ['name' => 'other/package', 'version' => '1.0.0', 'install-path' => '../other/package'],
                [
                    'name' => 'phpstan/phpstan',
                    'version' => '2.1.33',
                    'dist' => ['type' => 'zip', 'reference' => 'ref-from-project'],
                    'install-path' => '../phpstan/phpstan',
                ],
            ],
        ]));

        return $project;
    }

    private function remove(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
