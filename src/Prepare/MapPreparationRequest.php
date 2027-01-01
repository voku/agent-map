<?php

declare(strict_types=1);

namespace voku\AgentMap\Prepare;

use voku\AgentMap\Language\Languages;
use voku\AgentMap\MapArtifactPaths;

final readonly class MapPreparationRequest
{
    /**
     * @param list<string> $paths
     * @param list<string> $scanPaths
     * @param list<string> $excludes
     * @param 'auto'|'structural'|'phpstan'|'existing' $backend
     * @param 'json'|'toon' $format
     * @param ?Languages $known what a map can be of, for a project with languages of its own; null for all that agent-map
     *                          knows by itself. An existing map keeps its languages, a new one is of PHP.
     */
    public function __construct(
        public string $root,
        public string $indexPath,
        public string $outputPath,
        public string $format,
        public array $paths,
        public bool $pathsProvided,
        public array $scanPaths,
        public bool $scanPathsProvided,
        public array $excludes,
        public bool $excludesProvided,
        public string $backend,
        public ?string $phpStanConfig,
        public ?string $phpStanMemoryLimit,
        public MapArtifactPaths $artifacts,
        public bool $includeRelationsInResult = true,
        public ?Languages $known = null,
    ) {
    }
}
