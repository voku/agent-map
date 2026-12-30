<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use voku\AgentMap\PhpStan\DeclaredMember;
use voku\AgentMap\PhpStan\Projection;
use voku\AgentMap\PhpStan\TypeProjector;

/**
 * @implements Collector<StaticCall, array<string, mixed>>
 */
final readonly class StaticCallCollector implements Collector
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    /** @return array<string, mixed> */
    public function processNode(Node $node, Scope $scope): array
    {
        $type = $node->class instanceof Node\Name ? $scope->resolveTypeByName($node->class) : $scope->getType($node->class);
        $methodName = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        $targets = [];
        if ($methodName !== null) {
            foreach ($type->getObjectClassReflections() as $classReflection) {
                if (!$classReflection->hasMethod($methodName)) {
                    continue;
                }
                $method = $classReflection->getMethod($methodName, $scope);
                $targets[] = DeclaredMember::methodId($method->getDeclaringClass(), $method->getName());
            }
        }

        return Projection::relation(
            kind: 'calls',
            scope: $scope,
            node: $node,
            targetIds: $targets,
            receiverType: TypeProjector::describe($type),
            resultType: TypeProjector::describe($scope->getType($node)),
            // A written class name is a known receiver, even if PHPStan does not find the class.
            memberName: Projection::namesClass($node->class) ? null : $methodName,
        );
    }
}
