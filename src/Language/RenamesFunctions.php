<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;

/** A language in which a function can get another name. It says where that is to be written; no file of the project is changed. */
interface RenamesFunctions
{
    public function renameFunction(AgentMapIndex $index, Declaration $function, string $newName): FunctionRename;

    /** Whether the language can have a function of this name. Whether the name is free is what `renameFunction` finds out. */
    public function isFunctionName(string $name): bool;

    /** Whether both mean the same function. Most languages tell `total` from `Total`; PHP does not. */
    public function isSameName(string $one, string $other): bool;

    /** @return list<int> the bytes of a source at which the name stands in a comment or a string */
    public function mentions(string $source, string $name): array;
}
