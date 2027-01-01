<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

/** Where a text declares what the map says it declares. */
interface DeclarationLines
{
    /**
     * @param string $name as in the map after the `#`
     * @return ?int the line next to `$near` that declares the name as this kind of symbol; null when none does
     */
    public function line(string $kind, string $name, int $near): ?int;

    /** The line next to `$near` that declares the method in its class or interface, which can have moved along with it. */
    public function memberLine(string $ownerKind, string $owner, int $ownerNear, string $name, int $near): ?int;
}
