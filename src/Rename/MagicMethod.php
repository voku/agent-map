<?php

declare(strict_types=1);

namespace voku\AgentMap\Rename;

/** The methods that PHP calls by itself, because of their name. */
final class MagicMethod
{
    private const NAMES = [
        '__call',
        '__callstatic',
        '__clone',
        '__construct',
        '__debuginfo',
        '__destruct',
        '__get',
        '__invoke',
        '__isset',
        '__serialize',
        '__set',
        '__set_state',
        '__sleep',
        '__tostring',
        '__unserialize',
        '__unset',
        '__wakeup',
    ];

    public static function isOne(string $name): bool
    {
        return in_array(strtolower($name), self::NAMES, true);
    }
}
