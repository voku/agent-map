<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use RuntimeException;
use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\IO\FilesystemPath;

/**
 * Extracts the top-level declarations of Blood sources from the tokens of the file alone.
 *
 * The compiler is not asked: `blood map` prints no lines, and its language server checks the whole workspace before it answers
 * for one file. A declaration starts a line outside of every bracket with one of a few words, so its name and its lines are
 * plain to see. Whether this reader and the compiler agree is checked with `tools/blood-evidence/compare.php`.
 *
 * Symbols are named `<project-relative path>#<Name>`; `Name` is as the source declares it, with the type of a function that
 * belongs to one: `app/field.blood#Field.insert`. `impl` and `test` blocks declare no name that code can use. An `impl` of a
 * type of the same file is in the `implements` of that type.
 */
final readonly class BloodSymbolExtractor implements SymbolExtractor, ProjectRootAware
{
    /** What the declaring word is called in the map. */
    private const array KINDS = [
        'fn' => 'function',
        'const' => 'constant',
        'struct' => 'struct',
        'enum' => 'enum',
        'trait' => 'trait',
        'type' => 'type_alias',
        'service' => 'service',
        'layer' => 'layer',
        'bundle' => 'layer',
    ];

    /**
     * A string can hold code between `${` and `}`, and that code strings again; raw strings and byte literals hold none.
     * There are only line comments. What begins like a literal is one or an error, never something else.
     */
    private const string DEFINE = '(?(DEFINE)'
        . '(?<raw>(?<!\w)r(?<hash>#*+)".*?"\g{hash})'
        . '(?<plain>(?<!\w)[bc]"(?:[^"\\\\]++|\\\\.)*+")'
        . '(?<text>"""(?:[^"\\\\$]++|\\\\.|\$\$|\$\{(?&code)\}|\$|"(?!""))*+"""|"(?!"")(?:[^"\\\\$]++|\\\\.|\$\$|\$\{(?&code)\}|\$)*+")'
        . '(?<char>\'(?:\\\\[^\n][^\'\n]*+|[^\'\\\\\n]++)\')'
        . '(?<comment>//[^\n]*+)'
        . '(?<literal>(?&raw)|(?&plain)|(?&text)|(?&char)|(?&comment))'
        . '(?<plainly>/|(?<=\w)[rbc]|r(?!\#*")|[bc](?!"))'
        . '(?<code>(?:[^{}"\'/rbc]++|(?&literal)|\{(?&code)\}|(?&plainly)|["\'])*+)'
        . ')';

    /** Up to the next bracket that is code, in steps: PCRE gives up on a body with very many literals. */
    private const string TO_BRACKET = '~' . self::DEFINE . '(?:[^{}()\[\]"\'/rbc]++|(?&literal)|(?&plainly)){0,500}+~As';

    private const string LITERALS = '~' . self::DEFINE . '(?:[^"\'/rbc]++|(?<found>(?&literal))|(?&plainly))~s';

    /** In an outline: what stands before the word, the word, and the name or the rest of an `impl`. */
    private const string DECLARATION = '~(?:^|(?<=;))[ \t]*+(?<before>(?:@[\w.\#]++(?:\([^()]*+\))?\s*+)*+)(?<modifiers>(?:(?:pub|priv|linear|shareable|extern)\s++)*+)'
        . '(?<word>fn|const|struct|enum|trait|type|service|layer|bundle|namespace|impl|test)\b(?=\s*+[\w"<])~m';

    private const string NAME = '(?:r\#)?[A-Za-z_]\w*';

    public function __construct(private ?string $projectRoot = null)
    {
    }

    public function withProjectRoot(string $root): SymbolExtractor
    {
        return new self($root);
    }

    public function extract(string $file): ExtractResult
    {
        $root = $this->projectRoot === null ? false : realpath($this->projectRoot);
        if (!is_string($root)) {
            return new ExtractResult($file, false, [], 'Blood extraction needs the analysed project root to name symbols; none was configured.');
        }
        $source = is_file($file) ? file_get_contents($file) : false;
        if ($source === false) {
            return new ExtractResult($file, false, [], 'Unable to read the file.');
        }
        $root = rtrim(FilesystemPath::normalize($root), '/') . '/';
        $path = FilesystemPath::normalize($file);

        try {
            return new ExtractResult(
                $file,
                true,
                self::symbols($source, str_starts_with($path, $root) ? substr($path, strlen($root)) : $path),
                namespace: self::namespaceOf($source),
            );
        } catch (RuntimeException $exception) {
            return new ExtractResult($file, false, [], $exception->getMessage());
        }
    }

    public function extractMany(array $files): array
    {
        $results = [];
        foreach ($files as $file) {
            $results[$file] = $this->extract($file);
        }

        return $results;
    }

    /** The namespace that the text begins with, which is nearly always the only one; empty without one. */
    public static function namespaceOf(string $source): string
    {
        return preg_match('~\A(?:\s++|//[^\n]*+)*+namespace\s+([\w.\#]+)~', $source, $match) === 1 ? $match[1] : '';
    }

    /**
     * @return list<SymbolEntry> in the order of the source
     * @throws RuntimeException when a bracket or a string is not closed
     */
    public static function symbols(string $source, string $path): array
    {
        $outline = self::outline($source);
        preg_match_all(self::DECLARATION, $outline, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $declared = [];
        $implements = [];
        $namespace = '';
        $line = 1;
        $counted = 0;
        foreach ($found as $index => $match) {
            $word = $match['word'][0];
            $start = $match['modifiers'][1];
            $written = rtrim(substr($outline, $start, ($found[$index + 1][0][1] ?? strlen($outline)) - $start));
            $line += substr_count($source, "\n", $counted, $start - $counted);
            $counted = $start;
            $rest = substr($source, $match['word'][1] + strlen($word), $start + strlen($written) - $match['word'][1] - strlen($word));
            if ($word === 'impl') {
                if (preg_match('~\A(?:<.*?>\s)?\s*([\w.\#]+)(?:<.*>)?\s+for\s+([\w.\#]+)~s', $rest, $of) === 1) {
                    $implements[$of[2]][] = $of[1];
                }
                continue;
            }
            if (preg_match('~\A\s*(' . self::NAME . '(?:\s*\.\s*' . self::NAME . ')*+)(.*)\z~s', $rest, $named) !== 1) {
                continue;
            }
            $name = (string) preg_replace('~\s+~', '', $named[1]);
            if ($word === 'namespace') {
                $namespace = $name;
                continue;
            }
            if ($word === 'test') {
                continue;
            }
            // A name can be written with the namespace that it is in already.
            $declared[] = [
                self::KINDS[$word],
                $namespace !== '' && str_starts_with($name, $namespace . '.') ? substr($name, strlen($namespace) + 1) : $name,
                $line,
                $line + substr_count($written, "\n"),
                $word === 'fn' ? self::signature($named[2]) : [[], null],
                preg_split('~\s+~', $match['modifiers'][0], -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ];
        }

        $traits = array_column(array_filter($declared, static fn (array $symbol): bool => $symbol[0] === 'trait'), 1, 1);
        $symbols = [];
        foreach ($declared as [$kind, $name, $start, $end, [$parameters, $returns], $attributes]) {
            $symbols[] = new SymbolEntry(
                kind: $kind,
                name: $name,
                fqn: $path . '#' . $name,
                lineStart: $start,
                lineEnd: $end,
                implements: in_array($kind, ['struct', 'enum', 'type_alias'], true) ? array_map(
                    static fn (string $trait): string => isset($traits[$trait]) ? $path . '#' . $trait : $trait,
                    array_values(array_unique($implements[$name] ?? [])),
                ) : [],
                parameters: $parameters,
                nativeReturnType: $returns,
                attributes: $attributes,
            );
        }

        return $symbols;
    }

    /** @return list<int> the bytes at which the name stands in a comment or a string, also in code that a string holds */
    public static function mentions(string $source, string $name): array
    {
        $word = '~(?<![\w\#])' . preg_quote($name, '~') . '(?!\w)~';
        $found = [];
        for ($offset = 0; preg_match($word, $source, $match, 0, $offset) === 1 && preg_match(self::LITERALS, $source, $match, PREG_OFFSET_CAPTURE, $offset) === 1; $offset = $match[0][1] + strlen($match[0][0])) {
            if (($match['found'][0] ?? '') !== '' && preg_match_all($word, $match[0][0], $names, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($names[0] as [, $at]) {
                    $found[] = $match[0][1] + $at;
                }
            }
        }

        return $found;
    }

    /**
     * The source with every character in its place, but blank where no top-level declaration can stand: between brackets and
     * in comments. Of a string only quotes are left.
     */
    private static function outline(string $source): string
    {
        $outline = '';
        $open = [];
        $length = strlen($source);
        for ($offset = 0; $offset < $length; ++$offset) {
            if (preg_match(self::TO_BRACKET, $source, $match, 0, $offset) !== 1) {
                throw new RuntimeException('The text could not be read: ' . preg_last_error_msg() . '.');
            }
            $outline .= $open === []
                ? preg_replace_callback(
                    self::LITERALS,
                    static fn (array $part): string => ($part['found'] ?? '') === '' ? $part[0] : self::blank($part[0], str_starts_with($part[0], '//') ? ' ' : '"'),
                    $match[0],
                )
                : self::blank($match[0], ' ');
            $offset += strlen($match[0]);
            if ($offset >= $length) {
                break;
            }
            $bracket = $source[$offset];
            if (in_array($bracket, ['{', '(', '['], true)) {
                $outline .= $open === [] ? $bracket : ' ';
                $open[] = [['{' => '}', '(' => ')', '[' => ']'][$bracket], $offset];
                continue;
            }
            if (!in_array($bracket, ['}', ')', ']'], true)) {
                if ($match[0] !== '') {
                    --$offset;
                    continue;
                }
                throw new RuntimeException('The text that starts on line ' . self::lineAt($source, $offset) . ' is not closed.');
            }
            if ((array_pop($open)[0] ?? null) !== $bracket) {
                throw new RuntimeException('The `' . $bracket . '` on line ' . self::lineAt($source, $offset) . ' closes nothing.');
            }
            $outline .= $open === [] ? $bracket : ' ';
        }
        if ($open !== []) {
            throw new RuntimeException('The `' . $source[$open[0][1]] . '` on line ' . self::lineAt($source, $open[0][1]) . ' is not closed.');
        }

        if (strlen($outline) !== $length) {
            throw new RuntimeException('The text could not be read: ' . preg_last_error_msg() . '.');
        }

        return $outline;
    }

    private static function blank(string $text, string $with): string
    {
        return (string) preg_replace('~[^\n]~', $with, $text);
    }

    /**
     * @param string $rest what follows the name of a function, up to the end of its body
     * @return array{list<ParameterEntry>, ?string}
     */
    private static function signature(string $rest): array
    {
        // Types are written with brackets of every kind; the `>` of an arrow closes none.
        $list = self::DEFINE . '(?(DEFINE)(?<list>(?:[^()\[\]{}<>"\'/rbc-]++|->|(?&literal)|<(?&list)>|\((?&list)\)|\[(?&list)\]|\{(?&list)\}|[/rbc-])*+))';
        if (preg_match('~' . $list . '(?(DEFINE)(?<gap>(?:\s++|(?&comment))*+))\A(?&gap)(?:<(?&list)>)?(?&gap)\((?<parameters>(?&list))\)(?&gap)(?:->\s*(?<returns>(?:->|(?!\b(?:needs|fails|requires|ensures)\b)[^()\[\]{}<>-]|<(?&list)>|\((?&list)\)|\[(?&list)\])++))?~s', $rest, $match) !== 1) {
            return [[], null];
        }

        $parameters = [];
        preg_match_all('~' . $list . '(?:->|[^,()\[\]{}<>"\'/rbc-]++|(?&literal)|<(?&list)>|\((?&list)\)|\[(?&list)\]|\{(?&list)\}|[/rbc-])++~s', $match['parameters'], $parts);
        foreach ($parts[0] as $part) {
            $part = self::inOneLine($part);
            if (preg_match('~\A((?:(?:mut|move|view|linear)\s)*+)(' . self::NAME . ')\s*(?::\s*(.+?))?(?:\s(?:=|from)\s.*)?\z~s', $part, $named) === 1) {
                $type = $named[1] . ($named[3] ?? '');
                $parameters[] = new ParameterEntry(name: $named[2], nativeType: trim($type) === '' ? null : trim($type));
            }
        }
        $returns = self::inOneLine($match['returns'] ?? '');

        return [$parameters, $returns === '' ? null : $returns];
    }

    private static function inOneLine(string $code): string
    {
        $code = (string) preg_replace('~' . self::DEFINE . '(?&comment)~', '', $code);

        return trim((string) preg_replace('~\s+~', ' ', $code));
    }

    private static function lineAt(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, $offset) + 1;
    }
}
