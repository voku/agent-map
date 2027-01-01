<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use voku\AgentMap\IO\SourceLanguage;

/**
 * Dispatches each file to the extractor of its language, by file extension.
 */
final readonly class LanguageRoutingSymbolExtractor implements SymbolExtractor, ProjectRootAware
{
    public function __construct(
        private SymbolExtractor $php = new SimplePhpParserSymbolExtractor(),
        private SymbolExtractor $typeScript = new TypeScriptSymbolExtractor(),
        private SymbolExtractor $blood = new BloodSymbolExtractor(),
    ) {
    }

    public function withProjectRoot(string $root): SymbolExtractor
    {
        return new self(
            $this->php instanceof ProjectRootAware ? $this->php->withProjectRoot($root) : $this->php,
            $this->typeScript instanceof ProjectRootAware ? $this->typeScript->withProjectRoot($root) : $this->typeScript,
            $this->blood instanceof ProjectRootAware ? $this->blood->withProjectRoot($root) : $this->blood,
        );
    }

    public function extract(string $file): ExtractResult
    {
        return $this->extractorFor($file)->extract($file);
    }

    public function extractMany(array $files): array
    {
        $byLanguage = [];
        foreach ($files as $file) {
            $byLanguage[SourceLanguage::ofPath($file) ?? SourceLanguage::PHP][] = $file;
        }

        $extracted = [];
        foreach ($byLanguage as $filesOfLanguage) {
            $extracted = [...$extracted, ...$this->extractorFor($filesOfLanguage[0])->extractMany($filesOfLanguage)];
        }

        $results = [];
        foreach ($files as $file) {
            if (isset($extracted[$file])) {
                $results[$file] = $extracted[$file];
            }
        }

        return $results;
    }

    private function extractorFor(string $file): SymbolExtractor
    {
        return match (SourceLanguage::ofPath($file)) {
            SourceLanguage::TYPESCRIPT => $this->typeScript,
            SourceLanguage::BLOOD => $this->blood,
            default => $this->php,
        };
    }
}
