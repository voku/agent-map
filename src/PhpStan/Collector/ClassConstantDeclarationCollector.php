<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan\Collector;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\EnumCase;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;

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
        $class = $node->getOriginalNode();
        $className = $node->getClassReflection()->getName();
        $targets = [];
        foreach ($class->stmts as $statement) {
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
            'file' => $scope->getFile(),
            'line_start' => $class->getStartLine(),
            'line_end' => $class->getEndLine(),
            'resolution' => 'phpstan_resolved',
            'receiver_type' => $className,
            'result_type' => null,
        ];
    }
}
