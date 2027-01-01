<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;

final readonly class BloodLanguage implements Language, FindsDeclarations
{
    public function name(): string
    {
        return 'blood';
    }

    public function backend(): string
    {
        return 'blood-declarations';
    }

    public function suffixes(): array
    {
        return ['.blood'];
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
        return new BloodSymbolExtractor();
    }

    public function isCacheable(): bool
    {
        return true;
    }

    public function missing(string $root): ?string
    {
        return null;
    }

    public function declarationsIn(string $source): DeclarationLines
    {
        return new BloodDeclarations($source);
    }
}
