<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Extract\ToolProcess;

final class ToolProcessTest extends TestCase
{
    public function testAProgramThatClosesItsOutputAndRunsOnIsStopped(): void
    {
        $start = microtime(true);
        $run = ToolProcess::run([PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); sleep(20);'], '', 1);

        self::assertSame([null, 'timed out after 1 second(s)'], [$run->exitCode, $run->error]);
        self::assertLessThan(10, microtime(true) - $start);
    }

    public function testTheExitCodeIsTheOneOfTheProgram(): void
    {
        foreach ([0, 3] as $code) {
            self::assertSame($code, ToolProcess::run([PHP_BINARY, '-r', 'exit(' . $code . ');'], '', 20)->exitCode);
        }
    }
}
