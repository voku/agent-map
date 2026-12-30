<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests\Support;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;

/**
 * Logs every file that PHPStan analyses, so a test sees whether the result came from PHPStan's cache.
 *
 * @implements Rule<FileNode>
 */
final class AnalysedFilesRule implements Rule
{
    public const LOG = 'analysed.log';

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        file_put_contents(dirname($scope->getFile(), 2) . '/' . self::LOG, basename($scope->getFile()) . "\n", FILE_APPEND | LOCK_EX);

        return [];
    }
}
