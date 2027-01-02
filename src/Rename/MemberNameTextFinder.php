<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeFinder;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * Finds the calls that name a method, a property or a constant of a class as a text: mocks such as `$mock->method('save')` and
 * `onlyMethods(['save'])`, and questions such as `new ReflectionMethod($o, 'save')`, `property_exists($o, 'total')` and
 * `constant('Order::OPEN')`. A rename or a removal leaves such a text as it is, and the test or the call then fails.
 *
 * A call that names another class is left out, if its first argument or the receiver type in the map says which class it is.
 */
final readonly class MemberNameTextFinder
{
    /** Calls that look for a member by its name. All names are in lower case. */
    private const LOOKUPS = [
        'method' => ['method_exists', 'reflectionmethod', 'getmethod', 'hasmethod'],
        'property' => ['property_exists', 'reflectionproperty', 'getproperty', 'hasproperty'],
        'class_constant' => ['constant', 'defined', 'reflectionclassconstant', 'getconstant', 'getreflectionconstant', 'hasconstant'],
    ];

    /** Calls whose first argument is the class or an object of it. */
    private const WITH_CLASS = [
        'method_exists', 'reflectionmethod', 'property_exists', 'reflectionproperty', 'constant', 'defined', 'reflectionclassconstant',
        'createpartialmock', 'createconfiguredmock', 'createconfiguredstub',
    ];

    /** Methods of a mock or its builder, and those that make one. */
    private const MOCKS = [
        'createpartialmock', 'createconfiguredmock', 'createconfiguredstub', 'method', 'onlymethods', 'addmethods', 'setmethods', 'setmethodsexcept',
        'shouldreceive', 'shouldnotreceive', 'shouldhavereceived', 'shouldnothavereceived', 'allows', 'expects',
    ];

    /** Calls that ask whether there is a method with the name. */
    private const QUESTIONS = ['method_exists', 'hasmethod'];

    private const RENAMED = '%s() gets the %s name %s as a text, which the rename does not change.';

    /** Types that say that a receiver is a mock or a reflection class, and not which class it stands for. */
    private const API_TYPE = '/^(?:PHPUnit\\\\Framework\\\\MockObject\\\\|Mockery\\\\|Reflection(?:Class|Object|Enum)$)/i';

    public function __construct(private AgentMapIndex $map)
    {
    }

    /**
     * @param array<string, true> $types ids of the types whose objects can have the method
     * @return list<PlanBlindSpot>
     */
    public function find(string $name, array $types): array
    {
        return $this->spots('method', $name, $types, [...self::LOOKUPS['method'], ...self::MOCKS], self::RENAMED);
    }

    /**
     * Calls that look for the member in the class or in one that has it from there. Mocks are not in it: none has a private member.
     *
     * @param key-of<self::LOOKUPS> $member
     * @return list<PlanBlindSpot>
     */
    public function lookups(string $member, string $name, string $owner, bool $isRemoved): array
    {
        $message = $isRemoved ? '%s() looks for the %s %s by its name, and after the removal there is none.' : self::RENAMED;

        return $this->spots($member, $name, array_fill_keys($this->withHeirs($owner), true), self::LOOKUPS[$member], $message, onlyReflection: true);
    }

    /**
     * `method_exists($o, 'store')` is false as long as the method is called `save`. After the rename it is true, and the
     * code behind it runs.
     *
     * @param array<string, true> $types ids of the types whose objects can have the method
     * @return list<PlanBlindSpot>
     */
    public function questionsAfter(string $replacementName, array $types): array
    {
        return $this->spots('method', $replacementName, $types, self::QUESTIONS, '%s() asks for a %s called %s, and after the rename there is one.');
    }

    /**
     * @param key-of<self::LOOKUPS> $member
     * @param array<string, true> $types
     * @param list<string> $calls
     * @param bool $onlyReflection whether a method such as `getProperty()` of any other known class is left out
     * @return list<PlanBlindSpot>
     */
    private function spots(string $member, string $name, array $types, array $calls, string $message, bool $onlyReflection = false): array
    {
        $related = [];
        foreach (array_keys($types) as $id) {
            $related[strtolower(substr($id, (int) strpos($id, ':') + 1))] = true;
        }

        $spots = [];
        foreach ($this->map->files as $file) {
            $source = file_get_contents(rtrim(FilesystemPath::normalize($this->map->root), '/') . '/' . $file->path);
            if (!is_string($source)) {
                throw new RuntimeException('Cannot read rename source file: ' . $file->path);
            }
            // To parse takes long, so only a file that has the text and one of the calls is parsed. A call can have an alias from `use`.
            if (preg_match('/(?:[\'"]|::)' . preg_quote($name, '/') . '[\'"]/i', $source) === 0
                || preg_match('/\b(?:' . implode('|', $calls) . ')\s*(?:[(\/#]|as\b)/i', $source) === 0) {
                continue;
            }
            $tree = PhpCodeParser::getAstFromString($source);
            $found = (new NodeFinder())->find(
                $tree,
                fn (Node $node): bool => $node instanceof Expr\CallLike && !$node->isFirstClassCallable() && $this->text($node, $member, $name, $calls) !== null,
            );
            foreach ($found as $call) {
                /** @var Expr\CallLike $call */
                $classes = $this->classes($call, $file->path, $tree);
                $text = $this->text($call, $member, $name, $calls);
                if ($text === null || ($classes === null && $onlyReflection)
                    || (($classes ?? []) !== [] && array_intersect_key(array_fill_keys($classes, true), $related) === [])) {
                    continue;
                }
                $spots[] = new PlanBlindSpot(
                    kind: $member . '_name_text',
                    message: sprintf($message, $this->calledName($call), str_replace('_', ' ', $member), $name),
                    path: $file->path,
                    lineStart: $text->getStartLine(),
                    lineEnd: $text->getEndLine(),
                );
            }
        }

        return $spots;
    }

    /**
     * The name in an argument of the call, alone or in an array: `['save']` or, with what the mock returns, `['save' => true]`.
     * `constant()` and `defined()` take `'Order::OPEN'` or `Order::class . '::OPEN'`.
     *
     * @param list<string> $calls
     */
    private function text(Expr\CallLike $call, string $member, string $name, array $calls): ?Node\Scalar\String_
    {
        // PHP knows a method in any case, and a property or a constant only as it is written.
        $isName = static fn (string $text): bool => $member === 'method' ? strcasecmp($text, $name) === 0 : $text === $name;
        $called = strtolower($this->calledName($call));
        if (!in_array($called, $calls, true)) {
            return null;
        }
        // Without a class, these two ask for a constant that `define()` or `const` made.
        if ($called === 'constant' || $called === 'defined') {
            $text = $call->getArgs()[0]->value ?? null;
            $text = $text instanceof Expr\BinaryOp\Concat ? $text->right : $text;

            return $text instanceof Node\Scalar\String_ && str_contains($text->value, '::') && $isName(explode('::', $text->value)[1]) ? $text : null;
        }
        foreach ($call->getArgs() as $argument) {
            $values = [$argument->value];
            foreach ($argument->value instanceof Expr\Array_ ? $argument->value->items : [] as $item) {
                $values[] = $item->key instanceof Node\Scalar\String_ ? $item->key : $item->value;
            }
            foreach ($values as $value) {
                if ($value instanceof Node\Scalar\String_ && $isName($value->value)) {
                    return $value;
                }
            }
        }

        return null;
    }

    private function calledName(Expr\CallLike $call): string
    {
        $called = match (true) {
            $call instanceof Expr\New_ => $call->class,
            $call instanceof Expr\FuncCall,
            $call instanceof MethodCall,
            $call instanceof Expr\NullsafeMethodCall,
            $call instanceof Expr\StaticCall => $call->name,
            default => null,
        };

        return match (true) {
            $called instanceof Node\Identifier => $called->toString(),
            $called instanceof Node\Name => $called->getLast(),
            default => '',
        };
    }

    /**
     * @param array<Node> $tree the file of the call
     * @return ?list<string> the classes that the call is about, in lower case; none if that is not known, null if it is about something else
     */
    private function classes(Expr\CallLike $call, string $path, array $tree): ?array
    {
        if (in_array(strtolower($this->calledName($call)), self::WITH_CLASS, true)) {
            $class = $call->getArgs()[0]->value ?? null;
            $class = $class instanceof Expr\BinaryOp\Concat ? $class->left : $class;
            if ($class instanceof Expr\Variable && $class->name === 'this') {
                // `Closure::bind()` can give a function without a name another `$this`.
                if (!$this->around($call, Node\FunctionLike::class, $tree) instanceof Node\Stmt\ClassMethod) {
                    return [];
                }
                $around = $this->around($call, Node\Stmt\ClassLike::class, $tree)?->namespacedName;
                $symbol = $around === null ? null : $this->map->symbolById('type:' . $around->toString());

                return $symbol === null ? [] : array_map(
                    static fn (string $id): string => strtolower(substr($id, (int) strpos($id, ':') + 1)),
                    $this->withHeirs($symbol['symbol']->id()),
                );
            }
            $class = $class instanceof Expr\Variable && is_string($class->name) ? $this->onlyValue($class->name, $call, $path, $tree) : $class;
            $name = match (true) {
                $class instanceof Node\Scalar\String_ => ltrim(explode('::', $class->value)[0], '\\'),
                $class instanceof Expr\ClassConstFetch && $class->class instanceof Node\Name && !$class->class->isSpecialClassName()
                    && $class->name instanceof Node\Identifier && $class->name->toLowerString() === 'class' => $class->class->toString(),
                $class instanceof Expr\New_ && $class->class instanceof Node\Name && !$class->class->isSpecialClassName() => $class->class->toString(),
                default => '',
            };

            // A class that the map does not have can be an alias of one of the family.
            return $this->map->symbolById('type:' . $name) !== null ? [strtolower($name)] : [];
        }

        // `$mock->expects($this->once())->method('save')`: only the receiver of `expects` is the mock itself.
        if ($call instanceof MethodCall && $call->var instanceof MethodCall && strtolower($this->calledName($call->var)) === 'expects') {
            $call = $call->var;
        }
        foreach ($this->map->relations as $relation) {
            if ($relation->kind === 'calls' && $relation->receiverType !== null && $relation->file === $path
                && $relation->startFilePos === $call->getStartFilePos() && $relation->endFilePos === $call->getEndFilePos()) {
                return $this->classesOf($relation->receiverType);
            }
        }

        return [];
    }

    /**
     * The new object in the variable, if nothing else can get into it in the function around the call: `$order = new Order();`.
     *
     * @param array<Node> $tree
     */
    private function onlyValue(string $name, Expr\CallLike $call, string $path, array $tree): ?Expr\New_
    {
        $function = $this->around($call, Node\FunctionLike::class, $tree);
        $values = [];
        foreach ($function === null ? [] : (new NodeFinder())->find($function, static fn (): bool => true) as $node) {
            // `$$name = ...`, `extract($all)` and the code of another file can write to any variable.
            if (($node instanceof Expr\Variable && !is_string($node->name)) || $node instanceof Expr\Include_ || $node instanceof Expr\Eval_
                || ($node instanceof Expr\FuncCall && in_array(strtolower($this->calledName($node)), ['extract', 'parse_str'], true))) {
                return null;
            }
            $written = match (true) {
                $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Node\Param, $node instanceof Node\ClosureUse,
                $node instanceof Node\StaticVar, $node instanceof Node\Stmt\Catch_ => [$node->var],
                $node instanceof Expr\AssignRef => [$node->var, $node->expr],
                $node instanceof Node\ArrayItem && $node->byRef => [$node->value],
                $node instanceof Node\Stmt\Global_ => $node->vars,
                $node instanceof Expr\CallLike && !$node->isFirstClassCallable() && $this->canReplace($node, $path)
                    => array_map(static fn (Node\Arg $argument): Expr => $argument->value, $node->getArgs()),
                $node instanceof Node\Stmt\Foreach_ => [$node->keyVar, $node->valueVar],
                $node instanceof Expr\List_ => array_map(static fn (?Node\ArrayItem $item): ?Expr => $item?->value, $node->items),
                default => [],
            };
            foreach ($written as $variable) {
                if ($variable instanceof Expr\Variable && $variable->name === $name) {
                    $values[] = $node instanceof Expr\Assign ? $node->expr : null;
                }
            }
        }

        return count($values) === 1 && $values[0] instanceof Expr\New_ ? $values[0] : null;
    }

    /** Whether the call can put something else into a variable that it gets: it has a parameter by reference, or it is not known what it calls. */
    private function canReplace(Expr\CallLike $call, string $path): bool
    {
        // `new static($order)` can be the constructor of an heir, which can have other parameters.
        $targets = $call instanceof Expr\New_ && $call->class instanceof Node\Name && $call->class->toLowerString() === 'static'
            ? [] : $this->targets($call, $path);
        foreach ($targets as $id) {
            [$kind, $name] = explode(':', $id, 2);
            [$class, $method] = $kind === 'method' ? explode('::', $name, 2) : [$name, '__construct'];
            $called = $kind === 'function' ? ($this->map->symbolById($id)['symbol'] ?? null) : $this->map->resolvedMethodById('method:' . $class . '::' . $method)?->method;
            // What PHP itself brings is not in the map. Nothing is loaded for the question: it is there, or it is not part of PHP.
            $native = match (true) {
                $called !== null => null,
                $kind === 'function' => function_exists($name) ? new ReflectionFunction($name) : null,
                default => class_exists($class, false) && method_exists($class, $method) ? new ReflectionMethod($class, $method) : null,
            };
            $isByReference = match (true) {
                $called !== null => array_map(static fn (ParameterEntry $parameter): bool => $parameter->byReference, $called->parameters),
                $native?->isInternal() === true => array_map(static fn (ReflectionParameter $parameter): bool => $parameter->isPassedByReference(), $native->getParameters()),
                default => [true],
            };
            if (in_array(true, $isByReference, true)) {
                return true;
            }
        }

        return $targets === [];
    }

    /** @return list<string> ids of all that the call can reach; code of a trait has them from each class that uses it */
    private function targets(Expr\CallLike $call, string $path): array
    {
        $targets = [];
        foreach ($this->map->relations as $relation) {
            if (in_array($relation->kind, ['calls', 'instantiates'], true) && $relation->file === $path
                && $relation->startFilePos === $call->getStartFilePos() && $relation->endFilePos === $call->getEndFilePos()) {
                $targets = [...$targets, ...$relation->targetIds];
            }
        }

        return $targets;
    }

    /**
     * The innermost node of the type that the call is in.
     *
     * @template T of Node
     * @param class-string<T> $type
     * @param array<Node> $tree
     * @return ?T
     */
    private function around(Expr\CallLike $call, string $type, array $tree): ?Node
    {
        $around = null;
        foreach ((new NodeFinder())->findInstanceOf($tree, $type) as $node) {
            if ($node->getStartFilePos() <= $call->getStartFilePos() && $node->getEndFilePos() >= $call->getEndFilePos()) {
                $around = $node;
            }
        }

        return $around;
    }

    /** @return list<string> the type and all that extend, implement or use it */
    private function withHeirs(string $id): array
    {
        $types = [$id];
        for ($i = 0; isset($types[$i]); ++$i) {
            foreach (['extends', 'implements', 'uses_trait'] as $kind) {
                $types = [...$types, ...array_diff(array_column($this->map->incoming($types[$i], $kind), 'sourceId'), $types)];
            }
        }

        return $types;
    }

    /** @return ?list<string> as classes() */
    private function classesOf(string $receiverType): ?array
    {
        $classes = [];
        $isApi = false;
        // `ReflectionClass<A>|ReflectionObject<object>` can be about any class, because one part names none.
        foreach (explode('|', $receiverType) as $part) {
            preg_match_all('/[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z0-9_\x80-\xff]+)*/', $part, $matches);
            $api = preg_grep(self::API_TYPE, $matches[0]) ?: [];
            $named = array_filter(
                array_diff($matches[0], $api),
                fn (string $type): bool => str_contains($type, '\\') || $this->map->symbolById('type:' . $type) !== null,
            );
            if ($named === [] && $matches[0] !== ['null']) {
                return [];
            }
            $isApi = $isApi || $api !== [];
            $classes = [...$classes, ...array_map(strtolower(...), array_values($named))];
        }

        // Neither a mock nor a reflection class, so the type does not say whose method is meant.
        return $isApi ? $classes : null;
    }
}
