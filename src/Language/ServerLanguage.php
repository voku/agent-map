<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Extract\LanguageServer;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;

/**
 * A language with a language server, the program that editors ask about it. The map itself is made as before and needs no
 * server: that one is asked only who uses a declaration, and what a new name changes.
 */
final readonly class ServerLanguage implements Language, FindsCallers, RenamesFunctions
{
    /** So many uses of which the server may know nothing are asked about one by one. */
    private const int MOST_ASKED = 300;

    /**
     * @param non-empty-list<string> $server the program and its arguments, which make it talk on its pipes
     * @param array<string, mixed> $options what the server gets at its start
     * @param ?string $called regular expression for the names that the language or its tools call by themselves
     */
    public function __construct(private Language $language, private array $server, private array $options = [], private ?string $called = null)
    {
    }

    public function name(): string
    {
        return $this->language->name();
    }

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

    public function callersOf(AgentMapIndex $index, FileEntry $file, string $name): array
    {
        [$first, $last] = self::linesOf($file, $name);

        return $this->ask($index->root, static function (LanguageServer $server) use ($file, $name, $first, $last): array {
            $declared = self::declared($server, $file, $name, $first, $last);
            $uses = [];
            foreach ($server->references($file->path, $declared) as $path => $bytes) {
                foreach ($bytes as $byte) {
                    if ($path !== $file->path || $byte !== $declared) {
                        $uses[] = ['file' => $path, 'line' => self::line($server->text($path), $byte), 'kind' => null, 'name' => null];
                    }
                }
            }

            return $uses;
        });
    }

    public function renameFunction(AgentMapIndex $index, FileEntry $file, SymbolEntry $function, string $newName): FunctionRename
    {
        try {
            return $this->ask($index->root, fn (LanguageServer $server): FunctionRename => $this->rename($server, $index, $file, $function, $newName));
        } catch (RuntimeException $exception) {
            return FunctionRename::refused('language_server', [$exception->getMessage()]);
        }
    }

    /** What is a comment or a string is not known here. */
    public function mentions(string $source, string $name): array
    {
        return [];
    }

    private function rename(LanguageServer $server, AgentMapIndex $index, FileEntry $file, SymbolEntry $function, string $newName): FunctionRename
    {
        $oldName = self::shortName($function->name);
        if (in_array($newName, array_column($file->symbols, 'name'), true)) {
            return FunctionRename::refused('language_server', [$file->path . ' already declares ' . $newName . '.']);
        }
        if ($this->called !== null && preg_match($this->called, $oldName) !== preg_match($this->called, $newName)) {
            return FunctionRename::refused('language_server', [preg_match($this->called, $oldName) === 1
                ? 'The name ' . $oldName . ' makes ' . $this->name() . ' or its tools call this function, and ' . $newName . ' does not.'
                : 'The name ' . $newName . ' would make ' . $this->name() . ' or its tools call this function.']);
        }
        $declared = self::declared($server, $file, $function->name, $function->lineStart, $function->lineEnd);
        $uses = $server->references($file->path, $declared);
        $places = $found = $problems = [];
        foreach ($server->rename($file->path, $declared, $newName) as $path => $edits) {
            foreach ($edits as [$start, $end, $text]) {
                if (substr($server->text($path), $start, $end - $start) !== $oldName) {
                    $problems[] = 'The language server changes more than the name in ' . $path . ':' . self::line($server->text($path), $start) . '.';
                }
                $places[$path][$start] = $text;
                $found[$path][] = [$start, $text];
            }
        }
        foreach ($uses as $path => $bytes) {
            foreach ($bytes as $byte) {
                if (!isset($places[$path][$byte])) {
                    $problems[] = 'The language server would leave the old name in ' . $path . ':' . self::line($server->text($path), $byte) . '.';
                }
            }
        }
        if ($problems !== []) {
            return FunctionRename::refused('language_server', $problems);
        }

        $unclear = $this->unclear($server, $index, $oldName, $places);
        $problems = self::changedMeaning($server, $file->path, $declared, $uses, $places, strlen($oldName), $newName);

        return $problems !== []
            ? FunctionRename::refused('language_server', $problems)
            : FunctionRename::of('language_server', $found, $unclear);
    }

    /**
     * Where the name stands behind a value, and the server does not know what it is, as in a language whose values need no
     * type.
     *
     * @param array<string, array<int, string>> $places
     *
     * @return list<array{path: string, line: int, why: string}>
     */
    private function unclear(LanguageServer $server, AgentMapIndex $index, string $name, array $places): array
    {
        $asked = 0;
        $unclear = [];
        foreach ($index->files as $file) {
            if ($file->language !== $this->name()) {
                continue;
            }
            $text = $server->text($file->path);
            preg_match_all('~^(?!\s*(?:#|//|/?\*)).*?\K(?:(?:\.|->|::)\s*' . preg_quote($name, '~') . '(?!\w).*?)+$~m', $text, $lines, PREG_OFFSET_CAPTURE);
            foreach ($lines[0] as [$found, $offset]) {
                preg_match_all('~(?:\.|->|::)\s*\K' . preg_quote($name, '~') . '(?!\w)~', $found, $names, PREG_OFFSET_CAPTURE);
                foreach ($names[0] as [, $at]) {
                    if (isset($places[$file->path][$offset + $at])) {
                        continue;
                    }
                    if (++$asked > self::MOST_ASKED) {
                        return [...$unclear, ['path' => $file->path, 'line' => self::line($text, $offset), 'why' => 'The name ' . $name . ' is in too many places to ask about each.']];
                    }
                    if (!$server->knows($file->path, $offset + $at)) {
                        $unclear[] = ['path' => $file->path, 'line' => self::line($text, $offset + $at), 'why' => 'The language server does not know what this ' . $name . ' is, so it can be this function.'];
                    }
                }
            }
        }

        return $unclear;
    }

    /**
     * Not every server looks whether the new name is free. So it gets the new texts, and must find the same uses in them.
     *
     * @param array<string, list<int>> $uses
     * @param array<string, array<int, string>> $places
     *
     * @return list<string> what would be another one
     */
    private static function changedMeaning(LanguageServer $server, string $declaredIn, int $declared, array $uses, array $places, int $length, string $newName): array
    {
        $moved = [];
        foreach ($places as $path => $edits) {
            ksort($edits);
            $text = '';
            $end = 0;
            $old = $server->text($path);
            foreach ($edits as $start => $new) {
                $text .= substr($old, $end, $start - $end);
                $moved[$path][$start] = strlen($text) + (int) strpos($new, $newName);
                $text .= $new;
                $end = $start + $length;
            }
            $server->open($path, $text . substr($old, $end));
        }
        $problems = [];
        $now = $server->references($declaredIn, $moved[$declaredIn][$declared]);
        foreach ($uses as $path => $bytes) {
            $expected = array_map(static fn (int $byte): int => $moved[$path][$byte], $bytes);
            foreach (array_diff($expected, $now[$path] ?? []) as $byte) {
                $problems[] = 'In ' . $path . ':' . self::line($server->text($path), $byte) . ' ' . $newName . ' would mean something else.';
            }
            $now[$path] = array_diff($now[$path] ?? [], $expected, array_values($moved[$path]));
        }
        foreach ($now as $path => $bytes) {
            foreach ($bytes as $byte) {
                $problems[] = 'There is already a ' . $newName . ' in ' . $path . ':' . self::line($server->text($path), $byte) . ', which would then mean this function.';
            }
        }

        return $problems;
    }

    private static function declared(LanguageServer $server, FileEntry $file, string $name, int $first, int $last): int
    {
        $server->open($file->path, $server->text($file->path));

        return $server->declaration($file->path, self::shortName($name), $first, max($first, $last));
    }

    /** @return array{int, int} */
    private static function linesOf(FileEntry $file, string $name): array
    {
        [$owner, $member] = [...explode('::', $name, 2), null];
        foreach ($file->symbols as $symbol) {
            if ($symbol->name === $name) {
                return [$symbol->lineStart, $symbol->lineEnd];
            }
            foreach ($symbol->name === $owner ? $symbol->methods : [] as $method) {
                if ($method->name === $member) {
                    return [$method->lineStart, $method->lineEnd];
                }
            }
        }

        throw new RuntimeException($file->path . ' does not declare ' . $name . ' in the map.');
    }

    private static function shortName(string $name): string
    {
        return (string) preg_replace('~^.*(?:::|\.)~', '', $name);
    }

    private static function line(string $text, int $byte): int
    {
        return substr_count($text, "\n", 0, min($byte, strlen($text))) + 1;
    }

    /**
     * @template T
     *
     * @param \Closure(LanguageServer): T $questions
     *
     * @return T
     */
    private function ask(string $root, \Closure $questions): mixed
    {
        return LanguageServer::with($this->server, $root, $this->name(), $this->options, $questions);
    }
}
