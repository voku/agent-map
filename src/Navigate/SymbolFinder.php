<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use InvalidArgumentException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\IO\FilesystemPath;

/**
 * Finds a declaration by its name while somebody types it: `UserService`, a part of it, its capitals `US`, or
 * `UserService::find` for a member.
 *
 * Names come from the map, lines from the current text. A name that text no longer has is left out.
 */
final readonly class SymbolFinder
{
    private DeclarationLocator $locator;

    /** @param ?AgentMapIndex $index null when the project has no map */
    public function __construct(string $root, private ?AgentMapIndex $index)
    {
        $real = realpath($root);
        if ($real === false) {
            throw new InvalidArgumentException('The project root does not exist: ' . $root);
        }
        $this->locator = new DeclarationLocator(FilesystemPath::normalize($real), $index);
    }

    public function find(string $query, int $limit = 20): SymbolMatches
    {
        $query = trim($query);
        $parts = preg_split('~::|->~', (string) preg_replace('~\(.*\z~s', '', $query), 2);
        $parts = array_map(static fn (string $part): string => ltrim(trim($part), '\\$'), $parts === false ? [$query] : $parts);
        if (implode('', $parts) === '') {
            throw new InvalidArgumentException('Type a part of a name to look for.');
        }
        if ($this->index === null) {
            return new SymbolMatches($query, 'no_map', [], 0);
        }

        $declarations = $this->declarations($this->index);
        $order = [];
        foreach ($declarations as $id => $declared) {
            $rank = count($parts) === 1 ? $this->rank($id, $declared, $parts[0]) : $this->memberRank($declared, $parts[0], $parts[1]);
            if ($rank !== null) {
                // Of names that fit equally well, a type before a member and a short one before a long one.
                $order[$id] = [$rank, $declared['owner'] === null ? 0 : 1, strlen($declared['name']), $id];
            }
        }
        asort($order);

        $symbols = [];
        $looked = 0;
        foreach ($order as $id => $_) {
            if (count($symbols) >= $limit) {
                break;
            }
            ++$looked;
            $target = $this->locator->locate($id);
            if ($target !== null) {
                $symbols[] = ['id' => $id, ...$declarations[$id], 'file' => $target['file'], 'line' => $target['line']];
            }
        }
        $builder = $this->index->fingerprint?->builderDigest;
        $reason = match (true) {
            $builder !== null && $builder !== BuilderDigest::current() => 'map_of_other_builder',
            str_ends_with($this->index->backend, '+structural-only') => 'structural_only_map',
            default => null,
        };

        return new SymbolMatches($query, $reason, $symbols, count($order) - $looked);
    }

    /** @return array<string, array{kind: string, name: string, owner: ?string}> by symbol id */
    private function declarations(AgentMapIndex $index): array
    {
        $declarations = [];
        foreach ($index->relations as $relation) {
            if ($relation->kind !== 'defines' && !str_starts_with($relation->kind, 'declares_')) {
                continue;
            }
            foreach ($relation->targetIds as $id) {
                [$kind, $identity] = [...explode(':', $id, 2), ''];
                $member = strpos($identity, '::');
                $declarations[$id] = [
                    'kind' => $kind,
                    'name' => $member === false ? $this->shortName($identity) : ltrim(substr($identity, $member + 2), '$'),
                    'owner' => $member === false ? null : substr($identity, 0, $member),
                ];
            }
        }

        return $declarations;
    }

    /** @param array{kind: string, name: string, owner: ?string} $declared */
    private function rank(string $id, array $declared, string $term): ?int
    {
        if (!str_contains($term, '\\')) {
            return $this->fit($declared['name'], $term);
        }

        // A term with a namespace means a type or a function, as in a `use` line.
        return $declared['owner'] === null && stripos($id, $term) !== false ? $this->fit($declared['name'], $this->shortName($term)) : null;
    }

    /** @param array{kind: string, name: string, owner: ?string} $declared */
    private function memberRank(array $declared, string $owner, string $member): ?int
    {
        if ($declared['owner'] === null) {
            return null;
        }
        $ownerFit = $owner === '' ? 0 : $this->fit($this->shortName($declared['owner']), $this->shortName($owner));
        $memberFit = $member === '' ? 0 : $this->fit($declared['name'], $member);

        return $ownerFit === null || $memberFit === null ? null : $ownerFit * 10 + $memberFit;
    }

    /** @return ?int 0 for the name itself, more the worse it fits, null when it does not */
    private function fit(string $name, string $term): ?int
    {
        return match (true) {
            $name === $term => 0,
            strcasecmp($name, $term) === 0 => 1,
            str_starts_with($name, $term) => 2,
            preg_match($this->capitals($term), $name) === 1 => 3,
            stripos($name, $term) === 0 => 4,
            stripos($name, $term) !== false => 5,
            default => null,
        };
    }

    /** `UsSe`, `usSe` and `US` fit `UserService`: every capital starts a word of the name, in this order. */
    private function capitals(string $term): string
    {
        $words = preg_split('~(?=[A-Z])~', $term, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || count($words) < 2) {
            return '~(?!)~';
        }
        $quoted = array_map(static fn (string $word): string => preg_quote($word, '~'), $words);
        if (!ctype_upper($words[0][0])) {
            $quoted[0] = '(?i:' . $quoted[0] . ')';
        }

        return '~\A' . implode('.*?', $quoted) . '~';
    }

    private function shortName(string $name): string
    {
        $separator = strrpos($name, '\\');

        return $separator === false ? $name : substr($name, $separator + 1);
    }
}
