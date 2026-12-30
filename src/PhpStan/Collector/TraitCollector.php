<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InTraitNode;
use voku\AgentMap\PhpStan\DeclaredMember;

/**
 * Publishes a trait and what it declares. PHPStan visits a trait once for each class that uses it, never by itself.
 *
 * @implements Collector<InTraitNode, list<array<string, mixed>>>
 */
final readonly class TraitCollector implements Collector
{
    public function getNodeType(): string
    {
        return InTraitNode::class;
    }

    /** @return list<array<string, mixed>> */
    public function processNode(Node $node, Scope $scope): array
    {
        $trait = $node->getTraitReflection();
        $file = DeclaredMember::file($scope);
        $constants = ClassConstantDeclarationCollector::record($trait, $node->getOriginalNode(), $file);
        $parent = $node->getImplementingClassReflection()->getParentClass();

        return [
            ClassLikeCollector::record($trait, $node->getOriginalNode(), $file),
            ...($constants === null ? [] : [$constants]),
            ...array_map(
                static function (ClassMethod $method) use ($trait, $file, $parent): array {
                    $record = ClassMethodCollector::record($trait->getNativeMethod($method->name->toString()), $method, $file);
                    // By itself a trait has no parent: `parent` names the one of the class that uses it.
                    $record['referenced_classes'] = array_values(array_filter(array_map(
                        static fn (string $class): ?string => strcasecmp($class, 'parent') === 0 ? $parent?->getName() : $class,
                        $record['referenced_classes'],
                    )));

                    return $record;
                },
                $node->getOriginalNode()->getMethods(),
            ),
        ];
    }
}
