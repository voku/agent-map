<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

/**
 * Where a TypeScript or JavaScript text declares its top-level names and the methods of its classes and interfaces, which
 * is what the map holds of it. Read from the tokens in one pass: parsing would run the compiler of the project, only to look.
 *
 * @internal
 */
final class ScriptDeclarations implements DeclarationLines
{
    /**
     * Comments, strings, an operator with the regular expression behind it, words, and any other character. The code in a
     * template can hold templates again.
     */
    private const string TOKENS = '~(?(DEFINE)'
        . '(?<string>"[^"\\\\\n]*+(?:\\\\.[^"\\\\\n]*+)*+"|\'[^\'\\\\\n]*+(?:\\\\.[^\'\\\\\n]*+)*+\')'
        . '(?<template>`(?:[^`\\\\$]++|\\\\.|\$(?:\{(?&code)\})?)*+`)'
        . '(?<code>(?:[^{}`"\'/]++|(?&string)|(?&template)|\{(?&code)\}|/\*.*?\*/|/)*+)'
        . ')\A\xEF\xBB\xBF|\A#![^\n]*|//[^\n]*|/\*.*?\*/|(?&string)|(?&template)'
        . '|(?:=>|[=(,:!&|?\[;{+]|\breturn\b)\s*+/(?![*/])(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*+\]|[^/\\\\\n\[])++/'
        . '|=>|[#@]?[\w$\x80-\xff]++|\S~s';

    private const array MODIFIERS = ['public', 'private', 'protected', 'static', 'abstract', 'override', 'readonly', 'async', 'get', 'set', 'accessor', 'declare', '*'];

    /** @var array<string, list<array{word: string, line: int, members: array<string, list<int>>}>> by name */
    private array $declared = [];

    /** @var list<array{string, int}> each token with its line, without comments */
    private array $tokens = [];

    public function __construct(string $source)
    {
        // Without tokens nothing is found, which is better than a place in a comment.
        preg_match_all(self::TOKENS, $source, $matches, PREG_OFFSET_CAPTURE);
        $line = 1;
        $last = 0;
        foreach ($matches[0] ?? [] as [$text, $offset]) {
            $line += substr_count($source, "\n", $last, $offset - $last);
            $last = $offset;
            if (preg_match('~\A(?://|/\*|#!|\xEF\xBB\xBF)~', $text) === 1) {
                continue;
            }
            $operator = in_array($text[0], ['"', "'", '`', '/'], true) ? false : strstr($text, '/', true);
            $this->tokens[] = [$operator === false ? $text : rtrim($operator), $line];
            if ($operator !== false) {
                $this->tokens[] = ['""', $line];
            }
        }
        $this->read();
        $this->tokens = [];
    }

    /** @return list<int> the bytes at which the name stands in a comment or a string, also in the code of a template */
    public static function mentions(string $source, string $name): array
    {
        preg_match_all(self::TOKENS, $source, $matches, PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($matches[0] ?? [] as [$text, $offset]) {
            if (preg_match('~\A(?:[\w$@#\x80-\xff]|.\z)~s', $text) !== 1 && preg_match_all('~(?<![\w$])' . preg_quote($name, '~') . '(?![\w$])~', $text, $names, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($names[0] as [, $at]) {
                    $found[] = $offset + $at;
                }
            }
        }

        return $found;
    }

    public function line(string $kind, string $name, int $near): ?int
    {
        return $this->nearest($kind, $name, $near)['line'] ?? null;
    }

    public function memberLine(string $ownerKind, string $owner, int $ownerNear, string $name, int $near): ?int
    {
        $declaration = $this->nearest($ownerKind, $owner, $ownerNear);
        $lines = $declaration['members'][$name] ?? [];
        $near += ($declaration['line'] ?? 0) - $ownerNear;
        usort($lines, static fn (int $left, int $right): int => abs($left - $near) <=> abs($right - $near));

        return $lines[0] ?? null;
    }

    /** @return ?array{word: string, line: int, members: array<string, list<int>>} */
    private function nearest(string $kind, string $name, int $near): ?array
    {
        $words = match ($kind) {
            'type_alias' => ['type'],
            'constant' => ['const', 'let', 'var'],
            'function' => ['function', 'const', 'let', 'var'],
            default => [$kind],
        };
        $found = array_filter($this->declared[$name] ?? [], static fn (array $declaration): bool => in_array($declaration['word'], $words, true));
        usort($found, static fn (array $left, array $right): int => abs($left['line'] - $near) <=> abs($right['line'] - $near));

        return $found[0] ?? null;
    }

    private function read(): void
    {
        $depth = 0;
        // Whether a `const` can go on with a comma, which it does not between the `<` and `>` of its type.
        $variables = false;
        $types = 0;
        // The class or interface whose body comes next, and the one whose body this is: its name and its place in the list.
        $next = $body = null;
        foreach ($this->tokens as $at => [$text, $line]) {
            if (in_array($text, ['}', ')', ']'], true)) {
                $depth = max(0, $depth - 1);
                $body = $depth === 0 ? null : $body;
                continue;
            }
            if ($depth === 0) {
                if ($text === '{' && $next !== null && !in_array($this->text($at - 1), ['<', ',', '|', '&', '=', '=>', ':', '?', 'extends'], true)) {
                    [$body, $next] = [$next, null];
                }
                $variables = match ($text) {
                    'const', 'let', 'var' => true,
                    ';', 'export', 'import', 'type', 'interface' => false,
                    default => $variables,
                };
                $types = $variables ? max(0, $types + (int) ($text === '<') - (int) ($text === '>')) : 0;
                [$word, $name] = $this->declaration($at, $variables && $types === 0);
                if ($name !== null) {
                    // Of the signatures of one function, the last has its body.
                    if ($word === 'function') {
                        $this->declared[$name] = array_values(array_filter($this->declared[$name] ?? [], static fn (array $other): bool => $other['word'] !== 'function'));
                    }
                    $this->declared[$name][] = ['word' => $word, 'line' => $line, 'members' => []];
                    $next = in_array($word, ['class', 'interface'], true) ? [$name, count($this->declared[$name]) - 1] : $next;
                }
            } elseif ($depth === 1 && $body !== null && $this->isMember($at)) {
                $this->declared[$body[0]][$body[1]]['members'][trim($text, '"\'`')][] = $line;
            }
            $depth += in_array($text, ['{', '(', '['], true) ? 1 : 0;
        }
    }

    /** @return array{string, ?string} the word that declares it and the name, which is null when nothing is declared here */
    private function declaration(int $at, bool $variables): array
    {
        $text = $this->text($at);
        $before = $this->text($at - 1) === '*' ? $this->text($at - 2) : $this->text($at - 1);
        $after = $this->text($at + 1);
        if (in_array($text, ['class', 'function'], true) && in_array('default', [$before, $this->text($at - 2)], true)) {
            $unnamed = $after === '*' ? $this->text($at + 2) : $after;

            return [$text, in_array($unnamed, ['{', '(', '<', 'extends', 'implements'], true) ? 'default' : null];
        }
        if (preg_match('~\A[\w$\x80-\xff]~', $text) !== 1) {
            return ['', null];
        }

        return [$before === ',' ? 'const' : $before, match ($before) {
            'class' => in_array($text, ['extends', 'implements'], true) ? null : $text,
            'interface', 'enum', 'function' => $text,
            'type' => in_array($after, ['=', '<'], true) ? $text : null,
            // `as const` and `<const T>` declare nothing.
            'const', 'let', 'var' => $text === 'enum' || in_array($this->text($at - 2), ['as', '<', ','], true) ? null : $text,
            // `const a = 1, b = 2` declares both.
            ',' => $variables && in_array($after, ['=', ':', '!'], true) ? $text : null,
            default => null,
        }];
    }

    /** Whether a member starts with this name: what follows says so, and so does what stands before it and its modifiers. */
    private function isMember(int $at): bool
    {
        if (preg_match('~\A[#\w$\x80-\xff"\'`]~', $this->text($at)) !== 1 || !in_array($this->text($at + 1), ['(', '<', '=', '?', '!', ':'], true)) {
            return false;
        }
        for ($before = $at - 1; in_array($this->text($before), self::MODIFIERS, true) || str_starts_with($this->text($before), '@');) {
            --$before;
        }

        return in_array($this->text($before), ['{', '}', ';', ')'], true)
            || ($this->tokens[$before][1] < $this->tokens[$at][1] && preg_match('~(?:[\w$\x80-\xff"\'`\]]|(?<!=)>)\z~', $this->text($before)) === 1);
    }

    private function text(int $at): string
    {
        return $this->tokens[$at][0] ?? '';
    }
}
