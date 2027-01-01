<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use InvalidArgumentException;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\IO\SourceLanguage;

/**
 * Finds a declaration by its name while somebody types it: `UserService`, a part of it, its capitals `US`, or
 * `UserService::find` for a member. Blood writes a dot, `Field.insert`, and a namespace in front of any name: `app.Field`.
 *
 * Names come from the map, lines from the current text. A name that text no longer has is left out.
 *
 * `full` is the name with its namespace, in TypeScript and JavaScript with its file: `src/user.ts#UserService`. Only there the
 * map's own place is needed.
 *
 * @phpstan-type Declared array{kind: string, name: string, owner: ?string, full: string, place: ?array{string, int}, namespace?: string}
 */
final readonly class SymbolFinder
{
    /** Longer than any name somebody types. */
    private const LONGEST = 200;

    /** So many files are parsed without finding the name in them. A map from before a rename could lead to thousands. */
    private const FILES_IN_VAIN = 40;

    private string $root;

    /** @param ?AgentMapIndex $index null when the project has no map */
    public function __construct(string $root, private ?AgentMapIndex $index)
    {
        $real = realpath($root);
        if ($real === false) {
            throw new InvalidArgumentException('The project root does not exist: ' . $root);
        }
        $this->root = FilesystemPath::normalize($real);
    }

    public function find(string $query, int $limit = 20): SymbolMatches
    {
        $query = trim($query);
        // `find()` is `find`, and `Name:` is on its way to `Name::`. The dot of a file name is not the last one of `a.ts#Name`.
        $parts = preg_split('~::|->|\.(?=\w*\z)~', (string) preg_replace('~\(.*\z|(?<!:):\z|-\z~s', '', $query), 2);
        $parts = array_map(static fn (string $part): string => ltrim(trim($part), '\\$'), $parts === false ? [$query] : $parts);
        if (implode('', $parts) === '') {
            throw new InvalidArgumentException('Type a part of a name to look for.');
        }
        if (strlen(implode('::', $parts)) > self::LONGEST) {
            throw new InvalidArgumentException(sprintf('No name is looked up by more than %d bytes.', self::LONGEST));
        }
        if ($this->index === null) {
            return new SymbolMatches($query, 'no_map', [], 0);
        }

        $locator = new DeclarationLocator($this->root, $this->index);
        $traits = $this->traits($this->index);
        $declarations = $this->declarations($this->index, $traits);
        $order = [];
        foreach ($declarations as $id => $declared) {
            $rank = count($parts) === 1 ? $this->rank($declared, $parts[0]) : $this->memberRank($declared, $parts[0], $parts[1]);
            if ($rank !== null) {
                // Of names that fit equally well, a type before a member and a short one before a long one.
                $order[$id] = [$rank, $declared['owner'] === null ? 0 : 1, strlen($declared['name']), $id];
            }
        }
        asort($order);

        $symbols = [];
        $looked = 0;
        $tooMany = false;
        foreach ($order as $id => $_) {
            if (count($symbols) >= $limit) {
                break;
            }
            if ($locator->parsed() - count($symbols) >= self::FILES_IN_VAIN) {
                $tooMany = true;
                break;
            }
            ++$looked;
            $declared = $declarations[$id];
            $target = null;
            // First in the traits, which are few: the classes that use one can be many. PHP lets such a class repeat the
            // property only unchanged.
            foreach ($this->traitsOf($declared, $traits) as $trait) {
                $target = $locator->locate('property:' . $trait . '::$' . $declared['name']);
                if ($target !== null) {
                    $id = $target['id'];
                    $declared['owner'] = $trait;
                    break;
                }
            }
            $target ??= $declared['place'] === null ? $locator->locate($id) : $locator->near($id, $declared['name'], ...$declared['place']);
            if ($target !== null) {
                $symbols[$id] = ['id' => $id, 'kind' => $locator->kind($id) ?? $declared['kind'], 'name' => $declared['name'], 'owner' => $declared['owner'], 'file' => $target['file'], 'line' => $target['line']];
            }
        }
        $builder = $this->index->fingerprint?->builderDigest;
        $reason = match (true) {
            $this->index->files === [] => 'empty_map',
            $tooMany => 'too_many_files',
            $builder !== null && $builder !== BuilderDigest::current() => 'map_of_other_builder',
            // Only PHP has more to offer than this.
            str_ends_with($this->index->backend, '+structural-only') && in_array(SourceLanguage::PHP, AgentMapBuilder::languagesForBackend($this->index->backend), true) => 'structural_only_map',
            default => null,
        };

        $omitted = 0;
        foreach (array_slice($order, $looked) as $id => $_) {
            // A property of a trait that is in the answer is not one more for every class that uses the trait.
            $ofTraits = array_map(static fn (string $trait): string => 'property:' . $trait . '::$' . $declarations[$id]['name'], $this->traitsOf($declarations[$id], $traits));
            $omitted += array_intersect($ofTraits, array_keys($symbols)) === [] ? 1 : 0;
        }

        return new SymbolMatches($query, $reason, array_values($symbols), $omitted);
    }

    /**
     * @param array<string, list<string>> $traits
     * @return array<string, Declared> by symbol id
     */
    private function declarations(AgentMapIndex $index, array $traits): array
    {
        $declarations = [];
        foreach ($index->relations as $relation) {
            if ($relation->kind !== 'defines' && !str_starts_with($relation->kind, 'declares_')) {
                continue;
            }
            foreach ($relation->targetIds as $id) {
                [$kind, $identity] = [...explode(':', $id, 2), ''];
                $member = strpos($identity, '::');
                $declared = [
                    'kind' => $kind,
                    'name' => match (true) {
                        $member === false => $this->shortName($identity),
                        // In TypeScript the `$` of a method is a part of its name.
                        $kind === 'property' => ltrim(substr($identity, $member + 2), '$'),
                        default => substr($identity, $member + 2),
                    },
                    'owner' => $member === false ? null : substr($identity, 0, $member),
                    'full' => $identity,
                    'place' => PhpFileFinder::isPhpSource($relation->file) ? null : [$relation->file, $relation->lineStart],
                ];
                if (SourceLanguage::ofPath($relation->file) === SourceLanguage::BLOOD) {
                    $declared = $this->bloodName($declared, $index->file($relation->file)->namespace ?? '');
                }
                // The name of an anonymous class stands in no file, so nothing of it can be located.
                if (preg_match('~\AAnonymousClass[0-9a-f]{32}(?:::|\z)~', $identity) !== 1) {
                    $declarations[$id] = $declared;
                }
                foreach ($this->traitsOf($declared, $traits) as $trait) {
                    $declarations['property:' . $trait . '::$' . $declared['name']] = ['owner' => $trait] + $declared;
                }
            }
        }

        return $declarations;
    }

    /**
     * In Blood `Field.insert` is one name, of a function that belongs to the type `Field`.
     *
     * @param Declared $declared
     * @return Declared
     */
    private function bloodName(array $declared, string $namespace): array
    {
        $dot = strrpos($declared['name'], '.');
        if ($dot !== false) {
            $declared['owner'] = substr($declared['full'], 0, strlen($declared['full']) - strlen($declared['name']) + $dot);
            $declared['name'] = substr($declared['name'], $dot + 1);
        }

        return ['namespace' => $namespace] + $declared;
    }

    /** @return array<string, list<string>> the traits of every type that uses some, also those of its traits */
    private function traits(AgentMapIndex $index): array
    {
        $uses = [];
        foreach ($index->files as $file) {
            foreach ($file->symbols as $symbol) {
                if ($symbol->uses !== [] && PhpFileFinder::isPhpSource($file->path)) {
                    $uses[ltrim($symbol->fqn, '\\')] = array_map(static fn (string $trait): string => ltrim($trait, '\\'), $symbol->uses);
                }
            }
        }
        $all = [];
        foreach ($uses as $type => $traits) {
            for ($i = 0; $i < count($traits); ++$i) {
                $traits = array_values(array_unique([...$traits, ...$uses[$traits[$i]] ?? []]));
            }
            $all[$type] = $traits;
        }

        return $all;
    }

    /**
     * The map gives a property of a trait to every class that uses the trait, and not to the trait.
     *
     * @param Declared $declared
     * @param array<string, list<string>> $traits
     * @return list<string> the traits that can be what declares it
     */
    private function traitsOf(array $declared, array $traits): array
    {
        return $declared['kind'] === 'property' ? $traits[$declared['owner'] ?? ''] ?? [] : [];
    }

    /** @param Declared $declared */
    private function rank(array $declared, string $term): ?int
    {
        if ($declared['owner'] === null) {
            return $this->qualifiedFit($declared['full'], $term);
        }

        // A term with a namespace or a file means a type or a function, as in a `use` line. `#run` is a private method.
        return strpbrk(substr($term, 1), '\\#') !== false || str_starts_with($term, '\\') ? null : $this->fit($declared['name'], $term);
    }

    /** @param Declared $declared */
    private function memberRank(array $declared, string $owner, string $member): ?int
    {
        if ($declared['owner'] === null) {
            $namespace = $declared['namespace'] ?? '';
            if ($owner === '' || ($namespace !== $owner && !str_ends_with($namespace, '.' . $owner))) {
                return null;
            }

            return $member === '' ? 0 : $this->fit($declared['name'], $member);
        }
        $ownerFit = $owner === '' ? 0 : $this->qualifiedFit($declared['owner'], $owner);
        $memberFit = $member === '' ? 0 : $this->fit($declared['name'], $member);

        return $ownerFit === null || $memberFit === null ? null : $ownerFit * 10 + $memberFit;
    }

    /** As `fit`, for a name with its namespace, or with its file in TypeScript. A term that has one too fits only in there. */
    private function qualifiedFit(string $name, string $term): ?int
    {
        $fit = $this->fit($this->shortName($name), $this->shortName($term));
        if ($fit === null || strpbrk($term, '\\#') === false) {
            return $fit;
        }

        return match (true) {
            $name === $term => 0,
            stripos($name, $term) !== false => max(1, $fit),
            default => null,
        };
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
        $file = strrpos($name, '#');
        $separator = $file === false ? strrpos($name, '\\') : $file;

        return $separator === false ? $name : substr($name, $separator + 1);
    }
}
