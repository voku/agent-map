<?php

declare(strict_types=1);

namespace voku\AgentMap\Cli;

use HelgeSverre\Toon\Toon;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\MethodEntry;
use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Index\SymbolEntry;

final readonly class OutputFormatter
{
    /**
     * @param array<string, mixed> $payload
     */
    public function render(array $payload, string $format): string
    {
        return match ($format) {
            'json' => JsonOutput::encode($payload),
            'markdown' => $this->markdown($payload),
            'toon' => Toon::encode($payload) . "\n",
            default => $this->text($payload),
        };
    }

    /**
     * @param list<FileEntry> $files
     * @return list<array{path: string, namespace: string, symbols: list<array{kind: string, name: string, fqn: string, line_start: int, line_end: int, extends: list<string>, implements: list<string>, uses: list<string>, params: list<string>, return_type: ?string, attributes: list<string>, methods: list<array{name: string, visibility: string, line_start: int, line_end: int, static: bool, params: list<string>, return_type: ?string, attributes: list<string>}>, methods_omitted: int}>, symbols_omitted: int}>
     */
    public function filesPayload(array $files, int $symbolLimit = 10, int $methodLimit = 10): array
    {
        return array_map(fn (FileEntry $file): array => $this->filePayload($file, $symbolLimit, $methodLimit), $files);
    }

    /**
     * @return array{path: string, namespace: string, symbols: list<array{kind: string, name: string, fqn: string, line_start: int, line_end: int, extends: list<string>, implements: list<string>, uses: list<string>, params: list<string>, return_type: ?string, attributes: list<string>, methods: list<array{name: string, visibility: string, line_start: int, line_end: int, static: bool, params: list<string>, return_type: ?string, attributes: list<string>}>, methods_omitted: int}>, symbols_omitted: int}
     */
    public function filePayload(FileEntry $file, int $symbolLimit = 10, int $methodLimit = 10): array
    {
        $symbols = array_slice($file->symbols, 0, $symbolLimit);

        return [
            'path' => $file->path,
            'namespace' => $file->namespace,
            'symbols' => array_map(fn (SymbolEntry $symbol): array => $this->symbolPayload($symbol, $methodLimit), $symbols),
            'symbols_omitted' => max(0, count($file->symbols) - count($symbols)),
        ];
    }

    /**
     * @return array{kind: string, name: string, fqn: string, line_start: int, line_end: int, extends: list<string>, implements: list<string>, uses: list<string>, params: list<string>, return_type: ?string, attributes: list<string>, methods: list<array{name: string, visibility: string, line_start: int, line_end: int, static: bool, params: list<string>, return_type: ?string, attributes: list<string>}>, methods_omitted: int}
     */
    public function symbolPayload(SymbolEntry $symbol, int $methodLimit = 10): array
    {
        $methods = $methodLimit === 0 ? [] : array_slice($symbol->methods, 0, $methodLimit);

        return [
            'kind' => $symbol->kind,
            'name' => $symbol->name,
            'fqn' => $symbol->fqn,
            'line_start' => $symbol->lineStart,
            'line_end' => $symbol->lineEnd,
            'extends' => $symbol->extends,
            'implements' => $symbol->implements,
            'uses' => $symbol->uses,
            'params' => self::parameters($symbol, $symbol->parameters),
            'return_type' => $symbol->displayReturnType(),
            'native_return_type' => $symbol->nativeReturnType,
            'phpdoc_return_type' => $symbol->phpDocReturnType,
            'resolved_return_type' => $symbol->resolvedReturnType,
            'templates' => $symbol->templates,
            'reconciliation_status' => $symbol->reconciliationStatus,
            'attributes' => $symbol->attributes,
            'methods' => array_map(static fn (MethodEntry $method): array => [
                'name' => $method->name,
                'visibility' => $method->visibility,
                'line_start' => $method->lineStart,
                'line_end' => $method->lineEnd,
                'static' => $method->static,
                'params' => self::parameters($symbol, $method->parameters),
                'return_type' => $method->displayReturnType(),
                'native_return_type' => $method->nativeReturnType,
                'phpdoc_return_type' => $method->phpDocReturnType,
                'resolved_return_type' => $method->resolvedReturnType,
                'reconciliation_status' => $method->reconciliationStatus,
                'attributes' => $method->attributes,
            ], $methods),
            'methods_omitted' => max(0, count($symbol->methods) - count($methods)),
        ];
    }

    /**
     * As PHP writes them, or `name: type` in a language that has no `$`.
     *
     * @param list<ParameterEntry> $parameters
     * @return list<string>
     */
    private static function parameters(SymbolEntry $symbol, array $parameters): array
    {
        // Only the FQN of a declaration that is not PHP starts with its file.
        $php = !str_contains($symbol->fqn, '#');

        return array_map(static function (ParameterEntry $parameter) use ($php): string {
            if ($php) {
                return $parameter->display();
            }
            // Blood writes how a value is handed over before the name.
            preg_match('~\A((?:(?:mut|move|view|linear) )*+)(.*)\z~s', $parameter->displayType() ?? '', $blood);

            return ($parameter->variadic ? '...' : '') . ($blood[1] ?? '') . $parameter->name . (($blood[2] ?? '') === '' ? '' : ': ' . $blood[2]);
        }, $parameters);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function text(array $payload): string
    {
        return match ($payload['type'] ?? '') {
            'summary' => $this->summaryText($payload),
            'stats' => $this->statsText($payload),
            'related' => $this->relatedText($payload),
            'changed' => $this->changedText($payload),
            'scope' => $this->scopeText($payload),
            'scope_ambiguous' => $this->scopeAmbiguousText($payload),
            'scope_not_found' => $this->scopeNotFoundText($payload),
            'query' => $this->matchTypeNote($payload) . $this->filesText(is_array($payload['files'] ?? null) ? $payload['files'] : [], (bool) ($payload['include_namespace'] ?? false)) . $this->filesOmittedLine($payload),
            'stale' => $this->staleText($payload),
            'relations' => $this->relationsText($payload),
            'edit_context' => $this->contextText($payload),
            default => $this->filesText(is_array($payload['files'] ?? null) ? $payload['files'] : [], (bool) ($payload['include_namespace'] ?? false)),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function matchTypeNote(array $payload): string
    {
        $matchType = $payload['match_type'] ?? null;
        if ($matchType === 'mixed') {
            return 'NOTE: includes case/separator-normalized matches alongside literal results'
                . " (e.g. isDevUser ~ is_dev_user ~ ->is_dev_user). Verify the normalized hints.\n\n";
        }

        if ($matchType !== 'normalized') {
            return '';
        }

        return 'NOTE: no exact match for "' . (string) ($payload['query'] ?? '') . '" — showing case/separator-normalized'
            . " matches instead (e.g. isDevUser ~ is_dev_user ~ ->is_dev_user). Verify these are the symbol you meant.\n\n";
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function markdown(array $payload): string
    {
        $title = (string) ($payload['title'] ?? 'Agent Map');
        if (($payload['type'] ?? '') === 'stale') {
            return '## ' . $title . "\n\n" . $this->staleMarkdown($payload);
        }

        return '## ' . $title . "\n\n" . str_replace("\n", "\n", $this->text($payload));
    }

    /**
     * @param array<int|string, mixed> $files
     */
    private function filesText(array $files, bool $includeNamespace): string
    {
        $out = '';
        foreach ($files as $file) {
            if (!is_array($file)) {
                continue;
            }

            $out .= (string) ($file['path'] ?? '') . "\n";
            if ($includeNamespace && ($file['namespace'] ?? '') !== '') {
                $out .= '  namespace ' . (string) $file['namespace'] . "\n\n";
            }

            foreach (is_array($file['symbols'] ?? null) ? $file['symbols'] : [] as $symbol) {
                if (!is_array($symbol)) {
                    continue;
                }

                $symbolName = $includeNamespace ? (string) ($symbol['name'] ?? '') : (string) ($symbol['fqn'] ?? '');
                $kind = (string) ($symbol['kind'] ?? '');
                $suffix = $kind === 'function' ? $this->signatureSuffix($symbol) : $this->classRelationsSuffix($symbol);
                $out .= $this->attributesLine('  ', $symbol);
                $out .= '  ' . $kind . ' ' . $symbolName . $suffix . $this->lineRangeSuffix($symbol) . "\n";
                foreach (is_array($symbol['methods'] ?? null) ? $symbol['methods'] : [] as $method) {
                    if (is_array($method)) {
                        $static = ($method['static'] ?? false) ? 'static ' : '';
                        $out .= $this->attributesLine('    ', $method);
                        $out .= '    ' . $this->visibilityMarker((string) ($method['visibility'] ?? 'public')) . ' ' . $static . (string) ($method['name'] ?? '') . $this->signatureSuffix($method) . $this->lineRangeSuffix($method) . "\n";
                    }
                }

                $omitted = (int) ($symbol['methods_omitted'] ?? 0);
                if ($omitted > 0) {
                    $out .= '    ... ' . $omitted . " more method(s)\n";
                }
            }

            $symbolsOmitted = (int) ($file['symbols_omitted'] ?? 0);
            if ($symbolsOmitted > 0) {
                $out .= '  ... ' . $symbolsOmitted . " more symbol(s)\n";
            }
        }

        return $out === '' ? "No matches\n" : $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function summaryText(array $payload): string
    {
        $out = "Agent Map Summary\n\n";
        $out .= 'Files indexed: ' . (int) ($payload['files_indexed'] ?? 0) . "\n";
        $out .= 'Symbols: ' . (int) ($payload['symbols'] ?? 0) . "\n";
        $out .= 'Classes: ' . (int) ($payload['classes'] ?? 0) . "\n";
        $out .= 'Interfaces: ' . (int) ($payload['interfaces'] ?? 0) . "\n";
        $out .= 'Traits: ' . (int) ($payload['traits'] ?? 0) . "\n";
        $out .= 'Enums: ' . (int) ($payload['enums'] ?? 0) . "\n";
        $out .= 'Functions: ' . (int) ($payload['functions'] ?? 0) . "\n\n";

        $out .= "Top namespaces:\n";
        foreach (is_array($payload['top_namespaces'] ?? null) ? $payload['top_namespaces'] : [] as $row) {
            if (is_array($row)) {
                $out .= '  ' . str_pad((string) ($row['namespace'] ?? ''), 36) . ' ' . (int) ($row['symbols'] ?? 0) . " symbols\n";
            }
        }

        $out .= "\nTop directories:\n";
        foreach (is_array($payload['top_directories'] ?? null) ? $payload['top_directories'] : [] as $row) {
            if (is_array($row)) {
                $out .= '  ' . str_pad((string) ($row['directory'] ?? ''), 36) . ' ' . (int) ($row['files'] ?? 0) . " files\n";
            }
        }

        $out .= "\nInteresting entrypoints:\n";
        foreach (is_array($payload['entrypoints'] ?? null) ? $payload['entrypoints'] : [] as $entrypoint) {
            $out .= '  ' . (string) $entrypoint . "\n";
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function statsText(array $payload): string
    {
        $out = 'Files: ' . (int) ($payload['files'] ?? 0) . "\n";
        $out .= 'Symbols: ' . (int) ($payload['symbols'] ?? 0) . "\n";
        $out .= 'Methods: ' . (int) ($payload['methods'] ?? 0) . "\n";
        $out .= 'Index size: ' . (string) ($payload['index_size'] ?? 'unknown') . "\n";
        $out .= "Largest files:\n";
        foreach (is_array($payload['largest_files'] ?? null) ? $payload['largest_files'] : [] as $row) {
            if (is_array($row)) {
                $out .= '  ' . str_pad((string) ($row['path'] ?? ''), 40) . ' ' . (int) ($row['symbols'] ?? 0) . " symbols\n";
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function relatedText(array $payload): string
    {
        $out = 'Query: ' . (string) ($payload['query'] ?? '') . "\n\n";
        $out .= $this->matchTypeNote($payload);
        foreach (['primary' => 'Primary', 'likely_tests' => 'Likely tests', 'same_namespace' => 'Same namespace', 'mentions' => 'Mentions'] as $key => $label) {
            $out .= $label . ":\n";
            $out .= $this->filesText(is_array($payload[$key] ?? null) ? $payload[$key] : [], false) . "\n";
        }
        $out .= $this->filesOmittedLine($payload);

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function changedText(array $payload): string
    {
        $out = (string) ($payload['title'] ?? 'Changed files') . ":\n\n";
        $out .= $this->filesText(is_array($payload['files'] ?? null) ? $payload['files'] : [], false);
        foreach (is_array($payload['unindexed'] ?? null) ? $payload['unindexed'] : [] as $path) {
            $out .= (string) $path . "\n  not indexed\n";
        }
        $out .= $this->filesOmittedLine($payload);
        $unindexedOmitted = $payload['unindexed_omitted'] ?? 0;
        if (is_int($unindexedOmitted) && $unindexedOmitted > 0) {
            $out .= '... ' . $unindexedOmitted . " more unindexed file(s) not shown; raise --limit to list them\n";
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function scopeText(array $payload): string
    {
        $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
        $out = (string) ($target['label'] ?? '') . "\n";
        $out .= (string) ($target['file'] ?? '') . ':' . (int) ($target['line_start'] ?? 0) . '-' . (int) ($target['line_end'] ?? 0) . "\n\n";

        $out .= "Calls:\n" . $this->scopeCallsText($payload);
        $out .= "\nTables:\n" . $this->scopeTablesText($payload);
        $out .= "\nTemplates:\n" . $this->scopeTemplatesText($payload);
        if (isset($payload['local_semantics']) && is_array($payload['local_semantics'])) {
            $flowText = $this->localSemanticsText($payload['local_semantics']);
            if ($flowText !== '') {
                $out .= "\n" . $flowText;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function localSemanticsText(array $payload): string
    {
        $checkpoints = is_array($payload['checkpoints'] ?? null) ? $payload['checkpoints'] : [];
        if ($checkpoints === []) {
            return '';
        }

        $out = "Flow:\n";
        foreach ($checkpoints as $cp) {
            if (!is_array($cp)) {
                continue;
            }
            $kind = (string) ($cp['kind'] ?? '');
            $line = (int) ($cp['line'] ?? 0);
            if ($kind === 'binding') {
                $meta = ['type: ' . ($cp['resolved_type'] ?? 'mixed'), 'kind: ' . ($cp['expression_kind'] ?? 'other')];
                if (!empty($cp['receiver_type'])) {
                    $meta[] = 'receiver: ' . $cp['receiver_type'];
                }
                if (!empty($cp['literal_value']) && ($cp['expression_kind'] ?? '') === 'literal') {
                    $meta[] = 'value: ' . $cp['literal_value'];
                }
                $out .= sprintf("  line %d: %s [%s]\n", $line, (string) ($cp['code_snippet'] ?? ''), implode(', ', $meta));
            } elseif ($kind === 'guard') {
                $details = [];
                if (!empty($cp['exits']) && !empty($cp['exit_kind'])) {
                    $details[] = 'exits: ' . $cp['exit_kind'] . (!empty($cp['exit_target']) ? ' ' . $cp['exit_target'] : '');
                }
                if (!empty($cp['narrowing'])) {
                    $details[] = 'narrows: ' . $cp['narrowing'];
                }
                $suffix = $details !== [] ? ' [' . implode(', ', $details) . ']' : '';
                $out .= sprintf("  line %d: guard on %s%s\n", $line, (string) ($cp['condition'] ?? ''), $suffix);
            } elseif ($kind === 'use') {
                $meta = [];
                if (!empty($cp['receiver_type'])) {
                    $meta[] = 'receiver: ' . $cp['receiver_type'];
                }
                if (!empty($cp['result_type'])) {
                    $meta[] = 'result: ' . $cp['result_type'];
                }
                $suffix = $meta !== [] ? ' [' . implode(', ', $meta) . ']' : '';
                $out .= sprintf("  line %d: semantic use: %s%s\n", $line, (string) ($cp['expression'] ?? ''), $suffix);
            } elseif ($kind === 'exit') {
                $snippet = (string) ($cp['code_snippet'] ?? ($cp['exit_kind'] ?? 'exit'));
                $out .= sprintf("  line %d: exit: %s [type: %s]\n", $line, $snippet, (string) ($cp['expression_type'] ?? 'void'));
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function scopeCallsText(array $payload): string
    {
        $calls = is_array($payload['calls'] ?? null) ? $payload['calls'] : [];
        if ($calls === []) {
            return "  (none)\n";
        }

        $out = '';
        foreach ($calls as $call) {
            if (is_array($call)) {
                $out .= '  ' . str_pad((string) ($call['label'] ?? ''), 28) . ' line ' . (int) ($call['line'] ?? 0);
                $targets = is_array($call['target_ids'] ?? null) ? $call['target_ids'] : [];
                if ($targets !== []) {
                    $out .= ' -> ' . implode(', ', array_map(static fn (mixed $target): string => (string) $target, $targets));
                }
                $out .= ' [' . (string) ($call['resolution'] ?? 'structural_only') . "]\n";
            }
        }

        return $out . $this->omittedLine((int) ($payload['calls_omitted'] ?? 0));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function scopeTablesText(array $payload): string
    {
        $tables = is_array($payload['tables'] ?? null) ? $payload['tables'] : [];
        if ($tables === []) {
            return "  (none)\n";
        }

        $out = '';
        foreach ($tables as $table) {
            if (is_array($table)) {
                $out .= '  ' . str_pad((string) ($table['table'] ?? ''), 20) . str_pad((string) ($table['action'] ?? ''), 10) . 'line ' . (int) ($table['line'] ?? 0) . "\n";
            }
        }

        return $out . $this->omittedLine((int) ($payload['tables_omitted'] ?? 0));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function scopeTemplatesText(array $payload): string
    {
        $templates = is_array($payload['templates'] ?? null) ? $payload['templates'] : [];
        if ($templates === []) {
            return "  (none)\n";
        }

        $out = '';
        foreach ($templates as $template) {
            if (is_array($template)) {
                $out .= '  ' . str_pad((string) ($template['path'] ?? ''), 28) . ' line ' . (int) ($template['line'] ?? 0) . "\n";
            }
        }

        return $out . $this->omittedLine((int) ($payload['templates_omitted'] ?? 0));
    }

    private function omittedLine(int $omitted): string
    {
        return $omitted > 0 ? '  ... ' . $omitted . " more\n" : '';
    }

    /** @param array<string, mixed> $payload */
    private function filesOmittedLine(array $payload): string
    {
        $omitted = $payload['files_omitted'] ?? 0;
        if (!is_int($omitted) || $omitted <= 0) {
            return '';
        }

        $limit = $payload['limit'] ?? null;
        $limitSuffix = is_int($limit) ? ' (limit ' . $limit . ')' : '';
        $subject = ($payload['type'] ?? '') === 'related' ? ' primary match(es)' : '';

        return '... ' . $omitted . ' more' . $subject . ' not shown' . $limitSuffix . "; raise --limit to list them\n";
    }

    /** @param array<string, mixed> $payload */
    private function staleText(array $payload): string
    {
        $stale = is_array($payload['stale'] ?? null) ? $payload['stale'] : [];
        if ($stale === []) {
            return "OK\n";
        }

        $out = '';
        foreach ($stale as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $out .= 'STALE ' . (string) ($entry['path'] ?? '') . ' ' . (string) ($entry['reason'] ?? '') . "\n";
        }

        return $out;
    }

    /** @param array<string, mixed> $payload */
    private function staleMarkdown(array $payload): string
    {
        $stale = is_array($payload['stale'] ?? null) ? $payload['stale'] : [];
        if ($stale === []) {
            return "OK\n";
        }

        $out = '';
        foreach ($stale as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $out .= '- STALE ' . (string) ($entry['path'] ?? '') . ' ' . (string) ($entry['reason'] ?? '') . "\n";
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function scopeAmbiguousText(array $payload): string
    {
        $out = 'Ambiguous: ' . (string) ($payload['query'] ?? '') . "\n\nCandidates:\n";
        foreach (is_array($payload['candidates'] ?? null) ? $payload['candidates'] : [] as $candidate) {
            $out .= '  ' . (string) $candidate . "\n";
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function scopeNotFoundText(array $payload): string
    {
        $out = 'No indexed class, method, or function matches: ' . (string) ($payload['query'] ?? '') . "\n";
        $candidates = is_array($payload['candidates'] ?? null) ? $payload['candidates'] : [];
        if ($candidates !== []) {
            $out .= "\nDid you mean:\n";
            foreach ($candidates as $candidate) {
                $out .= '  - ' . (string) $candidate . "\n";
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function attributesLine(string $indent, array $entry): string
    {
        $attributes = is_array($entry['attributes'] ?? null) ? $entry['attributes'] : [];
        if ($attributes === []) {
            return '';
        }

        return $indent . '#[' . implode(', ', array_map('strval', $attributes)) . "]\n";
    }

    /**
     * @param array<string, mixed> $symbol
     */
    private function classRelationsSuffix(array $symbol): string
    {
        $extends = is_array($symbol['extends'] ?? null) ? $symbol['extends'] : [];
        $implements = is_array($symbol['implements'] ?? null) ? $symbol['implements'] : [];
        $uses = is_array($symbol['uses'] ?? null) ? $symbol['uses'] : [];

        $suffix = '';
        if ($extends !== []) {
            $suffix .= ' extends ' . implode(', ', array_map('strval', $extends));
        }

        if ($implements !== []) {
            $suffix .= ' implements ' . implode(', ', array_map('strval', $implements));
        }

        if ($uses !== []) {
            $suffix .= ' uses ' . implode(', ', array_map('strval', $uses));
        }

        return $suffix;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function lineRangeSuffix(array $entry): string
    {
        $start = $entry['line_start'] ?? null;
        $end = $entry['line_end'] ?? null;
        if (!is_int($start) || !is_int($end) || $start <= 0) {
            return '';
        }

        return $start === $end ? "  #L{$start}" : "  #L{$start}-{$end}";
    }

    /**
     * @param array<string, mixed> $signature
     */
    private function signatureSuffix(array $signature): string
    {
        $params = is_array($signature['params'] ?? null) ? implode(', ', array_map('strval', $signature['params'])) : '';
        $returnType = $signature['return_type'] ?? null;

        return '(' . $params . ')' . ($returnType !== null ? ': ' . $returnType : '');
    }


    /** @param array<string, mixed> $payload */
    private function relationsText(array $payload): string
    {
        $out = (string) ($payload['title'] ?? 'Relations') . "\n\n";
        $relations = is_array($payload['relations'] ?? null) ? $payload['relations'] : [];
        $unresolved = is_array($payload['unresolved_receiver_calls'] ?? null) ? $payload['unresolved_receiver_calls'] : [];
        $message = is_string($payload['call_edges_message'] ?? null) ? "\n" . $payload['call_edges_message'] . "\n" : '';
        if ($relations === [] && $unresolved === []) {
            if (($payload['call_edges'] ?? true) === false) {
                if (($payload['call_edges_unknown_reason'] ?? null) === 'tool_failed') {
                    return $out . 'Callers are unknown. ' . (string) ($payload['call_edges_message'] ?? '') . "\n";
                }
                if (($payload['call_edges_unknown_reason'] ?? null) === 'non_php_target') {
                    return $out . "No call edges: the map records call edges for PHP code only, so callers and callees of this non-PHP target are unknown.\n";
                }

                return $out . "No call edges: this map was built structural-only (without PHPStan), so callers and callees are unknown.\n"
                    . "Install phpstan/phpstan and rebuild the map to record call edges.\n";
            }

            return $out . "No matches\n" . $message . $this->externalContractsText($payload);
        }
        $out .= $this->relationLines($relations);
        $omitted = $payload['relations_omitted'] ?? 0;
        if (is_int($omitted) && $omitted > 0) {
            $out .= '... ' . $omitted . " more not shown; raise --limit to list them\n";
        }
        if ($unresolved !== []) {
            $out .= "\nCalls with this name that PHPStan did not resolve (may or may not reach it):\n";
            $out .= $this->relationLines($unresolved, true);
            $omitted = $payload['unresolved_receiver_calls_omitted'] ?? 0;
            if (is_int($omitted) && $omitted > 0) {
                $out .= '... ' . $omitted . " more not shown; raise --limit to list them\n";
            }
        }

        return $out . $message . $this->externalContractsText($payload);
    }

    /** @param array<string, mixed> $payload */
    private function externalContractsText(array $payload): string
    {
        $contracts = is_array($payload['external_contracts'] ?? null) ? $payload['external_contracts'] : [];
        if ($contracts === []) {
            return '';
        }

        return "\nCode outside this map can call it through a method that it overrides or implements:\n"
            . implode("\n", array_map('strval', $contracts)) . "\n";
    }

    /** @param array<mixed> $relations */
    private function relationLines(array $relations, bool $withReceiver = false): string
    {
        $out = '';
        foreach ($relations as $relation) {
            if (!is_array($relation)) {
                continue;
            }
            $targets = is_array($relation['target_ids'] ?? null) ? implode(', ', array_map('strval', $relation['target_ids'])) : '';
            $out .= (string) ($relation['source_id'] ?? '') . ' --' . (string) ($relation['kind'] ?? '') . '--> ' . $targets;
            if (($relation['file'] ?? '') !== '') {
                $out .= '  ' . (string) $relation['file'] . ':' . (int) ($relation['line_start'] ?? 0);
            }
            if ($withReceiver && is_string($relation['receiver_type'] ?? null)) {
                $out .= '  receiver: ' . $relation['receiver_type'];
            }
            $out .= "\n";
        }

        return $out;
    }

    /** @param array<string, mixed> $payload */
    private function contextText(array $payload): string
    {
        $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
        $out = 'Edit context for ' . (string) ($target['resolved'] ?? $target['requested'] ?? '') . "\n";
        $out .= 'Map: ' . (string) ($payload['map_digest'] ?? '') . "\n";
        $out .= 'Source bytes: ' . (int) ($payload['source_bytes'] ?? 0) . "\n\n";
        foreach (is_array($payload['slices'] ?? null) ? $payload['slices'] : [] as $slice) {
            if (!is_array($slice)) {
                continue;
            }
            $roles = is_array($slice['roles'] ?? null) ? implode(', ', array_map('strval', $slice['roles'])) : '';
            $out .= (string) ($slice['path'] ?? '') . ':' . (int) ($slice['line_start'] ?? 0) . '-' . (int) ($slice['line_end'] ?? 0) . ' [' . $roles . "]\n";
            foreach (is_array($slice['reasons'] ?? null) ? $slice['reasons'] : [] as $reason) {
                $out .= '  reason: ' . (string) $reason . "\n";
            }
            $out .= "\n" . (string) ($slice['content'] ?? '') . "\n";
        }
        $blindSpots = is_array($payload['blind_spots'] ?? null) ? $payload['blind_spots'] : [];
        if ($blindSpots !== []) {
            $out .= "\nBlind spots:\n";
            foreach ($blindSpots as $blindSpot) {
                if (is_array($blindSpot)) {
                    $out .= '  - ' . (string) ($blindSpot['message'] ?? '') . "\n";
                }
            }
        }
        $omitted = is_array($payload['omitted'] ?? null) ? $payload['omitted'] : [];
        if ($omitted !== []) {
            $out .= "\nOmitted context:\n";
            foreach ($omitted as $entry) {
                if (is_array($entry)) {
                    $out .= '  - ' . (string) ($entry['symbol_id'] ?? '') . ': ' . (string) ($entry['reason'] ?? '') . "\n";
                }
            }
        }

        return $out;
    }
    private function visibilityMarker(string $visibility): string
    {
        return match ($visibility) {
            'private' => '-',
            'protected' => '#',
            default => '+',
        };
    }
}
