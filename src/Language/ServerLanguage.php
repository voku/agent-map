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
    private const string LINES_OF_A_COMMENT = '~^[ \t]*(?:\#(?!\w)|//|/\*|\*[\s/])[^\n]*~m';

    /**
     * @param non-empty-list<string> $server the program and its arguments, which make it talk on its pipes
     * @param array<string, mixed> $options what the server gets at its start
     * @param bool $findsRelatedMethods whether the server renames or refuses a method together with those that it stands for,
     *                                  such as the one of an interface
     * @param ?string $called   regular expression for the names that the language or its tools call by themselves, a method
     *                          with a dot before it
     * @param ?string $reserved regular expression for the names that no function can have, or that do not mean the same everywhere
     * @param string $text      regular expression for comments and strings, in which a name is no code. What its group
     *                          `holds_code` matches has code in `{}`
     * @param ?string $named    regular expression for what stands before the name of a function that something else finds by it
     * @param ?string $follows  regular expression for functions whose name has to follow that of another: `%1$s` is its name,
     *                          and `%2$s` the type of a method
     * @param ?string $quoted   regular expression for what stands before a name in a string that means the function
     */
    public function __construct(
        private Language $language,
        private array $server,
        private array $options = [],
        public bool $findsRelatedMethods = false,
        public ?string $called = null,
        private ?string $reserved = null,
        private string $text = self::LINES_OF_A_COMMENT,
        public ?string $named = null,
        public ?string $follows = null,
        public ?string $quoted = null,
    ) {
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
                        $uses[] = ['file' => $path, 'line' => $server->line($path, $byte), 'kind' => null, 'name' => null];
                    }
                }
            }

            return $uses;
        });
    }

    public function isFunctionName(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1 && ($this->reserved === null || preg_match($this->reserved, $name) !== 1);
    }

    public function renameFunction(AgentMapIndex $index, FileEntry $file, SymbolEntry $function, string $newName): FunctionRename
    {
        try {
            return $this->ask($index->root, fn (LanguageServer $server): FunctionRename => (new ServerRename($this, $server, $index, $file, $function, $newName))->plan(
                self::declared($server, $file, $function->name, $function->lineStart, $function->lineEnd),
            ));
        } catch (RuntimeException $exception) {
            return FunctionRename::refused('language_server', [$exception->getMessage()]);
        }
    }

    public function mentions(string $source, string $name): array
    {
        return array_keys(array_filter($this->places($source, $name)));
    }

    /** @return array<int, bool> by the byte of the name, whether it stands in a comment or a string */
    public function places(string $source, string $name): array
    {
        if (!str_contains($source, $name) || preg_match_all('~(?<!\w)' . preg_quote($name, '~') . '(?!\w)~', $source, $names, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        if (preg_match_all($this->text, $source, $texts, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('The comments and strings could not be found: ' . preg_last_error_msg() . '.');
        }
        $places = [];
        $next = 0;
        foreach (array_column($names[0], 1) as $at) {
            while (isset($texts[0][$next]) && $texts[0][$next][1] + strlen($texts[0][$next][0]) <= $at) {
                ++$next;
            }
            $places[$at] = isset($texts[0][$next]) && $texts[0][$next][1] <= $at;
            $begin = $texts['holds_code'][$next][1] ?? -1;
            if ($begin >= 0 && $begin <= $at) {
                $before = str_replace(['{{', '}}'], '', substr($source, $begin, $at - $begin));
                $places[$at] = substr_count($before, '{') <= substr_count($before, '}');
            }
        }

        return $places;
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

    /** Without the types and the file before it. */
    public static function shortName(string $name): string
    {
        return (string) preg_replace('~^.*(?:::|[.#])~', '', $name);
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
