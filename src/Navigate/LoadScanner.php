<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use Generator;
use RuntimeException;

/**
 * Reads which other files a page, a stylesheet or a script names, without running a tool of its language.
 *
 * Only what stands there as a literal is a name. An expression in its place is reported as `dynamic`.
 *
 * @phpstan-type Load array{kind: string, text: string, start: int, dynamic: bool}
 * @phpstan-type Token array{kind: string, text: string, start: int}
 */
final class LoadScanner
{
    public const HTML = 'html';

    /** Served from another path than its own, so a relative address in it does not start at the file. */
    public const TEMPLATE = 'template';

    public const COMPONENT = 'component';

    public const PHP = 'php';

    public const CSS = 'css';

    public const SCRIPT = 'script';

    /** The kind of a `<base>`: it loads nothing, but moves every relative address of the page. */
    public const BASE = 'base';

    private const LANGUAGES = [
        '.html' => self::HTML, '.htm' => self::HTML, '.xhtml' => self::HTML,
        '.twig' => self::TEMPLATE, '.tpl' => self::TEMPLATE, '.php' => self::PHP, '.phtml' => self::PHP,
        '.vue' => self::COMPONENT, '.svelte' => self::COMPONENT,
        '.css' => self::CSS, '.scss' => self::CSS, '.less' => self::CSS,
        '.js' => self::SCRIPT, '.jsx' => self::SCRIPT, '.mjs' => self::SCRIPT, '.cjs' => self::SCRIPT,
        '.ts' => self::SCRIPT, '.tsx' => self::SCRIPT, '.mts' => self::SCRIPT, '.cts' => self::SCRIPT,
    ];

    private const ATTRIBUTES = [
        'script' => 'src', 'link' => 'href', 'style' => 'src', 'img' => 'src', 'source' => 'src',
        'video' => 'src', 'audio' => 'src', 'iframe' => 'src', 'embed' => 'src', 'base' => 'href',
    ];

    /** Stands for the PHP code of a page, so that every place keeps its offset. */
    private const CODE = "\x01";

    /** After one of these words a slash begins a regular expression. */
    private const BEFORE_EXPRESSION = ['return', 'typeof', 'case', 'in', 'of', 'delete', 'void', 'throw', 'new', 'do', 'else', 'await', 'yield'];

    /** @return list<string> */
    public static function extensions(): array
    {
        return array_keys(self::LANGUAGES);
    }

    public static function language(string $path): ?string
    {
        return self::LANGUAGES[strtolower(strrchr(basename($path), '.') ?: '')] ?? null;
    }

    /** @return list<Load> in the order of the file */
    public function scan(string $path, string $source): array
    {
        $loads = match (self::language($path)) {
            self::HTML, self::COMPONENT, self::TEMPLATE => $this->page($source, self::language($path)),
            self::PHP => $this->page(self::withoutCode($source), self::PHP),
            self::CSS => $this->style($source, 0, !str_ends_with(strtolower($path), '.css')),
            self::SCRIPT => $this->script($source, 0),
            default => [],
        };
        usort($loads, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);

        return $loads;
    }

    private static function withoutCode(string $source): string
    {
        if (preg_match('~<(?:script|link|style|img|source|video|audio|iframe|embed)\b~i', $source) !== 1) {
            return '';
        }
        $page = '';
        foreach (token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $page .= is_array($token) && $token[0] === T_INLINE_HTML ? $text : preg_replace('~[^\n]~', self::CODE, $text);
        }

        return $page;
    }

    /** @return list<Load> */
    private function page(string $source, string $language): array
    {
        $loads = [];
        $offset = 0;
        // A comment, also of Twig and Smarty, or the start of a tag.
        $comment = '<!--(?:[^-]++|-(?!->))*+(?:-->|\z)' . ($language === self::TEMPLATE ? '|\{#(?:[^#]++|#(?!\}))*+(?:#\}|\z)|\{\*(?:[^*]++|\*(?!\}))*+(?:\*\}|\z)' : '');
        while (preg_match('~' . $comment . '|<([a-z][a-z0-9:-]*)(?=[\s/>\x01])~is', $source, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            if (!isset($match[1])) {
                continue;
            }
            $tag = strtolower($match[1][0]);
            $attributes = $this->attributes($source, $offset);
            $component = $language === self::COMPONENT;
            // Only a component takes its template from another file.
            $external = $component && $tag === 'template';
            $kind = $external ? 'asset' : self::kind($tag, $attributes);
            $address = $attributes[$external ? 'src' : self::ATTRIBUTES[$tag] ?? ''] ?? null;
            if ($kind !== null && $address !== null) {
                $loads[] = ['kind' => $kind, 'text' => $address['text'], 'start' => $address['start'], 'dynamic' => self::isExpression($address['text'])];
            }
            // What stands in these is text for the browser, not markup. In a component one of them can end at once.
            if (!in_array($tag, ['script', 'style', 'textarea', 'title'], true) || ($component && substr($source, $offset - 2, 2) === '/>')) {
                continue;
            }
            $end = preg_match('~</' . $tag . '(?=[\s/>])~i', $source, $closing, PREG_OFFSET_CAPTURE, $offset) === 1 ? $closing[0][1] : strlen($source);
            $body = substr($source, $offset, $end - $offset);
            if ($tag === 'style') {
                array_push($loads, ...$this->style($body, $offset, isset($attributes['lang'])));
            } elseif ($tag === 'script' && preg_match('~^(?:module|(?:text|application)/(?:javascript|babel|typescript))?$~i', $attributes['type']['text'] ?? '') === 1) {
                array_push($loads, ...$this->script($body, $offset));
            }
            $offset += strlen($body);
        }
        self::requireWholeText();

        return $loads;
    }

    /** @param array<string, array{text: string, start: int}> $attributes */
    private static function kind(string $tag, array $attributes): ?string
    {
        if ($tag === 'script' || $tag === 'style') {
            return $tag === 'script' ? 'script' : 'stylesheet';
        }
        if ($tag === 'base') {
            return self::BASE;
        }
        if ($tag !== 'link') {
            return isset(self::ATTRIBUTES[$tag]) ? 'asset' : null;
        }
        $relation = preg_split('~\s+~', strtolower($attributes['rel']['text'] ?? '')) ?: [];

        return match (true) {
            in_array('stylesheet', $relation, true) => 'stylesheet',
            in_array('modulepreload', $relation, true) => 'script',
            array_intersect(['preload', 'prefetch', 'icon', 'apple-touch-icon', 'manifest'], $relation) !== [] => 'asset',
            default => null,
        };
    }

    /**
     * @param int $offset after the name of the tag; afterwards behind its `>`
     *
     * @return array<string, array{text: string, start: int}>
     */
    private function attributes(string $source, int &$offset): array
    {
        $attributes = [];
        // Between two attributes a template can have code of its own, and the value of one can be an expression of Svelte.
        while (preg_match('~\G(?:[\s/\x01]+|\{\{.*?\}\}|\{%.*?%\}|(?&code))*+(?:(>)|([^\s=>/\x01]+)(?:\s*=\s*(?:"((?:\{\{.*?\}\}|\{%.*?%\}|[^"])*+)"|\'((?:\{\{.*?\}\}|\{%.*?%\}|[^\'])*+)\'|((?&code)|[^\s"\'>]+)))?)'
            . '(?(DEFINE)(?<code>\{(?:[^{}"\'`]++|"[^"\n]*+"|\'[^\'\n]*+\'|`[^`]*+`|(?&code))*+\}))~s', $source, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            $offset = $match[0][1] + strlen((string) $match[0][0]);
            if ($match[1][0] !== null) {
                break;
            }
            foreach ([3, 4, 5] as $group) {
                if (isset($match[$group][0])) {
                    $attributes[strtolower((string) $match[2][0])] ??= ['text' => $match[$group][0], 'start' => $match[$group][1]];
                }
            }
        }

        return $attributes;
    }

    /** @return list<Load> */
    private function style(string $source, int $base, bool $preprocessor): array
    {
        $loads = [];
        $statement = null;
        // Only `@import` takes a list. The commas of `@use "x" with (...)` stand between settings.
        $list = false;
        $offset = 0;
        $comment = '/\*(?:[^*]++|\*(?!/))*+(?:\*/|\z)' . ($preprocessor ? '|//[^\n]*' : '');
        $pattern = '~' . $comment . '|@(import|use|forward)\b|url\(\s*(?:"([^"\n]*)"|\'([^\'\n]*)\'|([^\s"\')]*))\s*\)|"((?:\\\\.|[^"\\\\\n]++)*+)"|\'((?:\\\\.|[^\'\\\\\n]++)*+)\'|[;{},]~is';
        while (preg_match($pattern, $source, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            $offset = $match[0][1] + strlen((string) $match[0][0]);
            $found = null;
            foreach ([2, 3, 4, 5, 6] as $group) {
                $found ??= isset($match[$group][0]) ? [$match[$group][0], $match[$group][1], $group < 5] : null;
            }
            if (isset($match[1][0])) {
                $statement = 'open';
                $list = $preprocessor && strtolower($match[1][0]) === 'import';
            } elseif ($match[0][0] === ';' || $match[0][0] === '{' || $match[0][0] === '}') {
                $statement = null;
            } elseif ($match[0][0] === ',') {
                $statement = $statement === 'named' && $list ? 'open' : $statement;
            } elseif ($found !== null && ($statement === 'open' || $found[2])) {
                $loads[] = [
                    'kind' => $statement === 'open' ? 'stylesheet' : 'asset',
                    'text' => $found[0],
                    'start' => $base + $found[1],
                    'dynamic' => self::isExpression($found[0]) || preg_match('~#\{|@\{|[$(]|^@[\w-]+$~', $found[0]) === 1,
                ];
                $statement = $statement === 'open' ? 'named' : $statement;
            }
        }
        self::requireWholeText();

        return $loads;
    }

    /** @return list<Load> */
    private function script(string $source, int $base): array
    {
        // A bundle can have a million tokens, so only those of the current statement are kept, and none is read behind the
        // last word that can load something.
        $last = max(array_map(static fn (string $word): int => strrpos($source, $word) ?: 0, ['import', 'export', 'require', 'URL']));
        $tokens = new LoadTokens($this->tokens($source));
        $loads = [];
        for ($at = 0; ($token = $tokens->at($at)) !== null && $token['start'] <= $last; ++$at) {
            $previous = $tokens->at($at - 1)['text'] ?? '';
            $tokens->forget($at - 2);
            if ($token['kind'] !== 'word' || in_array($previous, ['.', '?.', 'function', 'as'], true)) {
                continue;
            }
            $next = $tokens->at($at + 1);
            $name = match ($token['text']) {
                'import' => $next !== null && $next['text'] === '(' ? $this->argument($tokens, $at) : $this->from($tokens, $at),
                'export' => $this->from($tokens, $at),
                'require' => $next !== null && $next['text'] === '(' ? $this->argument($tokens, $at) : null,
                'URL' => $this->besideModule($tokens, $at),
                default => null,
            };
            if ($name !== null) {
                $loads[] = [
                    'kind' => $token['text'] === 'URL' ? 'asset' : 'import',
                    'text' => $name['text'],
                    'start' => $base + $name['start'],
                    'dynamic' => $name['kind'] !== 'string' || str_contains($name['text'], '\\') || self::isExpression($name['text']),
                ];
            }
        }

        return $loads;
    }

    /**
     * The file of `import ... from "x"`, `import "x"` and `export ... from "x"`.
     *
     * @return ?Token
     */
    private function from(LoadTokens $tokens, int $at): ?array
    {
        $word = $tokens->at($at)['text'] ?? '';
        $first = $tokens->at($at + 1);
        if ($first === null || ($word === 'export' && !in_array($first['text'], ['{', '*', 'type'], true))) {
            return null;
        }
        if ($word === 'import' && $first['kind'] === 'string') {
            return $first;
        }
        for ($next = $at + 1; ($token = $tokens->at($next)) !== null; ++$next) {
            $file = $token['kind'] === 'word' && $token['text'] === 'from' ? $tokens->at($next + 1) : null;
            if (($file['kind'] ?? '') === 'string') {
                return $file;
            }
            $statement = ($token['text'] === 'import' || $token['text'] === 'export') && ($tokens->at($next - 1)['text'] ?? '') !== 'as';
            if ($statement || ($token['kind'] === 'mark' && !in_array($token['text'], ['{', '}', ',', '*'], true))) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return ?Token the callee itself when the argument is no plain string
     */
    private function argument(LoadTokens $tokens, int $at): ?array
    {
        $word = $tokens->at($at);
        $argument = $tokens->at($at + 2);
        // The list of `require([...], done)` belongs to a loader with paths of its own.
        if ($argument === null || $argument['text'] === ')' || ($argument['text'] === '[' && ($word['text'] ?? '') === 'require')) {
            return null;
        }

        return $argument['kind'] === 'string' && in_array($tokens->at($at + 3)['text'] ?? '', [')', ','], true) ? $argument : $word;
    }

    /**
     * `new URL("./worker.js", import.meta.url)` is how a module names a file beside it.
     *
     * @return ?Token
     */
    private function besideModule(LoadTokens $tokens, int $at): ?array
    {
        $rest = '';
        for ($next = $at + 3; $next < $at + 9; ++$next) {
            $rest .= $tokens->at($next)['text'] ?? '';
        }
        $name = $tokens->at($at + 2);

        return $name !== null && $name['kind'] === 'string' && ($tokens->at($at + 1)['text'] ?? '') === '(' && $rest === ',import.meta.url' ? $name : null;
    }

    /**
     * Words, plain strings and marks. Comments, regular expressions and the text of templates are left out.
     *
     * @return Generator<int, Token>
     */
    private function tokens(string $source): Generator
    {
        $last = null;
        $length = strlen($source);
        $offset = 0;
        // One entry for each open `{`, true where its `}` goes back to the text of a template.
        $braces = [];
        $inTemplate = false;
        while ($offset < $length) {
            if ($inTemplate) {
                preg_match('~\G(?:\\\\.|\$(?!\{)|[^\\\\`$])*+(`|\$\{|\z)~s', $source, $match, 0, $offset);
                $offset += max(1, strlen($match[0] ?? ''));
                $inTemplate = false;
                if (($match[1] ?? '') === '${') {
                    $braces[] = true;
                    yield $last = ['kind' => 'mark', 'text' => '${', 'start' => $offset - 2];
                } else {
                    yield $last = ['kind' => 'template', 'text' => '`', 'start' => $offset - 1];
                }
                continue;
            }
            $space = strspn($source, " \t\r\n\f\v", $offset);
            if ($space > 0) {
                $offset += $space;
                continue;
            }
            $first = $source[$offset];
            if ($first === '/' && preg_match('~\G(?://[^\n]*|/\*.*?(?:\*/|\z))~s', $source, $match, 0, $offset) === 1) {
                $offset += strlen($match[0]);
                continue;
            }
            // The slash of `</b>` in JSX begins none.
            $expression = $last === null || ($last['kind'] === 'mark' && !in_array($last['text'], [')', ']', '}', '<'], true))
                || ($last['kind'] === 'word' && in_array($last['text'], self::BEFORE_EXPRESSION, true));
            if ($first === '/' && $expression && preg_match('~\G/(?:\\\\[^\n]|\[(?:\\\\[^\n]|[^\]\\\\\n])*+\]|[^/\[\\\\\n])++/[a-z]*~i', $source, $match, 0, $offset) === 1) {
                yield $last = ['kind' => 'expression', 'text' => '/', 'start' => $offset];
                $offset += strlen($match[0]);
                continue;
            }
            // A quote that does not close on its line is an apostrophe in the text of JSX.
            if (($first === '"' || $first === "'") && preg_match('~\G(?:"((?:\\\\.|[^"\\\\\n])*+)"|\'((?:\\\\.|[^\'\\\\\n])*+)\')~s', $source, $match, PREG_UNMATCHED_AS_NULL, $offset) === 1) {
                yield $last = ['kind' => 'string', 'text' => $match[1] ?? $match[2] ?? '', 'start' => $offset + 1];
                $offset += strlen((string) $match[0]);
                continue;
            }
            if (preg_match('~\G(?:([\w$#\x80-\xff]+)|\.\.\.|\?\.|.)~s', $source, $match, 0, $offset) !== 1) {
                break;
            }
            $text = $match[0];
            if ($text === '`') {
                $inTemplate = true;
            } elseif ($text === '{') {
                $braces[] = false;
            } elseif ($text === '}' && array_pop($braces) === true) {
                $inTemplate = true;
            }
            if ($text !== '`') {
                yield $last = ['kind' => isset($match[1]) ? 'word' : 'mark', 'text' => $text, 'start' => $offset];
            }
            $offset += strlen($text);
        }
    }

    /** A limit of PCRE ends a loop like the end of the text does, and the rest would be missing without a word. */
    private static function requireWholeText(): void
    {
        if (preg_last_error() !== PREG_NO_ERROR) {
            throw new RuntimeException('Cannot read which files are loaded: ' . preg_last_error_msg());
        }
    }

    private static function isExpression(string $text): bool
    {
        return preg_match('~\x01|\{|<[?%]|%[a-z][\w.]*%|\n~i', $text) === 1;
    }
}
