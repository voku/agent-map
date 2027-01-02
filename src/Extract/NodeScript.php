<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

use RuntimeException;

/** @internal One run of a script of this package (`resources/typescript`) with Node.js. */
final class NodeScript
{
    public static function run(string $script, string $input, int $timeoutSeconds, string $node = 'node'): ToolProcess
    {
        $scripts = dirname(__DIR__, 2) . '/resources/typescript';
        if (!str_contains($scripts, '://')) {
            return ToolProcess::run([$node, $scripts . '/' . $script], $input, $timeoutSeconds);
        }

        // PHP reads this package from an archive, such as the one file of agent-loop. Node.js cannot, so it gets a copy
        // in a new directory that only this user can write to.
        $copy = sys_get_temp_dir() . '/agent-map-' . bin2hex(random_bytes(16));
        $files = array_diff(scandir($scripts) ?: [], ['.', '..']);
        try {
            if (!@mkdir($copy, 0o700)) {
                throw new RuntimeException('Node.js needs a copy of its scripts, and ' . $copy . ' cannot be created.');
            }
            foreach ($files as $file) {
                $text = (string) file_get_contents($scripts . '/' . $file);
                if (@file_put_contents($copy . '/' . $file, $text) !== strlen($text)) {
                    throw new RuntimeException('Node.js needs a copy of its scripts, and ' . $copy . '/' . $file . ' cannot be written.');
                }
            }

            return ToolProcess::run([$node, $copy . '/' . $script], $input, $timeoutSeconds);
        } finally {
            foreach ($files as $file) {
                @unlink($copy . '/' . $file);
            }
            @rmdir($copy);
        }
    }
}
