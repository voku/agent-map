<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;

/**
 * A language with a tool that knows who uses a declaration. The map holds no such relations for a language other than PHP,
 * so the tool is asked when somebody asks, for the files as they are now.
 */
interface FindsCallers
{
    /**
     * Every declaration of the project that uses the one of this name, each once.
     *
     * @param string $namespace as the map has it for the file
     *
     * @return list<array{kind: string, name: string, file: string, line: int}> `name` with the namespace of its file and a dot before it
     *
     * @throws RuntimeException with the reason when the tool is missing or gives no whole answer: never an empty list instead
     */
    public function callersOf(string $root, string $namespace, string $name): array;
}
