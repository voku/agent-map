<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use PhpToken;
use RuntimeException;
use voku\AgentMap\Extract\SimplePhpParserSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\IO\PhpFileFinder;

final readonly class PhpLanguage implements FindsCallers, Language, RenamesFunctions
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

        $unknown = $index->callsUnknownIn($declaration->file);
        if ($method !== null || $unknown !== null) {
            return new CallEdges($relations, $unresolved, $externalContracts, $unknown);
        }
        $calls = new PhpFunctionCalls($index, new FunctionNameLocator($index->root));
        foreach ($calls->withoutATarget(ltrim($declaration->symbol->fqn, '\\')) as $call) {
            $unresolved[] = RelationEntry::create('file:' . $call['path'], 'calls', [$declaration->id()], $call['path'], $call['line'], $call['line_end'], 'not_analysed', startFilePos: $call['start_file_pos'], endFilePos: $call['end_file_pos']);
        }
        $others = $calls->throughAValue();

        return new CallEdges($relations, $unresolved, $externalContracts, message: $others === [] ? null : sprintf(
            '%d call(s) through a variable or another value can reach any function, such as %s:%d.',
            count($others),
            $others[0]->file,
            $others[0]->lineStart,
        ));
    }

    public function renameFunction(AgentMapIndex $index, Declaration $function, string $newName): FunctionRename
    {
        return (new PhpFunctionRename($index, $function, $newName))->plan();
    }

    public function isFunctionName(string $name): bool
    {
        // `print` and `match` look like names, but are words of the language; PHP forbids an own `assert` in every namespace,
        // and reads `yield from()` in another way.
        return preg_match('/\A[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*\z/', $name) === 1
            && (PhpToken::tokenize('<?php ' . $name)[1]->id ?? null) === T_STRING
            && !in_array(strtolower($name), ['assert', 'from'], true);
    }

    public function isSameName(string $one, string $other): bool
    {
        return strcasecmp($one, $other) === 0;
    }

    public function mentions(string $source, string $name): array
    {
        $found = [];
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML])
                && preg_match_all('/(?<![\w\x80-\xff])' . preg_quote($name, '/') . '(?![\w\x80-\xff])/i', $token->text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [, $at]) {
                    $found[] = $token->pos + $at;
                }
            }
        }

        return $found;
    }
}
