<?php

declare(strict_types=1);

namespace voku\AgentMap\Extract;

/** @internal One run of a program that reads source files: all its input at once, all its output at the end, one deadline. */
final readonly class ToolProcess
{
    /** @param ?int $exitCode null when the program did not run to its end; `$error` says why */
    private function __construct(public ?int $exitCode, public string $output, public string $error)
    {
    }

    /** The file that a program name stands for: on PATH, or with a directory in it below the one it runs in. */
    public static function find(string $program, string $directory = '.'): ?string
    {
        if (str_contains($program, '/')) {
            $files = [str_starts_with($program, '/') ? $program : rtrim($directory, '/') . '/' . $program];
        } else {
            $files = array_map(static fn (string $path): string => $path . '/' . $program, explode(PATH_SEPARATOR, (string) getenv('PATH')));
        }
        foreach ($files as $file) {
            if (is_file($file) && is_executable($file)) {
                return $file;
            }
        }

        return null;
    }

    /** @param non-empty-list<string> $command */
    public static function run(array $command, string $input, int $timeoutSeconds, ?string $directory = null): self
    {
        $pipes = [];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
        if (!is_resource($process)) {
            return new self(null, '', 'it cannot be started');
        }

        // All three pipes are non-blocking and share one deadline: a child that never reads its
        // stdin, or exits before reading it, must end as a batch failure, not as a hang or a notice.
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $pending = $input;
        $stdin = $pipes[0];
        $output = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = microtime(true) + $timeoutSeconds;
        while ($open !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                foreach ([$stdin, ...array_values($open)] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_terminate($process, 9);
                proc_close($process);

                return new self(null, '', 'timed out after ' . $timeoutSeconds . ' second(s)');
            }

            $read = array_values($open);
            $write = $stdin === null ? null : [$stdin];
            $except = null;
            if (@stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - (int) $remaining) * 1_000_000)) === false) {
                continue;
            }
            if ($stdin !== null && in_array($stdin, (array) $write, true)) {
                // select() reported the pipe writable, so a write of nothing means its reader is
                // gone (EPIPE). The exit code and stderr read below say why the child left.
                $written = @fwrite($stdin, $pending);
                $pending = $written === false || $written === 0 ? '' : substr($pending, $written);
                if ($pending === '') {
                    fclose($stdin);
                    $stdin = null;
                }
            }
            foreach ($open as $descriptor => $pipe) {
                if (!in_array($pipe, $read, true)) {
                    continue;
                }
                $chunk = fread($pipe, 65_536);
                if (is_string($chunk)) {
                    $output[$descriptor] .= $chunk;
                }
                if (feof($pipe)) {
                    fclose($pipe);
                    unset($open[$descriptor]);
                }
            }
        }
        if ($stdin !== null) {
            fclose($stdin);
        }
        // A program can close its output and run on.
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                proc_close($process);

                return new self(null, '', 'timed out after ' . $timeoutSeconds . ' second(s)');
            }
            usleep(1_000);
        }
        proc_close($process);

        // A wrapper ends like this too, when what it starts is missing, and says what that is.
        return $status['exitcode'] === 127
            ? new self(null, '', trim('it cannot be started. ' . $output[2], " \n\r\t."))
            : new self($status['exitcode'], $output[1], $output[2]);
    }
}
