<?php

declare(strict_types=1);

namespace voku\AgentMap\PhpStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;

/**
 * Names the method or function on every expression inside one of its parameter defaults.
 *
 * PHPStan visits a default before it enters the method, so its scope knows no function there. PHP runs the default when
 * the method is called without that argument: `new Dep()` in it is a dependency of the method, not of the file.
 */
final class ParameterDefaultVisitor extends NodeVisitorAbstract
{
    public const ATTRIBUTE = 'agentMapParameterDefaultOf';

    public function enterNode(Node $node): null
    {
        if (!$node instanceof ClassMethod && !$node instanceof Function_) {
            return null;
        }
        $owner = $node instanceof Function_
            ? 'function:' . ($node->namespacedName ?? $node->name)->toString()
            : '::' . $node->name->toString();
        foreach ($node->params as $parameter) {
            if ($parameter->default === null) {
                continue;
            }
            foreach ((new NodeFinder())->findInstanceOf($parameter->default, Node\Expr::class) as $expression) {
                $expression->setAttribute(self::ATTRIBUTE, $owner);
            }
        }

        return null;
    }
}
