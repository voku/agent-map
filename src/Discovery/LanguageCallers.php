<?php

declare(strict_types=1);

namespace voku\AgentMap\Discovery;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Inspect\ScopeTarget;
use voku\AgentMap\Language\FindsCallers;
use voku\AgentMap\Language\Language;

/** Who uses a declaration in a language that PHPStan does not read: what the tool of the language says, in the names of the map. */
final readonly class LanguageCallers
{
    /**
     * @return list<RelationEntry>
     *
     * @throws RuntimeException when the tool gives no whole answer
     */
    public static function of(AgentMapIndex $index, FindsCallers&Language $language, FileEntry $file, ScopeTarget $target): array
    {
        $id = $target->sourceId ?? $target->label;
        $relations = [];
        foreach ($language->callersOf($index, $file, substr($target->label, strlen($file->path) + 1)) as $caller) {
            $in = $index->file($caller['file']);
            [$source, $start, $end] = $caller['name'] === null
                ? [$in === null ? 'file:' . $caller['file'] : self::around($in, $caller['line']), $caller['line'], $caller['line']]
                : self::named($in, $caller['file'], $caller['line'], $caller['kind'] ?? 'function', $caller['name']);
            $relations[] = RelationEntry::create($source, 'uses', [$id], $caller['file'], $start, $end, $language->name());
        }

        return $relations;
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
