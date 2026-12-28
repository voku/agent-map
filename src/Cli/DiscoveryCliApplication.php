<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use HelgeSverre\Toon\Toon;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentMap\Discovery\ArchitectureDiscovery;
use voku\AgentMap\Discovery\ArchitectureImpactAnalyzer;
use voku\AgentMap\Discovery\ArchitectureImpactReport;
use voku\AgentMap\Discovery\ArchitectureMapReport;
use voku\AgentMap\Discovery\ArchitectureRegion;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\MapGraphIndex;
use voku\AgentMap\MapArtifactPaths;

final readonly class DiscoveryCliApplication
{
    private MapArtifactPaths $artifacts;

    public function __construct(
        private DiscoveryTextRenderer $textRenderer = new DiscoveryTextRenderer(),
        ?MapArtifactPaths $artifacts = null,
        private string $commandPrefix = 'agent-map',
    ) {
        $this->artifacts = $artifacts ?? MapArtifactPaths::forProject(getcwd() ?: '.');
    }

    /** @param list<string> $argv */
    public function supports(array $argv): bool
    {
        $command = $argv[1] ?? null;
        if (in_array($command, ['discover', 'impact'], true)) {
            return true;
        }

        return $command === 'help' && in_array($argv[2] ?? null, ['discover', 'impact'], true);
    }

    /** @param list<string> $argv */
    public function shouldAppendToGeneralHelp(array $argv): bool
    {
        return count($argv) === 2 && in_array($argv[1], ['help', '-h', '--help'], true);
    }

    public function helpOverview(): string
    {
        return "\nArchitecture discovery:\n"
            . "  discover   Infer PHP architecture regions and evidence-backed starting points\n"
            . "  impact     Trace bounded reverse impact for a method\n\n"
            . 'Run `' . $this->commandPrefix . " help <command>` for details.\n";
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            $command = $argv[1] ?? '';
            if ($command === 'help') {
                echo $this->help($argv[2] ?? '');
                return 0;
            }

            return match ($command) {
                'discover' => $this->discover(array_slice($argv, 2)),
                'impact' => $this->impact(array_slice($argv, 2)),
                default => 1,
            };
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");
            return 1;
        }
    }

    /** @param list<string> $tokens */
    private function discover(array $tokens): int
    {
        $parsed = $this->parse($tokens, ['index', 'limit', 'format', 'region']);
        if ($parsed['help']) {
            echo $this->help('discover');
            return 0;
        }
        $this->rejectArguments($parsed['arguments'], 'discover');

        $limit = $this->positiveInt('limit', $parsed['options']['limit'] ?? '10');
        $format = $this->format($parsed['options']['format'] ?? 'text');
        $map = $this->loadFresh($parsed['options']['index'] ?? $this->artifacts->indexJson());
        $report = (new ArchitectureDiscovery())->discover($map, $limit);
        $architecture = $report->architecture;
        if (!$architecture instanceof ArchitectureMapReport) {
            throw new RuntimeException('Architecture discovery did not return an architecture map.');
        }
        $regionQuery = $parsed['options']['region'] ?? null;

        if ($regionQuery !== null) {
            $region = $architecture->resolveRegion($regionQuery);
            $payload = [
                'type' => 'discover_region',
                'map_digest' => $report->mapDigest,
                'path' => $this->architecturePathPayload($architecture, $region),
                'region' => $region->toArray(),
            ];
            echo $this->render(
                $payload,
                $format,
                $this->textRenderer->region($region, $architecture, $limit),
            );
            return 0;
        }

        echo $this->render(
            ['type' => 'discover', ...$report->toArray()],
            $format,
            $this->textRenderer->discovery($report),
        );
        return 0;
    }

    /** @param list<string> $tokens */
    private function impact(array $tokens): int
    {
        $parsed = $this->parse($tokens, ['index', 'depth', 'max-nodes', 'format']);
        if ($parsed['help']) {
            echo $this->help('impact');
            return 0;
        }
        if (count($parsed['arguments']) !== 1) {
            throw new InvalidArgumentException('impact requires exactly one Class::method target.');
        }

        $depth = $this->positiveInt('depth', $parsed['options']['depth'] ?? '2');
        $maximumNodes = $this->positiveInt('max-nodes', $parsed['options']['max-nodes'] ?? '100');
        $format = $this->format($parsed['options']['format'] ?? 'text');
        $indexFile = $parsed['options']['index'] ?? $this->artifacts->indexJson();
        $report = $this->graphImpactReport(
            $indexFile,
            $parsed['arguments'][0],
            $depth,
            $maximumNodes,
        );

        echo $this->render(
            ['type' => 'impact', ...$report->toArray()],
            $format,
            $this->textRenderer->impact($report),
        );
        return 0;
    }

    private function graphImpactReport(
        string $indexFile,
        string $target,
        int $maximumDepth,
        int $maximumNodes,
    ): ArchitectureImpactReport {
        if (!is_file($indexFile)) {
            $this->loadFresh($indexFile, false);
        }

        $lockFile = MapArtifactPaths::writerLockFor($indexFile);
        $lock = fopen($lockFile, 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to open index reader lock: ' . $lockFile);
        }
        if (!flock($lock, LOCK_SH)) {
            fclose($lock);
            throw new RuntimeException('Unable to acquire index reader lock: ' . $lockFile);
        }

        try {
            $map = $this->loadFresh($indexFile, false);
            $graph = (new MapGraphIndex())->openCurrent($indexFile);
            $mapDigest = $graph->sourceRevision();
            if ($mapDigest === null) {
                throw new RuntimeException('Derived graph index has no source revision; rebuild the ' . $this->commandPrefix . ' index.');
            }

            return (new ArchitectureImpactAnalyzer())->forMethodUsingGraph(
                $map,
                $graph,
                $mapDigest,
                $target,
                $maximumDepth,
                $maximumNodes,
            );
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function loadFresh(string $path, bool $loadRelations = true): AgentMapIndex
    {
        $reader = new IndexReader();
        try {
            $map = $reader->readForRoot(
                $path,
                $this->artifacts->projectRoot(),
                loadRelations: $loadRelations,
                sections: $loadRelations ? null : ['files'],
            );
        } catch (RuntimeException $exception) {
            if (str_starts_with($exception->getMessage(), 'Index file not found: ')) {
                throw new RuntimeException(
                    $exception->getMessage() . "\n  " . $this->recoveryBuildCommand($path),
                    previous: $exception,
                );
            }

            throw $exception;
        }
        $stale = $map->staleEntries();
        if ($stale !== []) {
            throw new RuntimeException(sprintf(
                'Agent map is stale for %d file(s). Run %s refresh --root=%s --index=%s before architecture discovery.',
                count($stale),
                $this->commandPrefix,
                $this->shellArgument($this->artifacts->projectRoot()),
                $this->shellArgument($this->absolutePath($path)),
            ));
        }

        return $map;
    }

    /** @return list<array{id: string, label: string, kind: string, level: int}> */
    private function architecturePathPayload(ArchitectureMapReport $architecture, ArchitectureRegion $region): array
    {
        return array_map(
            static fn (ArchitectureRegion $item): array => [
                'id' => $item->id,
                'label' => $item->label,
                'kind' => $item->kind,
                'level' => $item->level,
            ],
            array_reverse($architecture->pathForRegion($region)),
        );
    }

    /**
     * @param list<string> $tokens
     * @param list<string> $allowedOptions
     * @return array{arguments: list<string>, options: array<string, string>, help: bool}
     */
    private function parse(array $tokens, array $allowedOptions): array
    {
        $arguments = [];
        $options = [];
        $help = false;

        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];
            if ($token === '-h' || $token === '--help') {
                $help = true;
                continue;
            }
            if ($token === '--json') {
                $options['format'] = 'json';
                continue;
            }
            if (!str_starts_with($token, '--')) {
                $arguments[] = $token;
                continue;
            }

            $raw = substr($token, 2);
            if (str_contains($raw, '=')) {
                [$name, $value] = explode('=', $raw, 2);
            } else {
                $name = $raw;
                $value = $tokens[$index + 1] ?? null;
                if (!is_string($value) || str_starts_with($value, '--')) {
                    throw new InvalidArgumentException('Missing value for option: --' . $name);
                }
                ++$index;
            }

            if (!in_array($name, $allowedOptions, true)) {
                throw new InvalidArgumentException('Unknown option: --' . $name);
            }
            if ($value === '') {
                throw new InvalidArgumentException('Empty value for option: --' . $name);
            }
            $options[$name] = $value;
        }

        return ['arguments' => $arguments, 'options' => $options, 'help' => $help];
    }

    /** @param list<string> $arguments */
    private function rejectArguments(array $arguments, string $command): void
    {
        if ($arguments !== []) {
            throw new InvalidArgumentException($command . ' does not accept positional arguments.');
        }
    }

    private function positiveInt(string $name, string $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($integer)) {
            throw new InvalidArgumentException('Invalid ' . $name . ': ' . $value);
        }

        return $integer;
    }

    private function format(string $format): string
    {
        if (!in_array($format, ['text', 'json', 'markdown', 'toon'], true)) {
            throw new InvalidArgumentException('Unknown output format: ' . $format);
        }

        return $format;
    }

    /** @param array<string, mixed> $payload */
    private function render(array $payload, string $format, string $text): string
    {
        return match ($format) {
            'json' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            'toon' => Toon::encode($payload) . "\n",
            'markdown' => "## Agent Map architecture discovery\n\n```text\n" . rtrim($text) . "\n```\n",
            default => $text,
        };
    }

    private function help(string $command): string
    {
        return match ($command) {
            'discover' => 'Usage: ' . $this->commandPrefix . " discover [--index PATH] [--limit N] [--region LABEL|ID] [--format text|json|markdown|toon] [--json]\n\n"
                . "Infer deterministic PHP architecture regions first, then report entrypoint candidates,\n"
                . "call hubs, orchestrators, type hubs, namespace/directory/file coupling and relation quality.\n"
                . "Use --region after the first discovery pass to inspect a region without guessing file names.\n"
                . "Region evidence exposes boundaries and structural agreement instead of an opaque confidence score.\n",
            'impact' => 'Usage: ' . $this->commandPrefix . " impact Class::method [--depth N] [--max-nodes N] [--index PATH] [--format FORMAT] [--json]\n\n"
                . "Trace bounded reverse dependency impact while preserving relation evidence and uncertainty.\n"
                . "Impacted nodes are also grouped by the inferred PHP architecture map.\n",
            default => $this->helpOverview(),
        };
    }

    private function recoveryBuildCommand(string $path): string
    {
        return $this->commandPrefix
            . ' build --root=' . $this->shellArgument($this->artifacts->projectRoot())
            . ' --out=' . $this->shellArgument($this->absolutePath($path));
    }

    private function absolutePath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return rtrim(getcwd() ?: '.', '/') . '/' . $path;
    }

    private function shellArgument(string $value): string
    {
        return preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $value) === 1
            ? $value
            : escapeshellarg($value);
    }
}
