<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use HelgeSverre\Toon\Toon;
use InvalidArgumentException;
use Throwable;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Plan\PlanCapability;
use voku\AgentMap\Rename\ParameterRenamePlan;
use voku\AgentMap\Rename\ParameterRenamePlanner;
use voku\AgentMap\Plan\PlanBlindSpot;
use voku\AgentMap\Plan\PlanEdit;

/** Read-only CLI boundary for deterministic method-parameter rename planning. */
final readonly class ParameterRenameCliApplication implements PlanCliApplication
{
    private MapArtifactPaths $artifacts;

    public function __construct(
        ?MapArtifactPaths $artifacts = null,
        private string $commandPrefix = 'agent-map',
    ) {
        $this->artifacts = $artifacts ?? MapArtifactPaths::forProject(getcwd() ?: '.');
    }

    public function capability(): PlanCapability
    {
        return new PlanCapability(
            family: PlanCapability::FAMILY_RENAME,
            kind: 'parameter',
            command: 'parameter-rename-plan',
            planType: 'parameter_rename_plan',
            contractVersion: ParameterRenamePlan::CONTRACT_VERSION,
        );
    }

    /** @param list<string> $argv */
    public function supports(array $argv): bool
    {
        $command = $argv[1] ?? null;
        if ($command === 'parameter-rename-plan') {
            return true;
        }

        return $command === 'help' && ($argv[2] ?? null) === 'parameter-rename-plan';
    }

    /** @param list<string> $argv */
    public function shouldAppendToGeneralHelp(array $argv): bool
    {
        return count($argv) === 2 && in_array($argv[1], ['help', '-h', '--help'], true);
    }

    public function helpOverview(): string
    {
        return str_replace('agent-map', $this->commandPrefix, <<<'TEXT'

Parameter refactoring evidence:
  parameter-rename-plan Build a read-only, fail-closed method-parameter rename plan

Run `agent-map help parameter-rename-plan` for details.
TEXT);
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            if (($argv[1] ?? null) === 'help') {
                echo $this->help();
                return 0;
            }

            $parsed = $this->parse(array_slice($argv, 2));
            if ($parsed['help']) {
                echo $this->help();
                return 0;
            }
            if (count($parsed['arguments']) !== 3) {
                throw new InvalidArgumentException('parameter-rename-plan requires exactly Class::method, originalParameter and replacementParameter.');
            }

            $indexPath = $parsed['options']['index'] ?? $this->artifacts->indexJson();
            $format = $this->format($parsed['options']['format'] ?? 'text');
            $map = (new IndexReader())->readForRoot($indexPath, $this->artifacts->projectRoot());
            $plan = (new ParameterRenamePlanner())->plan(
                $map,
                $parsed['arguments'][0],
                $parsed['arguments'][1],
                $parsed['arguments'][2],
            );

            echo $this->render($plan, $format);

            return $plan->isBlocked() ? 1 : 0;
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * @param list<string> $tokens
     * @return array{arguments: list<string>, options: array<string, string>, help: bool}
     */
    private function parse(array $tokens): array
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

            if (!in_array($name, ['index', 'format'], true)) {
                throw new InvalidArgumentException('Unknown option: --' . $name);
            }
            if ($value === '') {
                throw new InvalidArgumentException('Empty value for option: --' . $name);
            }
            $options[$name] = $value;
        }

        return ['arguments' => $arguments, 'options' => $options, 'help' => $help];
    }

    private function format(string $format): string
    {
        if (!in_array($format, ['text', 'json', 'toon'], true)) {
            throw new InvalidArgumentException('Unknown output format: ' . $format);
        }

        return $format;
    }

    private function render(ParameterRenamePlan $plan, string $format): string
    {
        return match ($format) {
            'json' => json_encode($plan->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            'toon' => Toon::encode($plan->toArray()) . "\n",
            default => $this->text($plan),
        };
    }

    private function text(ParameterRenamePlan $plan): string
    {
        $lines = [
            sprintf('Parameter rename plan: %s', strtoupper($plan->status)),
            sprintf('Target: %s', $plan->targetId),
            sprintf('Parameter: %s -> %s (index %d)', $plan->originalName, $plan->replacementName, $plan->parameterIndex),
            sprintf('Backend: %s', $plan->provenance->backend),
            sprintf('Map digest: %s', $plan->provenance->mapDigest),
            sprintf('Family: %d method(s)', count($plan->family)),
            sprintf('Edits: %d', count($plan->edits)),
        ];

        foreach ($plan->family as $methodId) {
            $lines[] = '  family ' . $methodId;
        }
        foreach ($plan->edits as $edit) {
            $lines[] = $this->editLine($edit);
        }
        foreach ($plan->blindSpots as $blindSpot) {
            $lines[] = $this->blindSpotLine($blindSpot);
        }
        foreach ($plan->staleEvidence as $stale) {
            $lines[] = sprintf('  STALE [%s] %s', $stale->reason, $stale->path);
        }
        foreach ($plan->blockers as $blocker) {
            $lines[] = '  BLOCKER: ' . $blocker;
        }
        if ($plan->notObservable !== []) {
            $lines[] = 'Not observable:';
            foreach ($plan->notObservable as $item) {
                $lines[] = '  - ' . $item;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function editLine(PlanEdit $edit): string
    {
        return sprintf(
            '  edit %s:%d-%d bytes %d-%d [%s/%s] %s -> %s',
            $edit->path,
            $edit->lineStart,
            $edit->lineEnd,
            $edit->startFilePos,
            $edit->endFilePos,
            $edit->role,
            $edit->resolution,
            $edit->expected,
            $edit->replacement,
        );
    }

    private function blindSpotLine(PlanBlindSpot $blindSpot): string
    {
        $location = $blindSpot->path === null
            ? ''
            : sprintf(' %s:%d-%d', $blindSpot->path, $blindSpot->lineStart ?? 0, $blindSpot->lineEnd ?? $blindSpot->lineStart ?? 0);

        return sprintf('  REVIEW [%s]%s %s', $blindSpot->kind, $location, $blindSpot->message);
    }

    private function help(): string
    {
        return str_replace('agent-map', $this->commandPrefix, <<<'TEXT'
Usage: agent-map parameter-rename-plan Class::method $old $new [--index PATH] [--format text|json|toon]

Build a read-only method-parameter rename plan. The command never modifies source.

The planner edits exact parameter declarations, direct lexical method-body references, and semantically resolved
named-argument labels. Positional arguments are intentionally untouched. Nested closure/arrow binding shapes,
public/protected contracts, dynamic dispatch, and observed argument unpacking remain fail-closed or explicit
review evidence; stale maps, split method-family parameter names, collisions, or ambiguous named-call targets
block the plan instead of publishing an apparently applicable edit set.

Each edit carries the indexed source SHA-256 plus the exact byte range and expected token. A later mutation
boundary must re-check those values before applying anything.

TEXT);
    }
}
