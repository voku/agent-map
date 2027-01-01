<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Extract\ExtractResult;
use voku\AgentMap\Extract\ProjectRootAware;
use voku\AgentMap\Extract\SymbolExtractor;

/** Hands every file to the extractor of its language, and all files of one language together. */
final readonly class LanguageRouter implements SymbolExtractor, ProjectRootAware
{
    /** @var non-empty-array<string, SymbolExtractor> by language */
    private array $extractors;

    public function __construct(private Languages $languages, ?string $root = null)
    {
        $extractors = [];
        foreach ($languages->all() as $language) {
            $extractor = $language->extractor();
            $extractors[$language->name()] = $root !== null && $extractor instanceof ProjectRootAware ? $extractor->withProjectRoot($root) : $extractor;
        }
        $this->extractors = $extractors;
    }

    public function withProjectRoot(string $root): SymbolExtractor
    {
        return new self($this->languages, $root);
    }

    public function extract(string $file): ExtractResult
    {
        return $this->extractMany([$file])[$file];
    }

    public function extractMany(array $files): array
    {
        $byLanguage = [];
        foreach ($files as $file) {
            // A file that none of them reads was asked for by name, and the first one says what is wrong with it.
            $byLanguage[$this->languages->ofPath($file)?->name() ?? array_key_first($this->extractors)][] = $file;
        }
        $extracted = [];
        foreach ($byLanguage as $language => $filesOfLanguage) {
            $extracted += $this->extractors[$language]->extractMany($filesOfLanguage);
        }
        $inOrder = [];
        foreach ($files as $file) {
            if (isset($extracted[$file])) {
                $inOrder[$file] = $extracted[$file];
            }
        }

        return $inOrder;
    }
}
