<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use ReflectionFunction;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/** Maps proven function identities to exact declaration or call tokens in current source. */
final class FunctionNameLocator
{
    /** @var array<string, list<Node>> */
    private array $nodesByPath = [];

    /** @var array<string, string> */
    private array $sourceByPath = [];

    public function __construct(private readonly string $root)
    {
    }

    /** @return array{start_file_pos: int, end_file_pos: int, actual: string} */
    public function declaration(string $path, int $lineStart, int $lineEnd, string $expected): array
    {
        $matches = $names = [];
        foreach ($this->nodes($path) as $node) {
            if (!$node instanceof Function_ || strcasecmp($node->name->toString(), $expected) !== 0) {
                continue;
            }
            $name = strtolower((string) $node->namespacedName?->toString());
            $names[$name] = ($names[$name] ?? 0) + 1;
            // The map has one of them, and each can be the one that runs.
            if ($names[$name] > 1) {
                throw new RuntimeException($path . ' declares ' . $expected . ' more than once.');
            }
            if ($node->getStartLine() !== $lineStart || $node->getEndLine() !== $lineEnd) {
                continue;
            }
            $matches[] = $this->position($path, $node->name, $expected, 'function declaration');
        }

        return $this->one($matches, $path, $lineStart, $lineEnd, 'function declaration', $expected);
    }

    /**
     * `$startFilePos` / `$endFilePos` are the byte range of the recorded call; they tell apart several calls of the same
     * function on one line. Without them the line alone must be unambiguous.
     *
     * @return array{start_file_pos: int, end_file_pos: int, actual: string}
     */
    public function call(string $path, int $lineStart, int $lineEnd, string $expected, ?int $startFilePos = null, ?int $endFilePos = null): array
    {
        $matches = [];
        foreach ($this->nodes($path) as $node) {
            if (!$node instanceof FuncCall || !$node->name instanceof Name) {
                continue;
            }
            // The first function-rename contract rewrites only the exact unqualified source token.
            // Aliases and qualified/FQN spellings require separate namespace/import evidence.
            if (strcasecmp($node->name->toString(), $expected) !== 0) {
                continue;
            }
            if ($node->getStartLine() !== $lineStart || $node->getEndLine() !== $lineEnd) {
                continue;
            }
            if ($startFilePos === null || $endFilePos === null || ($node->getStartFilePos() === $startFilePos && $node->getEndFilePos() === $endFilePos)) {
                $matches[] = $this->position($path, $node->name, $expected, 'function call');
            }
        }

        return $this->one($matches, $path, $lineStart, $lineEnd, 'function call', $expected);
    }

    /**
     * The function of the caller's own namespace that an unqualified call would reach first. Only if there is none, PHP
     * takes the global function. Null for a call that is qualified, imported or in no namespace.
     */
    public function nameInNamespace(string $path, int $startFilePos): ?string
    {
        foreach ($this->nodes($path) as $node) {
            if ($node instanceof FuncCall && $node->name instanceof Name && $node->getStartFilePos() === $startFilePos) {
                $name = $node->name->getAttribute('namespacedName');

                return $name instanceof Name ? $name->toString() : null;
            }
        }

        return null;
    }

    /** The namespace around a call, or null for none and for a call with a backslash, which does not look there. */
    public function namespaceAt(string $path, int $startFilePos): ?string
    {
        return ($this->source($path)[$startFilePos] ?? '') === '\\' ? null : $this->blockAt($path, $startFilePos)?->name?->toString();
    }

    private function blockAt(string $path, int $startFilePos): ?Namespace_
    {
        foreach ($this->nodes($path) as $node) {
            if ($node instanceof Namespace_ && $node->getStartFilePos() <= $startFilePos && $node->getEndFilePos() >= $startFilePos) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The calls that are written with the name of this function, also through an import. In a namespace without a function of
     * that name, `total()` is the global one.
     *
     * @param array<string, mixed> $functions those of the project, by their names in small letters
     *
     * @return list<array{line: int, line_end: int, start_file_pos: int, end_file_pos: int}>
     */
    public function callsOf(string $path, string $fqn, array $functions): array
    {
        $calls = [];
        foreach ($this->nodes($path) as $node) {
            if (!$node instanceof FuncCall || !$node->name instanceof Name) {
                continue;
            }
            $inNamespace = $node->name->getAttribute('namespacedName');
            $inNamespace = $inNamespace instanceof Name ? $inNamespace->toString() : '';
            if (strcasecmp($inNamespace, $fqn) === 0 || (strcasecmp($node->name->toString(), $fqn) === 0 && !isset($functions[strtolower($inNamespace)]))) {
                $calls[] = ['line' => $node->getStartLine(), 'line_end' => $node->getEndLine(), 'start_file_pos' => $node->getStartFilePos(), 'end_file_pos' => $node->getEndFilePos()];
            }
        }

        return $calls;
    }

    /**
     * Where the name of this function is a whole text that can become a call: `array_map('total', ...)`, `$by = 'total'`. A key,
     * a comparison, a part of a longer text and what a function of PHP takes for anything else cannot.
     *
     * @return list<int> the lines
     */
    public function namedInTexts(string $path, string $fqn): array
    {
        $texts = $noCall = [];
        foreach ($this->nodes($path) as $node) {
            if ($node instanceof String_ && strcasecmp(ltrim($node->value, '\\'), $fqn) === 0) {
                $texts[spl_object_id($node)] = $node->getStartLine();
            }
            $others = match (true) {
                $node instanceof ArrayItem => [$node->key],
                $node instanceof ArrayDimFetch => [$node->dim],
                $node instanceof BinaryOp && !$node instanceof Coalesce => [$node->left, $node->right],
                $node instanceof MatchArm => $node->conds ?? [],
                $node instanceof Case_ => [$node->cond],
                $node instanceof Echo_ => $node->exprs,
                $node instanceof FuncCall => $this->noFunctionIn($node),
                default => [],
            };
            foreach ($others as $other) {
                if ($other !== null) {
                    $noCall[spl_object_id($other)] = true;
                }
            }
        }

        return array_values(array_diff_key($texts, $noCall));
    }

    /** @return list<Node> what stands in this call for something else than a function */
    private function noFunctionIn(FuncCall $call): array
    {
        $name = $call->name instanceof Name ? $call->name->getLast() : '';
        if (!function_exists($name) || !($function = new ReflectionFunction($name))->isInternal()) {
            return [];
        }
        $parameters = $function->getParameters();
        $nodes = [];
        foreach ($call->args as $position => $argument) {
            if (!$argument instanceof Arg) {
                continue;
            }
            $parameter = $parameters[$position] ?? ($function->isVariadic() ? $parameters[count($parameters) - 1] : null);
            foreach ($parameters as $named) {
                $parameter = $named->getName() === $argument->name?->toString() ? $named : $parameter;
            }
            // `array_udiff()` and `ob_start()` have no type for it.
            $isFunction = str_contains((string) $parameter?->getType(), 'callable')
                || in_array($function->getName(), ['function_exists', 'is_callable', 'preg_replace_callback_array', 'filter_var'], true)
                || ($parameter?->hasType() === false && in_array($parameter->getName(), ['callback', 'rest', 'handler'], true));
            if (!$isFunction) {
                $nodes[] = $argument->value;
                foreach ($argument->value instanceof Array_ ? $argument->value->items : [] as $item) {
                    $nodes[] = $item->value;
                }
            }
        }

        return $nodes;
    }

    /** Whether a function is imported under this name in one of the namespaces around these places. */
    public function importsFunction(string $path, string $name, int ...$places): bool
    {
        $blocks = array_map(fn (int $place): ?Namespace_ => $this->blockAt($path, $place), $places);
        foreach ($this->nodes($path) as $node) {
            if ((!$node instanceof Use_ && !$node instanceof GroupUse) || !in_array($this->blockAt($path, $node->getStartFilePos()), $blocks, true)) {
                continue;
            }
            foreach ($node->uses as $use) {
                if (($node->type === Use_::TYPE_FUNCTION || $use->type === Use_::TYPE_FUNCTION) && strcasecmp($use->getAlias()->toString(), $name) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Confirms that unresolved call evidence at this range is specifically a dynamic FuncCall. */
    public function isDynamicFunctionCall(string $path, int $lineStart, int $lineEnd): bool
    {
        foreach ($this->nodes($path) as $node) {
            if (!$node instanceof FuncCall || $node->name instanceof Name) {
                continue;
            }
            if ($node->getStartLine() === $lineStart && $node->getEndLine() === $lineEnd) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{start_file_pos: int, end_file_pos: int, actual: string}> $matches
     * @return array{start_file_pos: int, end_file_pos: int, actual: string}
     */
    private function one(array $matches, string $path, int $lineStart, int $lineEnd, string $kind, string $expected): array
    {
        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf(
                'Cannot map %s evidence to exactly one unqualified "%s" token at %s:%d-%d; found %d candidate(s).',
                $kind,
                $expected,
                $path,
                $lineStart,
                $lineEnd,
                count($matches),
            ));
        }

        return $matches[0];
    }

    /** @return array{start_file_pos: int, end_file_pos: int, actual: string} */
    private function position(string $path, Identifier|Name $name, string $expected, string $kind): array
    {
        $start = $name->getStartFilePos();
        $end = $name->getEndFilePos();
        if ($start < 0 || $end < $start) {
            throw new RuntimeException('Parser did not expose byte positions for ' . $kind . ' in ' . $path . '.');
        }

        $actual = substr($this->source($path), $start, $end - $start + 1);
        if (strcasecmp($actual, $expected) !== 0) {
            throw new RuntimeException(sprintf(
                'Source token mismatch for %s at %s:%d-%d: expected "%s", found "%s".',
                $kind,
                $path,
                $name->getStartLine(),
                $name->getEndLine(),
                $expected,
                $actual,
            ));
        }

        return ['start_file_pos' => $start, 'end_file_pos' => $end, 'actual' => $actual];
    }

    /** @return list<Node> */
    private function nodes(string $path): array
    {
        if (!isset($this->nodesByPath[$path])) {
            $flat = [];
            foreach (PhpCodeParser::getAstFromString($this->source($path)) as $node) {
                $this->appendNode($flat, $node);
            }
            $this->nodesByPath[$path] = $flat;
        }

        return $this->nodesByPath[$path];
    }

    /** @param list<Node> $result */
    private function appendNode(array &$result, Node $node): void
    {
        $result[] = $node;
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            if ($child instanceof Node) {
                $this->appendNode($result, $child);
                continue;
            }
            if (!is_array($child)) {
                continue;
            }
            foreach ($child as $item) {
                if ($item instanceof Node) {
                    $this->appendNode($result, $item);
                }
            }
        }
    }

    public function has(string $path, string $name): bool
    {
        return stripos($this->source($path), $name) !== false;
    }

    private function source(string $path): string
    {
        if (!isset($this->sourceByPath[$path])) {
            $absolute = rtrim(FilesystemPath::normalize($this->root), '/') . '/' . ltrim(FilesystemPath::normalize($path), '/');
            $source = @file_get_contents($absolute);
            if (!is_string($source)) {
                throw new RuntimeException('Cannot read function rename source file: ' . $path);
            }
            $this->sourceByPath[$path] = $source;
        }

        return $this->sourceByPath[$path];
    }
}
