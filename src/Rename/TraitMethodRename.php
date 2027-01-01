<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\NodeFinder;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\ResolvedMethod;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * What a method of a trait adds to a rename. The map has an `overrides` relation from it to the method of an interface or a
 * parent class that it stands for. It has none between it and the method of a class that hides it, or the one of another
 * trait or class that an object can have instead.
 */
final readonly class TraitMethodRename
{
    /** @var array<string, list<string>> */
    private array $above;

    /** @var array<string, list<string>> */
    private array $below;

    public function __construct(private AgentMapIndex $map)
    {
        $above = $below = [];
        foreach ($map->relations as $relation) {
            if (in_array($relation->kind, ['extends', 'implements', 'uses_trait'], true)) {
                foreach ($relation->targetIds as $targetId) {
                    $above[$relation->sourceId][] = $targetId;
                    $below[$targetId][] = $relation->sourceId;
                }
            }
        }
        $this->above = $above;
        $this->below = $below;
    }

    /**
     * The methods that have to go with the family: no type may end up with some of its declarations under the old name and
     * some under the new one. Empty where no trait is involved, since the `overrides` relations say it all there.
     *
     * @param array<string, ResolvedMethod> $family
     * @param array<string, true> $owners ids of the types that declare the family, anonymous classes included
     * @param array<string, true> $related ids of the types that share an object with the family
     * @return array<string, ResolvedMethod>
     */
    public function missing(array $family, array $owners, array $related, string $name): array
    {
        $traits = array_filter(array_keys($related), fn (string $id): bool => str_starts_with($id, 'trait:') && $this->declared($id, $name) !== null);
        if ($traits === []) {
            return [];
        }
        $missing = [];
        foreach (array_keys($this->follow($owners, $this->below)) as $typeId) {
            foreach (array_keys($this->follow([$typeId => true], $this->above)) as $aboveId) {
                $method = $this->declared($aboveId, $name);
                if ($method !== null && !isset($family[$method->id])) {
                    $missing[$method->id] = $method;
                }
            }
        }

        return $missing;
    }

    /**
     * @param array<string, ResolvedMethod> $family
     * @param array<string, true> $anonymousOwners ids of the anonymous classes that belong to the family
     * @param array<string, true> $related ids of the types that share an object with the family
     * @return list<string>
     */
    public function blockers(array $family, array $anonymousOwners, array $related, string $originalName, string $replacementName): array
    {
        if (array_filter($family, static fn (ResolvedMethod $method): bool => $method->owner->kind === 'trait') === []) {
            return [];
        }

        $blockers = $files = [];
        foreach (array_keys($related) as $id) {
            $resolved = $this->map->symbolById($id);
            if ($resolved === null) {
                continue;
            }
            $files[$resolved['file']->path][$id] = $resolved['symbol'];
            // A class with the new name hides the method that its trait brings.
            $taken = $this->declared($id, $replacementName);
            if ($taken !== null) {
                $blockers[] = sprintf('Replacement name would collide with related method %s.', $taken->id);
            }
        }
        ksort($files, SORT_STRING);
        foreach ($files as $path => $types) {
            $source = $this->source($path);
            $anonymous = [];
            $named = [];
            foreach ($types as $id => $symbol) {
                if (str_starts_with($id, 'class:AnonymousClass')) {
                    $lines = $symbol->lineStart . '-' . $symbol->lineEnd;
                    // Several can stand on the same lines. One that is not in the rename counts for all.
                    $anonymous[$lines] = isset($anonymousOwners[$id]) && ($anonymous[$lines] ?? true);
                } else {
                    $named[strtolower($symbol->fqn)] = true;
                }
            }
            // To parse takes long, so only a file that can have one of the two is parsed.
            if ((stripos($source, $originalName) === false && stripos($source, $replacementName) === false)
                || ($anonymous === [] && preg_match('/\buse\b(?:[^;{(\/#]++|' . MethodRenameRelatives::COMMENT . ')*+\{/i', $source) === 0)) {
                continue;
            }
            foreach ((new NodeFinder())->findInstanceOf(PhpCodeParser::getAstFromString($source), ClassLike::class) as $class) {
                $lines = $class->getStartLine() . '-' . $class->getEndLine();
                if ($class->name === null ? !isset($anonymous[$lines]) : !isset($named[strtolower($class->namespacedName?->toString() ?? '')])) {
                    continue;
                }
                foreach ([$originalName, $replacementName] as $name) {
                    if ($this->adapts($class, $name)) {
                        $blockers[] = sprintf('A `use ... { }` at %s:%d names %s, and the rename does not change it.', $path, $class->getStartLine(), $name);
                    }
                }
                if ($class->name === null && !$anonymous[$lines] && $class->getMethod($originalName) !== null) {
                    $blockers[] = sprintf('The anonymous class at %s:%d has its own %s, which is not in the rename.', $path, $class->getStartLine(), $originalName);
                }
            }
        }

        return array_values(array_unique($blockers));
    }

    private function adapts(ClassLike $class, string $name): bool
    {
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation->method->toLowerString() === strtolower($name)
                    || ($adaptation instanceof Alias && $adaptation->newName?->toLowerString() === strtolower($name))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function declared(string $typeId, string $name): ?ResolvedMethod
    {
        $symbol = $this->map->symbolById($typeId)['symbol'] ?? null;
        if ($symbol === null) {
            return null;
        }
        foreach ($symbol->methods as $method) {
            if (strcasecmp($method->name, $name) === 0) {
                return $this->map->resolvedMethodById($symbol->methodId($method));
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $types
     * @param array<string, list<string>> $edges
     * @return array<string, true> the types and all that the edges lead to
     */
    private function follow(array $types, array $edges): array
    {
        $queue = array_keys($types);
        while ($queue !== []) {
            foreach ($edges[array_pop($queue)] ?? [] as $next) {
                if (!isset($types[$next])) {
                    $types[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return $types;
    }

    private function source(string $path): string
    {
        $source = file_get_contents(rtrim(FilesystemPath::normalize($this->map->root), '/') . '/' . $path);

        return $source === false ? throw new RuntimeException('Cannot read indexed file: ' . $path) : $source;
    }
}
