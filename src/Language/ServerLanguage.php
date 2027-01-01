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

    private const array WITHOUT_METHODS = ['object', 'ABC', 'Protocol', 'Generic'];

    /**
     * @param non-empty-list<string> $server the program and its arguments, which make it talk on its pipes
     * @param array<string, mixed> $options what the server gets at its start
     * @param bool $findsRelatedMethods whether the server renames or refuses a method together with those that it stands for,
     *                                  such as the one of an interface
     * @param ?string $called regular expression for the names that the language or its tools call by themselves
     */
    public function __construct(private Language $language, private array $server, private array $options = [], private bool $findsRelatedMethods = false, private ?string $called = null)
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

    public function isFunctionName(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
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

        $unclear = $this->unclear($server, $index, $function, $places);
        $problems = self::changedMeaning($server, $file->path, $declared, $uses, $places, strlen($oldName), $newName);

        return $problems !== []
            ? FunctionRename::refused('language_server', $problems)
            : FunctionRename::of('language_server', $found, [...$unclear, ...$this->unknownParents($index, $file, $function)]);
    }

    /**
     * Where the name can be this function without the server knowing: behind a value of which it does not know what it is, as
     * in a language whose values need no type, in an import that it cannot follow, and in a method that belongs to this one.
     *
     * @param array<string, array<int, string>> $places
     *
     * @return list<array{path: string, line: int, why: string}>
     */
    private function unclear(LanguageServer $server, AgentMapIndex $index, SymbolEntry $function, array $places): array
    {
        $name = self::shortName($function->name);
        $asked = 0;
        $unclear = [];
        foreach ($index->files as $file) {
            if ($file->language !== $this->name()) {
                continue;
            }
            $text = $server->text($file->path);
            foreach (self::candidates($text, $name) as $at) {
                if (isset($places[$file->path][$at])) {
                    continue;
                }
                if (++$asked > self::MOST_ASKED) {
                    return [...$unclear, ['path' => $file->path, 'line' => self::line($text, $at), 'why' => 'The name ' . $name . ' is in too many places to ask about each.']];
                }
                if (!$server->knows($file->path, $at)) {
                    $unclear[] = ['path' => $file->path, 'line' => self::line($text, $at), 'why' => 'The language server does not know what this ' . $name . ' is, so it can be this function.'];
                }
            }
            $lines = array_map(static fn (int $at): int => self::line($text, $at), array_keys($places[$file->path] ?? []));
            foreach ($this->findsRelatedMethods || $name === $function->name ? [] : $file->symbols as $symbol) {
                if ($symbol->kind === 'function' && $symbol->name !== $name && self::shortName($symbol->name) === $name
                    && array_intersect($lines, range($symbol->lineStart, max($symbol->lineStart, $symbol->lineEnd))) === []) {
                    $unclear[] = ['path' => $file->path, 'line' => $symbol->lineStart, 'why' => $symbol->name . ' keeps its name. When one of the two types stands for the other, its name has to change too.'];
                }
            }
        }

        return $unclear;
    }

    /**
     * A parent type of which the map has no code can call the method, or ask for it by its name.
     *
     * @return list<array{path: string, line: int, why: string}>
     */
    private function unknownParents(AgentMapIndex $index, FileEntry $file, SymbolEntry $method): array
    {
        $types = [];
        foreach ($this->findsRelatedMethods || !str_contains($method->name, '.') ? [] : $index->files as $one) {
            foreach ($one->language === $this->name() ? $one->symbols : [] as $symbol) {
                if ($symbol->kind !== 'function') {
                    $types[self::shortName($symbol->name)][] = $symbol;
                }
            }
        }
        $owner = self::shortName(substr($method->name, 0, (int) strrpos($method->name, '.')));
        $open = array_filter($types[$owner] ?? [], static fn (SymbolEntry $type): bool => in_array($type, $file->symbols, true));
        $seen = [];
        $unknown = [];
        while (($type = array_shift($open)) !== null) {
            foreach ([...$type->extends, ...$type->implements] as $parent) {
                $name = self::shortName((string) preg_replace('~\[.*~s', '', $parent));
                if (isset($seen[$name]) || in_array($name, self::WITHOUT_METHODS, true)) {
                    continue;
                }
                $seen[$name] = true;
                if (isset($types[$name])) {
                    $open = [...$open, ...$types[$name]];
                } else {
                    $unknown[] = ['path' => $file->path, 'line' => $method->lineStart, 'why' => 'The map has no type ' . $parent . ', from which ' . $type->name . ' inherits. When it has a ' . self::shortName($method->name) . ' too, this one has to keep its name.'];
                }
            }
        }

        return $unknown;
    }

    /** @return list<int> the bytes where the name is a member of something, or is imported */
    private static function candidates(string $text, string $name): array
    {
        $imports = '~^[ \t]*(?:from|import|use|pub(?:\([^)\n]*\))?\s+use|export)\b(?:[^(){}\n]|\([^)]*\)|\{[^}]*\})*~m';
        preg_match_all($imports, $text, $statements, PREG_OFFSET_CAPTURE);
        preg_match_all('~(?<!\w)' . preg_quote($name, '~') . '(?!\w)~', $text, $names, PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($names[0] as [, $at]) {
            $start = (int) strrpos("\n" . substr($text, 0, $at), "\n");
            if (preg_match('~\G\s*(?:#|//|/?\*)~', $text, offset: $start) === 1) {
                continue;
            }
            $isMember = preg_match('~(?:\.|->|::)\s*\z~', substr($text, max(0, $at - 200), min(200, $at))) === 1;
            if ($isMember || array_filter($statements[0], static fn (array $one): bool => $one[1] <= $at && $at < $one[1] + strlen($one[0])) !== []) {
                $found[] = $at;
            }
        }

        return $found;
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
