<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use RuntimeException;
use Throwable;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Context\EditContextPlanner;
use voku\AgentMap\Context\EditContextPolicy;
use voku\AgentMap\Discovery\CallSites;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\Index\SymbolEntry;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\Language\FindsCallers;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationException;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapWatcher;
use voku\AgentMap\Prepare\MapPreparationService;
use voku\AgentMap\Search\ChunkExtractor;
use voku\AgentMap\Search\ChunkInputs;
use voku\AgentMap\Search\HybridSearch;
use voku\AgentMap\Search\Embedding\CorpusEmbeddingProvider;
use voku\AgentMap\Search\SearchBenchmark;
use voku\AgentMap\Search\SearchIndexRefreshRequiredException;
use voku\AgentMap\Search\SearchIndexStore;
use voku\AgentMap\Search\SearchMaintenanceRequest;
use voku\AgentMap\Search\SearchMaintenanceService;
use voku\AgentMap\Search\SearchReadinessInspector;
use voku\AgentMap\Search\SearchVectorSync;
use voku\AgentMap\Inspect\ScopeInspector;
use voku\AgentMap\Inspect\ScopeSelector;
use voku\AgentMap\Inspect\ScopeTarget;

final readonly class AgentMapApplication
{
    /** What `--languages` can name. */
    private Languages $languages;

    public function __construct(
        private OutputFormatter $formatter = new OutputFormatter(),
        private ?MapArtifactPaths $artifacts = null,
        private ?string $defaultRoot = null,
        private string $commandPrefix = 'agent-map',
        ?Languages $languages = null,
    ) {
        $this->languages = $languages ?? Languages::known();
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        array_shift($argv);

        try {
            $options = CliOptions::parse($argv, $this->artifacts, $this->defaultRoot, $this->commandPrefix, $this->languages);
            if ($options->command === 'help' || $options->help) {
                $topic = $options->command === 'help' ? ($options->argument ?? '') : $options->command;
                echo $this->help($topic, $options);
                return 0;
            }

            return match ($options->command) {
                'build' => $this->build($options),
                'refresh' => $this->refresh($options),
                'watch' => $this->watch($options),
                'search-index' => $this->searchIndex($options),
                'search' => $this->search($options),
                'query' => $this->query($options),
                'file' => $this->file($options),
                'stale' => $this->stale($options),
                'summary' => $this->summary($options),
                'changed' => $this->changed($options),
                'related' => $this->related($options),
                'stats' => $this->stats($options),
                'scope' => $this->scope($options),
                'callers' => $this->relations($options, true),
                'callees' => $this->relations($options, false),
                'context' => $this->context($options),
                'extract-worker' => $this->extractWorker(),
                default => 1,
            };
        } catch (MapPreparationException $refusal) {
            // A typed refusal names its owner recovery; printing only the prose would make the
            // host reconstruct the command.
            fwrite(STDERR, $refusal->getMessage() . "\n  " . $refusal->recoveryCommand . "\n");
            return 1;
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");
            return 1;
        }
    }

    private function build(CliOptions $options): int
    {
        $previous = null;
        if ($options->merge && is_file($options->out)) {
            $previous = $this->readIndex($options->out, $options->root);
        }

        $structural = $options->backend === 'structural';
        $index = $this->builder($options)->build(
            $options->root,
            $options->paths,
            $options->excludes,
            $structural ? null : $options->phpStanConfig,
            $structural ? null : $options->phpStanMemoryLimit,
            $previous,
            $structural ? [] : $options->scanPaths,
        );
        (new IndexWriter())->write($index, $options->out, $options->format);
        echo 'Wrote ' . count($index->files) . ' file(s), ' . count($index->relations) . ' relation(s), and ' . count($index->diagnostics) . ' diagnostic(s) to ' . $options->out . "\n";
        if ($index->files === []) {
            // PHPStan would not change that.
            echo 'The map is empty: no ' . implode(' or ', $options->languages->names()) . ' file was found in '
                . implode(', ', $options->paths) . '. agent-map reads ' . implode(', ', $this->languages->names()) . ".\n";
        } elseif ($options->backend === 'auto' && str_ends_with($index->backend, '+structural-only')
            && $options->languages->has(PhpLanguage::NAME)) {
            // Without this, a PHP map silently loses its semantic layer: every file then reports
            // "no semantic records" as if PHPStan had run and found nothing.
            fwrite(STDERR, 'No PHPStan installation found for ' . $options->root
                . ' (neither this process nor the project vendor directory has phpstan/phpstan);'
                . " the map is structural-only. Install phpstan/phpstan in the project for semantic facts,"
                . " or pass --backend=structural to choose this explicitly.\n");
        }

        return 0;
    }

    /**
     * Rebuilds what the index no longer matches through the typed Map owner boundary.
     */
    private function refresh(CliOptions $options): int
    {
        $this->assertNoLanguagesChosen($options);
        $format = match ($options->format) {
            'json' => 'json',
            'toon' => 'toon',
            default => throw new RuntimeException('Map refresh requires json or toon output.'),
        };

        $request = new MapPreparationRequest(
            root: $options->root,
            indexPath: $options->index,
            outputPath: $options->out,
            format: $format,
            paths: $options->paths,
            pathsProvided: $options->pathsProvided,
            scanPaths: $options->scanPaths,
            scanPathsProvided: $options->scanPathsProvided,
            excludes: $options->excludes,
            excludesProvided: $options->excludesProvided,
            backend: $options->backend,
            phpStanConfig: $options->phpStanConfig,
            phpStanMemoryLimit: $options->phpStanMemoryLimit,
            artifacts: $options->artifacts,
            includeRelationsInResult: false,
            known: $this->languages,
        );
        $service = new MapPreparationService();
        $result = $options->ifExists ? $service->refreshIfExists($request) : $service->refresh($request);
        if ($result === null) {
            echo 'Index is absent: ' . $options->index . " (skipped)\n";

            return 0;
        }

        echo $result->message . "\n";

        if (!$options->withSearch) {
            return 0;
        }

        $search = (new SearchMaintenanceService())->refreshIfPresent(new SearchMaintenanceRequest(
            index: $result->index,
            artifacts: $options->artifacts,
            databasePath: $options->database,
        ));

        if ($search->state === 'absent') {
            return 0;
        }
        if (in_array($search->state, ['refused', 'stale', 'failed'], true)) {
            fwrite(STDERR, '[FAIL] ' . $search->message . "\n");

            return 1;
        }

        echo $search->message . "\n";

        return 0;
    }

    /**
     * Long-running refresh: keeps the map current after every file change.
     */
    private function watch(CliOptions $options): int
    {
        $this->assertNoLanguagesChosen($options);
        $format = match ($options->format) {
            'json' => 'json',
            'toon' => 'toon',
            default => throw new RuntimeException('Map watch requires json or toon output.'),
        };

        // One watcher per index: two would only duplicate the work and interleave logs.
        $directory = dirname($options->index);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create index directory: ' . $directory);
        }
        $watchLock = fopen($options->index . '.watch.lock', 'c');
        if ($watchLock === false || !flock($watchLock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another ' . $this->commandPrefix . ' watch is already running for ' . $options->index . '.');
        }

        $stop = false;
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = static function () use (&$stop): void {
                $stop = true;
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }

        $request = new MapPreparationRequest(
            root: $options->root,
            indexPath: $options->index,
            outputPath: $options->out,
            format: $format,
            paths: $options->paths,
            pathsProvided: $options->pathsProvided,
            scanPaths: $options->scanPaths,
            scanPathsProvided: $options->scanPathsProvided,
            excludes: $options->excludes,
            excludesProvided: $options->excludesProvided,
            backend: $options->backend,
            phpStanConfig: $options->phpStanConfig,
            phpStanMemoryLimit: $options->phpStanMemoryLimit,
            artifacts: $options->artifacts,
            includeRelationsInResult: false,
            known: $this->languages,
        );
        // Refused before the banner: "Watching ..." must not precede a watch that cannot run.
        (new MapPreparationService())->assertRefreshSupported($request);

        fwrite(STDERR, 'Watching ' . $options->root . ' every ' . $options->watchIntervalMilliseconds . " ms. Ctrl-C to stop.\n");

        (new MapWatcher())->watch(
            $request,
            $options->watchIntervalMilliseconds,
            static function (string $line): void {
                echo '[' . date('H:i:s') . '] ' . $line . "\n";
            },
            static function () use (&$stop): bool {
                return $stop;
            },
            withSearch: $options->withSearch,
            databasePath: $options->database,
        );

        return 0;
    }

    /**
     * `refresh` and `watch` keep the languages of the map; to accept `--languages` there would look like a way to change them.
     */
    private function assertNoLanguagesChosen(CliOptions $options): void
    {
        if (!$options->languages->isPhpOnly()) {
            throw new RuntimeException(
                $options->command . ' keeps the languages of the map. To change them, build it: ' . $this->commandPrefix . ' build' . Languages::option($options->languages->names()),
            );
        }
    }

    private function semanticInputsChanged(AgentMapIndex $index, CliOptions $options, SemanticScope $scope): bool
    {
        $fingerprint = $index->fingerprint;
        if ($fingerprint === null || $fingerprint->semanticScope === null) {
            return true;
        }
        if ($fingerprint->semanticScope->identitySha256() !== $scope->identitySha256()) {
            return true;
        }

        $configuration = AgentMapBuilder::resolvePhpStanConfiguration($index->root, $options->phpStanConfig);
        if ($configuration !== null) {
            $configurationHash = 'sha256:' . (string) hash_file('sha256', $configuration);
        } elseif ($fingerprint->phpStanConfigSha256 === MapPreparationService::defaultConfigurationHash()) {
            $configurationHash = MapPreparationService::defaultConfigurationHash();
        } else {
            // A map built on a configuration this read did not select is current only while the
            // recorded file is unchanged. Hashing it reads the file; it never executes it.
            $configurationHash = MapPreparationService::recordedConfigurationHash($index);
        }
        if ($fingerprint->phpStanConfigSha256 !== $configurationHash) {
            return true;
        }

        $composerLockHash = is_file($index->root . '/composer.lock') ? hash_file('sha256', $index->root . '/composer.lock') : false;

        return $fingerprint->composerLockSha256 !== (is_string($composerLockHash) ? 'sha256:' . $composerLockHash : 'sha256:none');
    }

    /**
     * One shell argument, quoted only when it would not survive being copied.
     *
     * A remedy that has to be re-quoted by hand before it runs is the same
     * defect as a remedy written in prose, and a project path containing a
     * space is not exotic. Values that need no quoting are printed bare so the
     * ordinary command stays readable.
     */
    private static function shellArgument(string $value): string
    {
        return preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $value) === 1 ? $value : escapeshellarg($value);
    }

    /** @param ?Languages $languages instead of `--languages` */
    private function builder(CliOptions $options, ?Languages $languages = null): AgentMapBuilder
    {
        $languages ??= $options->languages;
        // PHPStan reads PHP alone, so without PHP a map never has its name.
        $semanticAnalyzer = match ($languages->has(PhpLanguage::NAME) ? $options->backend : 'structural') {
            // Decided here, against the analysed root: the builder's own default only sees the
            // PHPStan the running process lists, which a PHAR or global install never does.
            'auto', 'existing' => PhpStanSemanticAnalyzer::isAvailable($options->root)
                ? new PhpStanSemanticAnalyzer($options->artifacts)
                : new StructuralOnlySemanticAnalyzer(),
            'structural' => new StructuralOnlySemanticAnalyzer(),
            'phpstan' => new PhpStanSemanticAnalyzer($options->artifacts),
        };

        return AgentMapBuilder::forLanguages(
            $languages,
            $semanticAnalyzer,
            $options->artifacts,
        );
    }

    /**
     * @param list<FileEntry> $files
     *
     * @return list<string>
     */
    private function indexedDirectories(array $files): array
    {
        $directories = [];
        foreach ($files as $file) {
            $separator = strpos($file->path, '/');
            $directories[$separator === false ? '.' : substr($file->path, 0, $separator)] = true;
        }

        if (isset($directories['.'])) {
            return ['.'];
        }

        return array_keys($directories);
    }

    /**
     * `search-index build|refresh|doctor` - the derived index is a cache, so every subcommand can be
     * re-run at any time; none of them is required for the structural commands to work.
     */
    private function searchIndex(CliOptions $options): int
    {
        $subcommand = $options->argument ?? 'build';
        if (!in_array($subcommand, ['build', 'refresh', 'doctor'], true)) {
            fwrite(STDERR, 'Unknown search-index subcommand: ' . $subcommand . "\n");

            return 1;
        }

        if (!SearchIndexStore::supportsFts5()) {
            fwrite(STDERR, "[FAIL] SQLite FTS5 is not available in this PHP build; the search index cannot be created.\n");

            return 1;
        }

        $index = $this->readIndex($options->index, $options->root, ['files']);
        $store = new SearchIndexStore($this->absolute($options->root, $options->database));

        if ($subcommand === 'doctor') {
            return $this->searchIndexDoctor($index, $store);
        }

        $stale = [];
        foreach ($index->staleEntries() as $entry) {
            $stale[] = $entry['path'];
        }
        if ($stale !== []) {
            fwrite(STDERR, '[FAIL] The map is stale for ' . count($stale) . " file(s); refresh it before indexing.\n");

            return 1;
        }

        $changedPaths = null;
        if ($subcommand === 'refresh') {
            $changedPaths = ChunkInputs::changedPaths($index, $store);
            if ($changedPaths === []) {
                // No chunk needs re-extraction, but the map identity can still have
                // moved: files can leave the scope without any surviving file changing,
                // and a file without a chunk leaves no row. Returning here
                // without reconciling left the recorded snapshot stale forever, so
                // `search doctor` reported a mismatch that no later refresh could
                // clear, and chunks of dropped files stayed searchable.
                $mapPaths = [];
                foreach ($index->files as $file) {
                    $mapPaths[] = $file->path;
                }
                $pruned = $store->pruneMissingPaths($mapPaths);
                // An interrupted refresh committed these chunks and stopped before it embedded them.
                $unembedded = $store->enableVectorSupport() ? $store->pathsMissingVectors() : [];
                if ($unembedded !== []) {
                    $this->embedChunks($store, $unembedded);
                }
                ChunkInputs::record($index, $store);

                echo 'Search index is up to date: ' . $options->database . "\n";
                if ($pruned > 0) {
                    echo '- ' . $pruned . " file(s) pruned: no longer part of the map\n";
                }

                return 0;
            }
        }

        $extractor = new ChunkExtractor();
        $chunks = $extractor->extract($index, $changedPaths);
        $skipped = $store->replaceChunks($chunks, $changedPaths);

        // A refresh names the files it rebuilt; a deleted file is not among them and would otherwise
        // keep its chunks. The map is the authority on what still exists.
        $mapPaths = [];
        foreach ($index->files as $file) {
            $mapPaths[] = $file->path;
        }
        $pruned = $store->pruneMissingPaths($mapPaths);
        // The snapshot goes last: a refresh that stops while embedding must not pass as current.
        $vectorNote = $this->embedChunks($store, $changedPaths);
        ChunkInputs::record($index, $store);

        echo 'Indexed ' . (count($chunks) - $skipped) . ' chunk(s) from ' . count($index->files) . ' file(s) into ' . $options->database . "\n";
        echo '- ' . $vectorNote . "\n";
        if ($extractor->skippedPaths() !== []) {
            echo '- ' . count($extractor->skippedPaths()) . " file(s) not indexed: their source changed after the map was built\n";
        }
        if ($pruned > 0) {
            echo '- ' . $pruned . " file(s) pruned: no longer part of the map\n";
        }
        if ($skipped > 0) {
            echo '- ' . $skipped . " chunk(s) skipped: their canonical symbol id is declared more than once in this repository\n";
        }

        return 0;
    }

    /**
     * Embeds every chunk with the local corpus provider when sqlite-vec is loadable.
     *
     * Not attempted when the extension is missing: the index stays lexical and says so, which is the
     * whole point of probing by calling vec_version() rather than trusting a loader that only warns.
     */
    /** @param list<string>|null $changedPaths */
    private function embedChunks(SearchIndexStore $store, ?array $changedPaths): string
    {
        $provider = $changedPaths === null ? null : $this->corpusProvider($store);
        if ($provider !== null) {
            // Files that an interrupted refresh left without vectors no longer count as changed.
            $changedPaths = array_values(array_unique([...$changedPaths, ...$store->pathsMissingVectors()]));
        }

        return SearchVectorSync::sync($store, $provider, $changedPaths);
    }

    /**
     * Rebuilds the same provider the index was written with. The corpus weighting is derived from
     * the stored chunks, so a query embeds into the same space without any model file on disk.
     *
     * The restoration itself belongs to the store, which owns the metadata it reads; the CLI is
     * one caller of it rather than the definition of it.
     */
    private function corpusProvider(SearchIndexStore $store): ?CorpusEmbeddingProvider
    {
        return $store->semanticProvider();
    }

    private function searchIndexDoctor(AgentMapIndex $index, SearchIndexStore $store): int
    {
        $mapSnapshot = $index->fingerprint === null ? 'sha256:none' : $index->fingerprint->sourceDigest;
        $indexSnapshot = $store->meta('map_snapshot'); // null: the rows belong to no recorded snapshot
        $inputsMatch = ChunkInputs::match($index, $store);
        $failures = $store->integrityFailures();

        echo "[OK] SQLite available\n";
        echo "[OK] FTS5 available\n";
        echo '[' . (SearchIndexStore::supportsFts5() ? 'OK' : 'FAIL') . "] lexical channel\n";
        if ($store->enableVectorSupport()) {
            echo '[OK] vector channel: sqlite-vec ' . ($store->vectorVersion() ?? 'unknown') . ', ' . $store->vectorCount() . " vector(s)\n";
        } else {
            $platform = \voku\AgentGraph\Sqlite\SqliteVecBinary::platform();
            echo '[SKIP] vector channel: no sqlite-vec for ' . ($platform ?? PHP_OS_FAMILY . '/' . php_uname('m'))
                . '; search stays lexical and reports degraded (set '
                . \voku\AgentGraph\Sqlite\SqliteVecBinary::ENVIRONMENT_OVERRIDE . " to point at your own build)\n";
        }
        echo '[' . ($mapSnapshot === $indexSnapshot ? 'OK' : 'FAIL') . '] map snapshot ' . ($mapSnapshot === $indexSnapshot ? 'matches' : 'differs from') . " search index\n";
        echo $inputsMatch
            ? "[OK] indexed signatures match the map\n"
            : "[FAIL] the search index was made from other signatures than the map has, or by another version; run search-index refresh\n";
        echo '[OK] indexed chunks: ' . $store->chunkCount() . "\n";
        foreach ($failures as $failure) {
            echo '[FAIL] ' . $failure . "\n";
        }

        return $failures === [] && $mapSnapshot === $indexSnapshot && $inputsMatch ? 0 : 1;
    }

    private function search(CliOptions $options): int
    {
        $this->assertSearchFormat($options);
        if ($options->argument === 'benchmark') {
            return $this->searchBenchmark($options);
        }

        if (!SearchIndexStore::supportsFts5()) {
            fwrite(STDERR, "[FAIL] SQLite FTS5 is not available in this PHP build.\n");

            return 1;
        }

        $index = $this->readIndex($options->index, $options->root, ['files']);
        $store = $this->openSearchIndex($options, $index);
        $result = (new HybridSearch(embeddings: $options->semantic ? $this->corpusProvider($store) : null))
            ->search($index, $store, (string)$options->argument, $options->limit);

        if ($options->format === 'json') {
            echo JsonOutput::encode($result, 'text');

            return 0;
        }

        echo 'Search: ' . $result['query'] . "\n";
        echo '- mode: ' . $result['effective_mode'] . ($result['degraded'] ? ' (degraded: ' . $result['degraded_reason'] . ')' : '') . "\n";
        if ($result['structural_terms'] !== []) {
            echo '- structural terms: ' . implode(', ', $result['structural_terms']) . "\n";
        }
        if ($result['results'] === []) {
            echo "- no matching chunk; the structural commands remain the exact path\n";
        }
        foreach ($result['results'] as $hit) {
            echo sprintf(
                "  %-8.6f %s:%d-%d  %s [%s]\n",
                $hit['rrf_score'],
                $hit['file_path'],
                $hit['start_line'],
                $hit['end_line'],
                $hit['symbol_id'],
                implode(' ', $hit['reasons']),
            );
        }

        return 0;
    }

    /** Opens the index for a query. A refusal names the command that repairs exactly this index. */
    private function openSearchIndex(CliOptions $options, AgentMapIndex $index): SearchIndexStore
    {
        $database = $this->absolute($options->root, $options->database);
        try {
            return SearchIndexStore::openReadOnly($database);
        } catch (RuntimeException $exception) {
            $operation = match (true) {
                !is_file($database) => 'build',
                $exception instanceof SearchIndexRefreshRequiredException => 'refresh',
                default => throw $exception,
            };

            throw new RuntimeException(
                $exception->getMessage() . "\n  "
                . SearchReadinessInspector::recoveryCommand($operation, $index, $options->index, $database, $this->commandPrefix),
                previous: $exception,
            );
        }
    }

    /**
     * `search benchmark` - the gate for every later ranking change. It reports each channel
     * separately, because an aggregate number would hide a hybrid ranking that wins on conceptual
     * queries by losing on exact ones.
     */
    private function searchBenchmark(CliOptions $options): int
    {
        if (!SearchIndexStore::supportsFts5()) {
            fwrite(STDERR, "[FAIL] SQLite FTS5 is not available in this PHP build.\n");

            return 1;
        }

        $index = $this->readIndex($options->index, $options->root, ['files']);
        $store = $this->openSearchIndex($options, $index);
        $provider = $options->semantic ? $this->corpusProvider($store) : null;
        $report = (new SearchBenchmark(new HybridSearch(embeddings: $provider), $provider))
            ->run($index, $store, $this->absolute($options->root, $options->cases));

        if ($options->format === 'json') {
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";

            return 0;
        }

        echo 'Benchmark: ' . $report['case_count'] . " case(s)\n";
        /** @var array<string, array<string, array{cases: int, recall_at_5: float, mrr_at_10: float}>> $categories */
        $categories = $report['categories'];
        printf("%-22s %-12s %6s %10s %10s\n", 'category', 'channel', 'cases', 'recall@5', 'mrr@10');
        foreach ($categories as $category => $channels) {
            foreach ($channels as $channel => $metrics) {
                printf(
                    "%-22s %-12s %6d %10.3f %10.3f\n",
                    $category,
                    $channel,
                    $metrics['cases'],
                    $metrics['recall_at_5'],
                    $metrics['mrr_at_10'],
                );
            }
        }

        return 0;
    }

    private function absolute(string $root, string $path): string
    {
        return str_starts_with($path, '/') ? $path : rtrim(FilesystemPath::normalize($root), '/') . '/' . $path;
    }

    private function query(CliOptions $options): int
    {
        $index = $this->readIndex($options->index, $options->root, ['files']);
        $this->warnIfStale($index->staleEntries(), $options);
        $result = $index->query((string) $options->argument);
        $files = array_slice($result->files, 0, $options->limit);
        echo $this->formatter->render([
            'type' => 'query',
            'title' => (string) $options->argument,
            'query' => (string) $options->argument,
            'match_type' => $result->matchType,
            'files' => $this->formatter->filesPayload($files, $options->symbolLimit, $options->methodLimit),
            'include_namespace' => false,
            'files_omitted' => count($result->files) - count($files),
            'limit' => $options->limit,
        ], $options->format);
        if ($result->files === [] && in_array($options->format, ['text', 'markdown'], true)) {
            echo $this->coverageNote($index);
        }

        return 0;
    }

    /** What an empty answer cannot see: a map of single paths does not know the rest of the project. */
    private function coverageNote(AgentMapIndex $index): string
    {
        $scope = SemanticScope::ofMap($index);
        if ($scope->coversRoot($index->root)) {
            return '';
        }

        $omitted = count($scope->paths) - 10;

        return 'This map covers only ' . implode(', ', array_slice($scope->paths, 0, 10)) . ($omitted > 0 ? ' and ' . $omitted . ' more path(s)' : '')
            . ". Files outside these paths were not searched.\n";
    }

    private function file(CliOptions $options): int
    {
        $index = $this->readIndex($options->index, $options->root, ['files']);
        $file = $index->file((string) $options->argument);
        if ($file === null) {
            fwrite(STDERR, 'File not found in index: ' . $options->argument . "\n");
            return 1;
        }

        $this->warnIfStale($index->staleEntries(), $options);
        echo $this->formatter->render([
            'type' => 'file',
            'title' => $file->path,
            'files' => [$this->formatter->filePayload($file, $options->symbolLimit, $options->methodLimit)],
            'include_namespace' => true,
        ], $options->format);

        return 0;
    }

    private function stale(CliOptions $options): int
    {
        $index = $this->readIndex($options->index, $options->root, ['files']);
        $stale = $index->staleEntries();
        echo $this->formatter->render([
            'type' => 'stale',
            'title' => 'Stale indexed files',
            'ok' => $stale === [],
            'stale' => $stale,
        ], $options->format);

        return $stale === [] ? 0 : 1;
    }

    private function summary(CliOptions $options): int
    {
        $index = $this->readIndex($options->index, $options->root, ['files']);
        $this->warnIfStale($index->staleEntries(), $options);
        echo $this->formatter->render([
            'type' => 'summary',
            'title' => 'Agent Map Summary',
            ...$index->summaryCounts(),
            'top_namespaces' => $index->topNamespaces(5),
            'top_directories' => $index->topDirectories(5),
            'entrypoints' => $this->entrypoints($index->root),
        ], $options->format);

        return 0;
    }

    private function stats(CliOptions $options): int
    {
        $index = $this->readIndex($options->index, $options->root, ['files']);
        $this->warnIfStale($index->staleEntries(), $options);
        echo $this->formatter->render([
            'type' => 'stats',
            'title' => 'Agent Map Stats',
            'files' => count($index->files),
            'symbols' => $index->summaryCounts()['symbols'],
            'methods' => $index->methodCount(),
            'index_size' => $this->humanSize($options->index),
            'largest_files' => $index->largestFiles($options->limit),
        ], $options->format);

        return 0;
    }

    private function changed(CliOptions $options): int
    {
        $index = $this->readIndex($options->index, $options->root, ['files']);
        $this->warnIfStale($index->staleEntries(), $options);
        $changed = $this->changedPhpFiles($index->root, $options->base);
        $files = [];
        $unindexed = [];
        foreach ($changed as $path) {
            $file = $index->file($path);
            if ($file === null) {
                $unindexed[] = $path;
            } else {
                $files[] = $file;
            }
        }

        $shownFiles = array_slice($files, 0, $options->limit);
        $shownUnindexed = array_slice($unindexed, 0, $options->limit);
        echo $this->formatter->render([
            'type' => 'changed',
            'title' => 'Changed PHP files',
            'base' => $options->base,
            'files' => $this->formatter->filesPayload($shownFiles, $options->symbolLimit, $options->methodLimit),
            'files_omitted' => count($files) - count($shownFiles),
            'unindexed' => $shownUnindexed,
            'unindexed_omitted' => count($unindexed) - count($shownUnindexed),
            'limit' => $options->limit,
        ], $options->format);

        // Empty Git results stay a non-zero status so scripts can distinguish "nothing changed"
        // from a successful listing, matching related/callers empty-result exits.
        return $changed === [] ? 1 : 0;
    }

    private function related(CliOptions $options): int
    {
        $index = $this->currentIndexForRead($options, ['files']);
        $result = $index->query((string) $options->argument);
        $sourceMatches = array_values(array_filter($result->files, fn (FileEntry $file): bool => !$this->looksLikeTestPath($file->path)));
        if ($sourceMatches === []) {
            $sourceMatches = $result->files;
        }

        $primary = array_slice($sourceMatches, 0, $options->limit);
        $contextSources = array_slice($sourceMatches, 0, max(10, $options->limit * 3));
        $likelyTests = $index->likelyTestFilesFor($contextSources, $options->limit);
        $sameNamespace = $index->sameNamespaceFilesFor($contextSources, $options->limit);
        $mentions = $this->mentionFiles($index, (string) $options->argument, [...$primary, ...$likelyTests], $options->limit);

        // likely_tests/same_namespace/mentions are context, not the answer to
        // the query: a full per-file symbol/method dump on all three (on top
        // of primary) is what made a default `related` call ~15x bigger than
        // a focused query for the same term. They keep the requested --limit
        // file count but render as bare paths; primary keeps full detail.
        echo $this->formatter->render([
            'type' => 'related',
            'title' => 'Related: ' . (string) $options->argument,
            'query' => (string) $options->argument,
            'match_type' => $result->matchType,
            'primary' => $this->formatter->filesPayload($primary, $options->symbolLimit, $options->methodLimit),
            'files_omitted' => count($sourceMatches) - count($primary),
            'limit' => $options->limit,
            'likely_tests' => $this->formatter->filesPayload($likelyTests, 0, 0),
            'same_namespace' => $this->formatter->filesPayload($sameNamespace, 0, 0),
            'mentions' => $this->formatter->filesPayload($mentions, 0, 0),
        ], $options->format);

        return $primary === [] ? 1 : 0;
    }

    /**
     * Read the index an exact answer needs, bringing it current when that is safe.
     *
     * A stale index used to end the conversation: `scope` threw "Agent map is
     * stale. Rebuild it before inspecting a scope." with no index path, no stale
     * count and no command, so the host had to remember `stale` -> `refresh` ->
     * re-issue. Editing an unrelated Markdown file was enough to trigger it, and a
     * tool that answers a maintenance errand instead of the question loses to `rg`,
     * which has no freshness concept at all.
     *
     * Repair here is deliberately narrow. It runs only when the index and this run
     * resolve the same backend, which is the same guard `refresh` applies before
     * merging, so PHPStan evidence is never quietly downgraded to structural-only.
     * It reuses the scope the index recorded rather than the wider search scope, so
     * indexed coverage cannot widen. Anything else keeps failing closed, and now
     * says which index it judged and exactly what to run.
     */
    /**
     * The observation scope the index itself recorded, ignoring this command's flags.
     *
     * `semanticScope()` deliberately honours `--paths`, `--exclude` and `--scan`,
     * which is right for `build` and `refresh`: those commands exist to change what
     * is observed. `CliOptions` accepts the same flags on read commands, so reusing
     * that method here would let `scope Foo::bar --paths=other/place` persist a
     * different observation scope as a side effect of asking a question. A read
     * answers from the configured envelope; it never reconfigures it.
     */
    private function recordedSemanticScope(AgentMapIndex $index): SemanticScope
    {
        $stored = $index->fingerprint?->semanticScope;
        if ($stored === null) {
            return new SemanticScope(
                paths: $this->indexedDirectories($index->files),
                excludes: [],
                scanDirectories: [],
            );
        }

        return str_ends_with($index->backend, '+structural-only') ? SemanticScope::ofMap($index) : $stored;
    }

    /**
     * The same incremental merge `refresh` performs, for one read.
     *
     * Returns the refreshed index, or null plus the reason it could not be produced.
     * A parse failure, a PHPStan failure and an I/O failure are different problems
     * and the host needs to know which one it has; collapsing them all into "refresh
     * it explicitly" turns a diagnosable fault into a maintenance errand.
     *
     * The note goes to STDERR: a repair that changed the index on disk is never
     * silent, and it stays out of the machine-readable answer on STDOUT.
     *
     * @return array{0: AgentMapIndex|null, 1: Throwable|null}
     */
    private function refreshForRead(
        CliOptions $options,
        AgentMapIndex $index,
        AgentMapBuilder $builder,
        SemanticScope $semanticScope,
        string $format,
    ): array {
        $structural = !str_ends_with($builder->backend(), '+phpstan');
        $phpStanRefresh = !$structural
            && PhpStanSemanticAnalyzer::isAvailable($index->root)
            && str_ends_with($index->backend, '+phpstan');
        // As in `refresh`: a map of other languages is not patched.
        $rebuild = $phpStanRefresh || Languages::namesOfBackend($index->backend) !== [PhpLanguage::NAME];

        $stale = $index->staleEntries();
        $changed = [];
        foreach ($stale as $entry) {
            if ($entry['reason'] !== 'missing') {
                $changed[$entry['path']] = true;
            }
        }

        // Announced before the work, not after: a PHPStan-backed repair re-analyses the
        // recorded semantic scope and can take tens of seconds, which is the same work a
        // manual `refresh` would do but arrives unannounced in the middle of a read that
        // is normally instant. The host should see why it is waiting while it waits.
            // Deleted files are stale too, and they are not in `$changed`: counting that
        // list alone announced "Repairing 0 stale file(s)" for a removal.
        fwrite(
            \STDERR,
            'Repairing ' . count($stale) . ' stale file(s) in ' . $options->index . " before answering.\n",
        );

        try {
            // Build against the scope the index recorded, never only the files that happened
            // to change: a rebuild without a previous index records exactly the paths it gets,
            // so a later refresh would stop looking anywhere else. A patched index names the
            // changed files as well, because its recorded exclude rules may cover one of them.
            // Every observation input comes from the index, not from this command.
            // `$options->root` is the working directory the question was asked from, so
            // a stale read run from elsewhere would rebuild the index against the wrong
            // project; and taking excludes or scan directories from the read would drop
            // or add coverage the index recorded.
            $rebuilt = $builder->build(
                $index->root,
                $rebuild ? $semanticScope->paths : [...$semanticScope->paths, ...array_keys($changed)],
                $rebuild ? $semanticScope->excludes : [],
                $structural ? null : $options->phpStanConfig,
                $structural ? null : $options->phpStanMemoryLimit,
                $rebuild ? null : $index,
                $structural ? [] : $semanticScope->scanDirectories,
            );
            (new IndexWriter())->write($rebuilt, $options->index, $format);
        } catch (Throwable $exception) {
            return [null, $exception];
        }

        return [$rebuilt, null];
    }

    /** @param list<string>|null $sections the sections the answer needs, or null for the whole map */
    private function currentIndexForRead(CliOptions $options, ?array $sections = null): AgentMapIndex
    {
        $index = $this->readIndex($options->index, $options->root, $sections);
        $semanticScope = $this->recordedSemanticScope($index);

        // Source hashes are not the whole definition of "current". A PHPStan-backed
        // index also depends on its configuration and on composer.lock, and those can
        // move while every indexed file's hash stays identical. `refresh` already knows
        // this; a read that answered from stale semantic evidence would be reporting
        // callers and types from the previous observation envelope, which is exactly
        // what the PHPStan backend is being paid for. The `+phpstan` gate mirrors
        // refresh: without a stored semantic scope the check always reports a change,
        // which would repair a structural index on every single read.
        $semanticInputsChanged = str_ends_with($index->backend, '+phpstan')
            && PhpStanSemanticAnalyzer::isAvailable($index->root)
            && $this->semanticInputsChanged($index, $options, $semanticScope);

        if ($index->staleEntries() === [] && !$semanticInputsChanged) {
            return $index;
        }
        if ($sections !== null) {
            // A repair patches the whole map.
            return $this->currentIndexForRead($options);
        }
        // A repair without --phpstan-config would rebuild a map built on another configuration with
        // the default one. It refuses exactly as `refresh` does, before anything is written.
        (new MapPreparationService())->assertConfigurationProvenance(new MapPreparationRequest(
            root: $options->root,
            indexPath: $options->index,
            outputPath: $options->index,
            format: (new IndexReader())->detectFormat($options->index) === 'toon' ? 'toon' : 'json',
            paths: $semanticScope->paths,
            pathsProvided: false,
            scanPaths: [],
            scanPathsProvided: false,
            excludes: [],
            excludesProvided: false,
            backend: $options->backend,
            phpStanConfig: $options->phpStanConfig,
            phpStanMemoryLimit: $options->phpStanMemoryLimit,
            artifacts: $options->artifacts,
        ), $index);
        $languages = Languages::namesOfBackend($index->backend);
        $known = array_diff($languages, $this->languages->names()) === [];
        $builder = $this->builder($options, $known ? $this->languages->only($languages) : null);
        if ($index->backend !== $builder->backend()) {
            $structuralOnly = str_ends_with($index->backend, '+structural-only');
            $rebuiltBackend = $known ? $builder->backend() : $index->backend;

            throw new RuntimeException(
                'Cannot use ' . $options->index . ': it is stale in ' . count($index->staleEntries())
                . ' file(s), it carries backend "' . $index->backend . '" and this run resolves "'
                . $builder->backend() . '". An incremental repair cannot merge two semantic backends.'
                . ' Run a full build:'
                . "\n  " . $this->commandPrefix . ' build'
                . ' --root=' . self::shellArgument($index->root)
                . ' --paths=' . self::shellArgument(implode(',', $semanticScope->paths))
                . implode('', array_map(static fn (string $exclude): string => ' --exclude=' . self::shellArgument($exclude), $semanticScope->excludes))
                . ' --out=' . self::shellArgument($options->index)
                . AgentMapBuilder::languagesOptionForBackend($index->backend)
                . ($structuralOnly ? ' --backend=structural' : '')
                . ($structuralOnly || $rebuiltBackend === $index->backend
                    ? ''
                    : "\nThe rebuilt index will carry \"" . $rebuiltBackend . '", not "' . $index->backend . '".'),
            );
        }

        $format = (new IndexReader())->detectFormat($options->index);
        [$refreshed, $failure] = $this->refreshForRead($options, $index, $builder, $semanticScope, $format);
        if ($refreshed === null) {
            throw new RuntimeException(
                'Cannot use ' . $options->index . ': the repair failed with: '
                . ($failure?->getMessage() ?? 'no reported reason')
                . "\nThe index was left unchanged. Refresh it explicitly:"
                . "\n  " . $this->commandPrefix . ' refresh --index=' . self::shellArgument($options->index)
                // Without the recorded root the remedy targets whatever directory it is
                // pasted into, and without the backend a structural index resolves `auto`
                // and refuses on the mismatch this repair already avoided.
                . ' --root=' . self::shellArgument($index->root)
                . ' --backend=' . (str_ends_with($index->backend, '+phpstan') ? 'phpstan' : 'structural'),
                previous: $failure,
            );
        }

        return $refreshed;
    }

    /**
     * An index is project data and can be committed by a repository contributor.
     * Never let its recorded root choose which project this CLI reads or updates.
     * The caller may select another project explicitly with --root after reviewing it.
     *
     * @param list<string>|null $sections
     */
    private function readIndex(string $path, string $expectedRoot, ?array $sections = null): AgentMapIndex
    {
        try {
            return (new IndexReader())->readForRoot($path, $expectedRoot, sections: $sections);
        } catch (RuntimeException $exception) {
            if (!str_starts_with($exception->getMessage(), 'Index file not found: ')) {
                throw $exception;
            }

            throw new RuntimeException(
                $exception->getMessage()
                . "\n  " . $this->commandPrefix . ' build --root=' . self::shellArgument($expectedRoot)
                . ' --out=' . self::shellArgument($path),
                previous: $exception,
            );
        }
    }

    private function scope(CliOptions $options): int
    {
        $index = $this->currentIndexForRead($options);

        $selection = (new ScopeSelector())->select($index, (string) $options->argument);
        if ($selection->status === 'not_found') {
            if ($options->format !== 'text') {
                echo $this->formatter->render([
                    'type' => 'scope_not_found',
                    'title' => 'Not found: ' . (string) $options->argument,
                    'query' => (string) $options->argument,
                    'candidates' => $selection->candidates,
                ], $options->format);
            } else {
                $msg = 'No indexed class, method, or function matches: ' . $options->argument . "\n";
                if ($selection->candidates !== []) {
                    $msg .= "Did you mean:\n- " . implode("\n- ", $selection->candidates) . "\n";
                }
                fwrite(STDERR, $msg);
            }

            return 1;
        }

        if ($selection->status === 'ambiguous') {
            echo $this->formatter->render([
                'type' => 'scope_ambiguous',
                'title' => 'Ambiguous: ' . (string) $options->argument,
                'query' => (string) $options->argument,
                'candidates' => $selection->candidates,
            ], $options->format);

            return 1;
        }

        $target = $selection->target;
        if ($target === null) {
            return 1;
        }

        $inspection = (new ScopeInspector())->inspect($index, $target, $options->limit);
        echo $this->formatter->render([
            'type' => 'scope',
            'title' => $target->label,
            ...$inspection->toArray(),
        ], $options->format);

        return 0;
    }


    private function relations(CliOptions $options, bool $incoming): int
    {
        $index = $this->currentIndexForRead($options);
        $selection = (new ScopeSelector())->select($index, (string) $options->argument);
        if ($selection->status === 'ambiguous' && !str_contains((string) $options->argument, '::')) {
            throw new RuntimeException('Several declarations have the name ' . $options->argument . ': ' . implode(', ', $selection->candidates));
        }
        $target = $selection->target;
        $file = $target === null ? null : $index->file($target->file);
        if ($target !== null && $file !== null && $file->language !== PhpLanguage::NAME) {
            return $this->relationsOfOtherLanguage($options, $index, $file, $target, $incoming);
        }
        $method = $index->resolveMethod((string) $options->argument);
        $externalContracts = [];
        if ($incoming) {
            ['relations' => $relations, 'external_contracts' => $externalContracts] = CallSites::of($index, $method->id);
        } else {
            // An instantiation runs the constructor of the class it names, so it is a callee as well.
            $relations = [...$index->outgoing($method->id, 'calls'), ...$index->outgoing($method->id, 'instantiates')];
        }
        $total = count($relations);
        $relations = array_slice($relations, 0, $options->limit);
        // A call whose receiver type PHPStan could not resolve has no target, so it never appears above. Listing the
        // calls that use this method's name keeps such callers visible as unknown instead of silently absent.
        $unresolved = [];
        if ($incoming && $method->file->language === PhpLanguage::NAME) {
            foreach ($index->relations as $relation) {
                if ($relation->kind === 'calls' && $relation->resolution === 'dynamic' && $relation->memberName !== null
                    && strcasecmp($relation->memberName, $method->method->name) === 0
                    && !in_array($method->id, $relation->targetIds, true)) {
                    $unresolved[] = $relation;
                }
            }
        }
        $unresolvedTotal = count($unresolved);
        $unresolved = array_slice($unresolved, 0, $options->limit);
        // Call edges come from PHPStan, which analyses PHP only: a structural-only map, or a target in a
        // non-PHP file, has none recorded, so an empty answer there means "not analysed", not "no callers".
        $callEdgesUnknownReason = match (true) {
            $method->file->language !== PhpLanguage::NAME => 'non_php_target',
            str_ends_with($index->backend, '+structural-only') => 'structural_only',
            default => null,
        };
        echo $this->formatter->render([
            'type' => 'relations',
            'title' => ($incoming ? 'Callers of ' : 'Callees of ') . $method->owner->fqn . '::' . $method->method->name,
            'target' => $method->id,
            'relations' => array_map(static fn ($relation): array => $relation->toArray(), $relations),
            'relations_omitted' => $total - count($relations),
            // A JSON reader sees only the count; naming the cap tells it which option lists the rest.
            'limit' => $options->limit,
            'call_edges' => $callEdgesUnknownReason === null,
            'call_edges_unknown_reason' => $callEdgesUnknownReason,
            'unresolved_receiver_calls' => array_map(static fn ($relation): array => $relation->toArray(), $unresolved),
            'unresolved_receiver_calls_omitted' => $unresolvedTotal - count($unresolved),
            // Code outside the map calls the method through these, for example a library that runs a visitor.
            'external_contracts' => $externalContracts,
        ], $options->format);

        return $relations === [] && $unresolved === [] ? 1 : 0;
    }

    /** What is in no map, because PHPStan reads PHP alone, and what the tool of the language knows of it. */
    private function relationsOfOtherLanguage(CliOptions $options, AgentMapIndex $index, FileEntry $file, ScopeTarget $target, bool $incoming): int
    {
        $language = $incoming && $this->languages->has($file->language) ? $this->languages->only([$file->language])->all()[0] : null;
        $id = $target->sourceId ?? $target->label;
        $relations = [];
        $reason = 'non_php_target';
        $message = null;
        if ($language instanceof FindsCallers) {
            $name = substr($target->label, (int) strpos($target->label, '#') + 1);
            try {
                foreach ($language->callersOf($index->root, $file->namespace, $name) as $caller) {
                    $in = $index->file($caller['file']);
                    $prefix = ($in->namespace ?? '') . '.';
                    $fqn = $caller['file'] . '#' . (str_starts_with($caller['name'], $prefix) ? substr($caller['name'], strlen($prefix)) : $caller['name']);
                    $declared = array_values(array_filter($in->symbols ?? [], static fn (SymbolEntry $symbol): bool => $symbol->fqn === $fqn))[0] ?? null;
                    $line = $declared->lineStart ?? $caller['line'];
                    $relations[] = RelationEntry::create($declared?->id() ?? $caller['kind'] . ':' . $fqn, 'uses', [$id], $caller['file'], $line, $declared->lineEnd ?? $line, $language->name());
                }
                $reason = null;
            } catch (RuntimeException $exception) {
                $reason = 'tool_failed';
                $message = $exception->getMessage();
            }
        }
        $shown = array_slice($relations, 0, $options->limit);
        echo $this->formatter->render([
            'type' => 'relations',
            'title' => ($incoming ? 'Callers of ' : 'Callees of ') . $target->label,
            'target' => $id,
            'relations' => array_map(static fn (RelationEntry $relation): array => $relation->toArray(), $shown),
            'relations_omitted' => count($relations) - count($shown),
            'limit' => $options->limit,
            'call_edges' => $reason === null,
            'call_edges_unknown_reason' => $reason,
            'call_edges_message' => $message,
            'unresolved_receiver_calls' => [],
            'unresolved_receiver_calls_omitted' => 0,
            'external_contracts' => [],
        ], $options->format);

        return $relations === [] ? 1 : 0;
    }

    private function context(CliOptions $options): int
    {
        $index = $this->currentIndexForRead($options);
        $plan = (new EditContextPlanner())->plan(
            $index,
            (string) $options->argument,
            new EditContextPolicy(
                maximumSourceBytes: $options->contextBudget,
                maximumFiles: $options->maxFiles,
                maximumCallers: $options->maxCallers,
                maximumCallees: $options->maxCallees,
                maximumTests: $options->maxTests,
                maximumTypeDefinitions: $options->maxTypeDefinitions,
            ),
        );
        echo $this->formatter->render($plan->toArray(), $options->format);

        return 0;
    }

    /**
     * @param list<array{path: string, reason: string}> $stale
     */
    private function warnIfStale(array $stale, CliOptions $options): void
    {
        if ($stale !== []) {
            fwrite(
                STDERR,
                // A build would need the paths and the languages of the map; a refresh takes them from it.
                'WARNING: index is stale. Renew it with ' . $this->commandPrefix
                . ' refresh --backend=existing --root=' . self::shellArgument($options->root)
                . ' --index=' . self::shellArgument($options->index)
                . ' --out=' . self::shellArgument($options->index) . ".\n",
            );
        }
    }

    /**
     * @return list<string>
     */
    private function entrypoints(string $root): array
    {
        $entrypoints = [];
        foreach (glob($root . '/bin/*') ?: [] as $file) {
            if (is_file($file)) {
                $entrypoints[] = 'bin/' . basename($file);
            }
        }

        foreach (glob($root . '/src/*Cli*.php') ?: [] as $file) {
            if (is_file($file)) {
                $entrypoints[] = 'src/' . basename($file);
            }
        }

        foreach (glob($root . '/scripts/private/*cli*.php') ?: [] as $file) {
            if (is_file($file)) {
                $entrypoints[] = 'scripts/private/' . basename($file);
            }
        }

        foreach (glob($root . '/scripts/private/*_cli.php') ?: [] as $file) {
            if (is_file($file)) {
                $entrypoints[] = 'scripts/private/' . basename($file);
            }
        }

        $entrypoints = array_values(array_unique($entrypoints));
        sort($entrypoints);

        return array_slice($entrypoints, 0, 10);
    }

    /** @return list<string> git pathspecs for every suffix the map indexes */
    private static function phpPathspecs(): array
    {
        return array_map(static fn (string $extension): string => '*' . $extension, PhpFileFinder::EXTENSIONS);
    }

    /**
     * @return list<string>
     */
    private function changedPhpFiles(string $root, string $base): array
    {
        $this->assertGitWorkTreeRoot($root);

        $files = [
            ...$this->gitChangedPhpFiles($root, ['diff', '-z', '--name-only', $base . '...HEAD', '--', ...self::phpPathspecs()], true),
            ...$this->gitChangedPhpFiles($root, ['diff', '-z', '--name-only', '--', ...self::phpPathspecs()]),
            ...$this->gitChangedPhpFiles($root, ['diff', '-z', '--cached', '--name-only', '--', ...self::phpPathspecs()]),
            ...$this->gitChangedPhpFiles($root, ['ls-files', '-z', '--others', '--exclude-standard', '--', ...self::phpPathspecs()]),
        ];

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * Refuses unless Git itself reports $root as the top of a work tree. A linked worktree or a
     * submodule has a `.git` file instead of a directory, so the shape of `.git` cannot answer
     * this (GH-223). Asking for the path to the top (`--show-cdup`) avoids comparing path
     * spellings, which differ for symlinks, letter case and Cygwin.
     */
    private function assertGitWorkTreeRoot(string $root): void
    {
        $process = proc_open(
            ['git', 'rev-parse', '--is-inside-work-tree', '--show-cdup'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            self::gitEnvironment(),
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start git.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $lines = explode("\n", str_replace("\r\n", "\n", $stdout));

        if ($exitCode !== 0 || trim($lines[0]) !== 'true' || trim($lines[1] ?? '') !== '') {
            throw new RuntimeException(
                'Changed requires a Git repository at index root: ' . $root . ($stderr !== '' ? ' (' . $stderr . ')' : ''),
            );
        }
    }

    /**
     * The inherited environment without Git's repository-location variables. A hook or wrapper that
     * exports GIT_DIR would otherwise make git treat any directory as the work tree it names.
     *
     * @return array<string, string>
     */
    private static function gitEnvironment(): array
    {
        $environment = array_filter(getenv(), 'is_string');
        // GIT_INDEX_FILE stays: it names no repository, and during `git commit -a` it is the index the
        // commit is built from, which `diff --cached` must read.
        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY'] as $name) {
            unset($environment[$name]);
        }

        return $environment;
    }

    /**
     * @param list<string> $args
     * @return list<string>
     */
    private function gitChangedPhpFiles(string $root, array $args, bool $allowFailure = false): array
    {
        $process = proc_open(
            ['git', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            self::gitEnvironment(),
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start git diff.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            if ($allowFailure) {
                fwrite(STDERR, 'WARNING: git diff failed for base comparison; continuing with working-tree changes.' . "\n");

                return [];
            }

            throw new RuntimeException(trim((string) $stderr) ?: 'git diff failed');
        }

        $files = [];
        foreach (explode("\0", (string) $stdout) as $file) {
            if (PhpFileFinder::isPhpSource($file)) {
                $files[] = str_replace('\\', '/', $file);
            }
        }

        return $files;
    }

    /**
     * @param list<FileEntry> $primary
     * @return list<FileEntry>
     */
    private function mentionFiles(AgentMapIndex $index, string $term, array $primary, int $limit): array
    {
        $primaryPaths = array_map(static fn (FileEntry $file): string => $file->path, $primary);
        $matches = [];
        foreach ($index->files as $file) {
            if ($file->symbols === [] || in_array($file->path, $primaryPaths, true)) {
                continue;
            }

            $absolute = $index->root . '/' . $file->path;
            if (is_file($absolute) && str_contains((string) file_get_contents($absolute), $term)) {
                $matches[] = $file;
            }

            if (count($matches) >= $limit) {
                break;
            }
        }

        return $matches;
    }

    private function looksLikeTestPath(string $path): bool
    {
        $normalized = strtolower(str_replace('\\', '/', $path));
        $segments = explode('/', $normalized);
        $fileName = array_pop($segments);

        return in_array('tests', $segments, true)
            || in_array('test', $segments, true)
            || str_ends_with($fileName, 'test.php')
            || str_ends_with($fileName, 'cest.php');
    }

    private function humanSize(string $path): string
    {
        if (!is_file($path)) {
            return 'unknown';
        }

        $bytes = filesize($path);
        if (!is_int($bytes)) {
            return 'unknown';
        }

        $relPath = MapArtifactPaths::relationsFileFor($path);
        if (is_file($relPath)) {
            $relBytes = filesize($relPath);
            if (is_int($relBytes)) {
                $bytes += $relBytes;
            }
        }

        return $bytes < 1024 ? $bytes . ' B' : round($bytes / 1024, 1) . ' KB';
    }

    private function help(string $command, CliOptions $options): string
    {
        $prefix = $this->commandPrefix;
        $index = $this->displayPath($options->index, $options->root);
        $database = $this->displayPath($options->database, $options->root);

        if ($command === 'build' || $command === 'refresh' || $command === 'watch') {
            return "Usage:\n"
                . '  ' . $prefix . " build [--root=.] [--paths=.] [--scan=vendor/acme] [--out=" . $index . "] [--format=json|toon] [--backend=auto|structural|phpstan] [--languages=php,typescript,...] [--phpstan-config=phpstan.neon] [--phpstan-memory-limit=512M] [--exclude=REGEX] [--merge]\n"
                . '  ' . $prefix . ' refresh [--root=.] [--index=' . $index . '] [--out=' . $index . '] [--backend=auto|structural|phpstan|existing] [--if-exists] [--with-search] [--database=' . $database . "]\n"
                . '  ' . $prefix . " watch [--root=.] [--index=...] [--paths=src] [--interval=500] [--backend=...] [--with-search] [--database=" . $database . "]\n\n"
                . "watch builds a missing map, then keeps it current: it polls file mtimes/sizes every --interval\n"
                . "milliseconds (minimum 50) and runs a refresh once the changes settle. Stop with Ctrl-C.\n\n"
                . "--if-exists lets refresh exit 0 cleanly when --index does not exist yet instead of failing\n"
                . "(useful in Git hooks or editor integrations that never cold-build). --with-search also\n"
                . "reconciles an existing derived search database in the same run without creating one when absent.\n\n"
                . "Build a repository map. auto uses PHPStan when available and otherwise structural analysis; structural never executes PHPStan; phpstan explicitly requires the semantic backend. JSON is the default; TOON is optional. --exclude is repeatable.\n\n"
                . "--languages selects what is indexed (default: php). typescript adds TypeScript/JavaScript\n"
                . "declarations (.ts .tsx .mts .cts .js .jsx .mjs .cjs) through the TypeScript compiler in\n"
                . "syntax-only mode; it needs Node.js and the \"typescript\" npm package at\n"
                . "AGENT_MAP_TYPESCRIPT_PATH or, when that is not set, in the project's node_modules (using the\n"
                . "project's copy executes code from the analysed project). blood adds the top-level declarations\n"
                . "of .blood files; agent-map reads them itself and needs no compiler. go, python, rust, java and\n"
                . "kotlin need Universal Ctags on PATH. refresh and watch keep the languages of the map. The\n"
                . "rename/removal/move plans cover PHP only.\n\n"
                . "--scan lists directories that only have to resolve symbols (never indexed): use it when the\n"
                . "analysed scope references classes living outside it that Composer cannot autoload, otherwise\n"
                . "their types stay unresolved and PHPStan's finding is stored as a diagnostic. With\n"
                . "--phpstan-config only --paths is analysed; the configuration's own paths are scanned.\n\n"
                . "--merge patches the existing --out index instead of replacing it, so a narrow --paths scope\n"
                . "keeps everything it did not cover. Structural refresh does the same for changed files.\n"
                . "PHPStan-backed refresh rebuilds the complete current indexed scope through the structural\n"
                . "cache so PHPStan can invalidate semantic dependents through its own result cache.\n\n"
                . "Keeping --paths on directories (no --exclude) lets PHPStan reuse its result cache; passing\n"
                . "individual files disables that cache and re-analyses everything from scratch.\n\n"
                . "--out, --index, and --database are relative to --root unless an absolute path is given.\n"
                . 'Defaults: --root=., --paths=., --out/--index=' . $index . ', --database=' . $database . ".\n";
        }

        $commandHelp = $this->readCommandHelp($command, $prefix, $index);
        if ($commandHelp !== null) {
            return $commandHelp;
        }

        return $prefix . " - compact PHP symbol maps for coding agents\n\n"
            . "Usage:\n"
            . '  ' . $prefix . " build\n"
            . '  ' . $prefix . " refresh\n"
            . '  ' . $prefix . " watch [--interval=500]\n"
            . '  ' . $prefix . " query EvidenceValidator\n"
            . '  ' . $prefix . " file src/EvidenceValidator.php\n"
            . '  ' . $prefix . " stale\n"
            . '  ' . $prefix . " summary\n"
            . '  ' . $prefix . " changed\n"
            . '  ' . $prefix . " related EvidenceValidator\n"
            . '  ' . $prefix . " stats\n"
            . '  ' . $prefix . " scope 'App\\Service\\UserService::save'\n"
            . '  ' . $prefix . " callers 'Foo::bar'\n"
            . '  ' . $prefix . " callees 'Foo::bar'\n"
            . '  ' . $prefix . " context 'Foo::bar'\n"
            . '  ' . $prefix . " search-index build|refresh|doctor\n"
            . '  ' . $prefix . " search 'why are trailing commas dropped' --limit=8\n"
            . '  ' . $prefix . " help [command]\n\n"
            . "Defaults:\n"
            . "  --root=. --paths=.\n"
            . '  --out/--index=' . $index . "\n"
            . '  --database=' . $database . "\n"
            . "  --limit=20 (scope: 10) --base=main\n"
            . "  --format=text for read commands, json for build/refresh/watch\n\n"
            . "Options:\n"
            . "  --format=text|json|markdown|toon  (--json is an alias for --format=json)\n"
            . '  --database=' . $database . " --semantic\n"
            . "  --scan=lib,vendor/acme --merge\n"
            . "  --limit=20\n"
            . "  --symbol-limit=10\n"
            . "  --method-limit=10\n"
            . "  --context-budget=60000\n"
            . "  --max-files=20 --max-callers=10 --max-callees=10 --max-tests=10\n"
            . "  --max-type-definitions=10\n\n"
            . 'Run `' . $prefix . " help <command>` for arguments, defaults, and a copy-pasteable example.\n";
    }

    private function readCommandHelp(string $command, string $prefix, string $index): ?string
    {
        $defaults = "Defaults: --root=., --index=" . $index . ", --limit=20, --format=text. --json is an alias for --format=json.\n";

        return match ($command) {
            'query' => "Usage: {$prefix} query <term> [--root=.] [--index=PATH] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
                . "Find indexed files whose symbols, methods, or paths match <term>.\n"
                . $defaults
                . "When --limit hides matches, the answer reports files_omitted.\n\n"
                . "Example:\n  {$prefix} query EvidenceValidator\n",
            'scope' => "Usage: {$prefix} scope <Class|Class::method|function> [--root=.] [--index=PATH] [--limit=10] [--format=text|json|markdown|toon] [--json]\n\n"
                . "Resolve one exact PHP identity and print its bounded declaration, calls, tables, and templates.\n"
                . "Defaults: --root=., --index={$index}, --limit=10, --format=text. --json is an alias for --format=json.\n\n"
                . "Example:\n  {$prefix} scope 'App\\Service\\UserService::save'\n",
            'context' => "Usage: {$prefix} context <Class::method> [--root=.] [--index=PATH] [--context-budget=60000] [--max-files=20] [--max-callers=10] [--max-callees=10] [--max-tests=10] [--max-type-definitions=10] [--format=text|json|markdown|toon] [--json]\n\n"
                . "Plan a bounded edit context: primary source, contracts, callers, callees, tests, types, and omissions.\n"
                . "Defaults: --root=., --index={$index}, --context-budget=60000, --max-files=20, --max-callers=10, --max-callees=10, --max-tests=10, --max-type-definitions=10, --format=text.\n\n"
                . "Example:\n  {$prefix} context 'Foo::bar'\n",
            'callers' => "Usage: {$prefix} callers <Class::method> [--root=.] [--index=PATH] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
                . "List call sites that reach the method. Needs a PHPStan-backed map.\n"
                . $defaults
                . "When --limit hides relations, the answer reports relations_omitted.\n\n"
                . "Example:\n  {$prefix} callers 'Foo::bar'\n",
            'callees' => "Usage: {$prefix} callees <Class::method> [--root=.] [--index=PATH] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
                . "List methods and constructors the target calls. Needs a PHPStan-backed map.\n"
                . $defaults
                . "When --limit hides relations, the answer reports relations_omitted.\n\n"
                . "Example:\n  {$prefix} callees 'Foo::bar'\n",
            'search' => "Usage: {$prefix} search <query> [--root=.] [--index=PATH] [--database=PATH] [--limit=20] [--semantic] [--format=text|json] [--json]\n"
                . "       {$prefix} search benchmark [--cases=tests/fixtures/search-cases.json] [--format=text|json]\n\n"
                . "Ranked hybrid search over a derived SQLite index. text and json are the supported output formats.\n"
                . $defaults
                . "Example:\n  {$prefix} search 'why are trailing commas dropped'\n",
            'changed' => "Usage: {$prefix} changed [--root=.] [--index=PATH] [--base=main] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
                . "List PHP files Git reports as changed against --base, plus uncommitted and untracked files.\n"
                . "Defaults: --root=., --index={$index}, --base=main, --limit=20, --format=text. --json is an alias for --format=json.\n"
                . "Exit 1 when Git reports zero changed PHP files; exit 0 when at least one changed file is listed.\n"
                . "When --limit hides files, the answer reports files_omitted.\n\n"
                . "Example:\n  {$prefix} changed\n",
            'related' => "Usage: {$prefix} related <term> [--root=.] [--index=PATH] [--limit=20] [--format=text|json|markdown|toon] [--json]\n\n"
                . "Show primary matches plus likely tests, same-namespace files, and mentions.\n"
                . $defaults
                . "When --limit hides primary matches, the answer reports files_omitted.\n\n"
                . "Example:\n  {$prefix} related EvidenceValidator\n",
            'stale' => "Usage: {$prefix} stale [--root=.] [--index=PATH] [--format=text|json|markdown|toon] [--json]\n\n"
                . "Compare indexed file hashes with the working tree. Text prints OK or one STALE line per file.\n"
                . "JSON and TOON emit the same stale list as structured output (`ok` and `stale`). Markdown is a human-readable projection of that list.\n"
                . "Defaults: --root=., --index={$index}, --format=text. --json is an alias for --format=json.\n"
                . "Exit 0 when every indexed file still matches; exit 1 when any indexed file is stale.\n\n"
                . "Example:\n  {$prefix} stale\n",
            default => null,
        };
    }

    private function displayPath(string $path, string $root): string
    {
        $normalizedRoot = rtrim(FilesystemPath::normalize($root), '/');
        $normalizedPath = FilesystemPath::normalize($path);
        if ($normalizedRoot !== '' && str_starts_with($normalizedPath, $normalizedRoot . '/')) {
            return substr($normalizedPath, strlen($normalizedRoot) + 1);
        }

        return $normalizedPath;
    }

    private function assertSearchFormat(CliOptions $options): void
    {
        if (!in_array($options->format, ['text', 'json'], true)) {
            throw new RuntimeException(
                'Unknown format for search: ' . $options->format . '. Use text or json.',
            );
        }
    }

    private function extractWorker(): int
    {
        $raw = file_get_contents('php://stdin');
        if (!is_string($raw) || $raw === '') {
            return 0;
        }

        try {
            /** @var list<string> $files */
            $files = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $extractor = new \voku\AgentMap\Extract\SimplePhpParserSymbolExtractor();
            $results = [];
            foreach ($files as $file) {
                $results[$file] = $extractor->extract($file);
            }

            echo serialize($results);

            return 0;
        } catch (Throwable $throwable) {
            fwrite(STDERR, $throwable->getMessage() . "\n");

            return 1;
        }
    }
}
