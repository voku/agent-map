<?php

declare(strict_types=1);

namespace voku\AgentMap\Prepare;

use voku\AgentMap\IO\FilesystemPath;
use Throwable;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\Search\SearchMaintenanceRequest;
use voku\AgentMap\Search\SearchMaintenanceService;

/**
 * Keeps a map current in a long-running process.
 *
 * Each cycle costs one directory walk plus one stat per file; the real
 * refresh (which hashes files and re-parses what moved) only runs when that
 * cheap signature changed and then stayed stable for one more interval, so a
 * save burst or a branch switch triggers a single refresh. The process stays
 * warm between edits: no PHP start-up, no autoload, and the parser's
 * memoized docblocks survive.
 *
 * Polling instead of inotify on purpose: it behaves the same on native Linux
 * paths, WSL2 `/mnt/c` mounts and containers, and for a few hundred files it
 * is cheaper than the refresh it guards.
 */
final readonly class MapWatcher
{
    /** @var \Closure(int): void */
    private \Closure $sleepMilliseconds;

    /**
     * @param (callable(int): void)|null $sleepMilliseconds replaceable for tests
     */
    public function __construct(
        private MapPreparationService $service = new MapPreparationService(),
        ?callable $sleepMilliseconds = null,
        private SearchMaintenanceService $searchMaintenance = new SearchMaintenanceService(),
    ) {
        $this->sleepMilliseconds = $sleepMilliseconds !== null
            ? \Closure::fromCallable($sleepMilliseconds)
            : static function (int $milliseconds): void {
                usleep($milliseconds * 1000);
            };
    }

    /**
     * @param callable(string): void $log
     * @param callable(): bool       $shouldStop polled once per cycle
     * @param int|null               $maxCycles  stop after this many polling cycles (tests)
     *
     * @return int number of refreshes that ran, including the initial one
     */
    public function watch(
        MapPreparationRequest $request,
        int $intervalMilliseconds,
        callable $log,
        callable $shouldStop,
        ?int $maxCycles = null,
        bool $withSearch = false,
        ?string $databasePath = null,
    ): int {
        if ($request->phpStanConfig !== null && $request->backend !== 'structural') {
            throw new \RuntimeException(
                'Cannot watch an explicit PHPStan configuration: its included and executable inputs cannot be monitored reliably. Use refresh with --phpstan-config instead.',
            );
        }
        $this->service->assertRefreshSupported($request);

        $refreshes = 0;
        $finder = new PhpFileFinder($this->service->languages($request));
        $seen = $this->signature($request, $finder) ?? [];

        $refreshes += $this->refreshOnce($request, $log, true, $withSearch, $databasePath) ? 1 : 0;

        for ($cycle = 0; $maxCycles === null || $cycle < $maxCycles; ++$cycle) {
            if ($shouldStop()) {
                break;
            }

            ($this->sleepMilliseconds)($intervalMilliseconds);
            $current = $this->signature($request, $finder);
            if ($current === null || $current === $seen) {
                continue;
            }

            // Debounce: wait until the file set stops moving before paying for a refresh.
            for ($settle = 0; $settle < 20; ++$settle) {
                ($this->sleepMilliseconds)($intervalMilliseconds);
                $next = $this->signature($request, $finder);
                if ($next === null) {
                    // Tree vanished while settling: keep $seen so the change is retried.
                    continue 2;
                }
                if ($next === $current) {
                    break;
                }
                $current = $next;
            }

            $seen = $current;
            $refreshes += $this->refreshOnce($request, $log, false, $withSearch, $databasePath) ? 1 : 0;
        }

        return $refreshes;
    }

    /**
     * A failing refresh (for example a file saved mid-edit with a syntax error)
     * is reported and retried on the next change, never fatal for the watcher.
     *
     * @param callable(string): void $log
     */
    private function refreshOnce(
        MapPreparationRequest $request,
        callable $log,
        bool $initial,
        bool $withSearch,
        ?string $databasePath,
    ): bool {
        $started = hrtime(true);
        try {
            // prepare() builds a map that does not exist yet (an earlier build may have failed).
            $result = ($initial || !is_file($request->indexPath))
                ? $this->service->prepare($request)
                : $this->service->refresh($request);
        } catch (Throwable $throwable) {
            // Parser failures carry a stack trace; the first line is the actionable part.
            $message = trim(strtok($throwable->getMessage(), "\n") ?: $throwable::class);
            $log('refresh failed, will retry on the next change: ' . mb_strimwidth($message, 0, 300, '...'));

            return false;
        }

        $line = $result->message;
        if ($withSearch) {
            $searchResult = $this->searchMaintenance->refreshIfPresent(new SearchMaintenanceRequest(
                index: $result->index,
                artifacts: $request->artifacts,
                databasePath: $databasePath,
            ));
            if ($searchResult->state !== 'absent' && $searchResult->state !== 'current') {
                $line .= '; ' . $searchResult->message;
            }
        }

        $log(sprintf('%s (%d ms)', $line, (int) ((hrtime(true) - $started) / 1_000_000)));

        return true;
    }

    /**
     * Null when the tree cannot be read right now (root unmounted, mid branch
     * switch): that cycle is skipped instead of being mistaken for "every file
     * was deleted".
     *
     * @return array<string, string>|null relative path => "mtime-size"
     */
    private function signature(MapPreparationRequest $request, PhpFileFinder $finder): ?array
    {
        clearstatcache();
        $real = realpath($request->root);
        if ($real === false) {
            return null;
        }

        try {
            $files = $finder->find($request->root, $request->paths, $request->excludes);
        } catch (Throwable) {
            return null;
        }

        $root = rtrim(FilesystemPath::normalize($real), '/');
        $signature = [];
        foreach ($files as $relative) {
            $signature[$relative] = $this->stamp($root . '/' . $relative);
        }

        // Inputs of the semantic backend that are not PHP files in scope.
        $configuration = $request->backend === 'structural'
            ? null
            : AgentMapBuilder::resolvePhpStanConfiguration($real, $request->phpStanConfig);
        foreach (['composer.lock', $configuration ?? ''] as $input) {
            if ($input === '') {
                continue;
            }
            $path = str_starts_with($input, '/') ? $input : $root . '/' . $input;
            $signature['@' . $input] = $this->stamp($path);
        }

        return $signature;
    }

    private function stamp(string $path): string
    {
        $mtime = @filemtime($path);
        $size = @filesize($path);

        $stamp = ($mtime === false ? 'x' : $mtime) . '-' . ($size === false ? 'x' : $size);

        // mtime has one-second resolution: a same-size edit within the same second
        // as the previous stamp would be invisible. Files modified this recently
        // are fingerprinted by content (like git's "racily clean" handling).
        if ($mtime !== false && abs(time() - $mtime) <= 2) {
            $hash = @hash_file('xxh3', $path);
            $stamp .= '-' . ($hash === false ? 'x' : $hash);
        }

        return $stamp;
    }
}
