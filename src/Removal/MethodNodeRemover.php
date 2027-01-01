<?php

declare(strict_types=1);

namespace voku\AgentMap\Removal;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\SimplePhpParser\Parsers\Helper\AstDeclarationFinder;
use voku\SimplePhpParser\Parsers\Helper\AstNodeInspector;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/** Maps a method declaration to a whole-line byte deletion, including its PHPDoc and attributes. */
final class MethodNodeRemover
{
    /** @var array{path: string, name: string, nodes: array<int, Node>}|null the last answer of nodesNaming() */
    private ?array $last = null;

    public function __construct(private readonly string $root)
    {
    }

    /** @return array{start: int, end: int, expected: string, has_attributes: bool} */
    public function locate(string $path, int $lineStart, int $lineEnd, string $name): array
    {
        $source = $this->source($path);
        $matches = AstDeclarationFinder::methods(PhpCodeParser::getAstFromString($source), $name, $lineStart, $lineEnd);
        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf('Cannot map method removal to exactly one declaration at %s:%d-%d; found %d candidate(s).', $path, $lineStart, $lineEnd, count($matches)));
        }

        $method = $matches[0];
        $owned = AstNodeInspector::ownedRange($method);
        if ($owned === null) {
            throw new RuntimeException('Parser did not expose source positions for the declaration in ' . $path . '.');
        }
        $nodeStart = $owned['startFilePos'];

        $previousNewline = strrpos(substr($source, 0, $nodeStart), "\n");
        $start = $previousNewline === false ? 0 : $previousNewline + 1;
        $prefix = substr($source, $start, $nodeStart - $start);
        if (trim($prefix) !== '') {
            throw new RuntimeException('Method removal requires the declaration and its metadata to start on their own line: ' . $path . '.');
        }

        $nodeEnd = $method->getEndFilePos();
        $nextNewline = strpos($source, "\n", $nodeEnd + 1);
        $lineEndExclusive = $nextNewline === false ? strlen($source) : $nextNewline;
        $suffix = substr($source, $nodeEnd + 1, $lineEndExclusive - ($nodeEnd + 1));
        if (trim($suffix) !== '') {
            throw new RuntimeException('Method removal requires the declaration to end on its own line without trailing source: ' . $path . '.');
        }

        $end = $nextNewline === false ? strlen($source) - 1 : $nextNewline;
        ['start' => $start, 'end' => $end] = BlankLineSeparation::absorb($source, $start, $end);
        if ($start < 0 || $end < $start) {
            throw new RuntimeException('Parser did not expose a valid method-removal byte range for ' . $path . '.');
        }

        return [
            'start' => $start,
            'end' => $end,
            'expected' => substr($source, $start, $end - $start + 1),
            'has_attributes' => $method->attrGroups !== [],
        ];
    }

    /** Detect static calls such as self::class::method() that the semantic collector cannot resolve. */
    public function hasClassStringStaticCall(string $path, string $name): bool
    {
        return (new NodeFinder())->findFirst(
            $this->nodesNaming($path, $name),
            fn (Node $node): bool => $this->isClassStringStaticCall($node, $name),
        ) !== null;
    }

    /**
     * PHP reaches a method through more than a call expression.
     *
     * `[$this, 'compare']`, `[self::class, 'compare']` and `'Foo::compare'` are
     * ordinary callables that usort/array_map/event wiring invoke at runtime,
     * and PHPStan records no call relation for building one. Without this check
     * a method held only by a callable looks unreferenced, and removal published
     * a SAFE plan whose edit deletes a method the same file still hands to
     * uasort - source that still parses and then fatals.
     */
    public function hasCallableReference(string $path, string $name): bool
    {
        return (new NodeFinder())->findFirst(
            $this->nodesNaming($path, $name),
            fn (Node $node): bool => $this->isCallableReference($node, $name),
        ) !== null;
    }

    /**
     * Byte ranges of the first-class callables `$o->name(...)` and `C::name(...)` in a file. They are the only callable
     * shape the map also records as resolved call relations, so a planner can match them against that evidence.
     *
     * @return list<array{start_file_pos: int, end_file_pos: int}>
     */
    public function firstClassCallableRanges(string $path, string $name): array
    {
        $ranges = [];
        foreach ((new NodeFinder())->find(
            $this->nodesNaming($path, $name),
            fn (Node $node): bool => $node instanceof Node\Expr\CallLike && $node->isFirstClassCallable() && $this->callLikeNamesMethod($node, $name),
        ) as $node) {
            $ranges[] = ['start_file_pos' => $node->getStartFilePos(), 'end_file_pos' => $node->getEndFilePos()];
        }

        return $ranges;
    }

    /**
     * The calls `$o->name()` and `C::name()` in a file, whatever the class is, with first-class callables. A planner can
     * compare them with the relations of the map, which does not have every call.
     *
     * @return list<array{start_file_pos: int, end_file_pos: int, line: int}>
     */
    public function callRanges(string $path, string $name): array
    {
        $ranges = [];
        foreach ((new NodeFinder())->find(
            $this->nodesNaming($path, $name),
            fn (Node $node): bool => $node instanceof Node\Expr\CallLike && $this->callLikeNamesMethod($node, $name),
        ) as $node) {
            /** @var StaticCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node */
            $ranges[] = [
                'start_file_pos' => $node->getStartFilePos(),
                'end_file_pos' => $node->getEndFilePos(),
                // The call starts where its chain does, which can be many lines above the name.
                'line' => $node->name->getStartLine(),
            ];
        }

        return $ranges;
    }

    /** Whether the file names the method as a callable in a shape other than first-class callable syntax. */
    public function hasNonFirstClassCallableReference(string $path, string $name): bool
    {
        return (new NodeFinder())->findFirst(
            $this->nodesNaming($path, $name),
            fn (Node $node): bool => $this->isCallableReference($node, $name)
                && !($node instanceof Node\Expr\CallLike && $node->isFirstClassCallable()),
        ) !== null;
    }

    private function isCallableReference(Node $node, string $name): bool
    {
        // Only genuine callable shapes, not any string that happens to share the
        // name. `$name = 'oldName'; $obj->{$name}()` is dynamic dispatch the
        // planners already handle as reviewable evidence with deterministic
        // edits, and treating it as a callable would block work that is provable.
        if ($node instanceof Node\Expr\Array_ && count($node->items) === 2) {
            $second = $node->items[1];
            if ($second->value instanceof Node\Scalar\String_
                && strcasecmp($second->value->value, $name) === 0) {
                return true;
            }
        }
        if ($node instanceof Node\Scalar\String_ && $this->qualifiedStringNamesMethod($node->value, $name)) {
            return true;
        }
        // First-class callable syntax: `self::handler(...)` builds a Closure, it
        // does not call the method, so PHPStan publishes no call relation for it.
        if ($node instanceof Node\Expr\CallLike
            && $node->isFirstClassCallable()
            && $this->callLikeNamesMethod($node, $name)) {
            return true;
        }


        return false;
    }

    private function callLikeNamesMethod(Node\Expr\CallLike $node, string $name): bool
    {
        $called = match (true) {
            $node instanceof StaticCall,
            $node instanceof Node\Expr\MethodCall,
            $node instanceof Node\Expr\NullsafeMethodCall => $node->name,
            default => null,
        };

        return $called instanceof Identifier && strcasecmp($called->toString(), $name) === 0;
    }

    /** Only the "Class::method" callable string, never a bare name. */
    private function qualifiedStringNamesMethod(string $value, string $name): bool
    {
        $separator = strrpos($value, '::');

        return $separator !== false && strcasecmp(substr($value, $separator + 2), $name) === 0;
    }

    private function isClassStringStaticCall(Node $node, string $name): bool
    {
        if ($node instanceof StaticCall
            && $node->class instanceof ClassConstFetch
            && $node->class->name instanceof Identifier
            && strcasecmp($node->class->name->toString(), 'class') === 0
            && $node->name instanceof Identifier
            && strcasecmp($node->name->toString(), $name) === 0) {
            return true;
        }


        return false;
    }

    /**
     * The nodes of a file, or none if its text cannot name the method. The planners ask several questions about every file
     * of the map, and to parse them all takes far longer than the rest of a plan.
     *
     * @return array<int, Node>
     */
    private function nodesNaming(string $path, string $name): array
    {
        if ($this->last === null || $this->last['path'] !== $path || $this->last['name'] !== $name) {
            $source = $this->source($path);
            $this->last = ['path' => $path, 'name' => $name, 'nodes' => $this->canName($source, $name) ? PhpCodeParser::getAstFromString($source) : []];
        }

        return $this->last['nodes'];
    }

    /** Whether a call or a string of the source can have the name. A search that fails counts as yes. */
    private function canName(string $source, string $name): bool
    {
        return preg_match('/(?<![A-Za-z0-9_\x80-\xff])' . preg_quote($name, '/') . '(?![A-Za-z0-9_\x80-\xff])/i', $source) !== 0
            // "\x66oo" is a name too. Only an escape for a letter, a digit, `_` or `:` can hide one, and "\0" or "\033" cannot.
            || preg_match('/\\\\(?:[04]?[67][0-7]|[15][0-7]{2}|x[3-7][0-9a-f]|u\{0*[3-7][0-9a-f]\})/i', $source) !== 0
            || preg_match('/[\x80-\xff]/', $name) !== 0;
    }

    private function source(string $path): string
    {
        $absolute = rtrim(FilesystemPath::normalize($this->root), '/') . '/' . ltrim(FilesystemPath::normalize($path), '/');
        $source = file_get_contents($absolute);
        if (!is_string($source)) {
            throw new RuntimeException('Cannot read method-removal source file: ' . $path);
        }

        return $source;
    }
}
