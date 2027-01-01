<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests\Support;

use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Language\Language;

final readonly class NamedTestLanguage implements Language
{
    /** @param non-empty-list<string> $suffixes */
    public function __construct(private string $name, private array $suffixes, private SymbolExtractor $extractor)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function backend(): string
    {
        return $this->name . '-test';
    }

    public function suffixes(): array
    {
        return $this->suffixes;
    }

    public function reads(string $path): bool
    {
        return true;
    }

    public function isGenerated(string $relativePath): bool
    {
        return false;
    }

    public function extractor(): SymbolExtractor
    {
        return $this->extractor;
    }

    public function isCacheable(): bool
    {
        return true;
    }

    public function missing(string $root): ?string
    {
        return null;
    }
}
