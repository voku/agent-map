<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use RuntimeException;
use voku\AgentMap\Extract\PhpStringLiteral;

/**
 * The JSON of commands that print source text. JSON holds only UTF-8, and a consumer may use the text for an edit or a
 * hash, so other bytes are refused instead of replaced.
 */
final readonly class JsonOutput
{
    /**
     * @param array<string, mixed> $payload
     * @param string $byteFormat the format of the command that prints the bytes unchanged
     */
    public static function encode(array $payload, string $byteFormat = 'toon'): string
    {
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            return $json . "\n";
        }

        $reason = json_last_error_msg();
        $invalid = PhpStringLiteral::firstInvalid($payload);
        if ($invalid === null) {
            throw new RuntimeException('Unable to print JSON: ' . $reason);
        }

        throw new RuntimeException(
            'Unable to print JSON: '
            . ($invalid['file'] === null ? PhpStringLiteral::escaped($invalid['text']) : 'the text for ' . $invalid['file'])
            . ' is not valid UTF-8. Use --format=' . $byteFormat . ', which prints the bytes unchanged, or convert the text to UTF-8.',
        );
    }
}
