<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

/**
 * Serves one map directory and switches to another when the relations file is opened for the nth time.
 *
 * That is what a reader sees when a build publishes between its reads.
 */
final class PublishDuringReadStream
{
    public const SCHEME = 'agent-map-publish';

    /** @var resource|null */
    public $context;

    private static string $published = '';

    private static string $next = '';

    private static int $opensUntilPublish = 0;

    /** @var resource */
    private $handle;

    public static function register(string $published, string $next, int $publishOnOpen = 1): void
    {
        self::$opensUntilPublish = $publishOnOpen;
        self::$published = $published;
        self::$next = $next;
        stream_wrapper_register(self::SCHEME, self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister(self::SCHEME);
    }

    public function stream_open(string $path, string $mode): bool
    {
        if (basename($path) === 'php-relations.json' && --self::$opensUntilPublish === 0) {
            self::$published = self::$next;
        }
        $handle = is_file(self::real($path)) ? fopen(self::real($path), $mode) : false;
        if ($handle === false) {
            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function stream_read(int $count): string
    {
        return (string) fread($this->handle, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        return is_file(self::real($path)) ? stat(self::real($path)) : false;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    private static function real(string $path): string
    {
        return self::$published . '/' . basename($path);
    }
}
