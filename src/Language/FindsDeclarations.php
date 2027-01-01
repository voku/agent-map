<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

/** A language whose declarations can be found in a text that was changed after the map was built, without running a tool. */
interface FindsDeclarations
{
    public function declarationsIn(string $source): DeclarationLines;
}
