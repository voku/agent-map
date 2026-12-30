<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use voku\AgentMap\PhpStan\Projection;

/** @implements Collector<ClassConstFetch, array<string, mixed>|null> */
final readonly class ClassConstantFetchCollector implements Collector
{
    public function getNodeType(): string
    {
        return ClassConstFetch::class;
    }

    /** @return array<string, mixed>|null */
    public function processNode(Node $node, Scope $scope): ?array
    {
        return Projection::classConstantAccess($node, $scope);
    }
}
