<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\IO\FilesystemPath;

/**
 * Declarations as a program writes them in the JSON lines of Universal Ctags: that program itself, or any other that is
 * asked the same way. It runs in the project root, reads the files line by line from its standard input, each below that
 * root, and writes one object for every declaration:
 *
 *     {"_type": "tag", "name": "Total", "path": "shop/order.go", "line": 23, "end": 26, "kind": "func",
 *      "scope": "shop.Order", "scopeKind": "struct", "signature": "(tax float64)", "typeref": "typename:float64"}
 *
 * Needed are `name`, `path`, `line` and `kind`. In the map a name holds the types it stands in, `Order.Total`, and not
 * the package. Left out are local names, fields, and a second declaration of a name in the same file.
 */
final readonly class CtagsSymbolExtractor implements SymbolExtractor, ProjectRootAware
{
    /** `--options=NONE` has to be first: no file of the project or the user changes what is read. */
    public const array COMMAND = ['ctags', '--options=NONE', '--output-format=json', '--fields=+neKSit', '--extras=+p', '--sort=no', '--map-python=+.pyi', '-f', '-', '-L', '-'];

    public const string NEEDED = 'Universal Ctags on PATH as `ctags`';

    private const array PACKAGES = ['package', 'namespace'];

    private const array CALLABLE = ['function', 'func', 'method', 'methodspec', 'singletonmethod', 'subroutine', 'procedure', 'constructor', 'member'];

    private const array TYPES = ['class', 'interface', 'struct', 'enum', 'trait', 'module', 'object', 'union', 'record', 'protocol', 'actor', 'type', 'talias', 'typedef', 'typealias'];

    /** Neither a declaration, nor one with a name that anybody uses. */
    private const array IGNORED = [...self::PACKAGES, 'implementation', 'import', 'packagename', 'alias', 'unknown', 'parameter', 'local', 'label', 'field', 'enumerator', 'anonmember'];

    private const array KINDS = ['type' => 'type_alias', 'talias' => 'type_alias', 'typedef' => 'type_alias', 'typealias' => 'type_alias', 'const' => 'constant', 'var' => 'variable'];

    /** @param non-empty-list<string> $command */
    public function __construct(private array $command = self::COMMAND, private ?string $root = null, private int $timeoutSeconds = 300)
    {
    }

    public function withProjectRoot(string $root): SymbolExtractor
    {
        return new self($this->command, $root, $this->timeoutSeconds);
    }

    public function extract(string $file): ExtractResult
    {
        return $this->extractMany([$file])[$file];
    }

    public function extractMany(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $root = rtrim(FilesystemPath::normalize((string) realpath($this->root ?? '')), '/') . '/';
        $results = [];
        $asked = [];
        foreach ($files as $file) {
            $path = FilesystemPath::normalize($file);
            $relative = str_starts_with($path, $root) ? substr($path, strlen($root)) : null;
            if ($relative === null || preg_match('~[\r\n]~', $relative) === 1) {
                $results[$file] = new ExtractResult($file, false, [], 'The file is not below the project root, or its name has a line break.');
                continue;
            }
            $asked[$relative] = $file;
        }

        if ($asked === []) {
            return $results;
        }

        $process = ToolProcess::run($this->command, implode("\n", array_keys($asked)) . "\n", $this->timeoutSeconds, $root);
        $program = '"' . implode(' ', $this->command) . '" ';
        $error = $process->exitCode === 0 ? null : $program . ($process->exitCode === null ? 'did not run: ' : 'failed (exit ' . $process->exitCode . '): ')
            . (trim($process->error) === '' ? 'no error output' : trim($process->error)) . '.'
            . ($this->command === self::COMMAND ? ' It needs ' . self::NEEDED . '; other programs of that name cannot do this.' : '');

        $tags = [];
        $version = null;
        foreach ($error === null ? explode("\n", $process->output) : [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $tag = json_decode($line, true, 64, JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_array($tag)) {
                $error = $program . 'wrote a line that is not JSON: ' . mb_strcut($line, 0, 120, 'UTF-8');
                break;
            }
            if (($tag['_type'] ?? null) === 'ptag') {
                $version = ($tag['name'] ?? null) === 'TAG_PROGRAM_VERSION' ? self::string($tag, 'path') : $version;
                continue;
            }
            $tags[self::string($tag, 'path')][] = $tag;
        }

        foreach ($asked as $relative => $file) {
            [$symbols, $namespace] = $error === null ? self::symbols($root, $relative, $tags[$relative] ?? []) : [[], null];
            $results[$file] = new ExtractResult($file, $error === null, $symbols, $error, $version === '' ? null : $version, $namespace);
        }

        return $results;
    }

    /**
     * @param list<array<mixed>> $tags
     *
     * @return array{list<SymbolEntry>, ?string} the declarations and the package
     */
    private static function symbols(string $root, string $file, array $tags): array
    {
        $packages = [];
        $types = [];
        $local = [];
        foreach ($tags as $tag) {
            $kind = strtolower(self::string($tag, 'kind'));
            $scope = self::dotted(self::string($tag, 'scope'));
            if (in_array($kind, self::PACKAGES, true)) {
                $packages[] = ($scope === '' ? '' : $scope . '.') . self::dotted(self::string($tag, 'name'));
            } elseif (in_array(strtolower(self::string($tag, 'scopeKind')), self::CALLABLE, true)) {
                $local[$scope] = true;
            }
        }
        // `a.b` before `a`, as the scope can be either.
        rsort($packages);
        $symbols = [];
        $lines = null;
        foreach ($tags as $tag) {
            $name = self::dotted(self::string($tag, 'name'));
            $kind = strtolower(self::string($tag, 'kind'));
            $line = is_int($tag['line'] ?? null) ? $tag['line'] : 0;
            $scope = self::dotted(self::string($tag, 'scope'));
            $owner = self::owner($scope, $packages);
            $isType = in_array($kind, self::TYPES, true);
            $signature = self::string($tag, 'signature');
            $callable = $kind === 'member' ? $signature !== '' : in_array($kind, self::CALLABLE, true);
            if (in_array($name, ['', '_'], true) || $kind === '' || $line < 1 || str_starts_with($name, '__anon') || in_array($kind, self::IGNORED, true)
                || self::isIn($scope, $local)
                || ($owner !== '' && !$callable && (!$isType || isset(self::KINDS[$kind])))) {
                continue;
            }
            $name = ($owner === '' ? '' : $owner . '.') . $name;
            $kind = $callable ? 'function' : self::KINDS[$kind] ?? trim((string) preg_replace('~[^a-z0-9]+~', '_', $kind), '_');
            if ($isType) {
                $types[$name] ??= $kind;
            }
            $end = is_int($tag['end'] ?? null) ? $tag['end'] : null;
            if (($end === null || $signature === '') && ($callable || $isType)) {
                // Not every parser of ctags says these, but the text does.
                $lines ??= explode("\n", (string) @file_get_contents($root . $file));
                $end ??= self::end($lines, $line);
                $signature = $callable && $signature === '' ? self::written($lines, $line, $end, self::string($tag, 'name')) : $signature;
            }
            [$parameters, $returns] = self::signature($signature);
            $type = self::string($tag, 'typeref');
            $symbols[$kind . ' ' . $name] ??= new SymbolEntry(
                kind: $kind,
                name: $name,
                fqn: $file . '#' . $name,
                lineStart: $line,
                lineEnd: max($line, $end ?? 0),
                extends: self::parts(self::string($tag, 'inherits')),
                parameters: array_map(static fn (string $parameter): ParameterEntry => new ParameterEntry($parameter), $parameters),
                nativeReturnType: $returns ?? ($callable && str_contains($type, ':') ? substr($type, strpos($type, ':') + 1) : null),
            );
        }

        return [array_map(static fn (SymbolEntry $symbol): SymbolEntry => self::resolved($symbol, $file, $types), array_values($symbols)), $packages === [] ? null : end($packages)];
    }

    /**
     * The brackets after the name, as they stand in the text.
     *
     * @param list<string> $lines
     */
    private static function written(array $lines, int $start, int $end, string $name): string
    {
        $text = implode("\n", array_slice($lines, $start - 1, min($end - $start + 1, 50)));

        return preg_match('~(?<!\w)' . preg_quote($name, '~') . '\s*(?:<[^()]*>|\[[^()]*\])?\s*(\((?:[^()]++|(?1))*+\))~', $text, $match) === 1 ? $match[1] : '';
    }

    /**
     * Where a declaration ends that the program gives no end for, as the indentation shows it: everything that is indented more
     * belongs to it, and so does a line that closes or opens its body.
     *
     * @param list<string> $lines
     */
    private static function end(array $lines, int $start): int
    {
        $indent = strspn($lines[$start - 1] ?? '', " \t");
        $end = $start;
        for ($number = $start + 1; $number <= count($lines); ++$number) {
            $line = rtrim($lines[$number - 1]);
            $column = strspn($line, " \t");
            if ($line === '') {
                continue;
            }
            if ($column <= $indent && ($column < $indent || preg_match('~\A\s*(?:[)\]}>{]|where\b|end\b)~', $line) !== 1)) {
                break;
            }
            $end = $number;
            if ($column === $indent && preg_match('~\A\s*(?:}(?!.*[{(]$)|end\b)|[;}]$~', $line) === 1) {
                break;
            }
        }

        return $end;
    }

    /** @param array<string, true> $scopes */
    private static function isIn(string $scope, array $scopes): bool
    {
        while (!isset($scopes[$scope])) {
            $dot = strrpos($scope, '.');
            if ($dot === false) {
                return false;
            }
            $scope = substr($scope, 0, $dot);
        }

        return true;
    }

    /** @param list<string> $packages */
    private static function owner(string $scope, array $packages): string
    {
        foreach ($packages as $package) {
            if (str_starts_with($scope . '.', $package . '.')) {
                return substr($scope, strlen($package) + 1);
            }
        }

        return $scope;
    }

    /**
     * What a type is made from is proven only for a type of the same file. The program does not say which ones are interfaces.
     *
     * @param array<string, string> $types kind by name
     */
    private static function resolved(SymbolEntry $symbol, string $file, array $types): SymbolEntry
    {
        if ($symbol->extends === []) {
            return $symbol;
        }
        $extends = [];
        $implements = [];
        foreach ($symbol->extends as $name) {
            if (($types[$name] ?? null) === 'interface') {
                $implements[] = $file . '#' . $name;
            } else {
                $extends[] = isset($types[$name]) ? $file . '#' . $name : $name;
            }
        }

        return new SymbolEntry($symbol->kind, $symbol->name, $symbol->fqn, $symbol->lineStart, $symbol->lineEnd, extends: $extends, implements: $implements);
    }

    /** @return array{list<string>, ?string} the parameters as they are written, and what a signature such as `(tax: f64) -> f64` says it returns */
    private static function signature(string $signature): array
    {
        // Rust writes its type parameters before, and what they have to be after.
        if (preg_match('~\A(?:<(?:[^<>]++|->|(?<=[^-])(?R))*+>)?+\s*(\((?:[^()]++|(?1))*+\))\s*(?:->\s*(.+?)(?:\swhere\s.*)?\z)?~s', $signature, $parts) !== 1) {
            return [[], null];
        }

        return [self::parts(substr($parts[1], 1, -1)), isset($parts[2]) ? trim($parts[2]) : null];
    }

    /** @return list<string> split at every comma that is not in brackets */
    private static function parts(string $list): array
    {
        $parts = [''];
        $depth = 0;
        foreach (preg_split('~(->|=>|<-|[(\[{<>}\]),])~', $list, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $piece) {
            $depth = max(0, $depth + match ($piece) {
                '(', '[', '{', '<' => 1,
                ')', ']', '}', '>' => -1,
                default => 0,
            });
            if ($piece === ',' && $depth === 0) {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $piece;
            }
        }

        return array_values(array_filter(array_map(static fn (string $part): string => trim((string) preg_replace('~\s+~', ' ', $part)), $parts), static fn (string $part): bool => $part !== ''));
    }

    private static function dotted(string $name): string
    {
        return str_replace('::', '.', $name);
    }

    /** @param array<mixed> $tag */
    private static function string(array $tag, string $field): string
    {
        return is_string($tag[$field] ?? null) ? $tag[$field] : '';
    }
}
