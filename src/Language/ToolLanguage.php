<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Extract\LanguageTool;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Index\FileEntry;

/** A language for which a program of the project knows who uses a declaration and where a function gets another name, see `LanguageTool`. */
final readonly class ToolLanguage implements FindsCallers, Language, RenamesFunctions
{
    /**
     * @param Language               $language what reads the declarations
     * @param non-empty-list<string> $tool     the program and its arguments; it runs in the project
     */
    public function __construct(private Language $language, private array $tool)
    {
    }

    public function name(): string
    {
        return $this->language->name();
    }

    /** The tool is asked later, so a map is the same without it. */
    public function backend(): string
    {
        return $this->language->backend();
    }

    public function suffixes(): array
    {
        return $this->language->suffixes();
    }

    public function reads(string $path): bool
    {
        return $this->language->reads($path);
    }

    public function isGenerated(string $relativePath): bool
    {
        return $this->language->isGenerated($relativePath);
    }

    public function extractor(): SymbolExtractor
    {
        return $this->language->extractor();
    }

    public function isCacheable(): bool
    {
        return $this->language->isCacheable();
    }

    public function missing(string $root): ?string
    {
        return $this->language->missing($root);
    }

    public function callersOf(AgentMapIndex $index, Declaration $declaration): CallEdges
    {
        return CallEdges::usedAt($index, $declaration, $this->name(), $this->tool($index)->callers($declaration->file->path, $declaration->name()));
    }

    public function renameFunction(AgentMapIndex $index, Declaration $function, string $newName): FunctionRename
    {
        $by = 'language_tool';
        try {
            $answer = $this->tool($index)->rename($function->file->path, $function->name(), $newName);
        } catch (RuntimeException $exception) {
            return FunctionRename::refused($by, [$exception->getMessage()]);
        }

        $early = $this->nameBeforeThePlaces($index, $function, array_column($answer['places'][$function->file->path] ?? [], 0));
        if ($early !== null) {
            $answer['unclear'][] = ['path' => $function->file->path, 'line' => $early, 'why' => 'The declaration begins here, and its first ' . $function->symbol->name . ' keeps the old name.'];
        }

        return $answer['problems'] === [] ? FunctionRename::of($by, $answer['places'], $answer['unclear']) : FunctionRename::refused($by, $answer['problems']);
    }

    /**
     * A program that has only the calls of the function in itself looks as if it had the declaration.
     *
     * @param list<int> $places
     *
     * @return ?int the line
     */
    private function nameBeforeThePlaces(AgentMapIndex $index, Declaration $function, array $places): ?int
    {
        $source = (string) @file_get_contents(rtrim($index->root, '/') . '/' . $function->file->path);
        $start = 0;
        for ($line = 1; $line < $function->symbol->lineStart; ++$line) {
            $start = (int) strpos($source . "\n", "\n", $start) + 1;
        }
        $name = substr($function->name(), (int) strrpos('.' . $function->name(), '.'));
        $found = preg_match('~(?<![A-Za-z0-9_])' . preg_quote($name, '~') . '(?![A-Za-z0-9_])~', $source, $match, PREG_OFFSET_CAPTURE, min($start, strlen($source))) === 1;

        return $found && !in_array($match[0][1], $places, true) ? $function->symbol->lineStart : null;
    }

    /** Only what is no name anywhere is refused here. The tool knows the reserved ones. */
    public function isFunctionName(string $name): bool
    {
        return preg_match('~\A[\p{L}\p{N}_$][^\s\p{C}()\[\]{}"\'`,;:.#/\\\\]*\z~u', $name) === 1;
    }

    public function isSameName(string $one, string $other): bool
    {
        return $one === $other;
    }

    /** What is a comment or a string is not known here. */
    public function mentions(string $source, string $name): array
    {
        return [];
    }

    private function tool(AgentMapIndex $index): LanguageTool
    {
        $files = array_filter($index->files, fn (FileEntry $file): bool => $file->language === $this->name());

        return new LanguageTool('`' . $this->tool[0] . '`', ['root' => $index->root, 'files' => array_column($files, 'path')], function (string $do, string $input, int $seconds) use ($index): ToolProcess {
            $program = ToolProcess::find($this->tool[0], $index->root) ?? throw new RuntimeException('`' . $this->tool[0] . '` is needed for this and was not found.');

            return ToolProcess::run([$program, ...array_slice($this->tool, 1)], $input, $seconds, $index->root);
        });
    }
}
