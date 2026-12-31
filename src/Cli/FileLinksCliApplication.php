<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use Throwable;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Navigate\FileLinkInspector;
use voku\AgentMap\Navigate\FileLinks;

/** Unlike `callers`, this never repairs a stale map: it answers a reader that opens files, and says what is missing. */
final readonly class FileLinksCliApplication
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
        return ($argv[1] ?? null) === 'file-links' || (($argv[1] ?? null) === 'help' && ($argv[2] ?? null) === 'file-links');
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
            $links = (new FileLinkInspector($options->root, $index))->inspect((string) $options->argument, $options->limit);
            echo match ($options->format) {
                'text' => $this->text($links),
                'markdown' => "## File links\n\n" . $this->text($links),
                default => (new OutputFormatter())->render($links->toArray(), $options->format),
            };

            return 0;
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");

            return 1;
        }
    }

    private function text(FileLinks $links): string
    {
        $text = $links->file . "\n";
        if ($links->reason !== null) {
            $text .= 'Partial: ' . $links->reason . "\n";
        }
        $text .= "\nDeclarations:\n";
        foreach ($links->declarations as $declaration) {
            $count = count($declaration['usages']) + $declaration['usages_omitted'];
            $text .= sprintf("  %d  %s  used in %d place(s)\n", $declaration['line'], $declaration['id'], $count);
        }
        $text .= "\nLinks:\n";
        foreach ($links->links as $link) {
            $targets = array_map(static fn (array $target): string => $target['file'] . ':' . $target['line'], $link['targets']);
            $text .= sprintf("  %d:%d  %s -> %s%s\n", $link['line'], $link['column'], $link['text'], implode(', ', $targets), $link['certain'] ? '' : ' (uncertain)');
        }

        if ($links->unresolved !== []) {
            $text .= "\nNot resolved:\n";
            foreach ($links->unresolved as $load) {
                $text .= sprintf("  %d:%d  %s (%s)\n", $load['line'], $load['column'], $load['text'], $load['reason']);
            }
        }
        if ($links->loadedBy !== null) {
            $text .= "\nLoaded by:\n";
            foreach ($links->loadedBy as $loader) {
                $text .= sprintf("  %s:%d%s\n", $loader['file'], $loader['line'], $loader['certain'] ? '' : ' (uncertain)');
            }
        }

        return $text . sprintf("\n%d name(s) lead outside of the %s.\n", $links->outside, $links->loadedBy === null ? 'map' : 'project');
    }

    private function help(): string
    {
        return 'Usage: ' . $this->commandPrefix . " file-links <file> [--root=.] [--index=PATH] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
            . "List what every name in one PHP file points to, and where its own declarations are used.\n"
            . "Members need a PHPStan-backed map of the current text. Without one the answer is `partial` and `reason` says why:\n"
            . "no_map, file_not_in_map, file_changed_since_map, map_of_other_builder or structural_only_map.\n"
            . "The map is read, never refreshed.\n"
            . "Of a page, a stylesheet or a script (HTML, Twig, Smarty, Vue, Svelte, CSS, SCSS, Less, JavaScript, TypeScript) it lists\n"
            . "which files it loads, which addresses it could not resolve and which files load it. Names in it are not followed, so\n"
            . "the answer is `partial` with the reason loaded_files_only. No map is needed for that.\n"
            . "--limit caps the usages listed of one declaration; the rest is counted in usages_omitted.\n\n"
            . "Example:\n  " . $this->commandPrefix . " file-links src/Service/UserService.php --format=json\n";
    }
}
