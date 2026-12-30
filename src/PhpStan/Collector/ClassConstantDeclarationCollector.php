<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\EnumCase;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use voku\AgentMap\PhpStan\DeclaredMember;

/**
 * Publishes the class constants and enum cases that a class-like declares itself.
 *
 * @implements Collector<InClassNode, array<string, mixed>|null>
 */
final readonly class ClassConstantDeclarationCollector implements Collector
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /** @return array<string, mixed>|null */
    public function processNode(Node $node, Scope $scope): ?array
    {
        return self::record($node->getClassReflection(), $node->getOriginalNode(), DeclaredMember::file($scope));
    }

    /** @return array<string, mixed>|null */
    public static function record(ClassReflection $class, ClassLike $declaration, string $file): ?array
    {
        $className = $class->getName();
        $targets = [];
        foreach ($declaration->stmts as $statement) {
            if ($statement instanceof EnumCase) {
                $targets[] = 'class_constant:' . $className . '::' . $statement->name->toString();
            } elseif ($statement instanceof ClassConst) {
                foreach ($statement->consts as $constant) {
                    $targets[] = 'class_constant:' . $className . '::' . $constant->name->toString();
                }
            }
        }
        if ($targets === []) {
            return null;
        }
        $targets = array_values(array_unique($targets));
        sort($targets, SORT_STRING);

        return [
            'record_type' => 'relation',
            'kind' => 'declares_class_constant',
            'source_id' => 'type:' . $className,
            'target_ids' => $targets,
            'file' => $file,
            'line_start' => $declaration->getStartLine(),
            'line_end' => $declaration->getEndLine(),
            'resolution' => 'phpstan_resolved',
            'receiver_type' => $className,
            'result_type' => null,
        ];
    }
}
