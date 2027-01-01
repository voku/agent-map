<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use RuntimeException;
use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\IO\SourceLanguage;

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

    /** @var array<string, ScriptDeclarations|array<string, int>|null> of a file that is not PHP, for Blood the lines by id; null when the map read the same text */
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
     * nearest line that declares the name, for a method in its class or interface.
     *
     * @return ?Target null when the current text does not declare the name
     */
    public function near(string $id, string $name, string $file, int $line): ?array
    {
        if (!array_key_exists($file, $this->changed)) {
            $source = $this->source($file) ?? '';
            $this->changed[$file] = $this->index?->file($file)?->sha256 === 'sha256:' . hash('sha256', $source) ? null : match (SourceLanguage::ofPath($file)) {
                SourceLanguage::BLOOD => $this->bloodLines($source, $file),
                default => new ScriptDeclarations($source),
            };
        }
        $changed = $this->changed[$file];
        if ($changed === null) {
            return ['id' => $id, 'file' => $file, 'line' => $line];
        }
        if (is_array($changed)) {
            return isset($changed[$id]) ? ['id' => $id, 'file' => $file, 'line' => $changed[$id]] : null;
        }

        [$kind, $identity] = explode(':', $id, 2);
        $now = $kind === 'method' ? null : $changed->line($kind, $name, $line);
        foreach ($kind === 'method' ? $this->index?->file($file)->symbols ?? [] : [] as $owner) {
            if (str_starts_with($identity, $owner->fqn . '::')) {
                $now ??= $changed->memberLine($owner->kind, $owner->name, $owner->lineStart, $name, $line);
            }
        }

        return $now === null ? null : ['id' => $id, 'file' => $file, 'line' => $now];
    }

    /** @return array<string, int> nothing while a bracket or a string of the text is not closed */
    private function bloodLines(string $source, string $file): array
    {
        try {
            $symbols = BloodSymbolExtractor::symbols($source, $file);
        } catch (RuntimeException) {
            return [];
        }

        return array_combine(
            array_map(static fn (SymbolEntry $symbol): string => $symbol->id(), $symbols),
            array_map(static fn (SymbolEntry $symbol): int => $symbol->lineStart, $symbols),
        );
    }

    /** What the declaration is in the current text, for example `enum_case` for the id of a `class_constant`. */
    public function kind(string $id): ?string
    {
        return $this->declaration($id)['kind'] ?? null;
    }

    /** How many files were parsed so far, which is what makes a lookup slow. */
    public function parsed(): int
    {
        return count($this->names) + count(array_filter($this->changed, is_array(...)));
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
