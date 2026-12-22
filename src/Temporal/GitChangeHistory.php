<?php

declare(strict_types=1);

namespace voku\AgentMap\Temporal;

final readonly class GitChangeHistory
{
    public function __construct(private GitCommandRunner $git = new GitCommandRunner())
    {
    }

    /** @return list<array{revision: string, files: list<string>}> */
    public function commits(string $root, int $limit): array
    {
        $stdout = $this->git->run(realpath($root) ?: $root, [
            'log',
            '--no-merges',
            '--no-renames',
            '-n',
            (string) max(1, $limit),
            '--name-only',
            '-z',
            // With log.showSignature Git would print the check of a signed commit before the marker.
            '--no-show-signature',
            '--pretty=format:__AGENT_MAP_COMMIT__%H',
        ]);

        $commits = [];
        $revision = null;
        $files = [];
        // With -z every file name ends in a NUL byte and is written as it is. The first one stands on the line after the
        // revision, and an empty entry separates two commits.
        foreach (explode("\0", $stdout) as $entry) {
            if (str_starts_with($entry, '__AGENT_MAP_COMMIT__')) {
                $this->append($commits, $revision, $files);
                [$revision, $entry] = [...explode("\n", substr($entry, strlen('__AGENT_MAP_COMMIT__')), 2), ''];
                $files = [];
            }
            if ($entry !== '') {
                $files[] = str_replace('\\', '/', $entry);
            }
        }
        $this->append($commits, $revision, $files);

        return $commits;
    }

    /**
     * @param list<array{revision: string, files: list<string>}> $commits
     * @param list<string> $files
     */
    private function append(array &$commits, ?string $revision, array $files): void
    {
        if ($revision === null || $revision === '' || $files === []) {
            return;
        }
        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);
        $commits[] = ['revision' => $revision, 'files' => $files];
    }
}
