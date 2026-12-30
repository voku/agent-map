<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan;

use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;

/**
 * Names a method or class constant by the class-like whose source declares it.
 *
 * PHP copies the members of a trait into every class that uses it, and PHPStan reports each copy as a member of that
 * class: with its alias as name, and with the file of the class next to the line numbers of the trait. A change happens
 * in the trait, so an id with the class in it would lead no reader there.
 */
final readonly class DeclaredMember
{
    /** The declaration behind the method that a class has under this name. */
    public static function methodId(ClassReflection $class, string $name): string
    {
        $native = $class->getNativeReflection();
        if (!$native->hasMethod($name)) {
            return 'method:' . $class->getName() . '::' . $name;
        }

        $method = $native->getMethod($name)->getBetterReflection();
        $declaring = $method->getDeclaringClass();
        $name = $method->getName();
        if ($declaring->isTrait()) {
            // An alias changes the name of the copy, not its position.
            foreach ($declaring->getImmediateMethods() as $declared) {
                if ($declared->getStartLine() === $method->getStartLine() && $declared->getStartColumn() === $method->getStartColumn()) {
                    $name = $declared->getName();
                }
            }
        }

        return 'method:' . $declaring->getName() . '::' . $name;
    }

    /** The declaration behind the constant or enum case that a class has under this name. */
    public static function constantId(ClassReflection $class, string $name): string
    {
        $constant = $class->getNativeReflection()->getReflectionConstant($name);
        $declaring = $constant === false ? $class : $constant->getBetterReflection()->getDeclaringClass();

        return 'class_constant:' . $declaring->getName() . '::' . $name;
    }

    /** The file that holds the code of the scope. */
    public static function file(Scope $scope): string
    {
        $class = $scope->getClassReflection();
        // An anonymous class in a trait hides the trait from the scope, but knows its own file.
        $owner = $scope->getTraitReflection() ?? ($class !== null && $class->isAnonymous() ? $class : null);

        return $owner?->getFileName() ?? $scope->getFile();
    }
}
