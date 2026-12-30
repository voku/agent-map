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

    /** @var array<string, ?Target> */
    private array $targets = [];

    /** @param string $root normalized real path */
    public function __construct(private readonly string $root, private readonly ?AgentMapIndex $index)
    {
    }

    /** @return ?Target null when the map or the current text of its file has no such declaration */
    public function locate(string $id): ?array
    {
        if (!array_key_exists($id, $this->targets)) {
            $this->targets[$id] = $this->find($id);
        }

        return $this->targets[$id];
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

    /** @return ?Target */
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
        $declaration = $this->namesOf($symbol['file']->path)?->declarations[$key] ?? null;
        if ($declaration === null) {
            return null;
        }

        return ['id' => $kind === 'type' ? $symbol['symbol']->id() : $id, 'file' => $symbol['file']->path, 'line' => $declaration['token']['line']];
    }

    private function namesOf(string $file): ?SourceNames
    {
        if (!array_key_exists($file, $this->names)) {
            $source = PhpFileFinder::isPhpSource($file) ? $this->source($file) : null;
            try {
                $this->names[$file] = $source === null ? null : new SourceNames($source);
            } catch (RuntimeException) {
                // Somebody is editing that file. Its names come back when it is valid again.
                $this->names[$file] = null;
            }
        }

        return $this->names[$file];
    }
}
