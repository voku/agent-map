<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;

/** A language whose own tool can rename a function. It says where; no file of the project is changed. */
interface RenamesFunctions
{
    public function renameFunction(AgentMapIndex $index, FileEntry $file, SymbolEntry $function, string $newName): FunctionRename;

    /** Whether the language can have a function of this name. Its tool still looks whether the name is free. */
    public function isFunctionName(string $name): bool;

    /** @return list<int> the bytes of a source at which the name stands in a comment or a string */
    public function mentions(string $source, string $name): array;
}
