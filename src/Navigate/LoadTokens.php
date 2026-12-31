<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use Iterator;

/**
 * The tokens of a script by their number, read when they are asked for. Those that nobody asks for again are forgotten.
 *
 * @phpstan-import-type Token from LoadScanner
 */
final class LoadTokens
{
    /** @var array<int, Token> */
    private array $tokens = [];

    private int $read = 0;

    /** @param Iterator<int, Token> $source */
    public function __construct(private readonly Iterator $source)
    {
    }

    /** @return ?Token */
    public function at(int $number): ?array
    {
        while ($this->read <= $number && $this->source->valid()) {
            $this->tokens[$this->read++] = $this->source->current();
            $this->source->next();
        }

        return $this->tokens[$number] ?? null;
    }

    public function forget(int $number): void
    {
        unset($this->tokens[$number]);
    }
}
