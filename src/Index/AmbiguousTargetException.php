<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use RuntimeException;

/** Multiple declarations match the supplied target. */
final class AmbiguousTargetException extends RuntimeException
{
}
