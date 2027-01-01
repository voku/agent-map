<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\SymbolEntry;

/**
 * Renames a function with Blood's own `blood rewrite`, in a copy of the sources.
 *
 * The copy has two reasons. `blood rewrite` finds nothing for a `priv fn` and reports success, so the function is `pub` in the
 * copy. And the command only prints a diff, or writes: what it wrote into the copy is compared with the sources byte by byte.
 *
 * @internal
 */
final readonly class BloodRewrite
{
    public const string NAME = 'blood_rewrite';
    private const int TIMEOUT_SECONDS = 300;

    /** @param non-empty-list<string> $command */
    public function __construct(private array $command = ['blood'])
    {
    }

    public function rename(string $root, FileEntry $file, SymbolEntry $function, string $newName): FunctionRename
    {
        $root = rtrim($root, '/');
        $source = (string) @file_get_contents($root . '/' . $file->path);
        if ($file->namespace === '') {
            return $this->refused($file->path . ' has no namespace, so Blood has no name for the function.');
        }
        if (ToolProcess::find($this->command[0]) === null) {
            return $this->refused('The Blood compiler finds the places, and `' . $this->command[0] . '` is not on the PATH.');
        }
        $workspace = $this->workspaceOf($root, dirname($root . '/' . $file->path));
        if ($workspace === null) {
            return $this->refused('No workspace.blood or package.blood below the root of the map belongs to ' . $file->path . '.');
        }

        $type = substr($function->name, 0, (int) strrpos('.' . $function->name, '.'));
        $oldName = substr($function->name, strlen($type));
        $prefix = $file->namespace . '.' . $type;
        $copy = sys_get_temp_dir() . '/agent-map-blood-' . bin2hex(random_bytes(8));
        try {
            $problem = $this->copy($workspace, $copy, $prefix . $oldName);
            if ($problem !== null) {
                return $this->refused($problem);
            }
            $below = $workspace === $root ? '' : substr($workspace, strlen($root) + 1) . '/';
            $this->makePublic($copy . '/' . substr($file->path, strlen($below)), $source, $function);
            file_put_contents($copy . '.blood', 'Migration { rules: [ .Rename { from: "' . $prefix . $oldName . '", to: "' . $prefix . $newName . "\", origin: .Workspace } ] }\n");
            $run = ToolProcess::run([...$this->command, '--json', 'rewrite', $copy . '.blood', '--apply', '--allow-dirty'], '', self::TIMEOUT_SECONDS, $copy);

            return $this->result($run, $workspace, $copy, $below, $oldName, $newName, $prefix);
        } finally {
            $this->remove($copy);
        }
    }

    /** The directory that Blood works in for a file: of its workspace, or of its package when it has none. */
    private function workspaceOf(string $root, string $directory): ?string
    {
        $package = null;
        for (; $directory === $root || str_starts_with($directory, $root . '/'); $directory = dirname($directory)) {
            if (is_file($directory . '/workspace.blood')) {
                return $directory;
            }
            if (is_file($directory . '/package.blood')) {
                $package ??= $directory;
            }
        }

        return $package;
    }

    /** Only the sources: Blood needs no other file to find names, and with nothing else the copy is small. */
    private function copy(string $from, string $to, string $qualifiedName): ?string
    {
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => $file->isDir()
                ? !$file->isLink() && !str_starts_with($file->getFilename(), '.')
                : $file->getExtension() === 'blood' || $file->getFilename() === 'package.lock',
        ));
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($from) + 1);
            $target = $to . '/' . $path;
            if ((!is_dir(dirname($target)) && !mkdir(dirname($target), 0o700, true)) || !copy($file->getPathname(), $target)) {
                return 'The sources could not be copied to ' . $to . '.';
            }
            // The entry point of a package is a name in a string, which Blood leaves as it is.
            if (in_array($file->getFilename(), ['package.blood', 'workspace.blood'], true)
                && preg_match('~(?<![\w.])' . preg_quote($qualifiedName, '~') . '(?![\w.])~', (string) file_get_contents($target)) === 1
            ) {
                return $path . ' names ' . $qualifiedName . ', and Blood does not rename it there.';
            }
        }

        return null;
    }

    /** With the same number of bytes, so that every place in the copy is also the place in the source. */
    private function makePublic(string $path, string $source, SymbolEntry $function): void
    {
        if (!in_array('priv', $function->attributes, true)) {
            return;
        }
        $start = 0;
        for ($line = 1; $line < $function->lineStart; ++$line) {
            $start = (int) strpos($source, "\n", $start) + 1;
        }
        if (preg_match('~\bpriv\b~', $source, $word, PREG_OFFSET_CAPTURE, $start) === 1) {
            file_put_contents($path, substr_replace($source, 'pub ', $word[0][1], 4));
        }
    }

    private function result(ToolProcess $run, string $workspace, string $copy, string $below, string $oldName, string $newName, string $prefix): FunctionRename
    {
        $report = json_decode($run->output, true);
        if (!is_array($report)) {
            return $this->refused('`blood rewrite` gave no answer: ' . (trim($run->error) === '' ? 'exit code ' . ($run->exitCode ?? 'unknown') : trim($run->error)) . '.');
        }
        $problems = [];
        foreach (['blocked', 'notes'] as $kind) {
            foreach (is_array($report[$kind] ?? null) ? $report[$kind] : [] as $found) {
                if (is_array($found) && is_string($found['message'] ?? null)) {
                    $at = is_string($found['path'] ?? null) ? ' (' . $below . $found['path'] . (is_int($found['line'] ?? null) ? ':' . $found['line'] : '') . ')' : '';
                    $problems[] = 'Blood: ' . $found['message'] . $at;
                }
            }
        }
        if (($report['ok'] ?? null) !== true || $run->exitCode !== 0 || $problems !== []) {
            return $this->refused(...($problems === [] ? ['Blood: ' . (is_string($report['message'] ?? null) ? trim($report['message']) : 'the rename failed without a reason')] : $problems));
        }

        $places = [];
        foreach (is_array($report['files'] ?? null) ? $report['files'] : [] as $changed) {
            $path = is_array($changed) ? $changed['path'] ?? null : null;
            $before = is_string($path) ? @file_get_contents($workspace . '/' . $path) : false;
            $after = is_string($path) ? @file_get_contents($copy . '/' . $path) : false;
            if (!is_string($path) || !is_string($before) || !is_string($after)) {
                return $this->refused('`blood rewrite` names a file that is not there.');
            }
            $found = $this->compare($before, $after, $oldName, [$prefix . $newName, $newName]);
            if ($found === null || $found === []) {
                return $this->refused('Blood would change more than the name in ' . $below . $path . ', for example to keep `' . $newName . '` apart from a word of the language. Choose another name.');
            }
            $places[$below . $path] = $found;
        }

        return $places === [] ? $this->refused('Blood did not find the function.') : FunctionRename::of(self::NAME, $places);
    }

    /**
     * @param non-empty-list<string> $replacements the longest first
     * @return ?list<array{int, string}> null when something else than the name differs
     */
    private function compare(string $before, string $after, string $oldName, array $replacements): ?array
    {
        $found = [];
        $done = 0;
        $doneAfter = 0;
        preg_match_all('~(?<![\w\#])' . preg_quote($oldName, '~') . '(?!\w)~', $before, $names, PREG_OFFSET_CAPTURE);
        foreach ($names[0] as [, $at]) {
            if (!$this->sameBut($before, $done, $after, $doneAfter, $at - $done)) {
                return null;
            }
            $doneAfter += $at - $done;
            $done = $at + strlen($oldName);
            foreach ([...$replacements, $oldName] as $name) {
                if (substr_compare($after, $name, $doneAfter, strlen($name)) === 0 && preg_match('~\G\w~', $after, $none, 0, $doneAfter + strlen($name)) !== 1) {
                    if ($name !== $oldName) {
                        $found[] = [$at, $name];
                    }
                    $doneAfter += strlen($name);
                    continue 2;
                }
            }

            return null;
        }
        $rest = strlen($before) - $done;

        return $rest === strlen($after) - $doneAfter && $this->sameBut($before, $done, $after, $doneAfter, $rest) ? $found : null;
    }

    /** Whether both texts are the same there, apart from the `priv` that is `pub ` in the copy. */
    private function sameBut(string $before, int $from, string $after, int $fromAfter, int $length): bool
    {
        $left = substr($before, $from, $length);
        $right = substr($after, $fromAfter, $length);

        return $left === $right || (strlen($left) === strlen($right) && preg_replace('~\bpriv\b~', 'pub ', $left) === preg_replace('~\bpriv\b~', 'pub ', $right));
    }

    private function refused(string ...$problems): FunctionRename
    {
        return FunctionRename::refused(self::NAME, array_values($problems) ?: ['Blood refused the rename.']);
    }

    private function remove(string $copy): void
    {
        @unlink($copy . '.blood');
        if (!is_dir($copy)) {
            return;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($copy);
    }
}
