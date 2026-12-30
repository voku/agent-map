<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentMap\Discovery\CallSites;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;

/**
 * Answers "where does this name lead?" for every name of one PHP file, for a reader that jumps between files.
 *
 * Places are read from the current text, targets only from the map. A line of the map is never used for a target whose
 * file changed since: its declaration is looked up in the current text instead.
 *
 * @phpstan-import-type Declaration from FileLinks
 * @phpstan-import-type Link from FileLinks
 * @phpstan-import-type Target from FileLinks
 * @phpstan-import-type Usage from FileLinks
 */
final class FileLinkInspector
{
    private const CODE_LENGTH = 200;

    /** What a reader wants to see first about a declaration, before its plain uses. */
    private const HEIRS = ['overrides', 'implements', 'extends', 'uses_trait'];

    private readonly string $root;

    /** @var array<string, ?SourceNames> */
    private array $names = [];

    /** @var array<string, list<string>> */
    private array $lines = [];

    /** @var array<string, ?Target> */
    private array $targets = [];

    /** @param ?AgentMapIndex $index null when the project has no map */
    public function __construct(string $root, private readonly ?AgentMapIndex $index)
    {
        $real = realpath($root);
        if ($real === false) {
            throw new InvalidArgumentException('The project root does not exist: ' . $root);
        }
        $this->root = FilesystemPath::normalize($real);
    }

    /**
     * @param string $path of a PHP file, absolute or relative to the root
     * @param int $limit usages listed of one declaration
     */
    public function inspect(string $path, int $limit = 20): FileLinks
    {
        $relative = $this->relative($path);
        if (!PhpFileFinder::isPhpSource($relative)) {
            throw new InvalidArgumentException('file-links reads PHP files only: ' . $relative);
        }
        $source = $this->source($relative) ?? throw new RuntimeException('Cannot read source file: ' . $relative);
        $sha256 = 'sha256:' . hash('sha256', $source);
        $names = new SourceNames($source);
        $this->names[$relative] = $names;

        $entry = $this->index?->file($relative);
        $current = $entry !== null && hash_equals($entry->sha256, $sha256);
        $reason = match (true) {
            $this->index === null => 'no_map',
            $entry === null => 'file_not_in_map',
            !$current => 'file_changed_since_map',
            $this->index->fingerprint !== null && $this->index->fingerprint->builderDigest !== BuilderDigest::current() => 'map_of_other_builder',
            str_ends_with($this->index->backend, '+structural-only') => 'structural_only_map',
            default => null,
        };

        [$links, $outside] = $this->links($relative, $names, $current);

        return new FileLinks(
            file: $relative,
            sha256: $sha256,
            status: $reason === null ? FileLinks::STATUS_COMPLETE : FileLinks::STATUS_PARTIAL,
            reason: $reason,
            declarations: $this->declarations($names, $limit),
            links: $links,
            outside: $outside,
        );
    }

    /** @return list<Declaration> */
    private function declarations(SourceNames $names, int $limit): array
    {
        $result = [];
        foreach ($names->declarations as $identity => $declared) {
            $usages = $this->usages($declared['kind'], $identity);
            $result[] = [
                'id' => $this->id($declared['kind'], $identity),
                'kind' => $declared['kind'],
                'name' => ltrim($declared['name'], '$'),
                'owner' => $declared['owner'],
                'text' => $declared['token']['text'],
                'line' => $declared['token']['line'],
                'column' => $declared['token']['column'],
                'line_end' => $declared['line_end'],
                'usages' => array_map($this->usage(...), array_slice($usages, 0, $limit)),
                'usages_omitted' => max(0, count($usages) - $limit),
            ];
        }
        usort($result, static fn (array $left, array $right): int => [$left['line'], $left['column']] <=> [$right['line'], $right['column']]);

        return $result;
    }

    /** @return array{0: list<Link>, 1: int} */
    private function links(string $relative, SourceNames $names, bool $current): array
    {
        $found = [];
        $outside = 0;
        foreach ($names->types as $type) {
            $target = $this->target('type:' . $type['fqn']);
            if ($target === null) {
                ++$outside;
                continue;
            }
            $found[$type['token']['start']] = ['kind' => 'type', 'certain' => true, 'targets' => [$target], 'token' => $type['token']];
        }

        $relations = [];
        // The byte ranges of the map belong to the text it was built from.
        foreach ($current && $this->index !== null ? $this->index->relations : [] as $relation) {
            if ($relation->file === $relative && $relation->startFilePos !== null && $relation->endFilePos !== null) {
                $relations[$relation->kind . ':' . $relation->startFilePos . ':' . $relation->endFilePos][] = $relation;
            }
        }
        foreach ($names->uses as $use) {
            $targets = [];
            $certain = true;
            $matches = $relations[$use['kind'] . ':' . $use['start'] . ':' . $use['end']] ?? [];
            foreach ($matches as $relation) {
                $certain = $certain && $relation->resolution === 'phpstan_resolved';
                foreach ($relation->targetIds as $targetId) {
                    $target = $this->target($targetId);
                    if ($target === null) {
                        $certain = false;
                        continue;
                    }
                    $targets[$target['id']] = $target;
                }
            }
            if ($targets === []) {
                $outside += $matches === [] ? 0 : 1;
                continue;
            }
            $found[$use['token']['start']] = ['kind' => $use['kind'], 'certain' => $certain, 'targets' => array_values($targets), 'token' => $use['token']];
        }

        ksort($found);
        $links = [];
        foreach ($found as $link) {
            $links[] = [
                'text' => $link['token']['text'],
                'line' => $link['token']['line'],
                'column' => $link['token']['column'],
                'kind' => $link['kind'],
                'certain' => $link['certain'],
                'targets' => $link['targets'],
            ];
        }

        return [$links, $outside];
    }

    /** @return list<RelationEntry> one per line, heirs first */
    private function usages(string $kind, string $identity): array
    {
        if ($this->index === null) {
            return [];
        }
        $id = $this->id($kind, $identity);
        $relations = $this->index->incoming($id);
        if ($kind === 'method') {
            $relations = [...$relations, ...CallSites::of($this->index, $id)['relations']];
        }

        $places = [];
        foreach ($relations as $relation) {
            if ($relation->kind === 'defines' || str_starts_with($relation->kind, 'declares_')) {
                continue;
            }
            $place = $relation->file . "\0" . $relation->lineStart;
            $known = $places[$place] ?? null;
            if ($known === null || (!in_array($known->kind, self::HEIRS, true) && in_array($relation->kind, self::HEIRS, true))) {
                $places[$place] = $relation;
            }
        }
        $places = array_values($places);
        usort($places, static fn (RelationEntry $left, RelationEntry $right): int => [!in_array($left->kind, self::HEIRS, true), $left->file, $left->lineStart]
            <=> [!in_array($right->kind, self::HEIRS, true), $right->file, $right->lineStart]);

        return $places;
    }

    /** @return Usage */
    private function usage(RelationEntry $relation): array
    {
        $line = $relation->lineStart;
        if (in_array($relation->kind, self::HEIRS, true)) {
            // The map gives the whole declaration, which can begin with an attribute.
            $line = $this->target($relation->sourceId)['line'] ?? $line;
        }
        if (!isset($this->lines[$relation->file])) {
            $this->lines[$relation->file] = explode("\n", $this->source($relation->file) ?? '');
        }
        $code = substr(trim($this->lines[$relation->file][$line - 1] ?? ''), 0, self::CODE_LENGTH);

        return [
            'kind' => $relation->kind,
            'file' => $relation->file,
            'line' => $line,
            'source_id' => $relation->sourceId,
            // A cut can end inside a character, and old source is not always UTF-8.
            'code' => mb_check_encoding($code, 'UTF-8') ? $code : mb_scrub($code, 'UTF-8'),
        ];
    }

    /** @return ?Target null when the map or the current text of its file has no such declaration */
    private function target(string $id): ?array
    {
        if (!array_key_exists($id, $this->targets)) {
            $this->targets[$id] = $this->findTarget($id);
        }

        return $this->targets[$id];
    }

    /** @return ?Target */
    private function findTarget(string $id): ?array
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

    private function id(string $kind, string $identity): string
    {
        return ($kind === 'enum_case' ? 'class_constant' : $kind) . ':' . (str_ends_with($identity, '()') ? substr($identity, 0, -2) : $identity);
    }

    private function source(string $relative): ?string
    {
        $real = realpath($this->root . '/' . $relative);
        if ($real === false || !is_file($real) || !FilesystemPath::isWithin($this->root, FilesystemPath::normalize($real))) {
            return null;
        }
        $source = file_get_contents($real);

        return $source === false ? null : $source;
    }

    private function relative(string $path): string
    {
        $path = FilesystemPath::normalize($path);
        $real = realpath(str_starts_with($path, '/') || preg_match('~\A[A-Za-z]:/~', $path) === 1 ? $path : $this->root . '/' . $path);
        if ($real === false || !is_file($real)) {
            throw new RuntimeException('Source file does not exist: ' . $path);
        }
        $real = FilesystemPath::normalize($real);
        if (!FilesystemPath::isWithin($this->root, $real)) {
            throw new InvalidArgumentException('Source file is outside of the project root: ' . $path);
        }

        return ltrim(substr($real, strlen(rtrim($this->root, '/'))), '/');
    }
}
