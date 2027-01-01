<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;

/** A language whose own tool can rename a function. It says where; no file of the project is changed. */
interface RenamesFunctions
{
    /** @param string $root the project root, which the path of the file is relative to */
    public function renameFunction(string $root, FileEntry $file, SymbolEntry $function, string $newName): FunctionRename;

    /** @return list<int> the bytes of a source at which the name stands in a comment or a string */
    public function mentions(string $source, string $name): array;
}
