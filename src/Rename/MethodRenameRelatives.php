<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use ReflectionClass;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\IO\SourceLanguage;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * What the map does not say about the types that share an object with a rename family: the methods of an anonymous class
 * and of a class of PHP itself, the second declaration of a type, and a call that looks for the method in the class of the
 * object although the map names a private one.
 */
final readonly class MethodRenameRelatives
{
    public function __construct(private AgentMapIndex $map)
    {
    }

    /**
     * @param array<string, true> $types ids of the types that share an object with the family
     * @param array<string, true> $anonymousOwners ids of the anonymous classes that belong to the family
     * @return list<string>
     */
    public function blockers(array $types, array $anonymousOwners, string $originalName, string $replacementName): array
    {
        return [
            ...$this->builtInTypesWithTheNewName($types, $replacementName),
            ...$this->anonymousClassesWithTheNewName(array_diff_key($types, $anonymousOwners), $replacementName),
            ...$this->typesDeclaredTwice($types, $originalName, $replacementName),
            ...$this->lateCallsOfAPrivateMethod($types, $originalName),
        ];
    }

    /**
     * Whether a `dynamic` call names a method, and one that is not renamed. For `Foo::save()` the map keeps no name if `Foo`
     * has no such method, so that one is read from the source.
     */
    public function namesAnotherMethod(RelationEntry $relation, string $originalName): bool
    {
        if ($relation->memberName !== null || $relation->targetIds !== ['unresolved:calls']) {
            return $relation->memberName === null || strcasecmp($relation->memberName, $originalName) !== 0;
        }

        return preg_match('/^[\\\\\w\x80-\xff]+\s*::\s*([A-Za-z_\x80-\xff][\w\x80-\xff]*)\s*\(/', $this->call($relation), $match) === 1
            && strcasecmp($match[1], $originalName) !== 0;
    }

    /**
     * The map has no methods of `Exception` or `ArrayObject`, but PHP itself knows them. The renamed method would override
     * one of them, or PHP would refuse the class.
     *
     * @param array<string, true> $types
     * @return list<string>
     */
    private function builtInTypesWithTheNewName(array $types, string $replacementName): array
    {
        $blockers = [];
        foreach (array_keys($types) as $id) {
            $name = substr($id, (int) strpos($id, ':') + 1);
            if ($this->map->symbolById($id) !== null || (!class_exists($name, false) && !interface_exists($name, false))) {
                continue;
            }
            // Any other class that is loaded here belongs to this process and not to the project.
            $type = new ReflectionClass($name);
            if ($type->isInternal() && $type->hasMethod($replacementName)) {
                $blockers[] = sprintf('Replacement name would collide with %s::%s() of PHP.', $type->getName(), $type->getMethod($replacementName)->getName());
            }
        }

        return $blockers;
    }

    /**
     * An anonymous class that extends a class of the family has the new name already, and its method would answer the
     * renamed calls. The map has the class with its lines, and not its methods.
     *
     * @param array<string, true> $types
     * @return list<string>
     */
    private function anonymousClassesWithTheNewName(array $types, string $replacementName): array
    {
        return array_map(
            static fn (string $place): string => sprintf('Replacement name would collide with a method of the anonymous class at %s.', $place),
            $this->anonymousClassesThatDeclare($types, $replacementName),
        );
    }

    /**
     * @param array<string, true> $types
     * @return list<string> file and line of each
     */
    private function anonymousClassesThatDeclare(array $types, string $name): array
    {
        $places = [];
        foreach (array_keys($types) as $id) {
            $resolved = str_starts_with($id, 'class:AnonymousClass') ? $this->map->symbolById($id) : null;
            if ($resolved === null) {
                continue;
            }
            ['file' => $file, 'symbol' => $symbol] = $resolved;
            // To parse takes long, so only a file that has the name is parsed.
            if (stripos($this->source($file->path), $name) === false) {
                continue;
            }
            // Several classes can stand on the same lines. Any of them with the name is enough.
            foreach ($this->classes($file->path) as $class) {
                if ($class instanceof Class_ && $class->name === null
                    && $class->getStartLine() === $symbol->lineStart && $class->getEndLine() === $symbol->lineEnd
                    && $this->declares($class, $name)) {
                    $places[] = $file->path . ':' . $symbol->lineStart;
                }
            }
        }

        return $places;
    }

    /**
     * `if (...) { class Foo {} } else { class Foo {} }`: the map has one of the two declarations, so a rename would leave
     * the other one as it is.
     *
     * @param array<string, true> $types
     * @return list<string>
     */
    private function typesDeclaredTwice(array $types, string $originalName, string $replacementName): array
    {
        $names = [];
        foreach (array_keys($types) as $id) {
            $resolved = $this->map->symbolById($id);
            if ($resolved !== null && $resolved['file']->language === SourceLanguage::PHP) {
                $names[$resolved['file']->path][strtolower($resolved['symbol']->fqn)] = $resolved['symbol']->name;
            }
        }

        $blockers = [];
        foreach ($names as $path => $shortNames) {
            // Here too, only a file that seems to declare one of them twice is parsed. A comment can speak of the class.
            $source = $this->source($path);
            $twice = array_filter(
                $shortNames,
                static fn (string $name): bool => preg_match_all('/(?:^|[;{}]|\*\/|\b(?:abstract|final|readonly|php))\s*(?:class|interface|trait|enum)\s+' . preg_quote($name, '/') . '\b/im', $source) > 1,
            );
            if ($twice === []) {
                continue;
            }
            $declarations = [];
            foreach ($this->classes($path) as $class) {
                $fqn = strtolower($class->namespacedName?->toString() ?? '');
                if (isset($twice[$fqn])) {
                    $declarations[$fqn][] = $class;
                }
            }
            foreach ($declarations as $fqn => $classes) {
                $named = array_filter($classes, fn (ClassLike $class): bool => $this->declares($class, $originalName) || $this->declares($class, $replacementName));
                if (count($classes) > 1 && $named !== []) {
                    $blockers[] = sprintf('%s is declared %d times in %s, and the map has only one of the declarations.', $twice[$fqn], count($classes), $path);
                }
            }
        }

        return $blockers;
    }

    /**
     * `static::save()` and `$object::save()` take the method of the class that runs. If `save` is private, PHPStan names
     * the private one, but a child class can declare its own, and the two have no `overrides` relation.
     *
     * @param array<string, true> $types
     * @return list<string>
     */
    private function lateCallsOfAPrivateMethod(array $types, string $originalName): array
    {
        $private = [];
        $declared = 0;
        foreach (array_keys($types) as $id) {
            $symbol = $this->map->symbolById($id)['symbol'] ?? null;
            if ($symbol === null || $symbol->kind !== 'class') {
                continue;
            }
            foreach ($symbol->methods as $method) {
                if (strcasecmp($method->name, $originalName) === 0) {
                    ++$declared;
                    if ($method->visibility === 'private') {
                        $private[$symbol->methodId($method)] = true;
                    }
                }
            }
        }
        if ($private === [] || ($declared < 2 && $this->anonymousClassesThatDeclare($types, $originalName) === [])) {
            return [];
        }

        $blockers = [];
        foreach ($this->map->relations as $relation) {
            if ($relation->kind !== 'calls' || array_intersect_key($private, array_flip($relation->targetIds)) === []) {
                continue;
            }
            if (preg_match('/^(.+?)\s*::\s*' . preg_quote($originalName, '/') . '\s*\(/is', $this->call($relation), $match) === 1
                && (strcasecmp($match[1], 'static') === 0 || preg_match('/^[\\\\\w\x80-\xff]+$/', $match[1]) !== 1)) {
                $blockers[] = sprintf(
                    'Call at %s:%d-%d takes the method of the class that runs, which can be the private one or that of a child class.',
                    $relation->file,
                    $relation->lineStart,
                    $relation->lineEnd,
                );
            }
        }

        return $blockers;
    }

    /** The text of the call, empty if the map has no byte range for it. */
    private function call(RelationEntry $relation): string
    {
        return $relation->startFilePos === null || $relation->endFilePos === null
            ? ''
            : substr($this->source($relation->file), $relation->startFilePos, $relation->endFilePos - $relation->startFilePos + 1);
    }

    private function declares(ClassLike $class, string $name): bool
    {
        return $class->getMethod($name) !== null || in_array(strtolower($name), SourceNameLocator::aliasesOf($class), true);
    }

    /** @return list<ClassLike> */
    private function classes(string $path): array
    {
        return array_values((new NodeFinder())->findInstanceOf(PhpCodeParser::getAstFromString($this->source($path)), ClassLike::class));
    }

    private function source(string $path): string
    {
        $source = file_get_contents(rtrim(FilesystemPath::normalize($this->map->root), '/') . '/' . $path);
        if (!is_string($source)) {
            throw new RuntimeException('Cannot read rename source file: ' . $path);
        }

        return $source;
    }
}
