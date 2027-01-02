<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use InvalidArgumentException;

/** Some languages, always in the same order. Two of them never claim the same file. */
final readonly class Languages
{
    /** Except below `src`, where a package can have such a name. */
    private const string BUILD_OF_THE_JVM = '~^(?:(?!src/)[^/]+/)*(?:target|build|out|\.gradle)/~';

    /** @param non-empty-array<string, Language> $languages by name */
    private function __construct(private array $languages)
    {
    }

    /**
     * All that agent-map knows by itself. A new one that ctags reads is a line here; one with a reader of its own is a class
     * that implements `Language`. A project can add more `with()` its own settings.
     */
    public static function known(): self
    {
        return self::from([
            new PhpLanguage(),
            new TypeScriptLanguage(),
            new BloodLanguage(),
            new ServerLanguage(
                new CtagsLanguage('go', ['.go']),
                ['gopls'],
                findsRelatedMethods: true,
                // Methods for which the server names no interface: `error` has none in a file, and `errors` looks for the others.
                called: '~\A(?:main|init|(?:Test|Benchmark|Fuzz|Example)(?![a-z]).*|\.(?:Error|Is|As|Unwrap))\z~',
                reserved: '~\A(?:_|break|case|chan|const|continue|default|defer|else|fallthrough|for|func|go|goto|if|import|interface|map|package|range|return|select|struct|switch|type|var)\z~',
                text: '~//[^\n]*|/\*.*?\*/|"(?:[^"\\\\\n]|\\\\.)*+"|`[^`]*+`|\'(?:[^\'\\\\\n]|\\\\.)*+\'~s',
                // For C, or for another package that takes it without an import.
                named: '~^//(?:export|go:linkname) [^\n]*\n(?://[^\n]*\n)*func \z~m',
                // `go vet` and `go test` refuse an example whose function is gone.
                follows: '~\AExample(?:%1$s|%2$s_%1$s)(?:_[a-z]\w*)?\z~',
                quoted: '~\bMethodByName\("\z~',
            ),
            new ServerLanguage(
                new CtagsLanguage('python', ['.py', '.pyi'], generated: '~(?:^|/)(?:\.?venv|site-packages|__pycache__|\.tox)/~'),
                ['pyright-langserver', '--stdio'],
                // Those of the language, pytest and unittest.
                called: '~\A\.?(?:__\w+__|test\w*|(?:setUp|tearDown)(?:Class|Module)?|(?:setup|teardown)_(?:module|class|method|function)|pytest_\w+)\z~',
                // Python gives `__total` another name in every class.
                reserved: '~\A(?:__\w*(?<!__)|False|None|True|and|as|assert|async|await|break|class|continue|def|del|elif|else|except|finally|for|from|global|if|import|in|is|lambda|nonlocal|not|or|pass|raise|return|try|while|with|yield)\z~',
                text: '~#[^\n]*|(?<holds_code>(?<!\w)(?:[fFtT][rR]?|[rR][fFtT])("""|\'\'\'|["\'])(?:\\\\.|(?!\2).)*+\2)|("""|\'\'\'|["\'])(?:\\\\.|(?!\3).)*+\3~s',
                // pytest gives a fixture to every parameter of its name. Click, Typer, Celery and Flask take the name of a
                // command, a task or an endpoint from it, when none is given.
                named: '~@[\w.]*\b(?:fixture|(?:command|group|\w*task|route)\b(?!\(\s*["\'][^"\'/]*["\']|[^\n]*\b(?:name|endpoint)\s*=))\b(?:(?!\b(?:def|class)\b).)*+\bdef\s+\z~s',
                quoted: '~(?:\b(?:\w*attr|patch\.object)\((?:[^()]|\([^()]*\))*,|\b(?:attrgetter|methodcaller|url_for)\((?:[^()]*,)?)\s*\w?["\'](?:[\w.]*\.)?\z|^[ \t]*(?:>>>|\.\.\.) [^\n]*\z~m',
            ),
            new ServerLanguage(
                new CtagsLanguage('rust', ['.rs'], generated: '~(?:^|/)target/~'),
                ['rust-analyzer'],
                [
                    // It would run code of the project, and leave a `target` directory in it.
                    'checkOnSave' => false,
                    'cargo' => ['buildScripts' => ['enable' => false]],
                    'procMacro' => ['enable' => false],
                    'cachePriming' => ['enable' => false],
                ],
                true,
                '~\Amain\z~',
                '~\A(?:_|as|async|await|break|const|continue|crate|dyn|else|enum|extern|false|fn|for|gen|if|impl|in|let|loop|match|mod|move|mut|pub|ref|return|self|Self|static|struct|super|trait|true|try|type|unsafe|use|where|while|abstract|become|box|do|final|macro|override|priv|typeof|unsized|virtual|yield)\z~',
                '~//[^\n]*|(/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?1))*+\*/)|r(#*)".*?"\2|"(?:[^"\\\\]|\\\\.)*+"|\'(?:[\x20-\x7E]|[\x80-\xFF]{2,4}|\\\\[^\n]{1,9}?)\'~s',
                // For the linker.
                '~(?:\b(?:no_mangle|export_name)\b[^;{}]*|\bextern\s*(?:"[^"]*")?\s*\{[^}]*)\z~',
                // `#[serde(default = "total")]`
                quoted: '~#\[[^\]]*\b(?:default|\w*with|skip_\w*if|getter|function|\w*fn)\s*=\s*"(?:\w+::)*\z~',
            ),
            new CtagsLanguage('java', ['.java'], generated: self::BUILD_OF_THE_JVM),
            new CtagsLanguage('kotlin', ['.kt', '.kts'], generated: self::BUILD_OF_THE_JVM),
        ]);
    }

    /** These and the languages of a project, which replace one of the same name. */
    public function with(Language ...$own): self
    {
        foreach ($own as $language) {
            if ($language->name() === PhpLanguage::NAME) {
                throw new InvalidArgumentException('agent-map reads PHP itself; it cannot be replaced.');
            }
        }

        return self::from([...$this->all(), ...array_values($own)]);
    }

    /** @param list<string> $names */
    public function only(array $names): self
    {
        $supported = ' Supported: ' . implode(', ', $this->names()) . '.';
        $unknown = array_diff($names, $this->names());
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown language: ' . implode(', ', $unknown) . '.' . $supported);
        }
        $chosen = array_intersect_key($this->languages, array_flip($names));
        if ($chosen === []) {
            throw new InvalidArgumentException('At least one language is required.' . $supported);
        }
        $claimed = [];
        foreach ($chosen as $name => $language) {
            foreach ($language->suffixes() as $suffix) {
                foreach ($claimed as $other => $by) {
                    if ($by !== $name && (str_ends_with($suffix, $other) || str_ends_with($other, $suffix))) {
                        throw new InvalidArgumentException('Both ' . $by . ' and ' . $name . ' would read the files that end with ' . $suffix . '.');
                    }
                }
                $claimed[$suffix] = $name;
            }
        }

        return new self($chosen);
    }

    /**
     * The languages that the backend of a map names, also those that only its project knows; PHP for a backend that names
     * none, such as that of a very old map.
     *
     * @return non-empty-list<string>
     */
    public static function namesOfBackend(string $backend): array
    {
        $names = [];
        foreach (self::known()->languages as $name => $language) {
            $names[$language->backend()] = $name;
        }
        $found = [];
        foreach (explode('+', $backend) as $part) {
            $name = $names[$part] ?? CtagsLanguage::nameOf($part);
            if ($name !== null) {
                $found[] = $name;
            }
        }

        return $found === [] ? [PhpLanguage::NAME] : $found;
    }

    /**
     * The option that builds a map with these languages again, with a space before it; empty for PHP alone.
     *
     * @param list<string> $names
     */
    public static function option(array $names): string
    {
        return $names === [PhpLanguage::NAME] ? '' : ' --languages=' . implode(',', $names);
    }

    public static function php(): self
    {
        return self::from([new PhpLanguage()]);
    }

    /** @param non-empty-list<Language> $languages */
    public static function from(array $languages): self
    {
        $named = [];
        foreach ($languages as $language) {
            $named[$language->name()] = $language;
        }

        return new self($named);
    }

    /** @return non-empty-list<string> */
    public function names(): array
    {
        return array_keys($this->languages);
    }

    /** @return non-empty-list<Language> */
    public function all(): array
    {
        return array_values($this->languages);
    }

    /** @return non-empty-list<string> ends of file names */
    public function suffixes(): array
    {
        return array_merge(...array_map(static fn (Language $language): array => $language->suffixes(), $this->all()));
    }

    public function has(string $name): bool
    {
        return isset($this->languages[$name]);
    }

    public function named(string $name): ?Language
    {
        return $this->languages[$name] ?? null;
    }

    public function isPhpOnly(): bool
    {
        return $this->names() === [PhpLanguage::NAME];
    }

    /** The language that reads the file, or null when none of these does. */
    public function ofPath(string $path): ?Language
    {
        foreach ($this->languages as $language) {
            foreach ($language->suffixes() as $suffix) {
                if (str_ends_with($path, $suffix)) {
                    return $language->reads($path) ? $language : null;
                }
            }
        }

        return null;
    }

    public function backend(): string
    {
        return implode('+', array_map(static fn (Language $language): string => $language->backend(), $this->all()));
    }
}
