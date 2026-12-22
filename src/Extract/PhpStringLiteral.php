<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

/**
 * Text that is not valid UTF-8 as a PHP literal. A map is JSON or TOON, and neither can hold such bytes.
 */
final readonly class PhpStringLiteral
{
    private const string UTF8_SEQUENCE = '[\xC2-\xDF][\x80-\xBF]'
        . '|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
        . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    private const array ESCAPES = ["\n" => '\n', "\r" => '\r', "\t" => '\t', '"' => '\"', '\\' => '\\\\', '$' => '\$'];

    public static function isUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }

    /**
     * The value in double quotes. Bytes outside UTF-8 become `\xNN`, so PHP reads the literal back as the same value.
     */
    public static function escaped(string $value): string
    {
        return '"' . self::escape($value, '\x00-\x1F"$\x5C\x7F-\xFF') . '"';
    }

    /**
     * The same quoted literal, written without bytes outside UTF-8.
     */
    public static function reescaped(string $literal): string
    {
        return $literal[0] === "'"
            ? self::escaped(strtr(substr($literal, 1, -1), ['\\\\' => '\\', "\\'" => "'"]))
            : self::escape($literal, '\x80-\xFF');
    }

    private static function escape(string $text, string $bytes): string
    {
        return (string) preg_replace_callback(
            '~(?:' . self::UTF8_SEQUENCE . ')(*SKIP)(*FAIL)|[' . $bytes . ']~',
            static fn (array $match): string => self::ESCAPES[$match[0]] ?? sprintf('\x%02X', ord($match[0])),
            $text,
        );
    }
}
