<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Extract\BloodSymbolExtractor;

/** @internal */
final readonly class BloodDeclarations implements DeclarationLines
{
    /** @var array<string, int> by kind and name; nothing while a bracket or a string of the text is not closed */
    private array $lines;

    public function __construct(string $source)
    {
        $lines = [];
        try {
            foreach (BloodSymbolExtractor::symbols($source, '') as $symbol) {
                $lines[$symbol->kind . ' ' . $symbol->name] = $symbol->lineStart;
            }
        } catch (RuntimeException) {
            $lines = [];
        }
        $this->lines = $lines;
    }

    public function line(string $kind, string $name, int $near): ?int
    {
        return $this->lines[$kind . ' ' . $name] ?? null;
    }

    /** A function of a type is a symbol of its own in Blood. */
    public function memberLine(string $ownerKind, string $owner, int $ownerNear, string $name, int $near): ?int
    {
        return null;
    }
}
