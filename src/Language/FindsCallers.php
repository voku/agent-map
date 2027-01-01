<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;

/**
 * A language that knows who uses a declaration: from the relations that the build recorded, as for PHP, or from a tool that
 * is asked when somebody asks, for the files as they are now.
 */
interface FindsCallers
{
    /** @throws RuntimeException with the reason when there is no whole answer: never an empty list instead */
    public function callersOf(AgentMapIndex $index, Declaration $declaration): CallEdges;
}
