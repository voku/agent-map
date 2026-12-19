<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPUnit\Framework\TestCase;
use voku\AgentMap\PhpStan\CollectedMapExportRule;
use voku\AgentMap\PhpStan\Collector\ClassLikeCollector;

final class CollectedMapExportRuleTest extends TestCase
{
    public function testExportPreservesCollectedRecordsWithoutIndentation(): void
    {
        if (!class_exists(CollectedDataNode::class)) {
            self::markTestSkipped('PHPStan is unavailable.');
        }
        $export = tempnam(sys_get_temp_dir(), 'map-export-');
        self::assertIsString($export);
        $previous = getenv('AGENT_MAP_PHPSTAN_EXPORT');
        putenv('AGENT_MAP_PHPSTAN_EXPORT=' . $export);
        try {
            $records = [
                ['record_type' => 'symbol', 'file' => 'src/B.php', 'name' => 'B', 'line_start' => 3],
                ['record_type' => 'symbol', 'file' => 'src/A.php', 'name' => 'A', 'line_start' => 2],
            ];
            $node = new CollectedDataNode([
                'src/B.php' => [ClassLikeCollector::class => [$records[0]]],
                'src/A.php' => [ClassLikeCollector::class => [$records[1]]],
            ], false);
            self::assertSame([], (new CollectedMapExportRule())->processNode($node, $this->createStub(Scope::class)));
            $json = file_get_contents($export);
            self::assertIsString($json);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['schema_version' => '1.0', 'records' => [$records[1], $records[0]]], $decoded);
            self::assertSame(json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", $json);
        } finally {
            putenv($previous === false ? 'AGENT_MAP_PHPSTAN_EXPORT' : 'AGENT_MAP_PHPSTAN_EXPORT=' . $previous);
            unlink($export);
        }
    }
}
