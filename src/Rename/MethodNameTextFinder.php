<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeFinder;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * Finds the mocks and the reflection calls that name a method as a text: `$mock->method('save')`, `onlyMethods(['save'])`,
 * `new ReflectionMethod($o, 'save')`. A rename leaves such a text as it is, and the test or the call then fails.
 *
 * A call that names another class is left out, if its first argument or the receiver type in the map says which class it is.
 */
final readonly class MethodNameTextFinder
{
    /** Calls whose first argument is the class or an object of it. All names are in lower case. */
    private const WITH_CLASS = ['method_exists', 'reflectionmethod', 'createpartialmock', 'createconfiguredmock', 'createconfiguredstub'];

    /** Methods of a mock, its builder or a reflection class. */
    private const ON_OBJECT = [
        'getmethod', 'hasmethod',
        'method', 'onlymethods', 'addmethods', 'setmethods', 'setmethodsexcept',
        'shouldreceive', 'shouldnotreceive', 'shouldhavereceived', 'shouldnothavereceived', 'allows', 'expects',
    ];

    /** Calls that ask whether there is a method with the name. */
    private const QUESTIONS = ['method_exists', 'hasmethod'];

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
        return $this->spots($name, $types, [...self::WITH_CLASS, ...self::ON_OBJECT], '%s() gets the method name %s as a text, which the rename does not change.');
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
        return $this->spots($replacementName, $types, self::QUESTIONS, '%s() asks for a method called %s, and after the rename there is one.');
    }

    /**
     * @param array<string, true> $types
     * @param list<string> $calls
     * @return list<PlanBlindSpot>
     */
    private function spots(string $name, array $types, array $calls, string $message): array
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
            if (preg_match('/([\'"])' . preg_quote($name, '/') . '\1/i', $source) === 0
                || preg_match('/\b(?:' . implode('|', $calls) . ')\s*(?:[(\/#]|as\b)/i', $source) === 0) {
                continue;
            }
            $found = (new NodeFinder())->find(
                PhpCodeParser::getAstFromString($source),
                fn (Node $node): bool => $node instanceof Expr\CallLike && !$node->isFirstClassCallable() && $this->text($node, $name, $calls) !== null,
            );
            foreach ($found as $call) {
                /** @var Expr\CallLike $call */
                $classes = $this->classes($call, $file->path);
                $text = $this->text($call, $name, $calls);
                if ($text === null || ($classes !== [] && array_intersect_key(array_fill_keys($classes, true), $related) === [])) {
                    continue;
                }
                $spots[] = new PlanBlindSpot(
                    kind: 'method_name_text',
                    message: sprintf($message, $this->calledName($call), $name),
                    path: $file->path,
                    lineStart: $text->getStartLine(),
                    lineEnd: $text->getEndLine(),
                );
            }
        }

        return $spots;
    }

    /**
     * The method name in an argument of the call, alone or in an array: `['save']` or, with what the mock returns, `['save' => true]`.
     *
     * @param list<string> $calls
     */
    private function text(Expr\CallLike $call, string $name, array $calls): ?Node\Scalar\String_
    {
        if (!in_array(strtolower($this->calledName($call)), $calls, true)) {
            return null;
        }
        foreach ($call->getArgs() as $argument) {
            $values = [$argument->value];
            foreach ($argument->value instanceof Expr\Array_ ? $argument->value->items : [] as $item) {
                $values[] = $item->key instanceof Node\Scalar\String_ ? $item->key : $item->value;
            }
            foreach ($values as $value) {
                if ($value instanceof Node\Scalar\String_ && strcasecmp($value->value, $name) === 0) {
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

    /** @return list<string> the classes that the call is about, in lower case; none if that is not known */
    private function classes(Expr\CallLike $call, string $path): array
    {
        if (in_array(strtolower($this->calledName($call)), self::WITH_CLASS, true)) {
            $class = $call->getArgs()[0]->value ?? null;
            $name = match (true) {
                $class instanceof Node\Scalar\String_ => ltrim($class->value, '\\'),
                $class instanceof Expr\ClassConstFetch && $class->class instanceof Node\Name && !$class->class->isSpecialClassName()
                    && $class->name instanceof Node\Identifier && $class->name->toLowerString() === 'class' => $class->class->toString(),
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

    /** @return list<string> */
    private function classesOf(string $receiverType): array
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
        return $isApi ? $classes : [];
    }
}
