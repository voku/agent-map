<?php

declare(strict_types=1);

namespace voku\AgentMap\Prepare;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;

final readonly class MapPreparationService
{
    public function __construct(
        private IndexReader $reader = new IndexReader(),
        private IndexWriter $writer = new IndexWriter(),
    ) {
    }

    /**
     * Prepare the bounded map requested by a consumer.
     *
     * Missing maps are built from the request scope. Existing maps are refreshed
     * with the backend they already carry when the caller leaves backend choice
     * at `auto`. A refusal never replaces the existing artifact.
     */
    public function prepare(MapPreparationRequest $request): MapPreparationResult
    {
        if (!is_file($request->indexPath)) {
            return $this->rebuild($request);
        }

        try {
            // Only the backend is needed here. Decoding the relations companion would cost what
            // refresh() below saves, and the reader's cache would hold the old map during a rebuild.
            $index = $this->reader->readForRoot(
                $request->indexPath,
                $request->root,
                sections: ['files', 'fingerprint'],
            );
        } catch (Throwable $exception) {
            throw new MapPreparationException(
                reason: 'invalid_index',
                recoveryCommand: $this->fullBuildCommand($request),
                message: 'Cannot prepare ' . $request->indexPath . ': the existing map is unreadable. '
                    . $exception->getMessage(),
                previous: $exception,
            );
        }

        $normalized = $this->requestForExistingBackend($request, $index);
        try {
            return $this->refresh($normalized);
        } catch (MapPreparationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new MapPreparationException(
                reason: 'refresh_failed',
                recoveryCommand: $this->rebuildCommandFor($normalized, $index),
                message: 'Cannot prepare ' . $request->indexPath . ': ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    /**
     * Refresh an existing map when present, returning null instead of failing when absent.
     */
    public function refreshIfExists(MapPreparationRequest $request): ?MapPreparationResult
    {
        if (!is_file($request->indexPath)) {
            return null;
        }

        return $this->refresh($request);
    }

    /**
     * Refresh an existing map using the same deterministic currentness rules as the CLI.
     *
     * Search maintenance is intentionally outside this operation. The map is the
     * authoritative navigation artifact; Search remains an optional derived capability.
     */
    public function refresh(MapPreparationRequest $request): MapPreparationResult
    {
        // Load only files + fingerprint first so no-op checks and PHPStan-backed
        // rebuilds never pay to decode the relations companion file.
        $index = $this->reader->readForRoot(
            $request->indexPath,
            $request->root,
            sections: ['files', 'fingerprint'],
        );
        if ($request->backend === 'existing') {
            $request = $this->requestForExistingBackend($request, $index);
        }

        $languages = $this->languagesOf($request, $index);
        $builder = $this->builder($request, $languages);
        $this->assertSameReaders($request, $index, $languages);
        $structural = $request->backend === 'structural' || !$languages->has(PhpLanguage::NAME);
        $phpStanRefresh = $this->isPhpStanRefresh($request, $index);
        // What a file of another language declares can depend on other files and on the program that reads it, so such a
        // map is not patched: when something changed, its build runs again. Unchanged PHP still comes from the cache.
        $rebuild = $phpStanRefresh || !$languages->isPhpOnly();
        $semanticScope = $phpStanRefresh
            ? $this->semanticScope($index, $request)
            // A refresh that patches the map adds to its recorded scope and never replaces it.
            : SemanticScope::ofMap($index)->patchedWith(new SemanticScope($rebuild && $request->pathsProvided ? $request->paths : [], $request->excludes, $request->scanPaths), $request->root);

        $indexed = [];
        foreach ($index->files as $file) {
            $indexed[$file->path] = true;
        }

        $changed = [];
        $removed = 0;
        $staleEntries = $index->staleEntries();
        foreach ($staleEntries as $entry) {
            if ($entry['reason'] === 'missing') {
                ++$removed;
                continue;
            }

            $changed[$entry['path']] = true;
        }

        $searchPaths = $rebuild
            ? $semanticScope->paths
            : ($request->paths === ['.'] ? $this->indexedDirectories($index->files) : $request->paths);
        // A patched map keeps its recorded exclude rules, but a file the caller names is indexed anyway.
        $searchExcludes = $rebuild ? $semanticScope->excludes : $request->excludes;
        foreach ((new PhpFileFinder($languages))->find($request->root, $searchPaths, $searchExcludes, $semanticScope->excludes) as $relative) {
            if (!isset($indexed[$relative])) {
                $changed[$relative] = true;
            }
        }

        $semanticInputsChanged = $phpStanRefresh
            && $this->semanticInputsChanged($index, $request, $semanticScope);
        // A map whose configuration the caller did not select may only be confirmed as current:
        // anything that would rebuild it refuses instead of rebuilding on the default configuration.
        if ($changed !== [] || $removed !== 0 || $semanticInputsChanged) {
            $this->assertConfigurationProvenance($request, $index);
        }
        if ($changed === [] && $removed === 0 && !$semanticInputsChanged) {
            if ($this->outputDiffersFrom($request)) {
                // A separate output is a promise that the caller gets a complete, readable index
                // there. An up-to-date source still has to be materialized, with its companions.
                $fullIndex = $this->reader->readForRoot($request->indexPath, $request->root);
                $this->writer->write($fullIndex, $request->outputPath, $request->format);

                return new MapPreparationResult(
                    index: $fullIndex,
                    mutated: true,
                    changedFiles: 0,
                    removedFiles: 0,
                    message: 'Index is up to date: ' . $request->indexPath . '; wrote it to ' . $request->outputPath,
                );
            }

            $resultIndex = $request->includeRelationsInResult
                ? $this->reader->readForRoot($request->indexPath, $request->root)
                : $index;

            return new MapPreparationResult(
                index: $resultIndex,
                mutated: false,
                changedFiles: 0,
                removedFiles: 0,
                message: 'Index is up to date: ' . $request->indexPath,
            );
        }

        if ($changed === [] && !$rebuild) {
            $fullIndex = $this->reader->readForRoot($request->indexPath, $request->root);
            $missing = [];
            foreach ($staleEntries as $entry) {
                if ($entry['reason'] === 'missing') {
                    $missing[$entry['path']] = true;
                }
            }
            $files = array_values(array_filter(
                $fullIndex->files,
                static fn ($file): bool => !isset($missing[$file->path]),
            ));
            $pruned = new AgentMapIndex(
                schemaVersion: $fullIndex->schemaVersion,
                root: $fullIndex->root,
                backend: $fullIndex->backend,
                files: $files,
                // A remaining file's relation can name a symbol of a removed file: resolve as a full build would.
                relations: $builder->relationsOfRemainingFiles($request->root, $files, $fullIndex->relations),
                diagnostics: array_values(array_filter(
                    $fullIndex->diagnostics,
                    static fn ($diagnostic): bool => $diagnostic->file === null || !isset($missing[$diagnostic->file]),
                )),
                fingerprint: $fullIndex->fingerprint?->withSemanticScope($semanticScope),
                localBindings: array_values(array_filter(
                    $fullIndex->localBindings,
                    static fn ($binding): bool => !isset($missing[$binding->file]),
                )),
                localExits: array_values(array_filter(
                    $fullIndex->localExits,
                    static fn ($exit): bool => !isset($missing[$exit->file]),
                )),
            );
            $this->writer->write($pruned, $request->outputPath, $request->format);

            return new MapPreparationResult(
                index: $pruned,
                mutated: true,
                changedFiles: 0,
                removedFiles: $removed,
                message: 'Refreshed 0 changed and dropped ' . $removed . ' removed file(s); '
                    . count($pruned->files) . ' file(s) indexed in ' . $request->outputPath,
            );
        }

        if (!$phpStanRefresh && $index->backend !== $builder->backend()) {
            $structuralOnly = str_ends_with($index->backend, '+structural-only');
            throw new RuntimeException(
                'Cannot refresh ' . $request->indexPath . ': it carries backend "' . $index->backend
                . '" and this run resolves "' . $builder->backend()
                . '". An incremental refresh cannot merge two semantic backends. Run a full build:'
                . "\n  agent-map build"
                . ' --root=' . self::shellArgument($request->root)
                . ' --paths=' . self::shellArgument(implode(',', $semanticScope->paths))
                . implode('', array_map(static fn (string $exclude): string => ' --exclude=' . self::shellArgument($exclude), $semanticScope->excludes))
                . ' --out=' . self::shellArgument($request->outputPath)
                . ($structuralOnly ? ' --backend=structural' : '')
                . ($structuralOnly
                    ? ''
                    : "\nThe rebuilt index will carry \"" . $builder->backend() . '\", not \"' . $index->backend . '\".'),
            );
        }

        $previous = $rebuild ? null : $this->reader->readForRoot($request->indexPath, $request->root);
        $rebuilt = $builder->build(
            $request->root,
            $rebuild ? $semanticScope->paths : array_keys($changed),
            $rebuild ? $semanticScope->excludes : $request->excludes,
            $structural ? null : $request->phpStanConfig,
            $structural ? null : $request->phpStanMemoryLimit,
            $previous,
            $structural ? [] : ($rebuild ? $semanticScope->scanDirectories : $request->scanPaths),
        );
        $this->writer->write($rebuilt, $request->outputPath, $request->format);

        return new MapPreparationResult(
            index: $rebuilt,
            mutated: true,
            changedFiles: count($changed),
            removedFiles: $removed,
            message: 'Refreshed ' . count($changed) . ' changed and dropped ' . $removed . ' removed file(s); '
                . count($rebuilt->files) . ' file(s) indexed in ' . $request->outputPath,
        );
    }

    /**
     * Fails when the files of the existing map cannot be read the way they were.
     *
     * A watcher calls this before it starts: every later refresh would fail the same way, so
     * logging one failure and then polling forever would look like a working watch.
     */
    public function assertRefreshSupported(MapPreparationRequest $request): void
    {
        if (!is_file($request->indexPath)) {
            return;
        }
        try {
            $index = $this->reader->readForRoot($request->indexPath, $request->root);
        } catch (Throwable) {
            return; // An unreadable map is prepare()'s to report.
        }
        if ($request->backend === 'existing') {
            $request = $this->requestForExistingBackend($request, $index);
        }
        $this->assertSameReaders($request, $index, $this->languagesOf($request, $index));
        // A long-running watch must refuse at start-up what every later refresh would refuse,
        // instead of failing on each change while it reports that it will retry.
        $this->assertConfigurationProvenance($request, $index);
    }

    private function isPhpStanRefresh(MapPreparationRequest $request, AgentMapIndex $index): bool
    {
        return $request->backend !== 'structural'
            && PhpStanSemanticAnalyzer::isAvailable($request->root)
            && str_ends_with($index->backend, '+phpstan');
    }

    /**
     * A PHPStan map built with an explicit or unknown configuration is never refreshed on the
     * default one: that would silently change what the map's semantic answers are based on.
     *
     * Nor does the map select its own configuration: PHPStan configuration is executable project
     * input, and a recorded path is only the caller's hint which file to select again. `refresh()`
     * calls this only when the map would be rebuilt; a watch calls it at start-up, because every
     * later change would be refused the same way; a read calls it before it would repair the map.
     */
    public function assertConfigurationProvenance(MapPreparationRequest $request, AgentMapIndex $index): void
    {
        if (!$this->requiresSelectedConfiguration($request, $index)) {
            return;
        }

        $built = $index->fingerprint?->phpStanConfigSha256;
        $recorded = $index->fingerprint?->phpStanConfigPath;
        $current = $recorded === null ? null : self::recordedConfigurationHash($index);
        if ($recorded === null) {
            $state = 'the map was built with an explicit or unknown PHPStan configuration and does not record which configuration file. '
                . 'agent-map never selects a configuration on its own; select the original configuration explicitly with --phpstan-config, '
                . 'or run a full build to change it.';
        } elseif ($current === null) {
            $state = 'the map was built with the PHPStan configuration ' . $recorded . ', which no longer exists. '
                . 'agent-map never selects a configuration on its own; select the original configuration explicitly with --phpstan-config, '
                . 'or run a full build to change it.';
        } else {
            $state = 'the map was built with the PHPStan configuration ' . $recorded
                . ($current !== $built ? ', which changed since the build. ' : '. ')
                . 'agent-map never selects a configuration on its own; select it explicitly with --phpstan-config=' . self::shellArgument($recorded)
                . ' if you trust it, or run a full build to change it.';
        }

        $configuration = $this->configurationToSelect($index);
        throw new MapPreparationException(
            reason: 'phpstan_config_required',
            recoveryCommand: $this->configuredRefreshCommand($request, $configuration),
            message: 'Cannot refresh ' . $request->indexPath . ' without --phpstan-config: ' . $state,
        );
    }

    /**
     * True for a PHPStan map that is refreshed without --phpstan-config although it was not built
     * on the default configuration.
     */
    private function requiresSelectedConfiguration(MapPreparationRequest $request, AgentMapIndex $index): bool
    {
        return $this->isPhpStanRefresh($request, $index) && $request->phpStanConfig === null
            && $index->fingerprint?->phpStanConfigSha256 !== self::defaultConfigurationHash();
    }

    /**
     * The current hash of the configuration file the map records, or null when it records none or
     * the file is gone. Hashing reads the file; it never executes it.
     */
    public static function recordedConfigurationHash(AgentMapIndex $index): ?string
    {
        $recorded = $index->fingerprint?->phpStanConfigPath;
        if ($recorded === null || !is_file($index->root . '/' . $recorded)) {
            return null;
        }
        $hash = hash_file('sha256', $index->root . '/' . $recorded);

        return is_string($hash) ? 'sha256:' . $hash : null;
    }

    public static function defaultConfigurationHash(): string
    {
        return 'sha256:' . hash('sha256', 'default-level-0');
    }

    /**
     * The refresh the caller attempted, with the configuration it has to select explicitly.
     */
    private function configuredRefreshCommand(MapPreparationRequest $request, string $configuration): string
    {
        $command = 'agent-map refresh'
            . ' --root=' . self::shellArgument($request->root)
            . ' --index=' . self::shellArgument($request->indexPath)
            . ' --out=' . self::shellArgument($request->outputPath);
        if ($request->pathsProvided) {
            $command .= ' --paths=' . self::shellArgument(implode(',', $request->paths));
        }
        foreach ($request->excludesProvided ? $request->excludes : [] as $exclude) {
            $command .= ' --exclude=' . self::shellArgument($exclude);
        }
        if ($request->scanPathsProvided) {
            $command .= ' --scan=' . self::shellArgument(implode(',', $request->scanPaths));
        }
        $command .= ' --format=' . self::shellArgument($request->format)
            . ' --backend=phpstan'
            . ' --phpstan-config=' . self::shellArgument($configuration);
        if ($request->phpStanMemoryLimit !== null) {
            $command .= ' --phpstan-memory-limit=' . self::shellArgument($request->phpStanMemoryLimit);
        }

        return $command;
    }

    /**
     * The languages a refresh of this map reads; those of a new map when there is none that can be read.
     */
    public function languages(MapPreparationRequest $request): Languages
    {
        try {
            return $this->languagesOf($request, $this->reader->readForRoot($request->indexPath, $request->root, sections: ['files']));
        } catch (Throwable) {
            return Languages::php(); // Every refresh says what is wrong with the map.
        }
    }

    /**
     * The languages of the map, each with who reads it here.
     */
    private function languagesOf(MapPreparationRequest $request, AgentMapIndex $index): Languages
    {
        try {
            return ($request->known ?? Languages::known())->only(Languages::namesOfBackend($index->backend));
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Cannot refresh ' . $request->indexPath . ': ' . $exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Another program can find something else in the same files, so a map of another language than PHP is current only for
     * the readers it was built with. What PHP needs is checked where it is patched.
     */
    private function assertSameReaders(MapPreparationRequest $request, AgentMapIndex $index, Languages $languages): void
    {
        $backend = $this->builder($request, $languages)->backend();
        if ($languages->isPhpOnly() || $backend === $index->backend) {
            return;
        }

        throw new MapPreparationException(
            reason: 'backend_mismatch',
            recoveryCommand: $this->rebuildCommandFor($request, $index),
            message: 'Cannot refresh ' . $request->indexPath . ': it carries backend "' . $index->backend
                . '" and this run resolves "' . $backend . '". Run a full build:'
                . "\n  " . $this->rebuildCommandFor($request, $index),
        );
    }

    /**
     * The build that reproduces a map indexing more than PHP: its recorded scope and languages.
     */
    private function rebuildCommandFor(MapPreparationRequest $request, AgentMapIndex $index): string
    {
        $explicit = $request->phpStanConfig === null && $request->backend !== 'structural'
            && str_ends_with($index->backend, '+phpstan')
            && $index->fingerprint?->phpStanConfigSha256 !== self::defaultConfigurationHash();

        return $this->fullBuildCommand(
            $request,
            // A map built on an explicit or unknown PHPStan configuration is never reproduced on
            // the default one: the build names the recorded configuration, or a placeholder.
            match (true) {
                $explicit => 'phpstan',
                str_ends_with($index->backend, '+structural-only') => 'structural',
                default => null,
            },
            AgentMapBuilder::languagesOptionForBackend($index->backend),
            $this->semanticScope($index, $request),
            $explicit ? $this->configurationToSelect($index) : null,
        );
    }

    /**
     * The configuration a recovery names: the recorded path while that file exists, else a
     * placeholder the caller has to replace. Naming it executes nothing.
     */
    private function configurationToSelect(AgentMapIndex $index): string
    {
        $recorded = $index->fingerprint?->phpStanConfigPath;

        return $recorded !== null && self::recordedConfigurationHash($index) !== null ? $recorded : '<original-phpstan-config>';
    }

    /**
     * Build the requested scope from scratch and publish it to the output path.
     *
     * Nothing is read from an existing map: this is the owner's full-rebuild operation for a missing
     * map or an explicit rebuild request. The map is built completely before the writer is touched,
     * so a build failure leaves any existing artifact exactly as it was. Publication itself is
     * `IndexWriter`'s per-file temp-and-rename; it is not a transaction across the index and its
     * relations companion.
     */
    public function rebuild(MapPreparationRequest $request): MapPreparationResult
    {
        try {
            $structural = $request->backend === 'structural';
            $builder = $this->builder($request);
            $index = $builder->build(
                $request->root,
                $request->paths,
                $request->excludes,
                $structural ? null : $request->phpStanConfig,
                $structural ? null : $request->phpStanMemoryLimit,
                null,
                $structural ? [] : $request->scanPaths,
            );
            $this->writer->write($index, $request->outputPath, $request->format);
        } catch (Throwable $exception) {
            throw new MapPreparationException(
                reason: 'build_failed',
                recoveryCommand: $this->fullBuildCommand($request),
                message: 'Cannot build map ' . $request->outputPath . ': ' . $exception->getMessage(),
                previous: $exception,
            );
        }

        return new MapPreparationResult(
            index: $index,
            mutated: true,
            changedFiles: count($index->files),
            removedFiles: 0,
            message: 'Built ' . count($index->files) . ' file(s) in ' . $request->outputPath,
        );
    }

    private function outputDiffersFrom(MapPreparationRequest $request): bool
    {
        return self::fileIdentity($request->outputPath) !== self::fileIdentity($request->indexPath);
    }

    /**
     * `map.json` and `./map.json`, or a path through a symlinked directory, name the same file.
     */
    private static function fileIdentity(string $path): string
    {
        $directory = realpath(dirname($path));

        return ($directory === false ? dirname($path) : $directory) . '/' . basename($path);
    }

    private function requestForExistingBackend(
        MapPreparationRequest $request,
        AgentMapIndex $index,
    ): MapPreparationRequest {
        $backend = $request->backend;
        if ($backend === 'auto' || $backend === 'existing') {
            if (str_ends_with($index->backend, '+structural-only')) {
                $backend = 'structural';
            } elseif (str_ends_with($index->backend, '+phpstan')) {
                if (!PhpStanSemanticAnalyzer::isAvailable($request->root)) {
                    throw new MapPreparationException(
                        reason: 'backend_unavailable',
                        recoveryCommand: $this->fullBuildCommand($request, 'phpstan'),
                        message: 'Cannot prepare ' . $request->indexPath . ': the recorded PHPStan backend is unavailable.',
                    );
                }
                $backend = 'phpstan';
            } else {
                throw new MapPreparationException(
                    reason: 'backend_unavailable',
                    recoveryCommand: $this->fullBuildCommand($request),
                    message: 'Cannot prepare ' . $request->indexPath . ': its backend "' . $index->backend
                        . '" cannot be reproduced automatically.',
                );
            }
        }

        if ($backend === 'phpstan' && !PhpStanSemanticAnalyzer::isAvailable($request->root)) {
            throw new MapPreparationException(
                reason: 'backend_unavailable',
                recoveryCommand: $this->fullBuildCommand($request),
                message: 'Cannot prepare ' . $request->indexPath . ': PHPStan semantic capability is unavailable.',
            );
        }

        $normalized = new MapPreparationRequest(
            root: $request->root,
            indexPath: $request->indexPath,
            outputPath: $request->outputPath,
            format: $request->format,
            paths: $request->paths,
            pathsProvided: $request->pathsProvided,
            scanPaths: $request->scanPaths,
            scanPathsProvided: $request->scanPathsProvided,
            excludes: $request->excludes,
            excludesProvided: $request->excludesProvided,
            backend: $backend,
            phpStanConfig: $request->phpStanConfig,
            phpStanMemoryLimit: $request->phpStanMemoryLimit,
            artifacts: $request->artifacts,
            includeRelationsInResult: $request->includeRelationsInResult,
            known: $request->known,
        );
        $languages = $this->languagesOf($request, $index);
        $this->assertSameReaders($normalized, $index, $languages);
        $builder = $this->builder($normalized, $languages);
        if ($builder->backend() !== $index->backend) {
            throw new MapPreparationException(
                reason: 'backend_mismatch',
                recoveryCommand: $this->fullBuildCommand($request),
                message: 'Cannot refresh ' . $request->indexPath . ': it carries backend "' . $index->backend
                    . '" and the requested run resolves "' . $builder->backend() . '".',
            );
        }

        return $normalized;
    }

    private function fullBuildCommand(
        MapPreparationRequest $request,
        ?string $backend = null,
        string $languagesOption = '',
        ?SemanticScope $scope = null,
        ?string $phpStanConfig = null,
    ): string {
        $scope ??= new SemanticScope($request->paths, $request->excludes, $request->scanPaths);
        $command = 'agent-map build'
            . ' --root=' . self::shellArgument($request->root)
            . ' --paths=' . self::shellArgument(implode(',', $scope->paths))
            . ' --out=' . self::shellArgument($request->outputPath)
            . $languagesOption;

        foreach ($scope->excludes as $exclude) {
            $command .= ' --exclude=' . self::shellArgument($exclude);
        }
        if ($scope->scanDirectories !== []) {
            $command .= ' --scan=' . self::shellArgument(implode(',', $scope->scanDirectories));
        }

        $command .= ' --format=' . self::shellArgument($request->format);

        $backend ??= $request->backend;
        if ($backend !== 'auto' && $backend !== 'existing') {
            $command .= ' --backend=' . $backend;
        }
        $phpStanConfig ??= $request->phpStanConfig;
        if ($phpStanConfig !== null) {
            $command .= ' --phpstan-config=' . self::shellArgument($phpStanConfig);
        }
        if ($request->phpStanMemoryLimit !== null) {
            $command .= ' --phpstan-memory-limit=' . self::shellArgument($request->phpStanMemoryLimit);
        }

        return $command;
    }

    private function semanticScope(AgentMapIndex $index, MapPreparationRequest $request): SemanticScope
    {
        $stored = $index->fingerprint?->semanticScope;
        if ($stored === null) {
            return new SemanticScope(
                paths: $request->pathsProvided ? $request->paths : $this->indexedDirectories($index->files),
                excludes: $request->excludes,
                scanDirectories: $request->scanPaths,
            );
        }

        return new SemanticScope(
            paths: $request->pathsProvided ? $request->paths : $stored->paths,
            excludes: $request->excludesProvided ? $request->excludes : $stored->excludes,
            scanDirectories: $request->scanPathsProvided ? $request->scanPaths : $stored->scanDirectories,
        );
    }

    private function semanticInputsChanged(
        AgentMapIndex $index,
        MapPreparationRequest $request,
        SemanticScope $scope,
    ): bool {
        $fingerprint = $index->fingerprint;
        if ($fingerprint === null || $fingerprint->semanticScope === null) {
            return true;
        }
        if ($fingerprint->semanticScope->identitySha256() !== $scope->identitySha256()) {
            return true;
        }

        // An explicitly selected configuration may load included files, PHP
        // bootstraps and extensions. The stored fingerprint covers only the
        // top-level file, so it cannot prove the semantic inputs are unchanged.
        if ($request->phpStanConfig !== null) {
            return true;
        }

        // Without --phpstan-config the map is current only on the configuration it was built with:
        // the default one, or the recorded file whose content is unchanged.
        $configurationHash = $fingerprint->phpStanConfigSha256 === self::defaultConfigurationHash()
            ? self::defaultConfigurationHash()
            : self::recordedConfigurationHash($index);
        if ($fingerprint->phpStanConfigSha256 !== $configurationHash) {
            return true;
        }

        $composerLockHash = is_file($index->root . '/composer.lock')
            ? hash_file('sha256', $index->root . '/composer.lock')
            : false;

        return $fingerprint->composerLockSha256 !== (
            is_string($composerLockHash) ? 'sha256:' . $composerLockHash : 'sha256:none'
        );
    }

    private function builder(MapPreparationRequest $request, ?Languages $languages = null): AgentMapBuilder
    {
        $languages ??= Languages::php();
        // PHPStan reads PHP alone, so without PHP a map never has its name.
        $semanticAnalyzer = match ($languages->has(PhpLanguage::NAME) ? $request->backend : 'structural') {
            // Decided against the analysed root, as the CLI does: the builder's own default only
            // sees the PHPStan the running process lists.
            'auto', 'existing' => PhpStanSemanticAnalyzer::isAvailable($request->root)
                ? new PhpStanSemanticAnalyzer($request->artifacts)
                : new StructuralOnlySemanticAnalyzer(),
            'structural' => new StructuralOnlySemanticAnalyzer(),
            'phpstan' => new PhpStanSemanticAnalyzer($request->artifacts),
        };

        return AgentMapBuilder::forLanguages($languages, $semanticAnalyzer, $request->artifacts);
    }

    /**
     * @param list<FileEntry> $files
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

    private static function shellArgument(string $value): string
    {
        return preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $value) === 1
            ? $value
            : escapeshellarg($value);
    }
}
