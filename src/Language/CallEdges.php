<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\RelationEntry;

/** Who uses a declaration, or what it calls, and what is not known of that. */
final readonly class CallEdges
{
    /**
     * @param list<RelationEntry> $relations
     * @param list<RelationEntry> $unresolved        calls of this name that may reach it or something else
     * @param list<string>        $externalContracts methods outside the map through which other code can call it
     * @param ?string             $unknown           why `relations` is no answer; an empty list without it means nobody
     * @param ?string             $message           what the tool said
     */
    public function __construct(
        public array $relations = [],
        public array $unresolved = [],
        public array $externalContracts = [],
        public ?string $unknown = null,
        public ?string $message = null,
    ) {
    }

    /**
     * What a tool found, in the names of the map.
     *
     * A tool that only knows which declaration uses it gives the `name` of that one, with the namespace of its file and a
     * dot before it, and the place of that declaration. Otherwise `name` is null and the place is that of the use.
     *
     * @param list<array{file: string, line: int, kind: ?string, name: ?string}> $uses
     */
    public static function usedAt(AgentMapIndex $index, Declaration $declaration, string $language, array $uses): self
    {
        $relations = [];
        foreach ($uses as $use) {
            $in = $index->file($use['file']);
            [$source, $start, $end] = $use['name'] === null
                ? [$in === null ? 'file:' . $use['file'] : self::around($in, $use['line']), $use['line'], $use['line']]
                : self::named($in, $use['file'], $use['line'], $use['kind'] ?? 'function', $use['name']);
            $relations[] = RelationEntry::create($source, 'uses', [$declaration->id()], $use['file'], $start, $end, $language);
        }

        return new self($relations);
    }

    /** The innermost declaration of the map that holds this line, else the file. */
    private static function around(FileEntry $file, int $line): string
    {
        foreach ($file->symbols as $symbol) {
            if ($symbol->lineStart > $line || $symbol->lineEnd < $line) {
                continue;
            }
            foreach ($symbol->methods as $method) {
                if ($method->lineStart <= $line && $method->lineEnd >= $line) {
                    return $symbol->methodId($method);
                }
            }

            return $symbol->id();
        }

        return 'file:' . $file->path;
    }

    /** @return array{string, int, int} */
    private static function named(?FileEntry $file, string $path, int $line, string $kind, string $name): array
    {
        $prefix = ($file->namespace ?? '') . '.';
        $fqn = $path . '#' . (str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name);
        foreach ($file->symbols ?? [] as $symbol) {
            if ($symbol->fqn === $fqn) {
                return [$symbol->id(), $symbol->lineStart, $symbol->lineEnd];
            }
        }

        return [$kind . ':' . $fqn, $line, $line];
    }
}
