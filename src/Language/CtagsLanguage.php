<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use InvalidArgumentException;
use voku\AgentMap\Extract\CtagsSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Extract\ToolProcess;

/**
 * A language that agent-map does not read itself: Universal Ctags does, which knows more than a hundred, or another program
 * that writes the same lines.
 */
final readonly class CtagsLanguage implements Language
{
    private const string BACKEND = 'ctags:';

    /**
     * @param non-empty-list<string> $suffixes
     * @param ?non-empty-list<string> $command the program and its arguments, see `CtagsSymbolExtractor`; null for ctags
     * @param ?string $generated regular expression for the paths that a build or an installation makes
     */
    public function __construct(private string $name, private array $suffixes, private ?array $command = null, private ?string $generated = null)
    {
        if (preg_match('~\A[a-z][a-z0-9-]*\z~', $name) !== 1) {
            throw new InvalidArgumentException('The name of a language has lower case letters, digits and "-", and begins with a letter: ' . $name);
        }
        foreach ($suffixes as $suffix) {
            if (preg_match('~\A\.[^/\s]+\z~', $suffix) !== 1) {
                throw new InvalidArgumentException('The end of a file name begins with a dot, like ".rb": ' . $suffix);
            }
        }
    }

    /** The language that the part of a backend stands for. */
    public static function nameOf(string $backend): ?string
    {
        return preg_match('~\A' . self::BACKEND . '([a-z][a-z0-9-]*)(?:@[0-9a-f]{8})?\z~', $backend, $match) === 1 ? $match[1] : null;
    }

    public function name(): string
    {
        return $this->name;
    }

    /** Another command can find something else in the same files, so a map of the old one is not repaired with it. */
    public function backend(): string
    {
        return self::BACKEND . $this->name . ($this->command === null ? '' : '@' . substr(hash('sha256', implode("\0", $this->command)), 0, 8));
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
        return $this->generated !== null && preg_match($this->generated, $relativePath) === 1;
    }

    public function extractor(): SymbolExtractor
    {
        return new CtagsSymbolExtractor($this->command ?? CtagsSymbolExtractor::COMMAND);
    }

    /** Another version of the program can find something else. */
    public function isCacheable(): bool
    {
        return false;
    }

    public function missing(string $root): ?string
    {
        if ($this->command !== null) {
            return ToolProcess::find($this->command[0], $root) === null ? '`' . $this->command[0] . '`' : null;
        }

        return str_contains(ToolProcess::run([CtagsSymbolExtractor::COMMAND[0], '--version'], '', 10)->output, 'Universal Ctags')
            ? null
            : CtagsSymbolExtractor::NEEDED;
    }
}
