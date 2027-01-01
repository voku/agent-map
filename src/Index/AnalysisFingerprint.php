<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use voku\AgentMap\Build\PhpStanInstallation;

final readonly class AnalysisFingerprint
{
    public string $phpStanReference;

    /** See BuilderDigest; 'unknown' for a map of an agent-map that did not record it. */
    public string $builderDigest;

    /** @param array<string, string> $toolVersions the tools that read the files of a language, by language, as far as they say it */
    public function __construct(
        public string $phpStanVersion,
        public string $phpStanConfigSha256,
        public string $composerLockSha256,
        public string $sourceDigest,
        ?string $phpStanReference = null,
        public ?SemanticScope $semanticScope = null,
        public array $toolVersions = [],
        public ?string $phpStanConfigPath = null,
        ?string $builderDigest = null,
    ) {
        $this->phpStanReference = $phpStanReference ?? self::runtimePhpStanReference($phpStanVersion);
        $this->builderDigest = $builderDigest ?? BuilderDigest::current();
    }

    public function withSemanticScope(SemanticScope $scope): self
    {
        return new self(
            $this->phpStanVersion,
            $this->phpStanConfigSha256,
            $this->composerLockSha256,
            $this->sourceDigest,
            $this->phpStanReference,
            $scope,
            $this->toolVersions,
            $this->phpStanConfigPath,
            $this->builderDigest,
        );
    }

    /**
     * @return array{phpstan_version: string, phpstan_reference: string, phpstan_config_sha256: string, composer_lock_sha256: string, source_digest: string, builder_digest: string, semantic_scope?: array{paths: list<string>, excludes: list<string>, scan_directories: list<string>, identity_sha256: string}, tool_versions?: array<string, string>, phpstan_config_path?: string}
     */
    public function toArray(): array
    {
        $data = [
            'phpstan_version' => $this->phpStanVersion,
            'phpstan_reference' => $this->phpStanReference,
            'phpstan_config_sha256' => $this->phpStanConfigSha256,
            'composer_lock_sha256' => $this->composerLockSha256,
            'source_digest' => $this->sourceDigest,
            'builder_digest' => $this->builderDigest,
        ];
        if ($this->semanticScope !== null) {
            $data['semantic_scope'] = $this->semanticScope->toArray();
        }
        // Absent without one, so a PHP-only fingerprint keeps its exact shape.
        if ($this->toolVersions !== []) {
            $data['tool_versions'] = $this->toolVersions;
        }
        // The project-relative file an explicit PHPStan build selected. It tells a caller which
        // configuration to select again; it is never executed on its own. Absent for default and
        // structural builds, so their fingerprints keep their exact shape.
        if ($this->phpStanConfigPath !== null) {
            $data['phpstan_config_path'] = $this->phpStanConfigPath;
        }

        return $data;
    }

    /**
     * @param array{phpstan_version?: mixed, phpstan_reference?: mixed, phpstan_config_sha256?: mixed, phpstan_config_path?: mixed, composer_lock_sha256?: mixed, source_digest?: mixed, builder_digest?: mixed, semantic_scope?: mixed, tool_versions?: mixed} $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            phpStanVersion: (string) ($data['phpstan_version'] ?? ''),
            phpStanConfigSha256: (string) ($data['phpstan_config_sha256'] ?? ''),
            composerLockSha256: (string) ($data['composer_lock_sha256'] ?? ''),
            sourceDigest: (string) ($data['source_digest'] ?? ''),
            phpStanReference: array_key_exists('phpstan_reference', $data)
                ? (string) $data['phpstan_reference']
                : 'unknown',
            semanticScope: is_array($data['semantic_scope'] ?? null)
                ? SemanticScope::fromArray($data['semantic_scope'])
                : null,
            toolVersions: array_filter(
                is_array($data['tool_versions'] ?? null) ? $data['tool_versions'] : [],
                static fn (mixed $version, int|string $language): bool => is_string($version) && is_string($language),
                ARRAY_FILTER_USE_BOTH,
            ),
            phpStanConfigPath: self::projectRelativePath($data['phpstan_config_path'] ?? null),
            builderDigest: is_string($data['builder_digest'] ?? null) ? $data['builder_digest'] : 'unknown',
        );
    }

    /**
     * An index is project data. A recorded configuration path that is not a plain path inside the
     * project is not evidence of what was selected, so it reads as unrecorded.
     */
    private static function projectRelativePath(mixed $path): ?string
    {
        if (!is_string($path) || $path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }
        $normalized = str_replace('\\', '/', $path);
        if (str_starts_with($normalized, '/') || preg_match('~^[A-Za-z]:~', $normalized) === 1
            || in_array('..', explode('/', $normalized), true)) {
            return null;
        }

        return $path;
    }

    private static function runtimePhpStanReference(string $phpStanVersion): string
    {
        if ($phpStanVersion === 'none') {
            return 'none';
        }
        return PhpStanInstallation::locate()['reference'] ?? 'unknown';
    }
}
