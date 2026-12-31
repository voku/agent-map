<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\BetterReflection\Reflection\ReflectionClass;
use PHPStan\BetterReflection\Reflection\ReflectionMethod;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use voku\AgentMap\PhpStan\DeclaredMember;
use voku\AgentMap\PhpStan\Projection;

/**
 * Publishes the methods that a class provides for a trait or an interface although it does not declare them there itself,
 * and what a method that comes from a trait overrides. ClassMethodCollector sees only the methods written in the class.
 *
 * The class is the only place that knows: a trait outside the analysed paths is never visited, and an inherited method
 * belongs to a class that need not know the interface. So the relation has the file of the class that makes the promise.
 *
 * @implements Collector<InClassNode, list<array<string, mixed>>>
 */
final readonly class ContractCollector implements Collector
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /** @return list<array<string, mixed>> */
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if ($class->isInterface() || $class->isTrait()) {
            return [];
        }

        $reflection = $class->getNativeReflection()->getBetterReflection();
        $file = DeclaredMember::file($scope);
        $records = [];
        foreach (self::promises($class) as [$name, $promisedId]) {
            $method = $reflection->getMethod($name);
            $providerId = DeclaredMember::methodId($class, $name);
            if ($method === null || $providerId === $promisedId || ($method->isAbstract() && !self::standsFor($class, $method, $promisedId))) {
                continue;
            }
            // PHP itself writes `cases()` of an enum, and `from()` and `tryFrom()` if its cases have values. These have no line.
            $builtIn = $class->isEnum() && in_array(strtolower($name), $class->isBackedEnum() ? ['cases', 'from', 'tryfrom'] : ['cases'], true);
            $written = !$builtIn && $method->getDeclaringClass()->getName() === $class->getName() ? $method : $reflection;
            $records[] = Projection::overrides($providerId, $promisedId, $file, $written->getStartLine(), $written->getEndLine());
        }

        return $records;
    }

    /**
     * An abstract method that a class declares stands for every contract of the same name, so it is renamed or removed only
     * with them. What the parent class already promised, its own records say. The abstract method of an interface or a
     * trait is only one more contract.
     */
    private static function standsFor(ClassReflection $class, ReflectionMethod $method, string $promisedId): bool
    {
        $declaring = $method->getDeclaringClass();
        $parent = $class->getParentClass();

        return !$declaring->isInterface()
            && !$declaring->isTrait()
            && ($parent === null || $declaring->getName() === $class->getName() || !in_array([$method->getName(), $promisedId], self::promises($parent), true));
    }

    /** @return list<array{non-empty-string, string}> name and id of each method that the class has to provide or replaces */
    private static function promises(ClassReflection $class): array
    {
        $reflection = $class->getNativeReflection()->getBetterReflection();
        $parent = $class->getParentClass();
        $inherited = $parent?->getNativeReflection()->getBetterReflection();
        // What the parent class provides, its own records say. What it leaves open is left to this class.
        $promises = $parent === null ? [] : array_values(array_filter(
            self::promises($parent),
            static fn (array $promise): bool => $inherited->getMethod($promise[0])?->isAbstract() === true,
        ));
        foreach (self::traits($reflection) as $trait) {
            foreach ($trait->getImmediateMethods() as $method) {
                if ($method->isAbstract()) {
                    $promises[] = [$method->getName(), 'method:' . $trait->getName() . '::' . $method->getName()];
                }
            }
        }
        foreach ($class->getInterfaces() as $interface) {
            // PHP itself keeps the promise of an enum.
            if ($parent?->implementsInterface($interface->getName()) === true || in_array($interface->getName(), ['UnitEnum', 'BackedEnum'], true)) {
                continue;
            }
            foreach ($interface->getNativeReflection()->getBetterReflection()->getImmediateMethods() as $method) {
                $promises[] = [$method->getName(), 'method:' . $interface->getName() . '::' . $method->getName()];
                // The prototype of a method names only the interface then, not the method of the parent class.
                if ($parent !== null && $inherited->getMethod($method->getName())?->isPrivate() === false) {
                    $promises[] = [$method->getName(), DeclaredMember::methodId($parent, $method->getName())];
                }
            }
        }
        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->isTrait() && $method->getImplementingClass()->getName() === $class->getName()) {
                $prototype = $class->getNativeMethod($method->getName())->getPrototype()->getDeclaringClass();
                if ($prototype->getName() !== $class->getName()) {
                    $promises[] = [$method->getName(), DeclaredMember::methodId($prototype, $method->getName())];
                }
            }
        }

        return $promises;
    }

    /** @return array<string, ReflectionClass> the traits of the class and the traits of those */
    private static function traits(ReflectionClass $class): array
    {
        $traits = [];
        foreach ($class->getTraits() as $trait) {
            $traits += [$trait->getName() => $trait, ...self::traits($trait)];
        }

        return $traits;
    }
}
