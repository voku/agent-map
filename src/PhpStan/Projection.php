<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Expr\Throw_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

final readonly class Projection
{
    /**
     * The declaration a node belongs to: the function whose body or parameter default holds it, else the class-like
     * that declares it (a constant, a property default, an attribute), else the file.
     */
    public static function callerId(Scope $scope, Node $node): string
    {
        $function = $scope->getFunction();
        if ($function instanceof ExtendedMethodReflection) {
            return DeclaredMember::methodId($function->getDeclaringClass(), $function->getName());
        }
        if ($function instanceof FunctionReflection) {
            return 'function:' . ltrim($function->getName(), '\\');
        }

        $class = $scope->getTraitReflection() ?? $scope->getClassReflection();
        $defaultOf = $node->getAttribute(ParameterDefaultVisitor::ATTRIBUTE);
        if (is_string($defaultOf)) {
            return $class !== null && str_starts_with($defaultOf, '::') ? 'method:' . $class->getName() . $defaultOf : $defaultOf;
        }
        if ($class !== null) {
            return self::classKind($class) . ':' . $class->getName();
        }

        return 'file:' . str_replace('\\', '/', DeclaredMember::file($scope));
    }

    public static function classKind(ClassReflection $class): string
    {
        return $class->isInterface() ? 'interface' : ($class->isTrait() ? 'trait' : ($class->isEnum() ? 'enum' : 'class'));
    }

    /**
     * @param list<string> $targetIds
     * @return array<string, mixed>
     */
    public static function relation(
        string $kind,
        Scope $scope,
        Node $node,
        array $targetIds,
        ?string $receiverType,
        ?string $resultType,
        ?string $memberName = null,
        bool $reachesMore = false,
    ): array {
        $targetIds = array_values(array_unique($targetIds));
        sort($targetIds, SORT_STRING);

        $record = [
            'record_type' => 'relation',
            'kind' => $kind,
            'source_id' => self::callerId($scope, $node),
            'target_ids' => $targetIds,
            'file' => DeclaredMember::file($scope),
            'line_start' => $node->getStartLine(),
            'line_end' => $node->getEndLine(),
            'start_file_pos' => $node->getStartFilePos() >= 0 ? $node->getStartFilePos() : null,
            'end_file_pos' => $node->getEndFilePos() >= 0 ? $node->getEndFilePos() : null,
            'resolution' => $targetIds === [] || $reachesMore ? 'dynamic' : (count($targetIds) === 1 ? 'phpstan_resolved' : 'multiple_targets'),
            'receiver_type' => $receiverType,
            'result_type' => $resultType,
            'in_trait' => $scope->isInTrait(),
        ];
        if ($targetIds === [] && $memberName !== null) {
            $record['member_name'] = $memberName;
        }

        return $record;
    }

    /** @return array<string, mixed> */
    public static function overrides(string $methodId, string $overriddenId, string $file, int $lineStart, int $lineEnd): array
    {
        return [
            'record_type' => 'relation',
            'kind' => 'overrides',
            'source_id' => $methodId,
            'target_ids' => [$overriddenId],
            'file' => $file,
            'line_start' => $lineStart,
            'line_end' => $lineEnd,
            'resolution' => 'phpstan_resolved',
        ];
    }

    /** @return array<string, mixed> */
    public static function functionCall(FuncCall $node, Scope $scope, ReflectionProvider $reflectionProvider): array
    {
        $targets = [];
        if ($node->name instanceof Node\Name && $reflectionProvider->hasFunction($node->name, $scope)) {
            // The name as it is declared: PHP takes `total()` and `TOTAL()` for one function.
            $targets[] = 'function:' . ltrim($reflectionProvider->getFunction($node->name, $scope)->getName(), '\\');
        }

        return self::relation(
            kind: 'calls',
            scope: $scope,
            node: $node,
            targetIds: $targets,
            receiverType: null,
            resultType: TypeProjector::describe($scope->getType($node)),
        );
    }

    /** @return array<string, mixed> */
    public static function methodCall(MethodCall|NullsafeMethodCall $node, Scope $scope): array
    {
        $receiverType = $scope->getType($node->var);
        // `?->` only dispatches on the non-null part; `T|null` has no object class reflections of its own, so the
        // call would otherwise be recorded as dynamic and mark every rename of T's method for review.
        $dispatchType = $node instanceof NullsafeMethodCall ? TypeCombinator::removeNull($receiverType) : $receiverType;
        $methodName = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        [$targets, $magic] = self::callTargets($dispatchType, $methodName, '__call', $scope);

        return self::relation(
            kind: 'calls',
            scope: $scope,
            node: $node,
            targetIds: $targets,
            receiverType: TypeProjector::describe($receiverType),
            resultType: TypeProjector::describe($scope->getType($node)),
            memberName: $methodName,
            reachesMore: $magic,
        );
    }

    /**
     * The declarations that a call reaches, and whether one of the classes answers it with its magic method instead.
     * That method gets the name as text, so the call depends on more than the declarations. It also answers a call from
     * outside to a private or protected method.
     *
     * @return array{list<string>, bool}
     */
    public static function callTargets(Type $receiver, ?string $methodName, string $magicMethod, Scope $scope): array
    {
        if ($methodName === null) {
            return [[], false];
        }
        $targets = [];
        $magic = false;
        foreach ($receiver->getObjectClassReflections() as $class) {
            $method = $class->hasMethod($methodName) ? $class->getMethod($methodName, $scope) : null;
            $hasMagic = $class->hasNativeMethod($magicMethod);
            if ($method !== null && (!$hasMagic || $scope->canCallMethod($method))) {
                $targets[] = DeclaredMember::methodId($method->getDeclaringClass(), $method->getName());
            } elseif ($hasMagic) {
                $magic = true;
            }
        }

        return [$targets, $magic];
    }

    /** @return array<string, mixed> */
    public static function propertyAccess(PropertyFetch|NullsafePropertyFetch $node, Scope $scope): array
    {
        $receiverType = $scope->getType($node->var);
        $dispatchType = $node instanceof NullsafePropertyFetch ? TypeCombinator::removeNull($receiverType) : $receiverType;
        $targets = [];
        $propertyName = null;
        if ($node->name instanceof Node\Identifier) {
            $propertyName = $node->name->toString();
            // On a receiver with no known class (`mixed`, an untyped parameter) PHPStan still answers with a stand-in
            // `stdClass` property; recording it would present an unknown access as a resolved one. `T|null` (the
            // inner receiver of `$a?->b->c`) still names its class, so null is set aside for this check.
            $property = TypeCombinator::removeNull($dispatchType)->getObjectClassReflections() === []
                ? null
                : $scope->getInstancePropertyReflection($dispatchType, $propertyName);
            if ($property !== null) {
                $targets[] = 'property:' . $property->getDeclaringClass()->getName() . '::$' . $propertyName;
            }
        }

        return self::relation(
            kind: 'property_access',
            scope: $scope,
            node: $node,
            targetIds: $targets,
            receiverType: TypeProjector::describe($receiverType),
            resultType: TypeProjector::describe($scope->getType($node)),
            memberName: $propertyName,
        );
    }

    /** @return array<string, mixed> */
    public static function staticPropertyAccess(StaticPropertyFetch $node, Scope $scope): array
    {
        $receiverType = $node->class instanceof Node\Name
            ? $scope->resolveTypeByName($node->class)
            : $scope->getType($node->class);
        $targets = [];
        $propertyName = null;
        if ($node->name instanceof Node\VarLikeIdentifier) {
            $propertyName = $node->name->toString();
            // As in propertyAccess(): PHPStan answers for an unknown receiver with a stand-in.
            $property = TypeCombinator::removeNull($receiverType)->getObjectClassReflections() === []
                ? null
                : $scope->getStaticPropertyReflection($receiverType, $propertyName);
            if ($property !== null) {
                $targets[] = 'property:' . $property->getDeclaringClass()->getName() . '::$' . $propertyName;
            }
        }

        return self::relation(
            kind: 'property_access',
            scope: $scope,
            node: $node,
            targetIds: $targets,
            receiverType: TypeProjector::describe($receiverType),
            resultType: TypeProjector::describe($scope->getType($node)),
            memberName: self::namesClass($node->class) ? null : $propertyName,
        );
    }

    /**
     * `Foo::class` names a class and reads no constant, so it is no record.
     *
     * @return array<string, mixed>|null
     */
    public static function classConstantAccess(ClassConstFetch $node, Scope $scope): ?array
    {
        $constantName = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        if ($constantName !== null && strcasecmp($constantName, 'class') === 0) {
            return null;
        }
        $receiverType = $node->class instanceof Node\Name
            ? $scope->resolveTypeByName($node->class)
            : $scope->getType($node->class);
        // `static::NAME` and `$object::NAME` read the constant of the class that runs, and a subclass can declare its own.
        $lateBound = !self::namesClass($node->class);
        $targets = [];
        $certain = true;
        if ($constantName !== null) {
            foreach ($receiverType->getObjectClassReflections() as $classReflection) {
                $constant = $classReflection->hasConstant($constantName) ? $classReflection->getConstant($constantName) : null;
                if ($constant !== null) {
                    $targets[] = DeclaredMember::constantId($constant->getDeclaringClass(), $constantName);
                }
                // Each class of a union has to rule out a subclass. PHP does not enforce `@final`, which isFinal() counts as well.
                $certain = $certain && ($classReflection->isFinalByKeyword() || $constant?->isFinalByKeyword() === true);
            }
        }

        $record = self::relation(
            kind: 'class_constant_access',
            scope: $scope,
            node: $node,
            targetIds: $targets,
            receiverType: TypeProjector::describe($receiverType),
            // The type of a constant is its value. A large array constant would be copied into every read of it.
            resultType: null,
            memberName: $constantName,
        );

        return $lateBound && !$certain ? [...$record, 'resolution' => 'dynamic'] : $record;
    }

    /** `static` and an expression depend on the class that runs; any other written name is one known class. */
    public static function namesClass(Node $class): bool
    {
        return $class instanceof Node\Name && $class->toLowerString() !== 'static';
    }

    /**
     * @return list<array{name: string, native_type: ?string, phpdoc_type: ?string, resolved_type: string, by_reference: bool, variadic: bool, referenced_classes: list<string>}>
     */
    public static function parameters(ParametersAcceptor $acceptor): array
    {
        $result = [];
        foreach ($acceptor->getParameters() as $parameter) {
            $nativeType = null;
            $phpDocType = null;
            if ($parameter instanceof ExtendedParameterReflection) {
                $nativeType = $parameter->hasNativeType() ? TypeProjector::describe($parameter->getNativeType()) : null;
                $phpDocType = TypeProjector::describe($parameter->getPhpDocType());
                if ($phpDocType === 'mixed' && $nativeType !== null && $nativeType !== 'mixed') {
                    $phpDocType = null;
                }
            }
            $resolvedType = TypeProjector::describe($parameter->getType());
            $result[] = [
                'name' => $parameter->getName(),
                'native_type' => $nativeType,
                'phpdoc_type' => $phpDocType,
                'resolved_type' => $resolvedType,
                'by_reference' => $parameter->passedByReference()->yes(),
                'variadic' => $parameter->isVariadic(),
                'referenced_classes' => TypeProjector::referencedClasses($parameter->getType()),
            ];
        }

        return $result;
    }

    public static function extractLiteral(Expr $expr): ?string
    {
        if ($expr instanceof Scalar\String_) {
            $encoded = json_encode($expr->value, JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : null;
        }
        if ($expr instanceof Scalar\Int_ || $expr instanceof Scalar\Float_) {
            return (string) $expr->value;
        }
        if ($expr instanceof ConstFetch) {
            $name = strtolower($expr->name->toString());
            if (in_array($name, ['true', 'false', 'null'], true)) {
                return $name;
            }
        }

        return null;
    }

    public static function expressionKind(Expr $expr): string
    {
        if ($expr instanceof MethodCall) {
            return 'method_call';
        }
        if ($expr instanceof NullsafeMethodCall) {
            return 'nullsafe_method_call';
        }
        if ($expr instanceof StaticCall) {
            return 'static_call';
        }
        if ($expr instanceof FuncCall) {
            return 'func_call';
        }
        if ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch) {
            return 'property_fetch';
        }
        if ($expr instanceof StaticPropertyFetch) {
            return 'static_property_fetch';
        }
        if ($expr instanceof New_) {
            return 'new';
        }
        if ($expr instanceof Scalar || $expr instanceof ConstFetch) {
            return 'literal';
        }
        if ($expr instanceof Variable) {
            return 'variable';
        }
        if ($expr instanceof BinaryOp\Coalesce) {
            return 'coalesce';
        }
        if ($expr instanceof Ternary) {
            return 'ternary';
        }
        if ($expr instanceof ArrayDimFetch) {
            return 'array_dim_fetch';
        }
        if ($expr instanceof BinaryOp) {
            return 'binary_op';
        }

        return 'other';
    }

    public static function extractVariableName(Expr $expr): ?string
    {
        if ($expr instanceof Variable && is_string($expr->name)) {
            return '$' . $expr->name;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function assign(Assign|AssignOp|AssignRef $node, Scope $scope): ?array
    {
        $variable = self::extractVariableName($node->var);
        if ($variable === null) {
            return null;
        }

        $rhsType = $scope->getType($node->expr);
        $startFilePos = $node->getStartFilePos() >= 0 ? $node->getStartFilePos() : null;
        $endFilePos = $node->getEndFilePos() >= 0 ? $node->getEndFilePos() : null;
        $rhsStartFilePos = $node->expr->getStartFilePos() >= 0 ? $node->expr->getStartFilePos() : null;
        $rhsEndFilePos = $node->expr->getEndFilePos() >= 0 ? $node->expr->getEndFilePos() : null;

        return [
            'record_type' => 'local_binding',
            'owner_id' => self::callerId($scope, $node),
            'variable' => $variable,
            'file' => DeclaredMember::file($scope),
            'line_start' => $node->getStartLine(),
            'line_end' => $node->getEndLine(),
            'resolved_type' => TypeProjector::describe($rhsType),
            'in_trait' => $scope->isInTrait(),
            'expression_kind' => self::expressionKind($node->expr),
            'literal_value' => self::extractLiteral($node->expr),
            'start_file_pos' => $startFilePos,
            'end_file_pos' => $endFilePos,
            'rhs_start_file_pos' => $rhsStartFilePos,
            'rhs_end_file_pos' => $rhsEndFilePos,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function foreach(Foreach_ $node, Scope $scope): array
    {
        $ownerId = self::callerId($scope, $node);
        $file = DeclaredMember::file($scope);
        $records = [];

        $valueVar = self::extractVariableName($node->valueVar);
        if ($valueVar !== null) {
            $records[] = [
                'record_type' => 'local_binding',
                'owner_id' => $ownerId,
                'variable' => $valueVar,
                'file' => $file,
                'line_start' => $node->valueVar->getStartLine(),
                'line_end' => $node->valueVar->getEndLine(),
                'resolved_type' => TypeProjector::describe($scope->getType($node->valueVar)),
                'in_trait' => $scope->isInTrait(),
                'expression_kind' => 'foreach',
                'literal_value' => null,
                'start_file_pos' => $node->valueVar->getStartFilePos() >= 0 ? $node->valueVar->getStartFilePos() : null,
                'end_file_pos' => $node->valueVar->getEndFilePos() >= 0 ? $node->valueVar->getEndFilePos() : null,
                'rhs_start_file_pos' => $node->expr->getStartFilePos() >= 0 ? $node->expr->getStartFilePos() : null,
                'rhs_end_file_pos' => $node->expr->getEndFilePos() >= 0 ? $node->expr->getEndFilePos() : null,
            ];
        }

        if ($node->keyVar !== null) {
            $keyVar = self::extractVariableName($node->keyVar);
            if ($keyVar !== null) {
                $records[] = [
                    'record_type' => 'local_binding',
                    'owner_id' => $ownerId,
                    'variable' => $keyVar,
                    'file' => $file,
                    'line_start' => $node->keyVar->getStartLine(),
                    'line_end' => $node->keyVar->getEndLine(),
                    'resolved_type' => TypeProjector::describe($scope->getType($node->keyVar)),
                    'in_trait' => $scope->isInTrait(),
                    'expression_kind' => 'foreach',
                    'literal_value' => null,
                    'start_file_pos' => $node->keyVar->getStartFilePos() >= 0 ? $node->keyVar->getStartFilePos() : null,
                    'end_file_pos' => $node->keyVar->getEndFilePos() >= 0 ? $node->keyVar->getEndFilePos() : null,
                    'rhs_start_file_pos' => $node->expr->getStartFilePos() >= 0 ? $node->expr->getStartFilePos() : null,
                    'rhs_end_file_pos' => $node->expr->getEndFilePos() >= 0 ? $node->expr->getEndFilePos() : null,
                ];
            }
        }

        return $records;
    }

    /** @return array<string, mixed>|null */
    public static function catch(Catch_ $node, Scope $scope): ?array
    {
        if ($node->var === null || !is_string($node->var->name)) {
            return null;
        }
        $variable = '$' . $node->var->name;
        $type = $scope->getType($node->var);

        return [
            'record_type' => 'local_binding',
            'owner_id' => self::callerId($scope, $node),
            'variable' => $variable,
            'file' => DeclaredMember::file($scope),
            'line_start' => $node->var->getStartLine(),
            'line_end' => $node->var->getEndLine(),
            'resolved_type' => TypeProjector::describe($type),
            'in_trait' => $scope->isInTrait(),
            'expression_kind' => 'catch',
            'literal_value' => null,
            'start_file_pos' => $node->var->getStartFilePos() >= 0 ? $node->var->getStartFilePos() : null,
            'end_file_pos' => $node->var->getEndFilePos() >= 0 ? $node->var->getEndFilePos() : null,
            'rhs_start_file_pos' => null,
            'rhs_end_file_pos' => null,
        ];
    }

    /** @return array<string, mixed> */
    public static function return(Return_ $node, Scope $scope): array
    {
        $exprType = $node->expr !== null ? TypeProjector::describe($scope->getType($node->expr)) : 'void';
        $literal = $node->expr !== null ? self::extractLiteral($node->expr) : null;
        $var = $node->expr !== null ? self::extractVariableName($node->expr) : null;
        $exprStart = $node->expr !== null && $node->expr->getStartFilePos() >= 0 ? $node->expr->getStartFilePos() : null;
        $exprEnd = $node->expr !== null && $node->expr->getEndFilePos() >= 0 ? $node->expr->getEndFilePos() : null;

        return [
            'record_type' => 'local_exit',
            'owner_id' => self::callerId($scope, $node),
            'kind' => 'return',
            'file' => DeclaredMember::file($scope),
            'line_start' => $node->getStartLine(),
            'line_end' => $node->getEndLine(),
            'in_trait' => $scope->isInTrait(),
            'expression_type' => $exprType,
            'literal_value' => $literal,
            'variable' => $var,
            'start_file_pos' => $node->getStartFilePos() >= 0 ? $node->getStartFilePos() : null,
            'end_file_pos' => $node->getEndFilePos() >= 0 ? $node->getEndFilePos() : null,
            'expr_start_file_pos' => $exprStart,
            'expr_end_file_pos' => $exprEnd,
        ];
    }

    /** @return array<string, mixed> */
    public static function throw(Throw_ $node, Scope $scope): array
    {
        $exprType = TypeProjector::describe($scope->getType($node->expr));
        $literal = self::extractLiteral($node->expr);
        $var = self::extractVariableName($node->expr);
        $exprStart = $node->expr->getStartFilePos() >= 0 ? $node->expr->getStartFilePos() : null;
        $exprEnd = $node->expr->getEndFilePos() >= 0 ? $node->expr->getEndFilePos() : null;

        return [
            'record_type' => 'local_exit',
            'owner_id' => self::callerId($scope, $node),
            'kind' => 'throw',
            'file' => DeclaredMember::file($scope),
            'line_start' => $node->getStartLine(),
            'line_end' => $node->getEndLine(),
            'in_trait' => $scope->isInTrait(),
            'expression_type' => $exprType,
            'literal_value' => $literal,
            'variable' => $var,
            'start_file_pos' => $node->getStartFilePos() >= 0 ? $node->getStartFilePos() : null,
            'end_file_pos' => $node->getEndFilePos() >= 0 ? $node->getEndFilePos() : null,
            'expr_start_file_pos' => $exprStart,
            'expr_end_file_pos' => $exprEnd,
        ];
    }
}
