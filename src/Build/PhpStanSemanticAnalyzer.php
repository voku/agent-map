<?php

declare(strict_types=1);

namespace voku\AgentMap\Build;

use JsonException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;
use Throwable;
use voku\AgentMap\MapArtifactPaths;

final readonly class PhpStanSemanticAnalyzer implements SemanticAnalyzer
{
    public function __construct(private ?MapArtifactPaths $artifacts = null)
    {
    }

    public function backend(): string
    {
        return 'phpstan';
    }

    /**
     * @param string|null $projectRoot the analysed project; its own Composer metadata is the
     *                                 fallback when the running process has no PHPStan
     */
    public static function isAvailable(?string $projectRoot = null): bool
    {
        $installation = PhpStanInstallation::locate(null, $projectRoot);

        return $installation !== null && is_file($installation['install_path'] . '/phpstan.phar');
    }

    public function analyse(
        string $root,
        array $relativeFiles,
        ?string $configurationFile = null,
        ?string $memoryLimit = null,
        array $analyseDirectories = [],
        array $scanDirectories = [],
    ): SemanticAnalysisResult
    {
        $installation = PhpStanInstallation::locate(null, $root);
        if ($installation === null) {
            throw new RuntimeException('PHPStan semantic capability is unavailable: phpstan/phpstan is not installed.');
        }
        $phpStanInstallPath = $installation['install_path'];
        $phar = $phpStanInstallPath . '/phpstan.phar';
        if (!is_file($phar)) {
            throw new RuntimeException('PHPStan PHAR not found: ' . $phar);
        }

        if ($relativeFiles === []) {
            return new SemanticAnalysisResult(
                [],
                [],
                $installation['version'] ?? 'unknown',
                $this->configurationHash($configurationFile),
                $installation['reference'] ?? 'unknown',
            );
        }

        $autoload = $this->findComposerAutoload();
        self::assertPhpStanCanAddress(
            $root,
            [
                ...$relativeFiles,
                ...$analyseDirectories,
                ...$scanDirectories,
                ...($configurationFile !== null ? [$configurationFile] : []),
                $autoload,
            ],
        );
        $temporaryDirectory = sys_get_temp_dir() . '/agent-map-phpstan-' . bin2hex(random_bytes(8));
        if (!mkdir($temporaryDirectory, 0o775, true) && !is_dir($temporaryDirectory)) {
            throw new RuntimeException('Unable to create PHPStan temporary directory.');
        }

        try {
            $exportFile = $temporaryDirectory . '/semantic-export.json';
            $overlayConfiguration = $temporaryDirectory . '/agent-map.neon';
            $absoluteAnalysePaths = $analyseDirectories !== []
                ? $this->absoluteFiles($root, $analyseDirectories)
                : $this->absoluteFiles($root, $relativeFiles);
            $absoluteScanPaths = $this->absoluteFiles($root, $scanDirectories);
            // A project configuration brings its own `paths`, which NEON would merge into the analysed scope: a map
            // narrowed to one directory would still analyse the whole project. Its paths are read from PHPStan
            // itself, then only resolve symbols (scan) while the map scope alone is analysed. When they cannot be
            // read, the merged, slower scope stays: no fact is traded for speed.
            $projectPaths = $configurationFile !== null
                ? $this->projectPaths($phar, $configurationFile, $autoload, $root)
                : null;
            $absoluteScanFiles = [];
            if ($projectPaths !== null) {
                foreach ($projectPaths as $projectPath) {
                    if ($this->coveredBy($projectPath, $absoluteAnalysePaths)) {
                        continue;
                    }
                    if (is_dir($projectPath)) {
                        $absoluteScanPaths[] = $projectPath;
                    } elseif (is_file($projectPath)) {
                        $absoluteScanFiles[] = $projectPath;
                    }
                }
            }
            $overlay = $this->overlayConfiguration(
                $configurationFile,
                $absoluteAnalysePaths,
                array_values(array_unique($absoluteScanPaths)),
                $this->excludedPaths($root, $analyseDirectories, $relativeFiles),
                $this->resultCacheDirectory($root),
                $projectPaths !== null,
                array_values(array_unique($absoluteScanFiles)),
            );
            if (file_put_contents($overlayConfiguration, $overlay) === false) {
                throw new RuntimeException('Unable to write PHPStan overlay configuration: ' . $overlayConfiguration);
            }

            // The analysed paths travel inside the overlay configuration instead of the command
            // line: a long file list blows the operating system argument limit, and PHPStan skips
            // writing its result cache whenever paths are passed as arguments.
            $command = [PHP_BINARY, $phar, 'analyse'];
            $command[] = '--configuration=' . $overlayConfiguration;
            $command[] = '--autoload-file=' . $autoload;
            $command[] = '--no-progress';
            // JSON keeps stdout machine-readable: PHPStan 2.3+ prints prose for coding agents
            // (`AI_AGENT`, `CLAUDECODE`) next to raw errors, but sends it to stderr with JSON.
            $command[] = '--error-format=json';
            if ($memoryLimit !== null) {
                $command[] = '--memory-limit=' . $memoryLimit;
            }

            $environment = getenv();
            $environment['AGENT_MAP_PHPSTAN_EXPORT'] = $exportFile;

            [$exitCode, $stdout, $stderr] = $this->run($command, $root, $environment);

            if (!is_file($exportFile)) {
                throw new RuntimeException(
                    'PHPStan semantic export was not created.'
                    . ($stderr !== '' ? ' ' . trim($stderr) : '')
                    . ($stdout !== '' ? ' ' . trim($stdout) : ''),
                );
            }

            $json = file_get_contents($exportFile);
            if (!is_string($json)) {
                throw new RuntimeException('Unable to read PHPStan semantic export.');
            }

            try {
                $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('PHPStan semantic export is malformed.', 0, $exception);
            }
            if (!is_array($data) || !is_array($data['records'] ?? null)) {
                throw new RuntimeException('PHPStan semantic export is malformed.');
            }

            $records = [];
            foreach ($data['records'] as $record) {
                if (is_array($record)) {
                    $records[] = $record;
                }
            }

            return new SemanticAnalysisResult(
                records: $records,
                findings: $this->findings($root, $stdout, $stderr, $exitCode),
                phpStanVersion: $installation['version'] ?? 'unknown',
                configurationSha256: $this->configurationHash($configurationFile),
                phpStanReference: $installation['reference'] ?? 'unknown',
            );
        } finally {
            $this->removeDirectory($temporaryDirectory);
        }
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return array{0: int, 1: string, 2: string}
     */
    private function run(array $command, string $workingDirectory, array $environment): array
    {
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workingDirectory,
            $environment,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start PHPStan.');
        }

        /** @var array<int, resource> $streams */
        $streams = [1 => $pipes[1], 2 => $pipes[2]];
        foreach ($streams as $stream) {
            stream_set_blocking($stream, false);
        }
        $buffers = [1 => '', 2 => ''];

        try {
            while ($streams !== []) {
                $read = array_values($streams);
                $write = null;
                $except = null;
                $selected = stream_select($read, $write, $except, 1);
                if ($selected === false) {
                    throw new RuntimeException('Unable to read PHPStan process output.');
                }

                foreach ($read as $stream) {
                    $key = array_search($stream, $streams, true);
                    if (!is_int($key)) {
                        continue;
                    }
                    $chunk = stream_get_contents($stream);
                    if ($chunk === false) {
                        throw new RuntimeException('Unable to read PHPStan process output.');
                    }
                    $buffers[$key] .= $chunk;
                }

                foreach ($streams as $key => $stream) {
                    if (!feof($stream)) {
                        continue;
                    }
                    fclose($stream);
                    unset($streams[$key]);
                }
            }
        } catch (Throwable $exception) {
            foreach ($streams as $stream) {
                fclose($stream);
            }
            proc_terminate($process);
            proc_close($process);

            throw $exception;
        }

        return [proc_close($process), $buffers[1], $buffers[2]];
    }

    /**
     * @param list<string> $absolutePaths
     * @param list<string> $absoluteScanPaths
     * @param list<string> $absoluteExcludePaths
     * @param list<string> $absoluteScanFiles
     */
    private function overlayConfiguration(
        ?string $configurationFile,
        array $absolutePaths,
        array $absoluteScanPaths,
        array $absoluteExcludePaths,
        string $cacheDirectory,
        bool $replaceProjectPaths = false,
        array $absoluteScanFiles = [],
    ): string
    {
        $extension = dirname(__DIR__) . '/PhpStan/resources/extension.neon';
        $includes = [];
        if ($configurationFile !== null) {
            $realConfiguration = realpath($configurationFile);
            if (!is_string($realConfiguration)) {
                throw new RuntimeException('PHPStan configuration not found: ' . $configurationFile);
            }
            $includes[] = $realConfiguration;
        }
        $includes[] = $extension;

        $content = "includes:\n";
        foreach ($includes as $include) {
            $content .= '    - ' . json_encode(FilesystemPath::normalize($include), JSON_THROW_ON_ERROR) . "\n";
        }

        $content .= "parameters:\n";
        if ($configurationFile === null) {
            $content .= "    level: 0\n";
        }
        $content .= '    agentMapBuilderDigest: ' . json_encode(BuilderDigest::current(), JSON_THROW_ON_ERROR) . "\n";
        // An own result cache directory keeps repeated map builds incremental without invalidating
        // the cache of the surrounding project configuration, which analyses different rules.
        $content .= '    tmpDir: ' . json_encode(FilesystemPath::normalize($cacheDirectory), JSON_THROW_ON_ERROR) . "\n";
        // Analyse every suffix the map indexes; NEON merges this list with PHPStan's default and the project's own.
        $content .= "    fileExtensions:\n";
        foreach (PhpFileFinder::EXTENSIONS as $extension) {
            $content .= '        - ' . ltrim($extension, '.') . "\n";
        }
        // `paths!` replaces the included project configuration's list instead of merging into it.
        $content .= $replaceProjectPaths ? "    paths!:\n" : "    paths:\n";
        foreach ($absolutePaths as $absolutePath) {
            $content .= '        - ' . json_encode(FilesystemPath::normalize($absolutePath), JSON_THROW_ON_ERROR) . "\n";
        }
        if ($absoluteExcludePaths !== []) {
            $content .= "    excludePaths:\n";
            $content .= "        analyse:\n";
            foreach ($absoluteExcludePaths as $absoluteExcludePath) {
                $content .= '            - ' . json_encode(FilesystemPath::normalize($absoluteExcludePath), JSON_THROW_ON_ERROR) . "\n";
            }
        }
        if ($absoluteScanPaths !== []) {
            $content .= "    scanDirectories:\n";
            foreach ($absoluteScanPaths as $absoluteScanPath) {
                $content .= '        - ' . json_encode(FilesystemPath::normalize($absoluteScanPath), JSON_THROW_ON_ERROR) . "\n";
            }
        }
        if ($absoluteScanFiles !== []) {
            $content .= "    scanFiles:\n";
            foreach ($absoluteScanFiles as $absoluteScanFile) {
                $content .= '        - ' . json_encode(FilesystemPath::normalize($absoluteScanFile), JSON_THROW_ON_ERROR) . "\n";
            }
        }

        return $content;
    }

    /**
     * PHPStan keeps its result cache only for directory analysis scopes. The map
     * already knows which PHP files that scope excludes, so write that complement
     * into the generated PHPStan configuration rather than handing PHPStan the
     * included files one by one.
     *
     * @param list<string> $analyseDirectories
     * @param list<string> $includedFiles
     * @return list<string>
     */
    private function excludedPaths(string $root, array $analyseDirectories, array $includedFiles): array
    {
        if ($analyseDirectories === []) {
            return [];
        }

        $included = array_fill_keys($includedFiles, true);
        /** @var array<string, array{absolute: string, total: int, included: int}> $directories */
        $directories = [];
        /** @var array<string, string> $excludedFiles */
        $excludedFiles = [];

        foreach ($analyseDirectories as $directory) {
            $absoluteDirectory = $directory === '.' ? $root : $root . '/' . trim($directory, '/');
            if (!is_dir($absoluteDirectory)) {
                continue;
            }

            // Default exclusions are prefix-closed in PhpFileFinder: no indexed
            // PHP file may live below these directories. Express the excluded
            // directory to PHPStan without enumerating all of its PHP files.
            // Caller-defined regex exclusions are deliberately NOT pruned here.
            $iterator = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($absoluteDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
                    function (\SplFileInfo $entry) use ($root, &$directories): bool {
                        if (!$entry->isDir()) {
                            return true;
                        }

                        $relative = FilesystemPath::normalize($entry->getPathname());
                        $rootPrefix = rtrim(FilesystemPath::normalize($root), '/') . '/';
                        if (!str_starts_with($relative, $rootPrefix)) {
                            return true;
                        }

                        $relative = substr($relative, strlen($rootPrefix));
                        if (!self::isDefaultExcludedDirectory($relative)) {
                            return true;
                        }

                        // The old scan contributed each excluded PHP file to
                        // every ancestor. Preserve those zero-included ancestors
                        // so the later collapse can still exclude a whole parent
                        // (e.g. src/var instead of only src/var/cache).
                        foreach ([$relative, ...$this->directoryAncestors($relative)] as $ancestor) {
                            $directories[$ancestor] ??= [
                                'absolute' => $root . '/' . $ancestor,
                                'total' => 0,
                                'included' => 0,
                            ];
                            ++$directories[$ancestor]['total'];
                        }

                        return false;
                    },
                ),
            );
            foreach ($iterator as $item) {
                if (!$item->isFile() || !PhpFileFinder::isPhpSource($item->getFilename())) {
                    continue;
                }
                $absolute = realpath($item->getPathname());
                if (!is_string($absolute)) {
                    continue;
                }
                $absolute = FilesystemPath::normalize($absolute);
                if (!str_starts_with($absolute, rtrim($root, '/') . '/')) {
                    continue;
                }
                $relative = substr($absolute, strlen(rtrim($root, '/')) + 1);
                $isIncluded = isset($included[$relative]);
                foreach ($this->directoryAncestors($relative) as $ancestor) {
                    $directories[$ancestor] ??= [
                        'absolute' => $root . '/' . $ancestor,
                        'total' => 0,
                        'included' => 0,
                    ];
                    ++$directories[$ancestor]['total'];
                    if ($isIncluded) {
                        ++$directories[$ancestor]['included'];
                    }
                }
                if (!$isIncluded) {
                    $excludedFiles[$relative] = $absolute;
                }
            }
        }

        uksort($directories, static fn (string $left, string $right): int => substr_count($left, '/') <=> substr_count($right, '/') ?: $left <=> $right);
        $excluded = [];
        foreach ($directories as $relative => $stats) {
            if ($stats['included'] !== 0 || $this->hasExcludedParent($relative, $excluded)) {
                continue;
            }
            $excluded[$relative] = $stats['absolute'];
        }

        foreach ($excludedFiles as $relative => $absolute) {
            if (!$this->hasExcludedParent($relative, $excluded)) {
                $excluded[$relative] = $absolute;
            }
        }

        ksort($excluded, SORT_STRING);

        return array_values($excluded);
    }

    /**
     * Mirrors the prefix-closed *directory* exclusions in PhpFileFinder.
     * Never use caller-provided regular expressions for pruning: they may
     * exclude a directory name without excluding its descendants.
     */
    private static function isDefaultExcludedDirectory(string $relative): bool
    {
        $name = basename($relative);

        return $name === 'vendor'
            || $name === '.git'
            || $name === 'node_modules'
            || $name === 'phpstan-cache'
            || ($name === 'cache' && basename(dirname($relative)) === 'var');
    }

    /** @return list<string> */
    private function directoryAncestors(string $relativeFile): array
    {
        $directory = dirname($relativeFile);
        $ancestors = [];
        while ($directory !== '.' && $directory !== '/') {
            $ancestors[] = $directory;
            $directory = dirname($directory);
        }

        return $ancestors;
    }

    /** @param array<string, string> $excluded */
    private function hasExcludedParent(string $relative, array $excluded): bool
    {
        foreach ($excluded as $excludedRelative => $_absolute) {
            if ($relative === $excludedRelative || str_starts_with($relative, $excludedRelative . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $relativePaths
     * @return list<string>
     */
    private function absoluteFiles(string $root, array $relativePaths): array
    {
        $absolute = [];
        foreach ($relativePaths as $relativePath) {
            $absolute[] = $relativePath === '.' ? $root : $root . '/' . $relativePath;
        }

        return $absolute;
    }

    /**
     * The project configuration's own analysed paths, absolute, as PHPStan resolves them (includes, parameters and
     * relative paths). Null when PHPStan cannot report them.
     *
     * @return list<string>|null
     */
    private function projectPaths(string $phar, string $configurationFile, string $autoload, string $root): ?array
    {
        $command = [PHP_BINARY, $phar, 'dump-parameters', '--configuration=' . $configurationFile, '--autoload-file=' . $autoload, '--json'];
        try {
            [$exitCode, $stdout] = $this->run($command, $root, getenv());
            if ($exitCode !== 0) {
                return null;
            }
            $parameters = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($parameters) || !is_array($parameters['paths'] ?? null)) {
            return null;
        }
        $paths = [];
        foreach ($parameters['paths'] as $path) {
            if (!is_string($path) || $path === '') {
                return null;
            }
            $paths[] = rtrim(FilesystemPath::normalize($path), '/');
        }

        return $paths;
    }

    /** @param list<string> $absoluteAnalysePaths */
    private function coveredBy(string $path, array $absoluteAnalysePaths): bool
    {
        $path = rtrim(FilesystemPath::normalize($path), '/');
        foreach ($absoluteAnalysePaths as $analysed) {
            $analysed = rtrim(FilesystemPath::normalize($analysed), '/');
            if ($path === $analysed || str_starts_with($path, $analysed . '/')) {
                return true;
            }
        }

        return false;
    }

    private function resultCacheDirectory(string $root): string
    {
        $directory = ($this->artifacts ?? MapArtifactPaths::forProject($root))->phpStanCache();
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create PHPStan result cache directory: ' . $directory);
        }

        return $directory;
    }

    /**
     * PHPStan's FileHelper::normalizePath() turns every backslash into a slash,
     * also in an absolute POSIX path where a backslash is a valid file name
     * character. PHPStan would then analyse a different (usually missing) path
     * and never write the semantic export, so refuse up front with the
     * limitation and the structural-only option instead (#216).
     *
     * @param list<string> $paths project-relative or absolute paths handed to PHPStan
     */
    private static function assertPhpStanCanAddress(string $root, array $paths): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return;
        }
        foreach ([$root, ...$paths] as $path) {
            if (!str_contains($path, '\\')) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'PHPStan semantic analysis cannot address a path that contains a literal backslash on this platform: %s. '
                . 'PHPStan normalizes "\\" to "/", so it would analyse a different path. '
                . 'Use --backend=structural for a structural-only map, or move the project to a path without a backslash.',
                $path,
            ));
        }
    }

    private function findComposerAutoload(): string
    {
        $directory = dirname(__DIR__, 2);
        for ($i = 0; $i < 6; ++$i) {
            $candidate = $directory . '/vendor/autoload.php';
            if (is_file($candidate)) {
                return $candidate;
            }
            $candidate = $directory . '/autoload.php';
            if (is_file($candidate) && basename($directory) === 'vendor') {
                return $candidate;
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                break;
            }
            $directory = $parent;
        }

        throw new RuntimeException('Unable to locate Composer autoload.php for PHPStan extension loading.');
    }

    /** @return list<string> */
    private function findings(string $root, string $stdout, string $stderr, int $exitCode): array
    {
        $lines = $this->jsonFindings($root, $stdout);
        if ($lines === null) {
            // Not PHPStan's JSON report (a crash or a startup failure): keep its output visible as-is.
            $lines = [];
            foreach (preg_split('/\R/', trim($stdout . "\n" . $stderr)) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        if (count($lines) > 100) {
            $lines = array_slice($lines, 0, 100);
            $lines[] = 'Additional PHPStan findings omitted.';
        }
        if ($exitCode !== 0 && $lines === []) {
            $lines[] = 'PHPStan exited with code ' . $exitCode . ' while still producing a semantic map.';
        }

        return $lines;
    }

    /**
     * Reads PHPStan's `--error-format=json` report. Returns null when stdout is not such a report.
     *
     * @return list<string>|null
     */
    private function jsonFindings(string $root, string $stdout): ?array
    {
        try {
            $report = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($report) || !is_array($report['files'] ?? null) || !is_array($report['errors'] ?? null)) {
            return null;
        }

        $root = rtrim(FilesystemPath::normalize($root), '/');
        $lines = [];
        foreach ($report['files'] as $file => $fileReport) {
            $path = FilesystemPath::normalize((string) $file);
            if (str_starts_with($path, $root . '/')) {
                $path = substr($path, strlen($root) + 1);
            }
            foreach (is_array($fileReport) && is_array($fileReport['messages'] ?? null) ? $fileReport['messages'] : [] as $message) {
                if (!is_array($message) || !is_string($message['message'] ?? null)) {
                    continue;
                }
                $line = is_int($message['line'] ?? null) ? ':' . $message['line'] : '';
                $identifier = is_string($message['identifier'] ?? null) ? ' [identifier=' . $message['identifier'] . ']' : '';
                $lines[] = $path . $line . ':' . $message['message'] . $identifier;
            }
        }
        foreach ($report['errors'] as $error) {
            if (is_string($error) && trim($error) !== '') {
                $lines[] = trim($error);
            }
        }

        return $lines;
    }

    private function configurationHash(?string $configurationFile): string
    {
        if ($configurationFile === null) {
            return 'sha256:' . hash('sha256', 'default-level-0');
        }
        $hash = hash_file('sha256', $configurationFile);
        if (!is_string($hash)) {
            throw new RuntimeException('Unable to hash PHPStan configuration: ' . $configurationFile);
        }

        return 'sha256:' . $hash;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $removed = $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            if (!$removed) {
                throw new RuntimeException('Unable to remove temporary PHPStan path: ' . $item->getPathname());
            }
        }
        if (!rmdir($path)) {
            throw new RuntimeException('Unable to remove PHPStan temporary directory: ' . $path);
        }
    }
}
