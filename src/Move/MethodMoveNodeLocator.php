<?php

declare(strict_types=1);

namespace voku\AgentMap\Move;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\SimplePhpParser\Parsers\Helper\AstDeclarationFinder;
use voku\SimplePhpParser\Parsers\Helper\ImportContext;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * The move-specific node evidence agent-map does not already publish.
 *
 * Removal already maps a declaration range and rename already maps a name token,
 * but a relocation additionally needs a destination insertion anchor, the owner
 * observations that make copied text unsafe, and the class token of a static
 * call so the call can be re-pointed without touching the method name.
 */
final readonly class MethodMoveNodeLocator
{
    public function __construct(private string $root)
    {
    }

    /**
     * Owner observations inside the moved body. Copied text that parses is not
     * owner-independent, so these are reported rather than silently relocated.
     *
     * @return list<string>
     */
    public function ownerDependencies(string $path, int $lineStart, int $lineEnd, string $name): array
    {
        $method = $this->method($path, $lineStart, $lineEnd, $name);
        $found = [];
        $this->walk($method, static function (Node $node) use (&$found): void {
            if ($node instanceof Node\Expr\Variable && $node->name === 'this') {
                $found['$this'] = true;
            }
            if ($node instanceof Node\Name) {
                $lowered = strtolower($node->toString());
                if (in_array($lowered, ['self', 'static', 'parent'], true)) {
                    $found[$lowered . '::'] = true;
                }
            }
            if ($node instanceof Node\Scalar\MagicConst\Class_) {
                $found['__CLASS__'] = true;
            }
            if ($node instanceof Node\Expr\FuncCall
                && $node->name instanceof Node\Name
                && in_array(strtolower($node->name->toString()), ['get_called_class', 'get_class'], true)) {
                $found[strtolower($node->name->toString()) . '()'] = true;
            }
        });
        ksort($found);

        return array_keys($found);
    }

    /**
     * Names in the moved body that the destination file would resolve differently.
     *
     * A name written as `Formatter` means whatever the source file's namespace and `use` imports make it. The
     * moved text keeps that spelling, so it silently changes meaning (or stops resolving) unless the destination
     * file resolves the same spelling to the same class. A plan never invents an import, so such names are reported.
     *
     * @return list<string> spellings as written in the body, sorted
     */
    public function importDependencies(string $path, int $lineStart, int $lineEnd, string $name, string $destinationPath): array
    {
        return $this->importDependenciesAgainstSource($path, $lineStart, $lineEnd, $name, $this->source($destinationPath));
    }

    /**
     * Same check as {@see importDependencies()}, but against destination source text that is not on disk yet,
     * so a planner can judge the destination as it would look after its own planned `use` insertions.
     *
     * @return list<string> spellings as written in the body, sorted
     */
    public function importDependenciesAgainstSource(string $path, int $lineStart, int $lineEnd, string $name, string $destinationSource): array
    {
        $method = $this->method($path, $lineStart, $lineEnd, $name);
        $destination = ImportContext::fromSource($destinationSource);
        [$destinationFunctions, $destinationConstants] = $this->functionAndConstantImports($destinationSource);
        $found = [];
        $symbolKind = [];
        $this->walk($method, static function (Node $node) use (&$found, &$symbolKind, $destination, $destinationFunctions, $destinationConstants): void {
            // An unqualified function or constant name that is not imported falls back to the global symbol in any
            // namespace, so only an explicit `use function` / `use const` import (resolved to a fully qualified name
            // by the parser) can mean something else in the destination file.
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                $symbolKind[spl_object_id($node->name)] = 'function';
            } elseif ($node instanceof Node\Expr\ConstFetch) {
                $symbolKind[spl_object_id($node->name)] = 'const';
            }
            if (!$node instanceof Node\Name\FullyQualified) {
                return;
            }
            $original = $node->getAttribute('originalName');
            if (!$original instanceof Node\Name || $original instanceof Node\Name\FullyQualified) {
                return;
            }
            $written = $original->toString();
            $kind = $symbolKind[spl_object_id($node)] ?? null;
            if ($kind === 'function' || $kind === 'const') {
                $imports = $kind === 'function' ? $destinationFunctions : $destinationConstants;
                $key = $kind === 'function' ? strtolower($written) : $written;
                $resolved = $imports[$key] ?? null;
                $same = $resolved !== null
                    ? ($kind === 'function' ? strcasecmp($resolved, $node->toString()) === 0 : $resolved === $node->toString())
                    : !str_contains($node->toString(), '\\');
                if (!$same) {
                    $found[$written] = true;
                }

                return;
            }
            if (in_array(strtolower($written), ['self', 'static', 'parent'], true)) {
                return;
            }
            $resolved = $destination->resolveClassName($written);
            if (strcasecmp($resolved, $node->toString()) !== 0) {
                $found[$written] = true;
            }
        });
        $names = array_map('strval', array_keys($found));
        sort($names);

        return $names;
    }

    /**
     * `use function` / `use const` imports of a file, keyed by alias (lower-cased for functions, as PHP matches
     * function names case-insensitively and constants case-sensitively).
     *
     * @return array{array<string, string>, array<string, string>}
     */
    private function functionAndConstantImports(string $source): array
    {
        $functions = [];
        $constants = [];
        $collect = static function (array $statements) use (&$functions, &$constants): void {
            foreach ($statements as $statement) {
                if ($statement instanceof Node\Stmt\Use_) {
                    $prefix = '';
                    $groupType = $statement->type;
                    $uses = $statement->uses;
                } elseif ($statement instanceof Node\Stmt\GroupUse) {
                    $prefix = $statement->prefix->toString() . '\\';
                    $groupType = $statement->type;
                    $uses = $statement->uses;
                } else {
                    continue;
                }
                foreach ($uses as $use) {
                    $type = $use->type !== Node\Stmt\Use_::TYPE_UNKNOWN ? $use->type : $groupType;
                    $alias = $use->getAlias()->toString();
                    if ($type === Node\Stmt\Use_::TYPE_FUNCTION) {
                        $functions[strtolower($alias)] = $prefix . $use->name->toString();
                    } elseif ($type === Node\Stmt\Use_::TYPE_CONSTANT) {
                        $constants[$alias] = $prefix . $use->name->toString();
                    }
                }
            }
        };
        $ast = PhpCodeParser::getAstFromString($source);
        foreach ($ast as $statement) {
            if ($statement instanceof Node\Stmt\Namespace_) {
                $collect($statement->stmts);
            }
        }
        $collect($ast);

        return [$functions, $constants];
    }

    /**
     * Deterministic insertion anchor inside the destination class body.
     *
     * The anchor is the destination's closing brace: inserting before it needs
     * no reprinting of the surrounding class and stays stable under formatting
     * that does not touch that line.
     *
     * @return array{position: int, expected_anchor: string, line: int}
     */
    public function insertionAnchor(string $path, int $lineStart, int $lineEnd, string $fqn): array
    {
        $source = $this->source($path);
        $matches = [];
        foreach (PhpCodeParser::getAstFromString($source) as $node) {
            $this->walk($node, static function (Node $candidate) use (&$matches, $lineStart, $lineEnd): void {
                if ($candidate instanceof Class_
                    && $candidate->getStartLine() === $lineStart
                    && $candidate->getEndLine() === $lineEnd) {
                    $matches[] = $candidate;
                }
            });
        }
        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf(
                'Cannot map destination %s to exactly one class declaration at %s:%d-%d; found %d candidate(s).',
                $fqn,
                $path,
                $lineStart,
                $lineEnd,
                count($matches),
            ));
        }

        $closingBrace = $matches[0]->getEndFilePos();
        if ($closingBrace < 0 || $closingBrace >= strlen($source) || $source[$closingBrace] !== '}') {
            throw new RuntimeException('Parser did not expose the destination class closing brace for ' . $path . '.');
        }
        $lineStartPos = strrpos(substr($source, 0, $closingBrace), "\n");
        $lineStartPos = $lineStartPos === false ? 0 : $lineStartPos + 1;
        if (trim(substr($source, $lineStartPos, $closingBrace - $lineStartPos)) !== '') {
            throw new RuntimeException('Destination insertion requires the class closing brace to start its own line: ' . $path . '.');
        }

        return [
            'position' => $lineStartPos,
            'expected_anchor' => substr($source, $lineStartPos, $closingBrace - $lineStartPos + 1),
            'line' => $matches[0]->getEndLine(),
        ];
    }

    /**
     * The class token of a static call, so a relocation re-points the owner
     * without rewriting the method name a rename would touch.
     *
     * @return array{start: int, end: int, expected: string}
     */
    public function staticCallOwner(string $path, int $lineStart, int $lineEnd, string $methodName): array
    {
        $source = $this->source($path);
        $matches = [];
        foreach (PhpCodeParser::getAstFromString($source) as $node) {
            $this->walk($node, static function (Node $candidate) use (&$matches, $lineStart, $lineEnd, $methodName): void {
                if ($candidate instanceof StaticCall
                    && $candidate->name instanceof Node\Identifier
                    && strcasecmp($candidate->name->toString(), $methodName) === 0
                    && $candidate->getStartLine() >= $lineStart
                    && $candidate->getEndLine() <= $lineEnd
                    && $candidate->class instanceof Node\Name) {
                    $matches[] = $candidate;
                }
            });
        }
        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf(
                'Cannot map exactly one static call to %s at %s:%d-%d; found %d candidate(s).',
                $methodName,
                $path,
                $lineStart,
                $lineEnd,
                count($matches),
            ));
        }

        $class = $matches[0]->class;

        return [
            'start' => $class->getStartFilePos(),
            'end' => $class->getEndFilePos(),
            'expected' => substr($source, $class->getStartFilePos(), $class->getEndFilePos() - $class->getStartFilePos() + 1),
        ];
    }

    private function method(string $path, int $lineStart, int $lineEnd, string $name): ClassMethod
    {
        $matches = AstDeclarationFinder::methods(PhpCodeParser::getAstFromString($this->source($path)), $name, $lineStart, $lineEnd);
        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf(
                'Cannot map method move to exactly one declaration at %s:%d-%d; found %d candidate(s).',
                $path,
                $lineStart,
                $lineEnd,
                count($matches),
            ));
        }

        return $matches[0];
    }

    /** @param callable(Node): void $visitor */
    private function walk(Node $node, callable $visitor): void
    {
        (new NodeFinder())->find([$node], static function (Node $visited) use ($visitor): bool {
            $visitor($visited);

            return false;
        });
    }

    private function source(string $path): string
    {
        $absolute = rtrim(FilesystemPath::normalize($this->root), '/') . '/' . ltrim(FilesystemPath::normalize($path), '/');
        $source = file_get_contents($absolute);
        if (!is_string($source)) {
            throw new RuntimeException('Cannot read method-move source file: ' . $path);
        }

        return $source;
    }
}
