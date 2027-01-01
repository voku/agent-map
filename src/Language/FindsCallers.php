<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;

/**
 * A language with a tool that knows who uses a declaration. The map holds no such relations for a language other than PHP,
 * so the tool is asked when somebody asks, for the files as they are now.
 */
interface FindsCallers
{
    /**
     * Every use of a declaration in this project.
     *
     * A tool that only knows which declaration uses it gives the `name` of that one, with the namespace of its file and a
     * dot before it, and the place of that declaration. Otherwise `name` is null and the place is that of the use.
     *
     * @param string $name as the map has it: `total`, or `Cart::total` for a member
     *
     * @return list<array{file: string, line: int, kind: ?string, name: ?string}>
     *
     * @throws RuntimeException with the reason when the tool is missing or gives no whole answer: never an empty list instead
     */
    public function callersOf(AgentMapIndex $index, FileEntry $file, string $name): array;
}
