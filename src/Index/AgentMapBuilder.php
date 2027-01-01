<?php

declare(strict_types=1);

namespace voku\AgentMap\Index;

use RuntimeException;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\SemanticAnalysisResult;
use voku\AgentMap\Build\SemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Extract\LanguageRoutingSymbolExtractor;
use voku\AgentMap\Extract\PhpStringLiteral;
use voku\AgentMap\Extract\ProjectRootAware;
use voku\AgentMap\Extract\SimplePhpParserSymbolExtractor;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Extract\TypeScriptSymbolExtractor;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\SourceLanguage;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Reconcile\MapReconciler;

final readonly class AgentMapBuilder
{
    /**
     * Structural backend identity per indexed language.
     *
     * @var array<string, string>
     */
    private const STRUCTURAL_BACKENDS = [
        SourceLanguage::PHP => 'simple-php-code-parser',
        SourceLanguage::TYPESCRIPT => 'typescript-compiler',
        SourceLanguage::BLOOD => 'blood-declarations',
    ];

    private SemanticAnalyzer $semanticAnalyzer;

    /** @var list<string> */
    private array $languages;

    /**
     * @param list<string> $languages the languages `$finder` and `$extractor` cover; part of the
     *                                backend identity. Use `forLanguages()` to get all three wired
     *                                consistently.
     */
    public function __construct(
        private PhpFileFinder $finder = new PhpFileFinder(),
        private SymbolExtractor $extractor = new SimplePhpParserSymbolExtractor(),
        ?SemanticAnalyzer $semanticAnalyzer = null,
        private MapReconciler $reconciler = new MapReconciler(),
        private ?MapArtifactPaths $artifacts = null,
        array $languages = [SourceLanguage::PHP],
    ) {
        $this->semanticAnalyzer = $semanticAnalyzer
            ?? (PhpStanSemanticAnalyzer::isAvailable()
                ? new PhpStanSemanticAnalyzer($artifacts)
                : new StructuralOnlySemanticAnalyzer());
        $this->languages = SourceLanguage::normalize($languages);
    }

    /**
     * A builder that indexes exactly the given languages.
     *
     * `['php']` is the plain default builder. Enabling `typescript` adds the TypeScript/JavaScript
     * suffixes to the finder and routes those files to the TypeScript compiler extractor; `blood`
     * does the same for `.blood` files, which agent-map reads itself.
     *
     * @param list<string> $languages
     * @param string|null $typeScriptPath explicit `typescript` package directory, used when the
     *                                    analysed project has none in its own `node_modules`
     */
    public static function forLanguages(
        array $languages,
        ?SemanticAnalyzer $semanticAnalyzer = null,
        ?MapArtifactPaths $artifacts = null,
        ?string $typeScriptPath = null,
    ): self {
        $languages = SourceLanguage::normalize($languages);
        if ($languages === [SourceLanguage::PHP]) {
            return new self(semanticAnalyzer: $semanticAnalyzer, artifacts: $artifacts);
        }

        return new self(
            finder: new PhpFileFinder(SourceLanguage::extensions($languages)),
            extractor: new LanguageRoutingSymbolExtractor(
                typeScript: new TypeScriptSymbolExtractor(typeScriptPath: $typeScriptPath),
            ),
            semanticAnalyzer: $semanticAnalyzer,
            artifacts: $artifacts,
            languages: $languages,
        );
    }

    /**
     * The backend identity a build by this instance would write.
     *
     * An incremental refresh can only merge into an index carrying this exact
     * identity. Callers that know how to repair a mismatch - a CLI holding the
     * root, paths and output path - need the answer before attempting the
     * merge, not as the exception that follows it.
     */
    public function backend(): string
    {
        $structural = array_map(static fn (string $language): string => self::STRUCTURAL_BACKENDS[$language], $this->languages);

        return implode('+', $structural) . '+' . $this->semanticAnalyzer->backend();
    }

    /**
     * The ` --languages=...` build option that reproduces a recorded backend identity, or an empty
     * string for a PHP-only map. Recovery commands need it: rebuilding a map that indexed
     * TypeScript without the option would silently drop every TypeScript file.
     */
    public static function languagesOptionForBackend(string $backend): string
    {
        $languages = self::languagesForBackend($backend);

        return $languages === [SourceLanguage::PHP] ? '' : ' --languages=' . implode(',', $languages);
    }

    /**
     * The languages a recorded backend identity says were indexed; PHP for identities that name
     * none (maps written before languages existed, hand-built test maps).
     *
     * @return list<string>
     */
    public static function languagesForBackend(string $backend): array
    {
        $parts = explode('+', $backend);
        $languages = array_keys(array_filter(
            self::STRUCTURAL_BACKENDS,
            static fn (string $structural): bool => in_array($structural, $parts, true),
        ));

        return $languages === [] ? [SourceLanguage::PHP] : $languages;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $scanPaths directories that only need to resolve symbols, not be indexed
     * @param AgentMapIndex|null $previous already built index to patch instead of replace; only the
     *                                     files covered by `$paths` are re-analysed, everything else
     *                                     is carried over unchanged
     */
    public function build(
        string $root,
        array $paths,
        array $excludes,
        ?string $phpStanConfiguration = null,
        ?string $phpStanMemoryLimit = null,
        ?AgentMapIndex $previous = null,
        array $scanPaths = [],
    ): AgentMapIndex
    {
        $realRoot = realpath($root);
        if (!is_string($realRoot)) {
            throw new RuntimeException('Root directory not found: ' . $root);
        }

        $realRoot = FilesystemPath::normalize($realRoot);
        $semanticBackend = $this->semanticAnalyzer->backend();
        if (
            $semanticBackend === 'structural-only'
            && ($phpStanConfiguration !== null || $phpStanMemoryLimit !== null || $scanPaths !== [])
        ) {
            throw new RuntimeException(
                'PHPStan semantic capability is unavailable; PHPStan-specific build options require phpstan/phpstan.',
            );
        }

        $backend = $this->backend();
        if ($previous !== null && $previous->backend !== $backend) {
            throw new RuntimeException(
                'Cannot incrementally merge map backend "' . $previous->backend . '" with "' . $backend
                . '". Run a full build so every file uses one semantic backend.',
            );
        }

        $recordedScope = $previous === null ? null : SemanticScope::ofMap($previous);
        $relatives = $this->finder->find($realRoot, $paths, $excludes, $recordedScope->excludes ?? []);
        $extractor = $this->extractor instanceof ProjectRootAware
            ? $this->extractor->withProjectRoot($realRoot)
            : $this->extractor;

        $cache = $this->loadStructuralCache($realRoot);
        // Entries outside the current build scope stay in the cache: alternating between a narrow
        // and a wide scope should not force a full re-parse each time.
        $nextCache = $cache;

        // An incremental build that touched no TypeScript file keeps the recorded compiler version.
        $typeScriptVersion = $previous?->fingerprint?->typeScriptVersion;
        $sourceHashes = [];
        $cachedSymbols = [];
        $uncachedRelatives = [];
        $uncachedAbsolutes = [];

        foreach ($relatives as $relative) {
            if (!PhpStringLiteral::isUtf8($relative)) {
                throw new RuntimeException(
                    'Unable to map ' . PhpStringLiteral::escaped($relative)
                    . ': the file name is not valid UTF-8. Rename the file, or leave it out with --exclude.',
                );
            }

            $absolute = $realRoot . '/' . $relative;
            $sha256 = hash_file('sha256', $absolute);
            if (!is_string($sha256)) {
                throw new RuntimeException('Unable to hash PHP file: ' . $relative);
            }

            $sourceHashes[$relative] = $sha256;
            // PHP and Blood symbols are a function of the file's own bytes. A TypeScript symbol's
            // extends/implements identity also depends on the files its imports resolve to, so a
            // hash-keyed cache entry could go stale without the file changing.
            $symbols = self::languageOf($relative) !== SourceLanguage::TYPESCRIPT
                ? $this->cachedSymbols($cache, $relative, $sha256)
                : null;
            if ($symbols === null) {
                $uncachedRelatives[] = $relative;
                $uncachedAbsolutes[] = $absolute;
            } else {
                $cachedSymbols[$relative] = $symbols;
            }
        }

        if ($uncachedRelatives !== []) {
            $extracted = $extractor->extractMany($uncachedAbsolutes);
            foreach ($uncachedRelatives as $index => $relative) {
                $absolute = $uncachedAbsolutes[$index];
                $result = $extracted[$absolute] ?? null;
                if ($result === null || !$result->ok) {
                    throw new RuntimeException('Parsing failed for ' . $relative . '.' . ($result?->error === null ? '' : ' ' . $result->error));
                }
                $cachedSymbols[$relative] = $result->symbols;
                if ($result->toolVersion !== null && self::languageOf($relative) === SourceLanguage::TYPESCRIPT) {
                    $typeScriptVersion = $result->toolVersion;
                }
            }
        }

        $structuralFiles = [];
        // The semantic backend is PHP-only: it is never handed a file of another language.
        $phpRelatives = [];
        foreach ($relatives as $relative) {
            $sha256 = $sourceHashes[$relative];
            $symbols = $cachedSymbols[$relative];
            $language = self::languageOf($relative);
            if ($language !== SourceLanguage::TYPESCRIPT) {
                $nextCache[$relative] = [
                    'sha256' => $sha256,
                    'symbols' => array_map(static fn (SymbolEntry $symbol): array => $symbol->toArray(), $symbols),
                ];
            }

            if ($language !== SourceLanguage::PHP) {
                $directory = dirname($relative);
                $structuralFiles[] = new FileEntry(
                    path: $relative,
                    sha256: 'sha256:' . $sha256,
                    // A TypeScript module has no declared namespace; its directory is the nearest equivalent.
                    namespace: $language === SourceLanguage::BLOOD
                        ? BloodSymbolExtractor::namespaceOf((string) file_get_contents($realRoot . '/' . $relative))
                        : ($directory === '.' ? '' : $directory),
                    symbols: $symbols,
                    semanticStatus: 'pending',
                    language: $language,
                );
                continue;
            }

            $phpRelatives[] = $relative;
            $structuralFiles[] = new FileEntry(
                path: $relative,
                sha256: 'sha256:' . $sha256,
                namespace: $this->namespaceFromSymbols($symbols),
                symbols: $symbols,
                semanticStatus: 'pending',
            );
        }

        $this->saveStructuralCache($realRoot, $nextCache);

        $wider = $previous === null ? null : $this->withConnectedByTraits($realRoot, $paths, $excludes, $previous, $structuralFiles);
        if ($wider !== null) {
            return $this->build($root, $wider, $excludes, $phpStanConfiguration, $phpStanMemoryLimit, $previous, $scanPaths);
        }

        $configuration = self::resolvePhpStanConfiguration($realRoot, $phpStanConfiguration);
        $semantic = $this->semanticAnalyzer->analyse(
            $realRoot,
            $phpRelatives,
            $configuration,
            $phpStanMemoryLimit,
            $this->analyseDirectories($realRoot, $paths),
            $scanPaths,
        );
        // An incremental build keeps every previous file it did not re-analyse, minus files that have
        // meanwhile disappeared. Relation targets resolve against those symbols too, as in a full build.
        $carriedFiles = [];
        if ($previous !== null) {
            $rebuiltPaths = array_fill_keys($relatives, true);
            // A new exclude rule joins the recorded scope, so it also applies to the files that are in the map already.
            $newExcludes = array_values(array_diff($excludes, $recordedScope->excludes));
            foreach ($previous->files as $file) {
                if (!isset($rebuiltPaths[$file->path]) && is_file($realRoot . '/' . $file->path) && !$this->finder->isExcluded($file->path, $realRoot . '/' . $file->path, $newExcludes)) {
                    $carriedFiles[] = $file;
                }
            }
        }
        $reconciled = $this->reconciler->reconcile($realRoot, $structuralFiles, $semantic, $carriedFiles);
        // Only PHPStan reports anonymous classes, so a trait that one of them uses is not known before.
        $wider = $previous === null ? null : $this->withConnectedByTraits($realRoot, $paths, $excludes, $previous, $reconciled['files']);
        if ($wider !== null) {
            return $this->build($root, $wider, $excludes, $phpStanConfiguration, $phpStanMemoryLimit, $previous, $scanPaths);
        }
        if ($previous !== null) {
            $reconciled = $this->merge($previous, $reconciled, $carriedFiles, $sourceHashes);
        }

        ksort($sourceHashes, SORT_STRING);
        $sourceDigestParts = [];
        foreach ($sourceHashes as $relative => $hash) {
            $sourceDigestParts[] = $relative . "\0" . $hash;
        }
        $scope = new SemanticScope($paths, $excludes, $scanPaths);
        $composerLockHash = is_file($realRoot . '/composer.lock') ? hash_file('sha256', $realRoot . '/composer.lock') : false;

        return new AgentMapIndex(
            schemaVersion: $this->languages === [SourceLanguage::PHP]
                ? AgentMapIndex::SCHEMA_VERSION
                : AgentMapIndex::POLYGLOT_SCHEMA_VERSION,
            root: $realRoot,
            backend: $backend,
            files: $reconciled['files'],
            relations: $reconciled['relations'],
            diagnostics: $reconciled['diagnostics'],
            fingerprint: new AnalysisFingerprint(
                phpStanVersion: $semantic->phpStanVersion,
                phpStanConfigSha256: $semantic->configurationSha256,
                composerLockSha256: is_string($composerLockHash) ? 'sha256:' . $composerLockHash : 'sha256:none',
                sourceDigest: 'sha256:' . hash('sha256', implode("\n", $sourceDigestParts)),
                // The reference of the PHPStan that produced the records, captured when it was
                // located, so it cannot drift from the version and records beside it.
                phpStanReference: $semantic->phpStanReference,
                semanticScope: $recordedScope?->patchedWith($scope, $realRoot) ?? $scope,
                typeScriptVersion: $typeScriptVersion,
                phpStanConfigPath: $semantic->phpStanVersion === 'none'
                    ? null
                    : self::projectRelativeConfiguration($realRoot, $configuration),
                // A patch that keeps files does not renew what other mapping code said about them.
                builderDigest: $carriedFiles === [] ? null : $previous->fingerprint?->builderDigest,
            ),
            localBindings: $reconciled['local_bindings'],
            localExits: $reconciled['local_exits'],
        );
    }

    /**
     * The paths and the files that a trait connects with them, or null if the paths hold all of these.
     *
     * What the body of a trait reaches depends on every class that uses the trait, so the trait and all of these classes
     * are rebuilt together. The previous symbols count as well: a class can have stopped using a trait. A trait that is
     * not in the map has no body there, so it connects nothing.
     *
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<FileEntry> $files the files of the paths
     * @return list<string>|null
     */
    private function withConnectedByTraits(string $root, array $paths, array $excludes, AgentMapIndex $previous, array $files): ?array
    {
        $indexed = [];
        $symbols = [];
        $traits = [];
        $connected = array_fill_keys(array_map(static fn (FileEntry $file): string => $file->path, $files), true);
        foreach ([...$files, ...$previous->files] as $file) {
            foreach ($file->symbols as $symbol) {
                $indexed += $symbol->kind === 'trait' ? [strtolower($symbol->fqn) => true] : [];
                $symbols[] = [$file->path, array_flip(array_map(strtolower(...), [$symbol->fqn, ...$symbol->uses]))];
            }
        }
        $inScope = $connected;
        do {
            $known = count($connected) + count($traits);
            foreach ($symbols as [$path, $names]) {
                $names = array_intersect_key($indexed, $names);
                if ($names !== [] && (isset($inScope[$path]) || array_intersect_key($traits, $names) !== [])) {
                    $traits += $names;
                    $connected[$path] = true;
                }
            }
        } while (count($connected) + count($traits) !== $known);
        $connected = array_filter(array_diff_key($connected, $inScope), static fn (string $path): bool => is_file($root . '/' . $path), ARRAY_FILTER_USE_KEY);
        ksort($connected, SORT_STRING);
        $wider = [...$paths, ...array_keys($connected)];

        return $connected !== [] && count($this->finder->find($root, $wider, $excludes, SemanticScope::ofMap($previous)->excludes)) > count($files) ? $wider : null;
    }

    /**
     * Directories PHPStan may analyse as directories instead of as an expanded file list.
     *
     * PHPStan turns its result cache off completely as soon as individual files are passed
     * ("Result cache not used because only files were passed as analysed paths"), which makes every
     * rebuild a cold rebuild. Handing over the scope directories keeps the cache alive; the semantic
     * analyser translates the files removed from the map scope into PHPStan `excludePaths` instead of
     * widening the analysed scope or falling back to the file list.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function analyseDirectories(string $root, array $paths): array
    {
        $directories = [];
        foreach ($paths as $path) {
            if (!is_dir($path === '.' ? $root : $root . '/' . $path)) {
                return [];
            }

            $directories[] = $path;
        }

        return $directories;
    }

    /**
     * Patches an existing index with the freshly analysed scope.
     *
     * A full semantic build of a large project costs minutes, so day-to-day refreshes rebuild only
     * the touched files. Everything the current scope did not cover is carried over verbatim, minus
     * entries whose file has meanwhile disappeared. The structural relations of carried files were
     * derived again by the reconciler against the current symbol set and come with `$fresh`; their
     * other relations are keyed by their *source* file, so carried-over semantic edges pointing into
     * a rebuilt file keep the shape they had at their own last analysis - a periodic full rebuild is
     * still what makes those exact.
     *
     * @param array{files: list<FileEntry>, relations: list<RelationEntry>, diagnostics: list<DiagnosticEntry>, local_bindings: list<LocalBindingEntry>, local_exits: list<LocalExitEntry>} $fresh
     * @param list<FileEntry> $carriedFiles
     * @param array<string, string> $sourceHashes
     *
     * @return array{files: list<FileEntry>, relations: list<RelationEntry>, diagnostics: list<DiagnosticEntry>, local_bindings: list<LocalBindingEntry>, local_exits: list<LocalExitEntry>}
     */
    private function merge(AgentMapIndex $previous, array $fresh, array $carriedFiles, array &$sourceHashes): array
    {
        $carriedPaths = [];
        $files = $fresh['files'];
        foreach ($carriedFiles as $file) {
            $carriedPaths[$file->path] = true;
            $files[] = $file;
            $sourceHashes[$file->path] = str_starts_with($file->sha256, 'sha256:') ? substr($file->sha256, 7) : $file->sha256;
        }

        $relations = self::mergeRelations($fresh['relations'], $previous->relations, $carriedPaths);

        $diagnostics = $fresh['diagnostics'];
        $diagnosticIds = [];
        foreach ($diagnostics as $diagnostic) {
            $diagnosticIds[$diagnostic->id] = true;
        }
        foreach ($previous->diagnostics as $diagnostic) {
            // File-less diagnostics are run-scoped PHPStan findings; the fresh run reports its own.
            if ($diagnostic->file === null || !isset($carriedPaths[$diagnostic->file]) || isset($diagnosticIds[$diagnostic->id])) {
                continue;
            }

            $diagnosticIds[$diagnostic->id] = true;
            $diagnostics[] = $diagnostic;
        }

        $localBindings = $fresh['local_bindings'];
        $bindingIds = [];
        foreach ($localBindings as $binding) {
            $bindingIds[$binding->id] = true;
        }
        foreach ($previous->localBindings as $binding) {
            if (!isset($carriedPaths[$binding->file]) || isset($bindingIds[$binding->id])) {
                continue;
            }

            $bindingIds[$binding->id] = true;
            $localBindings[] = $binding;
        }

        $localExits = $fresh['local_exits'];
        $exitIds = [];
        foreach ($localExits as $exit) {
            $exitIds[$exit->id] = true;
        }
        foreach ($previous->localExits as $exit) {
            if (!isset($carriedPaths[$exit->file]) || isset($exitIds[$exit->id])) {
                continue;
            }

            $exitIds[$exit->id] = true;
            $localExits[] = $exit;
        }

        // The same order MapReconciler gives a full build (entries by id). A refresh that changes
        // nothing a relation records then publishes the relations in the order they had, so the
        // graph's ordered relation digest still matches and the graph is kept, not replaced.
        usort($files, static fn (FileEntry $left, FileEntry $right): int => strcmp($left->path, $right->path));
        usort($diagnostics, static fn (DiagnosticEntry $left, DiagnosticEntry $right): int => strcmp($left->id, $right->id));
        usort($localBindings, static fn (LocalBindingEntry $left, LocalBindingEntry $right): int => strcmp($left->id, $right->id));
        usort($localExits, static fn (LocalExitEntry $left, LocalExitEntry $right): int => strcmp($left->id, $right->id));

        return [
            'files' => $files,
            'relations' => $relations,
            'diagnostics' => $diagnostics,
            'local_bindings' => $localBindings,
            'local_exits' => $localExits,
        ];
    }

    /**
     * The relations of an index after files were removed from it, as a full build of the remaining
     * files derives them: their structural relations are derived again by the reconciler against
     * their symbols, as an incremental build does for the files it carries, so a target that was a
     * symbol of a removed file resolves as it would without that file. Every other relation of a
     * remaining file is kept; relations of removed files are dropped.
     *
     * @param list<FileEntry> $remainingFiles
     * @param list<RelationEntry> $relations
     * @return list<RelationEntry>
     */
    public function relationsOfRemainingFiles(string $root, array $remainingFiles, array $relations): array
    {
        $fresh = $this->reconciler->reconcile($root, [], new SemanticAnalysisResult([], [], 'none', 'sha256:none'), $remainingFiles);
        $remainingPaths = [];
        foreach ($remainingFiles as $file) {
            $remainingPaths[$file->path] = true;
        }

        return self::mergeRelations($fresh['relations'], $relations, $remainingPaths);
    }

    /**
     * Fresh relations plus the previous relations of carried files, in the order MapReconciler gives
     * a full build (by id).
     *
     * @param list<RelationEntry> $fresh
     * @param list<RelationEntry> $previous
     * @param array<string, true> $carriedPaths
     * @return list<RelationEntry>
     */
    private static function mergeRelations(array $fresh, array $previous, array $carriedPaths): array
    {
        $relations = $fresh;
        $relationIds = [];
        foreach ($relations as $relation) {
            $relationIds[$relation->id] = true;
        }
        foreach ($previous as $relation) {
            // `structural_only` relations of carried files are in `$fresh`, resolved again.
            if (!isset($carriedPaths[$relation->file]) || isset($relationIds[$relation->id]) || $relation->resolution === 'structural_only') {
                continue;
            }

            $relationIds[$relation->id] = true;
            $relations[] = $relation;
        }
        usort($relations, static fn (RelationEntry $left, RelationEntry $right): int => strcmp($left->id, $right->id));

        return $relations;
    }

    /**
     * @param array<string, array{sha256: string, symbols: list<array<string, mixed>>}> $cache
     * @return list<SymbolEntry>|null
     */
    private function cachedSymbols(array $cache, string $relative, string $sha256): ?array
    {
        $entry = $cache[$relative] ?? null;
        if ($entry === null || $entry['sha256'] !== $sha256) {
            return null;
        }

        $symbols = [];
        foreach ($entry['symbols'] as $symbol) {
            $symbols[] = SymbolEntry::fromArray($symbol);
        }

        return $symbols;
    }

    /**
     * @return array<string, array{sha256: string, symbols: list<array<string, mixed>>}>
     */
    private function loadStructuralCache(string $root): array
    {
        $file = $this->artifactPaths($root)->structuralCache();
        if (!is_file($file)) {
            return [];
        }

        $content = file_get_contents($file);
        if (!is_string($content)) {
            return [];
        }

        $data = json_decode($content, true);
        if (!is_array($data) || ($data['builder_digest'] ?? null) !== BuilderDigest::current() || !is_array($data['files'] ?? null)) {
            return [];
        }

        $cache = [];
        foreach ($data['files'] as $path => $entry) {
            if (is_string($path) && is_array($entry) && is_string($entry['sha256'] ?? null) && is_array($entry['symbols'] ?? null)) {
                /** @var array{sha256: string, symbols: list<array<string, mixed>>} $entry */
                $cache[$path] = $entry;
            }
        }

        return $cache;
    }

    /**
     * @param array<string, array{sha256: string, symbols: list<array<string, mixed>>}> $cache
     */
    private function saveStructuralCache(string $root, array $cache): void
    {
        $file = $this->artifactPaths($root)->structuralCache();
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return;
        }

        $json = json_encode(['builder_digest' => BuilderDigest::current(), 'files' => $cache], JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }

        $temporary = $file . '.tmp-' . getmypid();
        if (file_put_contents($temporary, $json) === false) {
            return;
        }
        if (!rename($temporary, $file)) {
            @unlink($temporary);
        }
    }

    private function artifactPaths(string $root): MapArtifactPaths
    {
        return $this->artifacts ?? MapArtifactPaths::forProject($root);
    }

    public static function resolvePhpStanConfiguration(string $root, ?string $configuration): ?string
    {
        if ($configuration !== null) {
            $candidate = self::isAbsolutePath($configuration) ? $configuration : $root . '/' . $configuration;
            if (!is_file($candidate)) {
                throw new RuntimeException('PHPStan configuration not found: ' . $configuration);
            }

            return $candidate;
        }

        // PHPStan configuration is executable project input: it can load
        // bootstrap files and extensions. Do not execute repository config
        // during an ordinary map build unless the caller selected it.
        return null;
    }

    /**
     * The selected configuration as a path relative to the project root, recorded so a refresh that
     * omits it can name the file to select again. A configuration outside the root records nothing:
     * the index must not carry absolute host paths.
     */
    private static function projectRelativeConfiguration(string $realRoot, ?string $configuration): ?string
    {
        $resolved = $configuration === null ? false : realpath($configuration);
        if ($resolved === false || !FilesystemPath::isWithin($realRoot, $resolved)) {
            return null;
        }

        return substr(FilesystemPath::normalize($resolved), strlen(rtrim(FilesystemPath::normalize($realRoot), '/')) + 1);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
    }

    /** Files no language claims are treated as PHP, as every finder result was before languages existed. */
    private static function languageOf(string $relative): string
    {
        return SourceLanguage::ofPath($relative) ?? SourceLanguage::PHP;
    }

    /**
     * @param list<SymbolEntry> $symbols
     */
    private function namespaceFromSymbols(array $symbols): string
    {
        foreach ($symbols as $symbol) {
            if (!str_contains($symbol->fqn, '\\')) {
                continue;
            }

            return substr($symbol->fqn, 0, (int) strrpos($symbol->fqn, '\\'));
        }

        return '';
    }
}
