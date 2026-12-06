<?php

declare(strict_types=1);

namespace voku\AgentMap\Build;

final readonly class SemanticAnalysisResult
{
    /**
     * @param list<array<string, mixed>> $records
     * @param list<string> $findings
     */
    public function __construct(
        public array $records,
        public array $findings,
        public string $phpStanVersion,
        public string $configurationSha256,
        // The reference of the PHPStan installation that produced these records; null when the
        // analyzer does not know it, and the fingerprint then looks it up as before.
        public ?string $phpStanReference = null,
    ) {
    }
}
