<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Extract\SimplePhpParserSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\IO\PhpFileFinder;

final readonly class PhpLanguage implements FindsCallers, Language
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

    /** PHPStan recorded the calls when the map was built. */
    public function callersOf(AgentMapIndex $index, Declaration $declaration): CallEdges
    {
        if ($declaration->method === null && $declaration->symbol->kind !== 'function') {
            throw new RuntimeException('The map has no complete list of what uses a PHP type. Name a member, for example ' . $declaration->label() . '::__construct.');
        }
        ['relations' => $relations, 'external_contracts' => $externalContracts] = CallSites::of($index, $declaration->id());
        // A call whose receiver type PHPStan could not resolve has no target, so it never appears above. Listing the
        // calls that use this method's name keeps such callers visible as unknown instead of silently absent.
        $method = $declaration->method;
        $unresolved = [];
        foreach ($index->relations as $relation) {
            if ($method !== null && $relation->kind === 'calls' && $relation->resolution === 'dynamic' && $relation->memberName !== null
                && strcasecmp($relation->memberName, $method->name) === 0
                && !in_array($declaration->id(), $relation->targetIds, true)) {
                $unresolved[] = $relation;
            }
        }

        return new CallEdges($relations, $unresolved, $externalContracts, $index->callsUnknownIn($declaration->file));
    }
}
