<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\ExtendedMethodReflection;
use voku\AgentMap\PhpStan\DeclaredMember;
use voku\AgentMap\PhpStan\Projection;
use voku\AgentMap\PhpStan\TypeProjector;

/**
 * @implements Collector<InClassMethodNode, array<string, mixed>|null>
 */
final readonly class ClassMethodCollector implements Collector
{
    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    /** @return array<string, mixed>|null */
    public function processNode(Node $node, Scope $scope): ?array
    {
        // TraitCollector publishes the methods of a trait, and ContractCollector what they override in a class.
        if ($scope->isInTrait()) {
            return null;
        }
        $method = $node->getMethodReflection();
        $prototype = $method->getPrototype();
        $prototypeId = $prototype->getDeclaringClass()->getName() === $method->getDeclaringClass()->getName()
            ? null
            : DeclaredMember::methodId($prototype->getDeclaringClass(), $method->getName());

        return ['prototype_id' => $prototypeId, ...self::record($method, $node->getOriginalNode(), DeclaredMember::file($scope))];
    }

    /** @return array<string, mixed> */
    public static function record(ExtendedMethodReflection $method, Node $declaration, string $file): array
    {
        $variant = $method->getOnlyVariant();
        $nativeReturn = TypeProjector::describe($variant->getNativeReturnType());
        $phpDocReturn = TypeProjector::describe($variant->getPhpDocReturnType());
        $resolvedReturn = TypeProjector::describe($variant->getReturnType());
        if ($phpDocReturn === 'mixed' && $nativeReturn !== 'mixed') {
            $phpDocReturn = null;
        }
        $referenced = [
            ...TypeProjector::referencedClasses($variant->getNativeReturnType()),
            ...TypeProjector::referencedClasses($variant->getPhpDocReturnType()),
            ...TypeProjector::referencedClasses($variant->getReturnType()),
        ];
        foreach ($variant->getParameters() as $parameter) {
            $referenced = [...$referenced, ...TypeProjector::referencedClasses($parameter->getType())];
        }
        $referenced = array_values(array_unique($referenced));
        sort($referenced, SORT_STRING);

        return [
            'record_type' => 'method',
            'class' => $method->getDeclaringClass()->getName(),
            'name' => $method->getName(),
            'file' => $file,
            'line_start' => $declaration->getStartLine(),
            'line_end' => $declaration->getEndLine(),
            'visibility' => $method->isPrivate() ? 'private' : ($method->isPublic() ? 'public' : 'protected'),
            'static' => $method->isStatic(),
            'abstract' => self::yes($method->isAbstract()),
            'final' => self::yes($method->isFinal()),
            'parameters' => Projection::parameters($variant),
            'native_return_type' => $nativeReturn,
            'phpdoc_return_type' => $phpDocReturn,
            'resolved_return_type' => $resolvedReturn,
            'referenced_classes' => $referenced,
        ];
    }
    private static function yes(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_object($value) && method_exists($value, 'yes') && $value->yes();
    }
}
