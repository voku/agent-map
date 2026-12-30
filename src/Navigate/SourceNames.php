<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\UseItem;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * The names of one PHP source text with their exact places: what it declares, which types it names, and which members
 * and functions it uses. Reads the text only; what a used member resolves to is the map's answer.
 *
 * @phpstan-type Token array{text: string, start: int, line: int, column: int}
 */
final class SourceNames
{
    /** @var array<string, array{kind: string, name: string, owner: ?string, line_end: int, token: Token}> keyed by symbol identity without its kind */
    public array $declarations = [];

    /** @var list<array{fqn: string, token: Token}> */
    public array $types = [];

    /** @var list<array{kind: string, start: int, end: int, token: Token}> keyed to a relation by kind and byte range */
    public array $uses = [];

    /** @throws \RuntimeException when the text is not valid PHP */
    public function __construct(private readonly string $source)
    {
        foreach (PhpCodeParser::getAstFromString($source) as $node) {
            $this->visit($node, null);
        }
    }

    private function visit(Node $node, ?string $owner): void
    {
        if ($node instanceof Stmt\ClassLike) {
            // A member of an anonymous class has no name that another place could use.
            $owner = null;
            if ($node->name instanceof Identifier && $node->namespacedName instanceof Name) {
                $owner = ltrim($node->namespacedName->toString(), '\\');
                $kind = match (true) {
                    $node instanceof Stmt\Interface_ => 'interface',
                    $node instanceof Stmt\Trait_ => 'trait',
                    $node instanceof Stmt\Enum_ => 'enum',
                    default => 'class',
                };
                $this->declare($owner, $kind, null, $node->name, $node);
            }
        } elseif ($node instanceof Stmt\Function_ && $node->namespacedName instanceof Name) {
            $this->declare(ltrim($node->namespacedName->toString(), '\\') . '()', 'function', null, $node->name, $node);
        } elseif ($owner !== null) {
            $this->member($node, $owner);
        }

        $this->reference($node);

        foreach ($node->getSubNodeNames() as $key) {
            // These name a function, a constant or the namespace itself, not a type.
            if ($key === 'name' && ($node instanceof Expr\FuncCall || $node instanceof Expr\ConstFetch || $node instanceof Stmt\Namespace_)
                && $node->name instanceof Name) {
                continue;
            }
            $child = $node->{$key};
            foreach (is_array($child) ? $child : [$child] as $item) {
                if ($item instanceof Node && !($item instanceof UseItem)) {
                    $this->visit($item, $owner);
                }
            }
        }
    }

    private function member(Node $node, string $owner): void
    {
        if ($node instanceof Stmt\ClassMethod) {
            $this->declare($owner . '::' . $node->name->toString() . '()', 'method', $owner, $node->name, $node);
            foreach ($node->params as $parameter) {
                if ($parameter->flags !== 0 && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                    $this->declare($owner . '::$' . $parameter->var->name, 'property', $owner, $parameter->var, $parameter);
                }
            }
        } elseif ($node instanceof Stmt\Property) {
            foreach ($node->props as $property) {
                $this->declare($owner . '::$' . $property->name->toString(), 'property', $owner, $property->name, $node);
            }
        } elseif ($node instanceof Stmt\ClassConst) {
            foreach ($node->consts as $constant) {
                $this->declare($owner . '::' . $constant->name->toString(), 'class_constant', $owner, $constant->name, $node);
            }
        } elseif ($node instanceof Stmt\EnumCase) {
            $this->declare($owner . '::' . $node->name->toString(), 'enum_case', $owner, $node->name, $node);
        }
    }

    private function reference(Node $node): void
    {
        if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                $type = $use->type === Stmt\Use_::TYPE_UNKNOWN ? $node->type : $use->type;
                if ($type === Stmt\Use_::TYPE_NORMAL) {
                    $prefix = $node instanceof Stmt\GroupUse ? $node->prefix->toString() . '\\' : '';
                    $this->types[] = ['fqn' => ltrim($prefix . $use->name->toString(), '\\'), 'token' => $this->token($use->name)];
                }
            }

            return;
        }
        if ($node instanceof Name) {
            if (!$node->isSpecialClassName()) {
                $this->types[] = ['fqn' => ltrim($node->toString(), '\\'), 'token' => $this->token($node)];
            }

            return;
        }

        [$kind, $name] = match (true) {
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\StaticCall => ['calls', $node->name],
            $node instanceof Expr\FuncCall => ['calls', $node->name],
            $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch, $node instanceof Expr\StaticPropertyFetch => ['property_access', $node->name],
            $node instanceof Expr\ClassConstFetch => ['class_constant_access', $node->name],
            default => ['', null],
        };
        // `$object->$name()` names nothing that could be pointed at, and `Foo::class` reads no constant.
        if (($name instanceof Identifier && $name->toLowerString() !== 'class') || ($kind === 'calls' && $name instanceof Name)) {
            $this->uses[] = ['kind' => $kind, 'start' => $node->getStartFilePos(), 'end' => $node->getEndFilePos(), 'token' => $this->token($name)];
        }
    }

    private function declare(string $identity, string $kind, ?string $owner, Node $name, Node $whole): void
    {
        $token = $this->token($name);
        // The first of two conditional declarations is the one the map keeps as well.
        $this->declarations[$identity] ??= ['kind' => $kind, 'name' => $token['text'], 'owner' => $owner, 'line_end' => $whole->getEndLine(), 'token' => $token];
    }

    /** @return Token `column` counts bytes from 1, `start` from 0 */
    private function token(Node $node): array
    {
        $start = $node->getStartFilePos();
        $before = $start === 0 ? false : strrpos($this->source, "\n", $start - 1 - strlen($this->source));

        return [
            'text' => substr($this->source, $start, $node->getEndFilePos() - $start + 1),
            'start' => $start,
            'line' => $node->getStartLine(),
            'column' => $start - ($before === false ? -1 : $before),
        ];
    }
}
