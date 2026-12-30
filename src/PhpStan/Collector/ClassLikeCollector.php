<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use voku\AgentMap\PhpStan\DeclaredMember;
use voku\AgentMap\PhpStan\Projection;
use voku\AgentMap\PhpStan\TypeProjector;

/**
 * @implements Collector<InClassNode, array<string, mixed>>
 */
final readonly class ClassLikeCollector implements Collector
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /** @return array<string, mixed> */
    public function processNode(Node $node, Scope $scope): array
    {
        return self::record($node->getClassReflection(), $node->getOriginalNode(), DeclaredMember::file($scope));
    }

    /** @return array<string, mixed> */
    public static function record(ClassReflection $class, Node $declaration, string $file): array
    {
        $kind = Projection::classKind($class);

        $parents = [];
        $parent = $class->getParentClass();
        if ($parent !== null) {
            $parents[$parent->getName()] = $parent->getDisplayName();
        }
        if ($class->isInterface()) {
            foreach ($class->getImmediateInterfaces() as $interface) {
                $parents[$interface->getName()] = $interface->getDisplayName();
            }
        }

        $interfaces = [];
        if (!$class->isInterface()) {
            foreach ($class->getImmediateInterfaces() as $interface) {
                $interfaces[$interface->getName()] = $interface->getDisplayName();
            }
        }

        $traitNames = [];
        foreach ($class->getTraits() as $trait) {
            $traitNames[] = $trait->getName();
        }

        $templates = [];
        foreach ($class->getTemplateTypeMap()->getTypes() as $name => $type) {
            $templates[$name] = TypeProjector::describe($type);
        }
        ksort($templates, SORT_STRING);
        ksort($parents, SORT_STRING);
        ksort($interfaces, SORT_STRING);
        sort($traitNames, SORT_STRING);

        return [
            'record_type' => 'symbol',
            'kind' => $kind,
            'name' => $class->getName(),
            'file' => $file,
            'line_start' => $declaration->getStartLine(),
            'line_end' => $declaration->getEndLine(),
            'extends' => array_values($parents),
            'extends_names' => array_keys($parents),
            'implements' => array_values($interfaces),
            'implements_names' => array_keys($interfaces),
            'uses' => $traitNames,
            'templates' => $templates,
        ];
    }
}
