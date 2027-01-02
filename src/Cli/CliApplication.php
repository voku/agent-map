<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use InvalidArgumentException;
use Throwable;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Plan\PlanCapability;

/** Public routing boundary for standalone and embedded agent-map. */
final readonly class CliApplication
{
    /** @param ?Languages $languages what a build, `callers` and a rename can be asked for; null for what agent-map knows by itself */
    public function __construct(
        private ?string $projectRoot = null,
        private ?string $mapRoot = null,
        private string $commandPrefix = 'agent-map',
        private ?Languages $languages = null,
    ) {
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $artifacts = $this->projectRoot === null && $this->mapRoot === null
            ? null
            : MapArtifactPaths::forProject($this->projectRoot ?? (getcwd() ?: '.'), $this->mapRoot);

        $definitionCapabilities = new DefinitionCapabilitiesCliApplication(
            artifacts: $artifacts,
            defaultRoot: $this->projectRoot,
            commandPrefix: $this->commandPrefix,
        );
        if ($definitionCapabilities->supports($argv)) {
            return $definitionCapabilities->run($argv);
        }

        $fileLinks = new FileLinksCliApplication(artifacts: $artifacts, defaultRoot: $this->projectRoot, commandPrefix: $this->commandPrefix);
        if ($fileLinks->supports($argv)) {
            return $fileLinks->run($argv);
        }

        $symbols = new SymbolsCliApplication(artifacts: $artifacts, defaultRoot: $this->projectRoot, commandPrefix: $this->commandPrefix);
        if ($symbols->supports($argv)) {
            return $symbols->run($argv);
        }

        $planApplications = $this->planApplications($artifacts);
        if (($argv[1] ?? null) === 'plan-capabilities'
            || (($argv[1] ?? null) === 'help' && ($argv[2] ?? null) === 'plan-capabilities')) {
            return $this->planCapabilities($argv, $planApplications);
        }

        $temporal = new TemporalCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix);
        if ($temporal->supports($argv)) {
            return $temporal->run($argv);
        }

        foreach ($planApplications as $planApplication) {
            if ($planApplication->supports($argv)) {
                return $planApplication->run($argv);
            }
        }

        $discovery = new DiscoveryCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix);
        if ($discovery->supports($argv)) {
            return $discovery->run($argv);
        }

        $workflow = new WorkflowCliApplication(artifacts: $artifacts, defaultRoot: $this->projectRoot, commandPrefix: $this->commandPrefix);
        if ($workflow->supports($argv)) {
            return $workflow->run($argv);
        }

        $testCli = new TestCliApplication(artifacts: $artifacts, defaultRoot: $this->projectRoot, commandPrefix: $this->commandPrefix);
        if ($testCli->supports($argv)) {
            return $testCli->run($argv);
        }

        // Keep the existing PHP query path completely untouched when its map exists.
        // Only a repository without that artifact reaches the first polyglot slice.
        $polyglot = new PolyglotQueryCliApplication(artifacts: $artifacts, defaultRoot: $this->projectRoot);
        if ($polyglot->supports($argv)) {
            return $polyglot->run($argv);
        }

        $status = (new AgentMapApplication(
            artifacts: $artifacts,
            defaultRoot: $this->projectRoot,
            commandPrefix: $this->commandPrefix,
            languages: $this->languages,
        ))->run($argv);
        $generalHelp = $this->isGeneralHelp($argv);
        if ($generalHelp) {
            echo "\nArtifact paths:\n  --out, --index, and --database are relative to --root unless an absolute path is given.\n\n";
            echo "Definition capability discovery:\n  definition-capabilities Report the owner route and operational definition capabilities\n\n";
            echo "Plan capability discovery:\n  plan-capabilities List every governed rename, removal, move, copy, and scaffold contract\n\n";
        }
        if ($generalHelp) {
            echo "File navigation:\n  file-links  List what every name in one PHP file points to, or which files a page, a stylesheet or a script loads\n  symbols     Find declarations by a part of their name\n\n";
        }
        if ($temporal->shouldAppendToGeneralHelp($argv)) {
            echo $temporal->helpOverview();
        }
        foreach ($planApplications as $planApplication) {
            if ($planApplication->shouldAppendToGeneralHelp($argv)) {
                echo $planApplication->helpOverview();
            }
        }
        if ($discovery->shouldAppendToGeneralHelp($argv)) {
            echo $discovery->helpOverview();
        }
        if ($workflow->shouldAppendToGeneralHelp($argv)) {
            echo $workflow->helpOverview();
        }
        if ($testCli->shouldAppendToGeneralHelp($argv)) {
            echo $testCli->helpOverview();
        }

        return $status;
    }

    /**
     * Every governed plan boundary, in one list.
     *
     * Routing and `plan-capabilities` read the same list on purpose: a contract that is reachable on
     * the command line but invisible to capability discovery is exactly the drift this prevents.
     *
     * @return list<PlanCliApplication>
     */
    private function planApplications(?MapArtifactPaths $artifacts): array
    {
        return [
            new ClassMoveCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new ClassRenameCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new ClassConstantRenameCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new ClassRemovalCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new ClassConstantRemovalCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new FunctionRenameCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix, languages: $this->languages),
            new MethodRemovalCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new MethodMoveCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new MethodCopyCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new MethodScaffoldCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new ClassScaffoldCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new ParameterRenameCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new PropertyRenameCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new PropertyRemovalCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
            new RenameCliApplication(artifacts: $artifacts, commandPrefix: $this->commandPrefix),
        ];
    }

    /**
     * @param list<string> $argv
     * @param list<PlanCliApplication> $applications
     */
    private function planCapabilities(array $argv, array $applications): int
    {
        try {
            if (($argv[1] ?? null) === 'help' || in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
                echo 'Usage: ' . $this->commandPrefix . " plan-capabilities [--format text|json]\n\n"
                    . "List every governed plan contract registered at the public CLI routing boundary: the rename, removal\n"
                    . "and move families, their commands, contract versions and the semantic backend each one needs.\n"
                    . 'The output describes evidence planning only; ' . $this->commandPrefix . " remains read-only.\n";
                return 0;
            }

            $format = 'text';
            $tokens = array_slice($argv, 2);
            for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
                $token = $tokens[$index];
                if ($token === '--format') {
                    $value = $tokens[$index + 1] ?? null;
                    if (!is_string($value) || $value === '' || str_starts_with($value, '--')) {
                        throw new InvalidArgumentException('Missing value for option: --format');
                    }
                    $format = $value;
                    ++$index;
                    continue;
                }
                if (str_starts_with($token, '--format=')) {
                    $format = substr($token, strlen('--format='));
                    continue;
                }

                throw new InvalidArgumentException('Unknown plan-capabilities option: ' . $token);
            }
            if (!in_array($format, ['text', 'json'], true)) {
                throw new InvalidArgumentException('Unknown plan-capabilities format: ' . $format);
            }

            $capabilities = array_map(
                static fn (PlanCliApplication $application): PlanCapability => $application->capability(),
                $applications,
            );
            usort(
                $capabilities,
                static fn (PlanCapability $left, PlanCapability $right): int => $left->family <=> $right->family
                    ?: $left->kind <=> $right->kind,
            );

            if ($format === 'json') {
                echo json_encode([
                    'type' => 'plan_capabilities',
                    'capabilities' => array_map(
                        static fn (PlanCapability $capability): array => $capability->toArray(),
                        $capabilities,
                    ),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

                return 0;
            }

            echo "Governed plan contracts:\n";
            foreach ($capabilities as $capability) {
                echo sprintf(
                    "  %s/%s: %s -> %s@%s [%s]\n",
                    $capability->family,
                    $capability->kind,
                    $capability->command,
                    $capability->planType,
                    $capability->contractVersion,
                    $capability->semanticBackend,
                );
            }

            return 0;
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");

            return 1;
        }
    }

    /** @param list<string> $argv */
    private function isGeneralHelp(array $argv): bool
    {
        $command = $argv[1] ?? null;
        if (in_array($command, ['--help', '-h'], true)) {
            return true;
        }

        return $command === 'help' && ($argv[2] ?? null) === null;
    }
}
