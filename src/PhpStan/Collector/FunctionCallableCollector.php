<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Reflection\ReflectionProvider;
use voku\AgentMap\PhpStan\Projection;

/**
 * First-class callable syntax `total(...)`; see MethodCallableCollector for why the original call is projected.
 *
 * @implements Collector<FunctionCallableNode, array<string, mixed>>
 */
final readonly class FunctionCallableCollector implements Collector
{
    public function __construct(private ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return FunctionCallableNode::class;
    }

    /** @return array<string, mixed> */
    public function processNode(Node $node, Scope $scope): array
    {
        return Projection::functionCall($node->getOriginalNode(), $scope, $this->reflectionProvider);
    }
}
