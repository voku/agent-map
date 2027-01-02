<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Extract\LanguageServer;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\IO\PhpFileFinder;

/**
 * What a language server would change to rename one function, and whether that is all.
 *
 * A server answers for the code that it understands, and says nothing of the rest. So every other place with the old name
 * is asked about: only when the server knows that it is something else, the place may keep the name without a word.
 */
final class ServerRename
{
    private const string BY = 'language_server';

    private const int MOST_ASKED = 1500;

    private const array WITHOUT_METHODS = ['object', 'ABC', 'Protocol', 'Generic'];

    private const string IMPORT = '~^[ \t]*(?:from|import|use|pub(?:\([^)\n]*\))?\s+use|export)\b(?:[^(){}\n]|\([^)]*\)|\{[^}]*\})*~m';

    private readonly FileEntry $file;

    private readonly string $oldName;

    /** The type of a method with a dot, or nothing. */
    private readonly string $owner;

    /** @var array<string, array<int, string>> the new texts by path and byte */
    private array $places = [];

    /** @var list<array{path: string, line: int, why: string}> */
    private array $unclear = [];

    public function __construct(
        private readonly ServerLanguage $language,
        private readonly LanguageServer $server,
        private readonly AgentMapIndex $index,
        private readonly Declaration $function,
        private readonly string $newName,
    ) {
        $this->file = $function->file;
        $this->oldName = ServerLanguage::shortName($function->name());
        $this->owner = substr($function->name(), 0, -strlen($this->oldName));
    }

    public function plan(int $declared): FunctionRename
    {
        $problems = $this->takenByItsName();
        if ($problems !== []) {
            return FunctionRename::refused(self::BY, $problems);
        }
        $uses = $this->server->references($this->file->path, $declared);
        $problems = array_map(static fn (string $uri): string => 'The name is also used in ' . $uri . ', which is not in this project.', $this->server->outside());
        foreach ($this->server->rename($this->file->path, $declared, $this->newName) as $path => $edits) {
            foreach ($edits as [$start, $end, $text]) {
                if (substr($this->server->text($path), $start, $end - $start) !== $this->oldName || !str_contains($text, $this->newName)) {
                    $problems[] = 'The language server changes more than the name in ' . $this->at($path, $start) . '.';
                }
                $this->places[$path][$start] = $text;
            }
        }
        foreach ($uses as $path => $bytes) {
            foreach (array_filter($bytes, fn (int $byte): bool => !isset($this->places[$path][$byte])) as $byte) {
                $problems[] = 'The language server would leave the old name in ' . $this->at($path, $byte) . '.';
            }
        }
        $problems = [...$problems, ...$this->takenInATypeOfTheFamily($declared)];
        if ($problems !== []) {
            return FunctionRename::refused(self::BY, $problems);
        }

        $this->askAboutEveryPlace();
        $this->lookAtTheDeclaration($declared);
        $this->lookForTheNewName();
        $places = array_map(static fn (array $edits): array => array_map(static fn (int $at, string $text): array => [$at, $text], array_keys($edits), $edits), $this->places);
        $problems = $this->changedMeaning($declared, $uses);

        return $problems !== [] ? FunctionRename::refused(self::BY, $problems) : FunctionRename::of(self::BY, $places, $this->unclear);
    }

    /** @return list<string> */
    private function takenByItsName(): array
    {
        $taken = $this->owner . $this->newName;
        if (in_array($taken, array_column($this->file->symbols, 'name'), true)) {
            return [$this->file->path . ' already declares ' . $taken . '.'];
        }
        $called = $this->language->called;
        $type = $this->owner === '' ? '' : '.';
        if ($called === null || preg_match($called, $type . $this->oldName) === preg_match($called, $type . $this->newName)) {
            return [];
        }

        return [preg_match($called, $type . $this->oldName) === 1
            ? 'The name ' . $this->oldName . ' makes ' . $this->language->name() . ' or its tools call this function, and ' . $this->newName . ' does not.'
            : 'The name ' . $this->newName . ' would make ' . $this->language->name() . ' or its tools call this function.'];
    }

    private function askAboutEveryPlace(): void
    {
        $asked = 0;
        foreach ($this->sources() as $path) {
            $text = $this->server->text($path);
            foreach ($this->language->places($text, $this->oldName) as $at => $isText) {
                $renamed = isset($this->places[$path][$at]);
                if (!$renamed && ($isText ? !$this->isRead($text, $at) : self::isArgument($text, $at, strlen($this->oldName)))) {
                    continue;
                }
                if (++$asked > self::MOST_ASKED) {
                    $this->doubt($path, $at, 'The name ' . $this->oldName . ' is in too many places to ask about each.');

                    return;
                }
                $definitions = $isText ? [] : $this->server->definitions($path, $at);
                $other = array_filter($definitions, fn (array $one): bool => $one[0] === null || !isset($this->places[$one[0]][$one[1]]));
                if ($renamed && $other !== [] && !$this->language->findsRelatedMethods) {
                    $one = reset($other);
                    $this->doubt($path, $at, 'This ' . $this->oldName . ' can also be the one in ' . ($one[0] === null ? 'a library' : $this->at($one[0], $one[1])) . ', which keeps its name.');
                } elseif (!$renamed && $isText) {
                    $this->doubt($path, $at, 'This text looks like it names ' . $this->oldName . ', and keeps the old name.');
                } elseif (!$renamed && $definitions === []) {
                    $this->doubt($path, $at, 'The language server does not know what this ' . $this->oldName . ' is, so it can be this function.');
                } elseif (!$renamed && $this->owner === '' && $this->isFieldAndValue($text, $at, $other)) {
                    $this->doubt($path, $at, 'This ' . $this->oldName . ' names a field and its value, and the value can be this function.');
                } elseif (!$renamed && $other !== $definitions) {
                    $this->doubt($path, $at, 'This ' . $this->oldName . ' is the function, but the language server does not rename it here.');
                }
            }
        }
    }

    /** What belongs to this declaration without using it. */
    private function lookAtTheDeclaration(int $declared): void
    {
        $before = substr($this->server->text($this->file->path), 0, $declared);
        if ($this->language->named !== null && preg_match($this->language->named, $before) === 1) {
            $this->doubt($this->file->path, $declared, 'What stands before ' . $this->oldName . ' lets something else find the function by its name.');
        }
        $type = ServerLanguage::shortName(rtrim($this->owner, '.'));
        foreach ($type === '' ? [] : $this->server->counterparts($this->file->path, $declared, $this->oldName) as [$where, $path, $byte]) {
            if ($path === null || !isset($this->places[$path][$byte])) {
                $this->doubt($this->file->path, $declared, 'It can stand for the ' . $this->oldName . ' in ' . $where . ', which keeps its name, or the other way round.');
                break;
            }
        }
        $follows = $this->language->follows === null ? null : sprintf($this->language->follows, $this->oldName, $type);
        foreach ($follows === null && ($type === '' || $this->language->findsRelatedMethods) ? [] : $this->files() as $file) {
            foreach ($file->symbols as $symbol) {
                if ($follows !== null && preg_match($follows, $symbol->name) === 1) {
                    $this->unclear[] = ['path' => $file->path, 'line' => $symbol->lineStart, 'why' => $symbol->name . ' is named after this function.'];
                }
            }
            if ($type === '' || $this->language->findsRelatedMethods || !str_contains($this->server->text($file->path), $this->oldName)) {
                continue;
            }
            foreach ($this->server->members($file->path, $this->oldName) as [$other, $at]) {
                if (!isset($this->places[$file->path][$at])) {
                    $this->doubt($file->path, $at, $other . '.' . $this->oldName . ' keeps its name. When one of the two types stands for the other, its name has to change too.');
                }
            }
        }
    }

    /** Where the new name can be taken without being used, so that the server finds nothing wrong with it. */
    private function lookForTheNewName(): void
    {
        $modules = static fn (FileEntry $file): array => array_column(array_filter($file->symbols, static fn (SymbolEntry $symbol): bool => $symbol->kind === 'module'), 'name');
        $isOfAModule = static fn (FileEntry $file, string $name): bool => str_contains($name, '.') && in_array(substr($name, 0, (int) strrpos($name, '.')), $modules($file), true);
        $isFree = $this->owner === '' || $isOfAModule($this->file, $this->function->name());
        // Two such imports can bring the same name, which is an error only where it is used.
        $importsAll = array_filter($this->files(), fn (FileEntry $file): bool => preg_match('~(?<!super)::\*|\bimport\s*\*~', $this->server->text($file->path)) === 1) !== [];
        foreach ($isFree ? array_keys($this->places) : [] as $path) {
            $text = $this->server->text($path);
            $at = $path === $this->file->path || $this->importsInto($path, $text) ? $this->importOfTheNewName($text) : null;
            if ($at !== null) {
                $this->doubt($path, $at, 'There is already an import of ' . $this->newName . ' here, which the new name can meet.');
            }
        }
        foreach ($this->files() as $file) {
            $text = $this->server->text($file->path);
            if (!str_contains($text, $this->newName)) {
                continue;
            }
            foreach ($file->symbols as $symbol) {
                if (ServerLanguage::shortName($symbol->name) !== $this->newName) {
                    continue;
                }
                if ($isFree && (!str_contains($symbol->name, '.') || $isOfAModule($file, $symbol->name))) {
                    $at = $this->server->byteOf($file->path, $symbol->lineStart, $this->newName);
                    $canMeet = $file->path === $this->file->path || $importsAll || $this->importsInto($file->path, $text)
                        || (dirname($file->path) === dirname($this->file->path) && $at !== null && $this->server->definitions($file->path, $at) === []);
                } else {
                    $canMeet = $file->path !== $this->file->path && $symbol->name === $this->owner . $this->newName
                        && $this->language->findsRelatedMethods && $file->namespace === $this->file->namespace;
                }
                if ($canMeet) {
                    $this->unclear[] = ['path' => $file->path, 'line' => $symbol->lineStart, 'why' => 'There is already the function ' . $symbol->name . ' here, which the new name can meet.'];
                }
            }
        }
    }

    private function importOfTheNewName(string $text): ?int
    {
        preg_match_all(self::IMPORT, $text, $imports, PREG_OFFSET_CAPTURE);
        foreach ($imports[0] as [$import, $start]) {
            foreach ($this->language->places($import, $this->newName) as $at => $isText) {
                if (!$isText) {
                    return $start + $at;
                }
            }
        }

        return null;
    }

    /** Whether the function gets its new name in an import of this file. */
    private function importsInto(string $path, string $text): bool
    {
        preg_match_all(self::IMPORT, $text, $imports, PREG_OFFSET_CAPTURE);
        foreach ($imports[0] as [$import, $start]) {
            foreach (array_keys($this->places[$path] ?? []) as $at) {
                if ($start <= $at && $at < $start + strlen($import)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Types that inherit from the one of this method, and all from which they or it inherit: there the new name must be free.
     * And what is in none of the files can have the method too.
     *
     * @return list<string>
     */
    private function takenInATypeOfTheFamily(int $declared): array
    {
        if ($this->owner === '' || $this->language->findsRelatedMethods) {
            return [];
        }
        $types = [];
        foreach ($this->files() as $file) {
            foreach ($file->symbols as $symbol) {
                if ($symbol->kind !== 'function') {
                    $types[] = [$file, $symbol];
                }
            }
        }
        $own = $this->file->path . '#' . rtrim($this->owner, '.');
        $parents = [];
        $open = [];
        foreach ($types as [$file, $type]) {
            $parents[$type->fqn] = [];
            $open[$type->fqn] = [$file, $type];
        }
        foreach ($types as [$file, $type]) {
            foreach ([...$type->extends, ...$type->implements] as $written) {
                $name = ServerLanguage::shortName((string) preg_replace('~\[.*~s', '', $written));
                // `metaclass=ABCMeta` is no parent.
                if (!str_contains($written, '=')) {
                    $parents[$type->fqn][$name] = $written;
                }
            }
        }
        $problems = [];
        $family = [$own => true];
        // Below it, by the name alone: too many cost a look, too few a program.
        $renamed = [];
        foreach ($open as $child => [$file, $type]) {
            foreach (array_keys($parents[$child]) as $name) {
                if (preg_match('~\bas\s+' . preg_quote((string) $name, '~') . '\b~', $this->server->text($file->path)) === 1) {
                    $renamed[$child] = [...$renamed[$child] ?? [], ...$this->parent($file, $type, (string) $name, $types)];
                }
            }
        }
        for ($next = [$own]; ($fqn = array_shift($next)) !== null;) {
            $name = ServerLanguage::shortName($fqn);
            foreach ($parents as $child => $names) {
                if ((isset($names[$name]) || in_array($fqn, $renamed[$child] ?? [], true)) && !isset($family[$child])) {
                    $family[$child] = true;
                    $next[] = $child;
                }
            }
        }
        // And above all of them, where a parent that is not here is a doubt.
        for ($next = array_keys($family); ($fqn = array_shift($next)) !== null;) {
            foreach ($parents[$fqn] ?? [] as $name => $written) {
                $found = $this->parent($open[$fqn][0], $open[$fqn][1], (string) $name, $types);
                if ($found === [] && !in_array($name, self::WITHOUT_METHODS, true)) {
                    $this->doubt($this->file->path, $declared, 'The map has no type ' . $written . ', from which ' . $open[$fqn][1]->name . ' inherits. When it has a ' . $this->oldName . ' or ' . $this->newName . ' too, this is another method than it seems.');
                }
                foreach ($found as $one) {
                    if (!isset($family[$one])) {
                        $family[$one] = true;
                        $next[] = $one;
                    }
                }
            }
        }
        foreach (array_unique(array_map(static fn (string $fqn): string => $open[$fqn][0]->path, array_keys(array_intersect_key($open, $family)))) as $path) {
            foreach (str_contains($this->server->text($path), $this->newName) ? $this->server->members($path, $this->newName) : [] as [$type]) {
                if (isset($family[$path . '#' . $type]) || array_filter(array_keys($family), static fn (string $fqn): bool => str_starts_with($fqn, $path . '#') && ServerLanguage::shortName($fqn) === $type) !== []) {
                    $problems[] = $type . '.' . $this->newName . ' has the new name already, and the types belong together.';
                }
            }
        }

        return $problems;
    }

    /**
     * The project can have a type with the name of one in a library, so the server says which one a type inherits from.
     *
     * @param list<array{FileEntry, SymbolEntry}> $types
     *
     * @return list<string>
     */
    private function parent(FileEntry $file, SymbolEntry $type, string $name, array $types): array
    {
        $at = $this->server->byteOf($file->path, $type->lineStart, $name, '(');
        $known = [];
        foreach ($at === null ? [] : $this->server->definitions($file->path, $at) as [$path, $byte]) {
            foreach ($path === null ? [] : $types as [$in, $one]) {
                if ($in->path === $path && $this->server->line($path, $byte) === $one->lineStart) {
                    $known[] = $one->fqn;
                }
            }
        }

        return $known;
    }

    /**
     * Not every server looks whether the new name is free. So it gets the new texts, and must find the same uses in them.
     *
     * @param array<string, list<int>> $uses
     *
     * @return list<string> what would be another one
     */
    private function changedMeaning(int $declared, array $uses): array
    {
        $moved = [];
        foreach ($this->places as $path => $edits) {
            ksort($edits);
            $text = '';
            $end = 0;
            $old = $this->server->text($path);
            foreach ($edits as $start => $new) {
                $text .= substr($old, $end, $start - $end);
                $moved[$path][$start] = strlen($text) + (int) strpos($new, $this->newName);
                $text .= $new;
                $end = $start + strlen($this->oldName);
            }
            $this->server->open($path, $text . substr($old, $end));
        }
        $problems = [];
        $now = $this->server->references($this->file->path, $moved[$this->file->path][$declared]);
        foreach ($this->owner === '' ? [] : $this->server->counterparts($this->file->path, $moved[$this->file->path][$declared], $this->newName) as [$where, $path, $byte]) {
            if ($path === null || !in_array($byte, $moved[$path] ?? [], true)) {
                $this->doubt($this->file->path, $moved[$this->file->path][$declared], 'With the new name it can stand for the ' . $this->newName . ' in ' . $where . ', or the other way round.');
                break;
            }
        }
        foreach ($uses as $path => $bytes) {
            $expected = array_map(static fn (int $byte): int => $moved[$path][$byte], $bytes);
            foreach (array_diff($expected, $now[$path] ?? []) as $byte) {
                $problems[] = 'In ' . $this->at($path, $byte) . ' ' . $this->newName . ' would mean something else.';
            }
            $now[$path] = array_diff($now[$path] ?? [], $expected, array_values($moved[$path]));
        }
        foreach ($now as $path => $bytes) {
            foreach ($bytes as $byte) {
                $problems[] = 'The name ' . $this->newName . ' is already in ' . $this->at($path, $byte) . ', and would then mean this function.';
            }
        }

        return $problems;
    }

    /** @return list<FileEntry> the files of this language in the map */
    private function files(): array
    {
        return array_values(array_filter($this->index->files, fn (FileEntry $file): bool => $file->language === $this->language->name()));
    }

    /** @return list<string> every file of this language in the project, also when the map was built without it */
    private function sources(): array
    {
        $root = rtrim($this->index->root, '/') . '/';
        $found = array_map(static fn (string $path): string => str_starts_with($path, $root) ? substr($path, strlen($root)) : $path, (new PhpFileFinder(Languages::from([$this->language])))->find($this->index->root, ['.']));

        return array_values(array_unique([...array_column($this->files(), 'path'), ...$found]));
    }

    /** A string such as `"shop.cart.total"` or `{{.Total}}`, by which tests and templates find a function. */
    private function isRead(string $text, int $at): bool
    {
        $before = substr($text, max(0, $at - 200), min(200, $at));

        return preg_match('~\{\{[^{}]*\.\z~', $before) === 1
            || (preg_match('~["\'][\w.= -]*\w[.:]\z~', $before) === 1 && preg_match('~\G["\']~', $text, offset: $at + strlen($this->oldName)) === 1)
            || ($this->language->quoted !== null && preg_match($this->language->quoted, $before) === 1)
            || self::isInADocumentedExample($text, $at);
    }

    /** In `/// ``` `, which Rust runs as a test. */
    private static function isInADocumentedExample(string $text, int $at): bool
    {
        $fences = 0;
        $isOne = false;
        for ($end = $at; $end > 0; $end = $start - 1) {
            $start = (int) strrpos("\n" . substr($text, 0, $end), "\n");
            if (preg_match('~\G[ \t]*//[/!][ \t]*(```)?~', $text, $line, 0, $start) !== 1) {
                break;
            }
            $isOne = true;
            $fences += isset($line[1]) ? 1 : 0;
        }

        return $isOne && $fences % 2 === 1;
    }

    /**
     * In `Shop { total, page }` the name stands for the field and for what it gets. For a local value a server tells both, for a
     * function only the field.
     *
     * @param array<array-key, array{?string, int}> $definitions
     */
    private function isFieldAndValue(string $text, int $at, array $definitions): bool
    {
        if (count($definitions) !== 1 || preg_match('~[{,]\s*\z~', substr($text, max(0, $at - 200), min(200, $at))) !== 1
            || preg_match('~\G\s*[,}]~', $text, offset: $at + strlen($this->oldName)) !== 1) {
            return false;
        }
        [$path, $byte] = reset($definitions);
        $source = $path === null ? '' : $this->server->text($path);
        if (preg_match('~\G\s*:(?!:)~', $source, offset: min(strlen($source), $byte + strlen($this->oldName))) !== 1
            || preg_match('~\b(?:let|mut|ref)\s+\z~', substr($source, max(0, $byte - 20), min(20, $byte))) === 1) {
            return false;
        }
        // A field stands in braces, a parameter in parentheses.
        $open = 0;
        preg_match_all('~[(){}]~', substr($source, 0, $byte), $brackets);
        foreach (array_reverse($brackets[0]) as $bracket) {
            $open += in_array($bracket, ['(', '{'], true) ? 1 : -1;
            if ($open > 0) {
                return $bracket === '{';
            }
        }

        return false;
    }

    /** `f(total=1)` names a parameter. */
    private static function isArgument(string $text, int $at, int $length): bool
    {
        return preg_match('~[(,]\s*\z~', substr($text, max(0, $at - 200), min(200, $at))) === 1 && preg_match('~\G\s*=(?!=)~', $text, offset: $at + $length) === 1;
    }

    private function doubt(string $path, int $byte, string $why): void
    {
        $this->unclear[] = ['path' => $path, 'line' => $this->server->line($path, $byte), 'why' => $why];
    }

    private function at(string $path, int $byte): string
    {
        return $path . ':' . $this->server->line($path, $byte);
    }
}
