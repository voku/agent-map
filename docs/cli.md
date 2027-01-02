# Commands

All read commands accept either a JSON or TOON index. The input format is detected from the file extension, while `--format` controls command output. `--json` is an alias for `--format=json` on commands that accept `--format`, including `discover` and `impact`.

`--root` (`.`), `--paths` (`.`), `--out` / `--index` (`.agent-map/php-symbols.json`), `--database` (`.agent-map/search.sqlite`), `--limit` (`20`, or `10` for `scope`), and `--base` (`main`) have defaults. Pass them only when the default is wrong. `agent-map help <command>` prints the arguments, defaults, and a copy-pasteable example for that command.

When `agent-map` is embedded, the host can set a command prefix and artifact root. Recovery hints then use that invocation and the configured index path, for example `agent-loop map build --out=.agent-loop/map/php-symbols.json`.

If the index file is missing, the error names the path and the `build` command that creates it.

## Locate symbols

```bash
vendor/bin/agent-map query UserService
vendor/bin/agent-map file src/Service/UserService.php
vendor/bin/agent-map related UserService
```

`query` lists at most `--limit` files (default 20). `related` applies `--limit` separately to `primary`, `likely_tests`, `same_namespace`, and `mentions`, so one response can list more files than the limit. Hidden matches are counted: text output ends with `... N more not shown (limit L); raise --limit to list them` (`related` names those as primary matches), and JSON carries `files_omitted` with the `limit` that applied. For `related`, `files_omitted` counts primary matches only.

## Inspect dependencies

```bash
vendor/bin/agent-map callers 'App\Service\UserService::save'
vendor/bin/agent-map callees 'App\Service\UserService::save'
vendor/bin/agent-map callers 'App\total'
```

The target is a function, a member as `Type::member`, or a declaration of another language as the map names it. `callers` of a PHP function does not know a call through a string, such as `array_map('total', $all)`, and of a PHP type the callers are unknown: name a member, for example the constructor. `\total` is the function in no namespace, when a namespace has a `total` too.

Both need a PHPStan-backed map, and PHPStan records call edges for PHP only. On a structural-only map they print "No call edges: this map was built structural-only", and for a TypeScript/JavaScript target "No call edges: the map records call edges for PHP code only", instead of `No matches` (JSON: `"call_edges": false` with `"call_edges_unknown_reason"` `structural_only` or `non_php_target`); see [scoped silence](when-to-use.md#when-not-to-use-it).

For TypeScript and JavaScript, `callers` asks the compiler of the project, version 6 or older, for every use in these files (`"kind": "uses"`, with the line of the use and the declaration around it, or the file). It follows renamed imports, re-exports and the paths of every `tsconfig.json`; imports are not listed. Uses in other files, such as `.vue`, `.svelte` or a template, are not found, and neither are those behind an import that only a bundler can resolve. TypeScript 7 has no such answer for other programs yet.

For Blood, `callers` asks the compiler (`blood show --callers`) about the files as they are now: functions, types and constants, each with every function, type and test that uses it (`"kind": "uses"`, with the place of the declaration that uses it, not of the use).

For Go, Python, Rust and every language with [a language server](building-a-map.md#language-servers), `callers` asks that server, in the same form as for TypeScript. What the server does not understand is not listed, such as a call on a value without a type.

All of them run when you ask, not with the build, and need seconds in a project of some hundred files. Without the compiler or server, for Blood code that does not compile and for a `tsconfig.json` that cannot be read, the callers are unknown (`"call_edges_unknown_reason": "tool_failed"`, the reason in `call_edges_message`), never none.

Both list at most `--limit` relations (default 20). The rest are counted, not dropped silently: text output ends with `... N more not shown; raise --limit to list them`, and JSON carries `relations_omitted` with the `limit` that applied.

A call whose receiver type PHPStan cannot resolve (an untyped parameter, `mixed`) has no target, so it is not a caller edge. `callers` lists the calls that use the method's name on such a receiver in a separate section, "Calls with this name that PHPStan did not resolve" (JSON: `unresolved_receiver_calls` and `unresolved_receiver_calls_omitted`). They may or may not reach the method. A dynamic method name (`$object->$name()`) has no name to match and is not listed. For a function, the section has the calls that PHPStan did not analyse, such as one behind a `return` or in a trait that no class uses. How many calls through a variable there are is in `call_edges_message`: each could reach any function.

A library can call a method through a contract of its own, for example `NodeVisitor::enterNode`. The map does not index that library, so it records no caller. `callers` then names the contracts under "Code outside this map can call it through a method that it overrides or implements" (JSON: `external_contracts`). No other caller there does not mean that nothing calls the method.

Method edit targets are exact:

```text
Foo::bar
App\Foo::bar
\App\Foo::bar
```

A short class name that matches multiple methods fails and lists the fully qualified candidates. Editing the wrong `Foo` faster was not a requested feature.

## Follow the names in a file

```bash
vendor/bin/agent-map file-links src/Service/UserService.php --format=json
```

For an editor or viewer that jumps between files. `links` lists every name in the file that the map can place, with its `line`, its `column` (bytes, from 1) and the `targets` it leads to: types, functions, methods, properties, constants and enum cases. `declarations` lists what the file declares, each with its `usages`: subclasses, implementations and overrides first, then calls and reads. A name with several targets, or one that PHPStan could not settle, has `"certain": false`.

The names are read from the current text, and so is the line of a target, also when its file changed after the build. What a member leads to comes from the map, which must know the current text of the file. Otherwise `status` is `partial` and `reason` says why:

| `reason` | What is missing |
|---|---|
| `no_map` | all links and usages |
| `file_not_in_map` | links of members; types still lead to files the map has |
| `file_changed_since_map` | the same, until the next `refresh` |
| `map_of_other_builder` | links and usages another version of agent-map did not find, until the next `refresh` |
| `structural_only_map` | links and usages of members, for lack of PHPStan |

In a `partial` answer a missing link proves nothing. `links_outside_map` counts the names whose declaration is not in the map, for example those of a library. `--limit` (default 20) caps the usages of one declaration; `usages_omitted` counts the rest. The command only reads: it never builds or refreshes the map.

### Pages, stylesheets and scripts

```bash
vendor/bin/agent-map file-links web/index.html --format=json
```

For HTML, Twig, Smarty, Vue, Svelte, CSS, SCSS, Less, JavaScript and TypeScript files the answer is which files one loads. It is read from the current text, without a map and without Node. Names in these files are not followed, so `status` is always `partial` with the `reason` `loaded_files_only`.

- `links`: the `kind` is `script`, `stylesheet`, `import` or `asset`, and each target has the id `file:<path>`. The HTML of a PHP page has them too.
- `certain` is `false` where the text allows more than one answer: an address from the root of the web server (`/js/app.js`), any address in a template or a PHP page, an image in SCSS or Less, and an import that fits several files. The targets are then the files of the project that fit; for an image in SCSS or Less only the one that stands where the address leads from that file.
- `loaded_by`: the files that load this one. It is `null` for a PHP file, where nothing looks for them. An expression can load a file too, so an empty list does not prove that nothing does. Files of a worktree or another repository inside the project are left out, and files that Git ignores, such as the output of a build.
- `unresolved`: addresses that lead to no file, with a `reason`:

| `reason` | Meaning |
|---|---|
| `dynamic` | an expression stands there |
| `no_such_file` | the address is clear, but the file is not there; a build can write it |
| `unknown_name` | neither a path nor a package that a `package.json` above the file names, for example an alias of a bundler |
| `too_many_files` | more than ten files fit |

`links_outside_map` counts packages, other servers and files outside the project.

## Find a declaration by a part of its name

```bash
vendor/bin/agent-map symbols UserServ --format=json
```

For a search that answers while somebody types. It finds types, functions, methods, properties and constants. For TypeScript and JavaScript that is what stands at the top of a file and the methods in there, not the properties:

| Query | Finds |
|---|---|
| `UserService`, `userserv`, `service` | the name, its start, or a part of it |
| `US`, `UsSe` | capitals that start words of the name |
| `UserService::find`, `::find` | a member of that type, or of any type |
| `App\Service\User`, `App\Service\User::find` | a type or function of a namespace, or a member of a type in there |

```json
{
  "type": "symbol_matches",
  "schema_version": "1.0",
  "query": "UserServ",
  "status": "complete",
  "reason": null,
  "symbols": [
    {"id": "class:App\\Service\\UserService", "kind": "class", "name": "UserService", "owner": null, "file": "src/Service/UserService.php", "line": 12}
  ],
  "symbols_omitted": 0
}
```

`id` is the id other commands use, `kind` what the current text declares (`enum_case` has the id of a `class_constant`), and `owner` the type of a member. A property of a trait has the trait as its owner.

The best match comes first: the name itself, then its start, its capitals, its start in another case, and a part of it. The same map and text always give the same order. `symbols_omitted` counts the names of the map that fit beyond `--limit`; they are not looked up, so some may be gone, and a property of a trait counts once more for each class that uses it. The names come from the map and the lines from the current text, so a declaration written after the last build is missing, as is one in a file that is not valid PHP at the moment, and a removed one is not listed. PHPStan reports the properties of a trait only where a class uses it, so those of an unused trait are missing too. Members of an anonymous class are not listed. A name of more than 200 bytes is refused.

| `reason` of a `partial` answer | What is missing |
|---|---|
| `no_map` | everything |
| `empty_map` | everything: `build` found no file of a language it reads |
| `map_of_other_builder` | names another version of agent-map did not record, until the next `refresh` |
| `structural_only_map` | properties and constants, for lack of PHPStan |
| `too_many_files` | the rest of the names: 40 files no longer had what the map says, so the search ended; `refresh` the map |

Unlike `query`, which prints whole files with everything they declare, each result is one place.

## Search when the target is not yet known

When the task names no PHP identity, ranked hybrid search turns prose into seeds. It is a **seed
generator**, not a location oracle - the exact commands above remain the way to confirm an identity.

```bash
vendor/bin/agent-map search-index build --index=.agent-map/php-symbols.json
vendor/bin/agent-map search 'why are trailing commas dropped' --limit=8
vendor/bin/agent-map search-index doctor
```

The index is derived state, not a second source of truth: `search-index build` refuses to run against
a stale map, `refresh` re-chunks only the files whose source or signatures changed (a type can change through
another file), and `doctor` reports drift between the map and the stored index. `--semantic` adds embedding-backed ranking when a corpus provider is available;
without it the ranking stays lexical.

`search` only reads the index. Without one it exits 1 and names the build command.

Search is **conditional**: it needs a SQLite build with FTS5 and a configured search database, and it
reports that plainly instead of returning an empty result that looks like an answer. Literal strings,
configuration, templates and file-name questions stay native text-search shapes - see
[ADR 0001](adr/0001-hybrid-search-is-a-derived-index.md).

## Discover architecture

```bash
vendor/bin/agent-map discover
vendor/bin/agent-map impact 'App\Service\UserService::save' --depth=3
```

`discover` derives evidence-backed repository orientation without requiring a search query. It reports entrypoint candidates, call hubs, orchestrators, type hubs, relation quality, and coupling across namespaces, directories, and files.

Namespaces are deliberately not the only architecture signal. PHP allows projects without namespaces, so path and file coupling remain available for flat and legacy codebases.

`impact` performs a bounded, cycle-safe reverse traversal and preserves relation evidence, path nodes, truncation, and `dynamic` / `multiple_targets` uncertainty instead of collapsing them into an opaque score.

Both are [experimental](stability.md): they produce real output, but no consumer and no replay has yet measured that the output is worth its prompt cost.

See [Architecture discovery](architecture-discovery.md) for the complete command, semantics, legacy-PHP, freshness, and library-API documentation.

## Generate edit context

```bash
vendor/bin/agent-map context 'App\Service\UserService::save' \
  --index=.agent-map/php-symbols.json \
  --context-budget=60000 \
  --max-files=20 \
  --max-callers=10 \
  --max-callees=10 \
  --max-tests=10 \
  --format=toon
```

The resulting `EditContextPlan` contains:

- the primary method;
- implemented or overridden contracts;
- direct callers that may need adaptation;
- tests calling the target or its direct callers;
- direct callees;
- referenced type definitions up to their first method, and the constructors that they declare. A definition of more than 31 lines is shortened, and the reason of the excerpt says so;
- exact source slices and SHA-256 evidence;
- dynamic or conflicting blind spots;
- candidates omitted by the configured budget;
- a deterministic map digest.

The default traversal is intentionally one hop. Context selection is deterministic and methods are never truncated halfway through.

Planning commands (rename, move, removal) are described in [Governed plans](plans.md).

## Keep a map current

A full semantic build of a large repository costs minutes. A structural-only `refresh` re-analyses
only files whose hash moved, drops deleted ones, and patches the result into the existing map. A
PHPStan-backed `refresh` instead rebuilds its complete stored semantic scope through the structural
cache and lets PHPStan's dependency-aware result cache select changed files and semantic dependents.
A map of other languages than PHP is not patched either: what a file declares there can depend on other
files and on the program that reads it. When a file changed, came or went, `refresh` runs the recorded build
again, with the same languages and paths:

```bash
vendor/bin/agent-map refresh --root=. --index=.agent-map/php-symbols.json
vendor/bin/agent-map refresh --root=. --index=.agent-map/php-symbols.json --backend=existing --if-exists --with-search
```

`--if-exists` exits `0` without building when the index does not exist yet (for Git hooks and automation). `--backend=existing` preserves the backend already recorded in the index (`structural` or `phpstan`) instead of refusing a structural-only map when PHPStan is installed. `--with-search` reconciles an existing derived search database in the same process when present, leaving it untouched when absent. Both `refresh` and `watch` accept `--backend=existing` and `--with-search`.

**Trust boundary.** The `phpstan` backend runs a PHPStan PHAR as the invoking user. Under `auto`, that is the first PHAR found: in the Composer packages of the running agent-map process, or else in the analysed project's own `vendor/composer/installed.json`. With agent-map installed in the project, those are the same files. From a PHAR or a global install, a project's vendored PHPStan is executed. `--backend=structural` avoids running PHPStan, but it is not a sandbox: agent-map installed in the project loads the project's `vendor/autoload.php`, which can run project code. For a repository you do not trust, use a trusted agent-map installation outside it, `--backend=structural`, and an isolated environment. The same holds for the other languages of a map: with every build, `refresh`, `watch` and repair of a stale map, `typescript` loads the compiler of the project, and a language that the project adds runs its command.

For a map built with an explicit PHPStan configuration, pass the trusted `--phpstan-config` again on refresh; omitting it is refused rather than silently changing the map's semantics. Refresh with an explicit configuration rebuilds even when sources are unchanged, because included or executable inputs cannot be proven current from the top-level file alone. Watch refuses explicit PHPStan configurations until their complete inputs can be monitored reliably; use explicit refresh instead.

To keep the map current while you edit, run `watch` instead. It stays in memory (no PHP start-up or
autoload per change), polls file mtimes and sizes, and refreshes once a save burst settles. Run it
with `XDEBUG_MODE=off`: Xdebug alone makes parsing about four times slower.

```bash
XDEBUG_MODE=off vendor/bin/agent-map watch --root=. --paths=src,tests --interval=500 --with-search
```

`refresh` reports `Index is up to date` and skips the analysis entirely when nothing changed. It also
looks for new files. Without an explicit `--paths`, a PHPStan-backed refresh looks in the recorded paths,
and a structural one in every top-level directory that holds an indexed file, or in the whole project when
a file at its root is indexed. A structural map of `--paths=src/Module` therefore grows to all of `src`,
unless the refresh gets the same `--paths`.

`refresh` and `watch` keep the languages of the map. When a language is read by another program than before, they refuse and name the build that renews the map.

An incremental build refuses to mix semantic backends. If PHPStan availability changed since the existing map was built, run a full `build` so every carried file and relation has one backend identity.

The map records its paths, exclude rules, and scan directories in the analysis fingerprint. A
structural refresh, a structural read repair and `build --merge` patch the map and only add to that
scope, and recorded exclude rules stay in force until a full `build`. They index an excluded file only
when `--paths` names that file itself; a PHPStan-backed refresh rebuilds the recorded scope and drops
such a file again. A PHPStan-backed map that `build --merge` patched with agent-map 0.26.11 or older
recorded only the paths of that merge: rebuild it once with a full `build` and its original `--paths`.
A normal PHPStan refresh reuses that recorded scope even when the caller omits flags; an explicit
scope, PHPStan configuration, or `composer.lock` change triggers a full semantic refresh. This
keeps call edges into a changed declaration exact without trusting source hashes alone.

### Repository status

```bash
vendor/bin/agent-map stale
vendor/bin/agent-map changed --base=main
vendor/bin/agent-map summary
vendor/bin/agent-map stats
```

`stale` compares the SHA-256 hashes of the indexed files with the map and names each file that changed or
is gone. After an update that changed how agent-map or its parser builds a map, it names every file with the reason
`builder`: the sources are the same, but the map can miss relations or hold wrong ones. `refresh` then renews the
whole map. `stale` does not look for new files: `OK` says nothing about a PHP file added since the build, whose
symbols and calls are still missing from every answer. A full `build` with the original `--paths` adds
such files, and so does `refresh` in the places where it looks for new ones (see above). Text output stays
`OK` or one `STALE <path> <reason>` line per file. `--format=json` and `--format=toon` emit the same
list as structured output (`ok` and `stale`). `--format=markdown` is a human-readable projection of that
list. `changed` marks the
ones that Git reports with `not indexed`. It lists at most `--limit` indexed and unindexed files and reports
`files_omitted` / `unindexed_omitted` when the rest are hidden. `changed` exits `1` when Git reports zero
changed files in the languages of the map, and `0` when at least one changed file is listed.

`related`, `scope`, `callers`, `callees` and `context` first repair a stale map, or refuse it when the repair
is not safe. `context` never prints source from a stale map.

## Output formats

Read commands support:

```text
text
json
markdown
toon
```

`text` and `markdown` are human projections. `json` and `toon` are the machine boundary and are two
serializers of one model, never two semantic implementations. Governed plans therefore emit `text`,
`json` and `toon` and deliberately not `markdown`: a plan is consumed by a mutation host, not pasted
into a report.

JSON holds only UTF-8. If a command would print source text with other bytes, for example from a Latin-1
file, `--format=json` exits 1 and names the file. A plan names the file that it would edit, so
`method-copy-plan` names the destination although the bytes come from the copied method. The text is never
converted, because an edit or a hash needs the exact bytes. `--format=toon` prints them unchanged; read such
output as bytes, as `agent-edit` does with a plan. `text` and `markdown` do not always include the source: the
text of a removal, method move, copy or scaffold plan names only the places of its edits. `search` supports
`text` and `json` only; `--format=toon` or `--format=markdown` exits 1 and names those two formats.
