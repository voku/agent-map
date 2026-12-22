<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use Closure;
use PDOStatement;

/**
 * Runs a callback right before a query reads the recorded map snapshot.
 *
 * That is the moment at which a refresh could commit between a query's rows and its snapshot marker.
 */
final class BeforeSnapshotReadStatement extends PDOStatement
{
    /** @param Closure(): void $callback */
    protected function __construct(private readonly Closure $callback)
    {
    }

    /** @param array<int|string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        if (str_contains($this->queryString, 'search_meta')) {
            ($this->callback)();
        }

        return parent::execute($params);
    }
}
