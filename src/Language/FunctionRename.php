<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

/** What the tool of a language would change to rename one function. */
final readonly class FunctionRename
{
    /**
     * @param array<string, list<array{int, string}>> $places by project-relative path: the byte where the old name starts, and
     *     what takes its place, which can be more than the new name, such as the name with its namespace
     * @param list<string> $problems why the function cannot be renamed like this; then there are no places
     */
    private function __construct(public string $by, public array $places, public array $problems)
    {
    }

    /** @param array<string, list<array{int, string}>> $places */
    public static function of(string $by, array $places): self
    {
        ksort($places, SORT_STRING);

        return new self($by, $places, []);
    }

    /** @param non-empty-list<string> $problems */
    public static function refused(string $by, array $problems): self
    {
        return new self($by, [], $problems);
    }
}
