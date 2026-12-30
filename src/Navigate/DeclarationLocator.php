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

    /** @param string $root normalized real path */
    public function __construct(private readonly string $root, private readonly ?AgentMapIndex $index)
    {
    }

    /** @return ?Target null when the map or the current text of its file has no such declaration */
    public function locate(string $id): ?array
    {
        return $this->declaration($id)['target'] ?? null;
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
