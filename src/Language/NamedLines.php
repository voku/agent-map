<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

/** For a language without a reader of its own: the nearest line with the name in it. It can be a use of the name. */
final readonly class NamedLines implements DeclarationLines
{
    public function __construct(private string $source)
    {
    }

    public function line(string $kind, string $name, int $near): ?int
    {
        $dot = strrpos($name, '.');
        $word = $dot === false ? $name : substr($name, $dot + 1);
        $found = null;
        foreach (preg_grep('~(?<![\w$])' . preg_quote($word, '~') . '(?![\w$])~', explode("\n", $this->source)) ?: [] as $index => $_) {
            if ($found === null || abs($index + 1 - $near) < abs($found - $near)) {
                $found = $index + 1;
            }
        }

        return $found;
    }

    public function memberLine(string $ownerKind, string $owner, int $ownerNear, string $name, int $near): ?int
    {
        return $this->line('method', $name, $near);
    }
}
