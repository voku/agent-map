<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use Throwable;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Navigate\SymbolFinder;
use voku\AgentMap\Navigate\SymbolMatches;

/** Like `file-links`, this never repairs a stale map: it answers while somebody types. */
final readonly class SymbolsCliApplication
{
    public function __construct(
        private ?MapArtifactPaths $artifacts = null,
        private ?string $defaultRoot = null,
        private string $commandPrefix = 'agent-map',
    ) {
    }

    /** @param list<string> $argv */
    public function supports(array $argv): bool
    {
        return ($argv[1] ?? null) === 'symbols' || (($argv[1] ?? null) === 'help' && ($argv[2] ?? null) === 'symbols');
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            if ($argv[1] === 'help' || in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
                echo $this->help();

                return 0;
            }
            $options = CliOptions::parse(array_slice($argv, 1), $this->artifacts, $this->defaultRoot);
            $index = is_file($options->index) ? (new IndexReader())->readForRoot($options->index, $options->root) : null;
            $matches = (new SymbolFinder($options->root, $index))->find((string) $options->argument, $options->limit);
            echo match ($options->format) {
                'text' => $this->text($matches),
                'markdown' => "## Symbols\n\n" . $this->text($matches),
                default => (new OutputFormatter())->render($matches->toArray(), $options->format),
            };

            return 0;
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");

            return 1;
        }
    }

    private function text(SymbolMatches $matches): string
    {
        $text = $matches->reason === null ? '' : 'Partial: ' . $matches->reason . "\n";
        foreach ($matches->symbols as $symbol) {
            $text .= sprintf("%s:%d  %s\n", $symbol['file'], $symbol['line'], $symbol['id']);
        }
        if ($matches->symbols === []) {
            $text .= "No name fits.\n";
        }

        return $matches->omitted === 0 ? $text : $text . sprintf("Up to %d more (--limit).\n", $matches->omitted);
    }

    private function help(): string
    {
        return 'Usage: ' . $this->commandPrefix . " symbols <name> [--root=.] [--index=PATH] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
            . "Find types, functions, methods, properties and constants by a part of their name, best match first:\n"
            . "UserService, userserv, the capitals US or UsSe, App\\Service\\User, or UserService::find for a member.\n"
            . "In Blood also Field.insert, or a name behind its namespace: shop.form.Field.\n"
            . "Lines are read from the current text. A declaration written after the last build is missing, and so is one in a\n"
            . "file that is not valid PHP at the moment. TypeScript and JavaScript files that changed since are not parsed again: the\n"
            . "line is the nearest that declares the name, for a method in its class. For an overloaded method it can be another signature.\n"
            . "Their properties are not in the map.\n"
            . "The answer is `partial` without a map (no_map), with one that holds no file (empty_map), with one that other mapping code built (map_of_other_builder),\n"
            . "with one that knows no properties and constants (structural_only_map), or when many files no longer have the names\n"
            . "the map says they have (too_many_files): `refresh` helps.\n"
            . "The map is read, never refreshed.\n\n"
            . "Example:\n  " . $this->commandPrefix . " symbols UserService --format=json\n";
    }
}
