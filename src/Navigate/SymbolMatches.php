<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

/**
 * Declarations whose name fits what somebody typed, best first.
 *
 * @phpstan-type Symbol array{id: string, kind: string, name: string, owner: ?string, file: string, line: int}
 */
final readonly class SymbolMatches
{
    public const SCHEMA_VERSION = '1.0';

    /**
     * @param ?string $reason why the answer is partial, null when it is complete
     * @param list<Symbol> $symbols
     * @param int $omitted further names of the map that fit; they were not looked up in the current text, so some may be gone
     */
    public function __construct(
        public string $query,
        public ?string $reason,
        public array $symbols,
        public int $omitted,
    ) {
    }

    /** @return array{type: string, schema_version: string, query: string, status: string, reason: ?string, symbols: list<Symbol>, symbols_omitted: int} */
    public function toArray(): array
    {
        return [
            'type' => 'symbol_matches',
            'schema_version' => self::SCHEMA_VERSION,
            'query' => $this->query,
            'status' => $this->reason === null ? FileLinks::STATUS_COMPLETE : FileLinks::STATUS_PARTIAL,
            'reason' => $this->reason,
            'symbols' => $this->symbols,
            'symbols_omitted' => $this->omitted,
        ];
    }
}
