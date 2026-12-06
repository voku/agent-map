<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;

/**
 * PHPStan 2.3+ prints prose for coding agents (`AI_AGENT`, `CLAUDECODE`) next to `--error-format=raw` errors. Every
 * line of it became a `phpstan_finding` diagnostic in the map, mixed in with the real findings and with absolute paths.
 * The JSON report keeps that prose on stderr, so findings now come from the report alone.
 */
final class PhpStanFindingsTest extends TestCase
{
    public function testFindingsComeFromTheJsonReportWithProjectRelativePaths(): void
    {
        $stdout = json_encode([
            'totals' => ['errors' => 1, 'file_errors' => 2],
            'files' => [
                '/project/src/Arrayy.php' => ['errors' => 2, 'messages' => [
                    ['message' => 'No error with identifier argument.type is reported on line 286.', 'line' => 286, 'ignorable' => false, 'identifier' => 'ignore.unmatchedIdentifier'],
                    ['message' => 'Method has no return type.', 'line' => null, 'ignorable' => true],
                ]],
            ],
            'errors' => ['Ignored error pattern #foo# was not matched in reported errors.'],
        ], JSON_THROW_ON_ERROR);
        $stderr = "Instructions for interpreting errors\n---------\nDo not add type casts just to silence errors.\n";

        self::assertSame([
            'src/Arrayy.php:286:No error with identifier argument.type is reported on line 286. [identifier=ignore.unmatchedIdentifier]',
            'src/Arrayy.php:Method has no return type.',
            'Ignored error pattern #foo# was not matched in reported errors.',
        ], $this->findings('/project', $stdout, $stderr, 1));
    }

    public function testACleanReportHasNoFindingsEvenWhenStderrIsNotEmpty(): void
    {
        $stdout = '{"totals":{"errors":0,"file_errors":0},"files":[],"errors":[]}';

        self::assertSame([], $this->findings('/project', $stdout, "Note: Using configuration file x.neon.\n", 0));
    }

    public function testOutputThatIsNotAReportStaysVisibleLineByLine(): void
    {
        self::assertSame(
            ['PHP Fatal error:  Allowed memory size exhausted', 'in phar://phpstan.phar/src/x.php'],
            $this->findings('/project', '', "PHP Fatal error:  Allowed memory size exhausted\nin phar://phpstan.phar/src/x.php\n", 255),
        );
        self::assertSame(
            ['PHPStan exited with code 1 while still producing a semantic map.'],
            $this->findings('/project', '', '', 1),
        );
    }

    public function testLongReportsAreCappedWithAVisibleNote(): void
    {
        $messages = [];
        for ($line = 1; $line <= 120; $line++) {
            $messages[] = ['message' => 'Finding ' . $line, 'line' => $line];
        }
        $stdout = json_encode(['files' => ['/project/a.php' => ['messages' => $messages]], 'errors' => []], JSON_THROW_ON_ERROR);

        $findings = $this->findings('/project', $stdout, '', 1);

        self::assertCount(101, $findings);
        self::assertSame('a.php:100:Finding 100', $findings[99]);
        self::assertSame('Additional PHPStan findings omitted.', $findings[100]);
    }

    /** @return list<string> */
    private function findings(string $root, string $stdout, string $stderr, int $exitCode): array
    {
        $method = new ReflectionMethod(PhpStanSemanticAnalyzer::class, 'findings');
        /** @var list<string> $findings */
        $findings = $method->invoke(new PhpStanSemanticAnalyzer(), $root, $stdout, $stderr, $exitCode);

        return $findings;
    }
}
