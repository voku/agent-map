<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use InvalidArgumentException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\MapArtifactPaths;

final readonly class CliOptions
{
    /**
     * @param list<string> $paths
     * @param list<string> $scanPaths
     * @param list<string> $excludes
     * @param 'auto'|'structural'|'phpstan'|'existing' $backend
     */
    public function __construct(
        public string $command,
        public ?string $argument,
        public string $root,
        public array $paths,
        public bool $pathsProvided,
        public array $scanPaths,
        public bool $scanPathsProvided,
        public string $out,
        public string $index,
        public string $database,
        public string $cases,
        public string $format,
        public int $limit,
        public int $symbolLimit,
        public int $methodLimit,
        public string $base,
        public array $excludes,
        public bool $excludesProvided,
        public bool $help,
        public bool $merge,
        public bool $semantic,
        public string $backend,
        public ?string $phpStanConfig,
        public ?string $phpStanMemoryLimit,
        public int $contextBudget,
        public int $maxFiles,
        public int $maxCallers,
        public int $maxCallees,
        public int $maxTests,
        public int $maxTypeDefinitions,
        public int $watchIntervalMilliseconds,
        public MapArtifactPaths $artifacts,
        public Languages $languages,
        public bool $ifExists = false,
        public bool $withSearch = false,
    ) {
    }

    /** @param list<string> $tokens */
    public static function parse(
        array $tokens,
        ?MapArtifactPaths $artifacts = null,
        ?string $defaultRoot = null,
        string $commandPrefix = 'agent-map',
        ?Languages $known = null,
    ): self {
        $command = array_shift($tokens);
        if ($command === null || $command === '') {
            throw new InvalidArgumentException('Missing command. Run ' . $commandPrefix . ' help.');
        }
        if (in_array($command, ['-h', '--help'], true)) {
            $command = 'help';
        }
        $commands = ['help', 'build', 'refresh', 'watch', 'query', 'file', 'file-links', 'symbols', 'stale', 'summary', 'changed', 'related', 'stats', 'scope', 'callers', 'callees', 'context', 'search-index', 'search', 'extract-worker'];
        if (!in_array($command, $commands, true)) {
            throw new InvalidArgumentException('Unknown command: ' . $command);
        }

        $values = [
            'root' => $defaultRoot ?? (getcwd() ?: '.'),
            'paths' => '.',
            'scan' => '',
            'out' => '',
            'index' => '',
            'database' => '',
            'cases' => 'tests/fixtures/search-cases.json',
            'format' => in_array($command, ['build', 'refresh', 'watch'], true) ? 'json' : 'text',
            'limit' => $command === 'scope' ? '10' : '20',
            'symbol-limit' => '10',
            'method-limit' => '10',
            'base' => 'main',
            'backend' => 'auto',
            'languages' => PhpLanguage::NAME,
            'phpstan-config' => '',
            'phpstan-memory-limit' => '',
            'context-budget' => '60000',
            'max-files' => '20',
            'max-callers' => '10',
            'max-callees' => '10',
            'max-tests' => '10',
            'max-type-definitions' => '10',
            'interval' => '500',
        ];
        $excludes = [];
        $argument = null;
        $help = false;
        $merge = false;
        $semantic = false;
        $ifExists = false;
        $withSearch = false;
        $formatProvided = false;
        $memoryLimitProvided = false;
        $pathsProvided = false;
        $scanPathsProvided = false;
        $excludesProvided = false;

        for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token === '--help' || $token === '-h') {
                $help = true;
                continue;
            }
            if ($token === '--json') {
                $values['format'] = 'json';
                $formatProvided = true;
                continue;
            }
            if ($token === '--merge') {
                $merge = true;
                continue;
            }
            if ($token === '--semantic') {
                $semantic = true;
                continue;
            }
            if ($token === '--if-exists') {
                $ifExists = true;
                continue;
            }
            if ($token === '--with-search') {
                $withSearch = true;
                continue;
            }
            if (!str_starts_with($token, '--')) {
                if ($argument !== null) {
                    throw new InvalidArgumentException('Unexpected argument: ' . $token);
                }
                $argument = $token;
                continue;
            }
            [$name, $value, $consumedNext] = self::readOption($token, $tokens, $i);
            if ($consumedNext) {
                ++$i;
            }
            if ($name === 'exclude') {
                $excludes[] = $value;
                $excludesProvided = true;
                continue;
            }
            if (!array_key_exists($name, $values)) {
                throw new InvalidArgumentException('Unknown option: --' . $name);
            }
            $values[$name] = $value;
            $formatProvided = $formatProvided || $name === 'format';
            $memoryLimitProvided = $memoryLimitProvided || $name === 'phpstan-memory-limit';
            $pathsProvided = $pathsProvided || $name === 'paths';
            $scanPathsProvided = $scanPathsProvided || $name === 'scan';
        }

        // The default memory limit applies only when the analysed root has PHPStan, which is known
        // once --root is parsed; a PHAR or global install finds it in the project, not in itself.
        if (!$memoryLimitProvided && PhpStanSemanticAnalyzer::isAvailable($values['root'])) {
            $values['phpstan-memory-limit'] = '2G';
        }

        if ($ifExists && $command !== 'refresh') {
            throw new InvalidArgumentException('--if-exists is only supported on refresh.');
        }
        if ($withSearch && !in_array($command, ['refresh', 'watch'], true)) {
            throw new InvalidArgumentException('--with-search is only supported on refresh and watch.');
        }

        if (in_array($command, ['query', 'file', 'file-links', 'symbols', 'related', 'scope', 'callers', 'callees', 'context', 'search'], true) && !$help && ($argument === null || $argument === '')) {
            throw new InvalidArgumentException('Missing argument for command: ' . $command);
        }

        // Derived artifacts follow the index the caller named. --index and
        // --database were already redirectable one by one, but the PHPStan result
        // cache was not: it always resolved against the default artifact root. A
        // project that keeps its index elsewhere then wrote the cache to a second
        // location, and a checkout or worktree without that location paid a full
        // semantic analysis again instead of reusing the cache it just built.
        if ($artifacts === null) {
            $artifactSource = in_array($command, ['refresh', 'watch'], true) && $values['index'] !== ''
                ? $values['index']
                : ($values['out'] !== '' ? $values['out'] : $values['index']);
            $artifacts = MapArtifactPaths::forProject(
                $values['root'],
                self::artifactRootFrom($artifactSource),
            );
        }
        // A watcher that builds --out must keep refreshing that same file, not the default index.
        if ($command === 'watch' && $values['index'] === '' && $values['out'] !== '') {
            $values['index'] = $values['out'];
        }
        if (in_array($command, ['build', 'refresh', 'watch'], true)) {
            if (!$formatProvided && $values['out'] !== '' && str_ends_with(strtolower($values['out']), '.toon')) {
                $values['format'] = 'toon';
            }
            // A refresh updates the index it was pointed at. Falling through to
            // the artifact-root default wrote the refreshed map to a second
            // file and left the named index stale for every later run, so
            // `refresh --index=map.json` reported success while map.json never
            // changed.
            if (in_array($command, ['refresh', 'watch'], true) && $values['out'] === '' && $values['index'] !== '') {
                $values['out'] = $values['index'];
                if (!$formatProvided && str_ends_with(strtolower($values['out']), '.toon')) {
                    $values['format'] = 'toon';
                }
            }
            if ($values['out'] === '') {
                $values['out'] = $values['format'] === 'toon' ? $artifacts->indexToon() : $artifacts->indexJson();
            }
        }
        $values['index'] = $values['index'] !== '' ? $values['index'] : $artifacts->indexJson();
        $values['database'] = $values['database'] !== '' ? $values['database'] : $artifacts->searchDatabase();

        $allowedFormats = in_array($command, ['build', 'refresh', 'watch'], true) ? ['json', 'toon'] : ['text', 'json', 'markdown', 'toon'];
        if (!in_array($values['format'], $allowedFormats, true)) {
            throw new InvalidArgumentException('Unknown format for ' . $command . ': ' . $values['format']);
        }
        if (!in_array($values['backend'], ['auto', 'structural', 'phpstan', 'existing'], true)) {
            throw new InvalidArgumentException('Unknown backend: ' . $values['backend']);
        }
        if ($values['backend'] === 'existing' && !in_array($command, ['refresh', 'watch'], true)) {
            throw new InvalidArgumentException('--backend=existing is only supported on refresh and watch.');
        }
        $languages = ($known ?? Languages::known())->only(self::splitList($values['languages']));
        if (!$languages->has(PhpLanguage::NAME)) {
            // PHPStan is the semantic backend of PHP files only. Without PHP in scope there is
            // nothing it could analyse, so the map must not carry its identity.
            if ($values['backend'] === 'phpstan') {
                throw new InvalidArgumentException('--backend=phpstan requires php in --languages.');
            }
            $values['backend'] = 'structural';
        }

        return new self(
            command: $command,
            argument: $argument,
            root: $values['root'],
            paths: self::splitPaths($values['paths']),
            pathsProvided: $pathsProvided,
            scanPaths: self::splitList($values['scan']),
            scanPathsProvided: $scanPathsProvided,
            out: self::artifactPath($values['root'], $values['out']),
            index: self::artifactPath($values['root'], $values['index']),
            database: self::artifactPath($values['root'], $values['database']),
            cases: $values['cases'],
            format: $values['format'],
            limit: self::positiveInt('limit', $values['limit'], 1),
            symbolLimit: self::positiveInt('symbol-limit', $values['symbol-limit'], 1),
            methodLimit: self::positiveInt('method-limit', $values['method-limit'], 0),
            base: $values['base'],
            excludes: $excludes,
            excludesProvided: $excludesProvided,
            help: $help,
            merge: $merge,
            semantic: $semantic,
            backend: $values['backend'],
            phpStanConfig: $values['phpstan-config'] !== '' ? $values['phpstan-config'] : null,
            phpStanMemoryLimit: self::memoryLimit($values['phpstan-memory-limit']),
            contextBudget: self::positiveInt('context-budget', $values['context-budget'], 1),
            maxFiles: self::positiveInt('max-files', $values['max-files'], 1),
            maxCallers: self::positiveInt('max-callers', $values['max-callers'], 0),
            maxCallees: self::positiveInt('max-callees', $values['max-callees'], 0),
            maxTests: self::positiveInt('max-tests', $values['max-tests'], 0),
            maxTypeDefinitions: self::positiveInt('max-type-definitions', $values['max-type-definitions'], 0),
            watchIntervalMilliseconds: self::positiveInt('interval', $values['interval'], 50),
            artifacts: $artifacts,
            languages: $languages,
            ifExists: $ifExists,
            withSearch: $withSearch,
        );
    }

    /**
     * The directory holding a named index is that run's artifact root, so the
     * result cache and search database live beside the index they belong to.
     */
    private static function artifactRootFrom(string $indexPath): ?string
    {
        $indexPath = trim(FilesystemPath::normalize($indexPath));
        if ($indexPath === '') {
            return null;
        }
        $directory = \dirname($indexPath);

        return $directory === '.' ? null : $directory;
    }

    /**
     * @param list<string> $tokens
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function readOption(string $token, array $tokens, int $index): array
    {
        $raw = substr($token, 2);
        if (str_contains($raw, '=')) {
            [$name, $value] = explode('=', $raw, 2);
            if ($value === '') {
                throw new InvalidArgumentException('Empty value for option: --' . $name);
            }

            return [$name, $value, false];
        }
        $value = $tokens[$index + 1] ?? null;
        if (!is_string($value) || $value === '' || str_starts_with($value, '--')) {
            throw new InvalidArgumentException('Missing value for option: --' . $raw);
        }

        return [$raw, $value, true];
    }

    private static function artifactPath(string $root, string $path): string
    {
        $root = FilesystemPath::normalize($root);
        $path = FilesystemPath::normalize($path);
        if (self::isAbsolutePath($path)) {
            return $path;
        }

        if (!self::isAbsolutePath($root)) {
            $cwd = rtrim(FilesystemPath::normalize(getcwd() ?: '.'), '/');
            $root = $root === '.' ? $cwd : $cwd . '/' . $root;
        }

        return rtrim($root, '/') . '/' . ltrim($path, '/');
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || (PHP_OS_FAMILY === 'Windows' && str_starts_with($path, '\\'))
            || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function positiveInt(string $name, string $value, int $minimum): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if (!is_int($integer)) {
            throw new InvalidArgumentException('Invalid ' . $name . ': ' . $value);
        }

        return $integer;
    }

    private static function memoryLimit(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/\A[1-9][0-9]*(?:[KMG])?\z/i', $value) !== 1) {
            throw new InvalidArgumentException('Invalid phpstan-memory-limit: ' . $value);
        }

        return strtoupper($value);
    }

    /** @return list<string> */
    private static function splitList(string $paths): array
    {
        $result = [];
        foreach (explode(',', $paths) as $path) {
            $path = trim($path);
            if ($path !== '') {
                $result[] = $path;
            }
        }

        return $result;
    }

    /** @return list<string> */
    private static function splitPaths(string $paths): array
    {
        $result = self::splitList($paths);

        return $result === [] ? ['.'] : $result;
    }
}
