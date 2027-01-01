<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Extract\SymbolExtractor;

/**
 * Everything agent-map knows about one language whose declarations it can index. Nothing outside of its class and of the
 * list in `Languages` names a language, except for PHP, the only one with a semantic backend (PHPStan).
 *
 * A language can also be a `FindsDeclarations`.
 */
interface Language
{
    /** The word for it in `--languages` and in the map: lower case letters, digits and `-`. */
    public function name(): string;

    /** Who reads the files. It is a part of the backend of a map, so a map is only ever patched by the same reader. */
    public function backend(): string;

    /** @return non-empty-list<string> ends of file names, such as `.ts` */
    public function suffixes(): array;

    /** Whether the file is one of this language that declares something. It has one of the suffixes. */
    public function reads(string $path): bool;

    /** Whether files of this language stand here only because a build or an installation put them there. */
    public function isGenerated(string $relativePath): bool;

    /** A new one for every build. */
    public function extractor(): SymbolExtractor;

    /** Whether the declarations depend on the text of their own file alone, so that they can be kept for an unchanged file. */
    public function isCacheable(): bool;

    /**
     * What is missing on this computer to read the files of this project, as the rest of "It needs ..."; null when nothing is.
     * For setup, which asks before it proposes a language. A build finds out by itself.
     */
    public function missing(string $root): ?string;
}
