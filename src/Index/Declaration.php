<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

/** A function, type, constant or member of the map that somebody asks about, whatever its language. */
final readonly class Declaration
{
    public function __construct(public FileEntry $file, public SymbolEntry $symbol, public ?MethodEntry $method = null)
    {
    }

    public function id(): string
    {
        return $this->method === null ? $this->symbol->id() : $this->symbol->methodId($this->method);
    }

    /** With its namespace, or with its file where the language has none. */
    public function label(): string
    {
        return $this->symbol->fqn . ($this->method === null ? '' : '::' . $this->method->name);
    }

    /** As its file has it: `total`, or `Cart::total` for a member. */
    public function name(): string
    {
        return $this->symbol->name . ($this->method === null ? '' : '::' . $this->method->name);
    }

    public function lineStart(): int
    {
        return $this->method->lineStart ?? $this->symbol->lineStart;
    }

    public function lineEnd(): int
    {
        return $this->method->lineEnd ?? $this->symbol->lineEnd;
    }
}
