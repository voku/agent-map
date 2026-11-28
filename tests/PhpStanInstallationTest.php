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
}
