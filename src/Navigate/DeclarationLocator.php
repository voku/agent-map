<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;

/**
 * The place of a declaration the map knows, read from the current text of its file. The map's own line would be wrong
 * as soon as somebody edits above it.
 *
 * @phpstan-import-type Target from FileLinks
 */
final class DeclarationLocator
{
    /** @var array<string, ?SourceNames> */
    private array $names = [];

    /** @var array{string, ?string} the file read last, as many names can lead to one file without them, and its text */
    private array $last = ['', null];

    /** @var array<string, ?array{target: Target, kind: string}> */
    private array $found = [];

    /** @var array<string, ?string> the code of a file that is not PHP, null when the map read the same text */
    private array $changed = [];

    /** @param string $root normalized real path */
    public function __construct(private readonly string $root, private readonly ?AgentMapIndex $index)
    {
    }

    /** @return ?Target null when the map or the current text of its file has no such declaration */
    public function locate(string $id): ?array
    {
        return $this->declaration($id)['target'] ?? null;
    }

    /**
     * A declaration in a file that is not PHP: on the line of the map while the file is the one the map read, else on the
     * nearest line that declares the name, for a method in its class or interface. Parsing the file again would run the
     * compiler of the project, only to look.
     *
     * @return ?Target null when the current text does not declare the name
     */
    public function near(string $id, string $name, string $file, int $line): ?array
    {
        if (!array_key_exists($file, $this->changed)) {
            $source = $this->source($file) ?? '';
            $this->changed[$file] = $this->index?->file($file)?->sha256 === 'sha256:' . hash('sha256', $source) ? null : self::codeOnly($source);
        }
        $code = $this->changed[$file];
        if ($code === null) {
            return ['id' => $id, 'file' => $file, 'line' => $line];
        }

        [$kind, $identity] = explode(':', $id, 2);
        if ($kind === 'method') {
            $owner = null;
            foreach ($this->index?->file($file)->symbols ?? [] as $symbol) {
                if (str_starts_with($identity, $symbol->fqn . '::') && in_array($symbol->kind, ['class', 'interface'], true)) {
                    $owner = $this->near($symbol->kind . ':' . $symbol->fqn, $symbol->name, $file, $symbol->lineStart);
                    // The method moved along with its class.
                    $line += ($owner['line'] ?? 0) - $symbol->lineStart;
                }
            }
            $code = $owner === null ? '' : self::membersOnly($code, $owner['line']);
        }
        $word = ['type_alias' => 'type', 'constant' => 'const|let|var', 'function' => 'function|const|let|var'][$kind] ?? $kind;
        $written = preg_quote($name, '~');
        $pattern = match (true) {
            $name === 'default' && $kind !== 'method' => '~\bexport\s+(?<name>default)\b~',
            $kind === 'method' => '~(?:^|[;{}])\s*(?:(?:public|private|protected|static|abstract|override|readonly|async|get|set)\s+)*\*?\s*(?<name>' . $written . ')\s*(?:[(<=?!]|:.*=)~m',
            // `const a = 1, b = 2` declares both.
            default => '~\b(?:' . $word . ')\b(?:[\s*]+|[^;]*?,\s*(?=' . $written . '\s*(?::[^=;,]*)?=[^=>]))(?<name>' . $written . ')(?![\w$])~',
        };
        preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($matches['name'] as [, $offset]) {
            $at = substr_count($code, "\n", 0, $offset) + 1;
            $found[$at] = abs($at - $line);
        }
        asort($found);

        return $found === [] ? null : ['id' => $id, 'file' => $file, 'line' => array_key_first($found)];
    }

    /** The text with spaces for what is in comments, strings and regular expressions, so that every line and column stays. */
    private static function codeOnly(string $source): string
    {
        $noCode = '~//[^\n]*|/\*.*?\*/|"(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])*\'|`(?:\\\\.|[^`\\\\])*`|(?:[=(,:!&|?\[;{]|\breturn)\s*\K/(?![*/])(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*\]|[^/\\\\\n\[])+/~s';

        return preg_replace_callback($noCode, static fn (array $match): string => (string) preg_replace('~[^\n]~', ' ', $match[0]), $source) ?? $source;
    }

    /** The code with spaces for all but the members of the class or interface on this line, and for what is in these members. */
    private static function membersOnly(string $code, int $line): string
    {
        $members = '';
        $depth = $around = 0;
        foreach (explode("\n", $code) as $index => $text) {
            foreach ($index + 1 < $line || $depth < 0 ? [] : str_split($text) as $column => $char) {
                // `class A extends B<{ c: string }> {`: the first brace is not the one of the class.
                $around += $depth > 0 ? 0 : (int) in_array($char, ['<', '('], true) - (int) ($char === ')' || ($char === '>' && ($text[$column - 1] ?? '') !== '='));
                $depth -= $char === '}' && $around === 0 ? 1 : 0;
                $members .= $depth === 1 ? $char : ' ';
                $depth += $char === '{' && $around === 0 ? 1 : 0;
                if ($char === '}' && $depth === 0 && $around === 0) {
                    $depth = -1;
                    break;
                }
            }
            $members .= "\n";
        }

        return $members;
    }

    /** What the declaration is in the current text, for example `enum_case` for the id of a `class_constant`. */
    public function kind(string $id): ?string
    {
        return $this->declaration($id)['kind'] ?? null;
    }

    /** How many files were parsed so far, which is what makes a lookup slow. */
    public function parsed(): int
    {
        return count($this->names);
    }

    /** @throws RuntimeException when the text is not valid PHP */
    public function read(string $relative, string $source): SourceNames
    {
        return $this->names[$relative] = new SourceNames($source);
    }

    /** The current text of a file of the project; null when it is gone or outside of the project. */
    public function source(string $relative): ?string
    {
        $real = realpath($this->root . '/' . $relative);
        if ($real === false || !is_file($real) || !FilesystemPath::isWithin($this->root, FilesystemPath::normalize($real))) {
            return null;
        }
        $source = file_get_contents($real);

        return $source === false ? null : $source;
    }

    /** @return ?array{target: Target, kind: string} */
    private function declaration(string $id): ?array
    {
        if (!array_key_exists($id, $this->found)) {
            $this->found[$id] = $this->find($id);
        }

        return $this->found[$id];
    }

    /** @return ?array{target: Target, kind: string} */
    private function find(string $id): ?array
    {
        $separator = strpos($id, ':');
        if ($separator === false || $this->index === null) {
            return null;
        }
        $kind = substr($id, 0, $separator);
        $identity = substr($id, $separator + 1);
        $member = strpos($identity, '::');
        $owner = $member === false ? $identity : substr($identity, 0, $member);
        $symbol = $kind === 'function' ? $this->index->symbolById($id) : $this->index->symbolById('type:' . $owner);
        if ($symbol === null) {
            return null;
        }

        $fqn = ltrim($symbol['symbol']->fqn, '\\');
        $key = $member === false ? $fqn : $fqn . substr($identity, $member);
        if ($kind === 'method' || $kind === 'function') {
            $key .= '()';
        }
        $written = substr($key, (int) max(strrpos($key, '\\'), strrpos($key, ':')));
        $declaration = $this->namesOf($symbol['file']->path, trim($written, '\\:$()'))?->declarations[$key] ?? null;
        if ($declaration === null) {
            return null;
        }

        return [
            'target' => ['id' => $kind === 'type' ? $symbol['symbol']->id() : $id, 'file' => $symbol['file']->path, 'line' => $declaration['token']['line']],
            'kind' => $declaration['kind'],
        ];
    }

    /** @param string $written a name without which the file is of no interest, and is not parsed */
    private function namesOf(string $file, string $written): ?SourceNames
    {
        if (!array_key_exists($file, $this->names)) {
            if ($this->last[0] !== $file) {
                $this->last = [$file, PhpFileFinder::isPhpSource($file) ? $this->source($file) : null];
            }
            $source = $this->last[1];
            if ($source === null || !str_contains($source, $written)) {
                return null;
            }
            try {
                $this->names[$file] = new SourceNames($source);
            } catch (RuntimeException) {
                // Somebody is editing that file. Its names come back when it is valid again.
                $this->names[$file] = null;
            }
        }

        return $this->names[$file];
    }
}
