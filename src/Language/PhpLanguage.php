<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Extract\SimplePhpParserSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\IO\PhpFileFinder;

final readonly class PhpLanguage implements Language
{
    public const string NAME = 'php';

    public function name(): string
    {
        return self::NAME;
    }

    public function backend(): string
    {
        return 'simple-php-code-parser';
    }

    public function suffixes(): array
    {
        return PhpFileFinder::EXTENSIONS;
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
        return new SimplePhpParserSymbolExtractor();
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
