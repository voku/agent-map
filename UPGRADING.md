# Upgrading

## The search index records what its rows were made from

An index that an earlier version wrote does not say whether its signatures still match the map. It is stale until its next refresh, with the reason
`chunk_inputs_mismatch`:

- `agent-map search-index refresh` (`agent-loop map search-index refresh`) renews it. This reads every mapped file once. A semantic index
  also embeds every chunk once, because the cache of vectors is now keyed by the signature too. agent-loop refreshes on its own only when it
  also has to renew the map. Otherwise `enter` warns that Search is stale and goes on without ranked evidence.
- Until then `search` still answers, but its `search_index_snapshot` is `sha256:none`, and `search-index doctor` exits with 1.

Code that writes `search_meta` itself, for example a test fixture, has to call `SearchMaintenanceService::refreshIfPresent()` instead.

## A map of other mapping code is stale

A map now records a digest of the code that built it, as `builder_digest` in its `fingerprint`. A map without this digest, or with another
one, is stale in every file with the reason `builder`. After this update that holds for every existing map:

- Commands that repair a stale map renew it on their next run, and so does `agent-map refresh`. This takes as long as a full build.
- Plans are `blocked` with `stale_evidence` until the map is renewed.
- A map built with `--phpstan-config` or `--languages` is not renewed on its own, as with a changed source file. The error names the command.

A later update does this again only if it changes how a map is built. `build` is no longer needed by hand after such an update.

Two installations with different versions that share one map file now renew it in turn. Give each its own map with `--out` and `--index`.
A running `watch` keeps the code it started with, so restart it after the update.

## Trait methods and constants belong to the trait

Run `agent-map build` once; `refresh` alone keeps the old relations as long as no source file changed.

A relation to or from a method or constant of a trait now names the trait: `method:App\Saves::save` instead of `method:App\Order::save`, and
the same for constants. The `file` of a relation inside a trait is the file of the trait; a call from elsewhere keeps the file of the caller.
Code that read such a relation by the using class finds that class through the `uses_trait` relation. A relation inside a trait can have several
targets, one per using class.

The source of an `overrides` relation need not be a method of a class in the same `file`: for an inherited method, `file` is the class that
implements the interface.

## Class constants and parameter defaults are in the graph

Run `agent-map build` once. A stored map stays readable, but it misses reads of class constants and names the file for a
`new` in a parameter default. As long as no source file changed, `refresh` says that the index is up to date and keeps
that map. The first `refresh` after a change renews all relations.

Code that reads relations can meet two new kinds, `class_constant_access` and `declares_class_constant`. The source of a
relation can now be a class, interface, trait or enum where it was a file before: for attributes, property defaults and
the values of constants.

## PHP files with syntax errors fail the build

agent-map now requires `voku/simple-php-code-parser ^0.22.17`, which reports every syntax error. Before, some errors
went unnoticed and the broken file was indexed as if it were complete. `build` and `refresh` now stop with
`Parsing failed for <file>` and exit 1. Fix the file, or leave out files that are broken on purpose, such as test
fixtures, with `--exclude`, for example `--exclude='~/fixtures/broken/~'`.

## `.phtml` templates are indexed

The map now includes `.phtml` files under `--paths` (default `.`). A project with plain PHP templates gets more files,
symbols and call relations in its map, and rename/removal plans can include template call sites, or refuse with a
blocker when a template call cannot be pinned to one exact token. Exclude templates you do not want analysed with
`--exclude`, for example `--exclude='~\.phtml$~'`. Rebuild existing maps to pick the templates up.

## agent-graph 0.3.0 and Simple-PHP-Code-Parser 0.22.13

agent-map now requires `voku/agent-graph ^0.3.0` (SQLite relation schema v2) and
`voku/simple-php-code-parser ^0.22.13` (PHPDoc memoization and reduced AST traversal).
The graph parser and graph store are independent; the version bumps are kept together
for the measured index/retrieval performance improvements.

A derived `.graph.sqlite` file created with agent-graph 0.2.x (schema v1) cannot
be opened read-only by agent-graph 0.3.0. The query path **fails closed** and reports
that the agent-map index must be rebuilt. Regenerate the map/derived graph using
the same original build inputs and output path, or let the owning writable graph
rebuild upgrade v1 to v2. Reading the old graph does not modify it. Keep the
canonical map and relation artifacts; deleting the graph is not deleting source evidence.

See [docs/stability.md](docs/stability.md) for the tier of every public surface and for what 1.0
freezes. Anything classified there as *experimental* or *subtraction candidate* may still change in a
0.9.x release.

## Package assets and third-party notices layout

Following the shared repository layout convention:
- The package Make include moved from root `Makefile.agent-map.mk` to `resources/make/agent-map.mk`. Runtime code can locate it with `PackageResources::makeInclude()` or `PackageResources::MAKE_INCLUDE`.
- `THIRD_PARTY_NOTICES.md` moved from root to `docs/reference/third-party-notices.md`.

## 0.8 to 0.9

### Removed pre-0.9 compatibility aliases

`MethodRenamePlan::$backend` and `MethodRenamePlan::$mapDigest`, together with the duplicated
top-level `backend` and `map_digest` keys in `method_rename_plan` JSON/TOON output, were announced in
0.8.4 as pre-0.9 compatibility aliases. They are gone. Read the evidence identity from `provenance`:

```php
$plan->provenance->backend;
$plan->provenance->mapDigest;
$plan->provenance->analysisFingerprint;
```

```jq
.provenance.backend, .provenance.map_digest
```

The contract version is unchanged: `provenance` already carried the same values in 0.8, so a consumer
that already reads it needs no change.

### One provenance type for the whole plan family

`MethodRenameProvenance` was a duplicate of the shared provenance type with an identical shape. It
has been removed; `MethodRenamePlan` and `ParameterRenamePlan` now expose `PlanProvenance` like every
other governed rename, removal and move plan. Machine output is unchanged.

Type hints referring to `voku\AgentMap\Rename\MethodRenameProvenance` must be updated to
`voku\AgentMap\Plan\PlanProvenance`.

### One behaviour contract for the plan family

Every governed rename, removal and move plan now implements
`voku\AgentMap\Plan\GovernedPlan`, which declares `isBlocked(): bool` and `toArray(): array`. This is
additive: the concrete plan classes, their constructor signatures and their machine output are
unchanged. Consumers that handle several plan types can now type against the interface instead of a
union.

The concrete plans stay separate types on purpose. A class move and a constant removal carry
genuinely different evidence; only the behaviour a mutation host depends on is shared.

### A map from another schema major is now rejected

`IndexReader` never checked `schema_version`. A map written by a schema-1.x agent-map was read
anyway, reconstructed from whichever fields happened to match, and then answered structural questions
with silence. Reading a map this build does not understand now fails:

```text
Unsupported agent map schema version 1.0; this build reads 2.x. Rebuild the map with agent-map build.
```

`AgentMapIndex::SCHEMA_VERSION` is what this build writes and `AgentMapIndex::SUPPORTED_SCHEMA_MAJOR`
is what it reads. Minor versions inside the supported major stay readable. If a project still has a
pre-2.0 map on disk, run `agent-map build` once; there is no migration path and there should not be
one, because a rebuild is cheap and a half-understood map is not.

The 1.x-only field readers this makes unreachable were removed with it: the `sha1` fallback on
`FileEntry`, the legacy `return_type` on `SymbolEntry` and `MethodEntry`, the `params` alias, and
`ParameterEntry::fromLegacyString()`.

### Shared plan value objects moved to `Plan\`

The value objects the whole plan family uses were named and namespaced as if only renames existed.
They now live where they belong:

| 0.8 | 0.9 |
| --- | --- |
| `voku\AgentMap\Rename\RenameProvenance` | `voku\AgentMap\Plan\PlanProvenance` |
| `voku\AgentMap\Rename\RenameEdit` | `voku\AgentMap\Plan\PlanEdit` |
| `voku\AgentMap\Rename\RenameBlindSpot` | `voku\AgentMap\Plan\PlanBlindSpot` |
| `voku\AgentMap\Rename\RenameStaleEvidence` | `voku\AgentMap\Plan\PlanStaleEvidence` |
| `voku\AgentMap\Rename\RenameMove` | `voku\AgentMap\Plan\PlanMove` |

Property names, constructor signatures and machine output are unchanged; this is a type rename only.

### `rename-capabilities` is now `plan-capabilities`

Capability discovery covers all ten governed contracts instead of the six rename ones. The payload
`type` changed from `rename_capabilities` to `plan_capabilities`, and each capability gained a
`family` field (`rename`, `removal` or `move`):

```bash
vendor/bin/agent-map plan-capabilities --format=json
```

`voku\AgentMap\Cli\RenamePlanCapability` became `voku\AgentMap\Plan\PlanCapability` (with the new
`family` constructor argument first), and `voku\AgentMap\Cli\RenamePlanCliApplication` became
`voku\AgentMap\Cli\PlanCliApplication`, now implemented by the removal and move boundaries too.

### `rank` is removed

`agent-map rank` had no consumer and its one-hop neighbour count is derivable from `callers` and
`callees`. Use those, or `discover`, which still ranks internally. `voku\AgentMap\Discovery\GraphRanker`
remains in the package as an implementation detail of `discover` and is no longer public API.

### New governed contract

`class_move_plan@1.0` is available through `agent-map class-move-plan` and
`voku\AgentMap\Move\ClassMovePlanner`. It is additive; nothing existing changes behaviour. See
[docs/class-move.md](docs/class-move.md).

### CLI changes at a glance

| 0.8 | 0.9 |
| --- | --- |
| `rename-capabilities` | `plan-capabilities` (all ten contracts, `family` field, payload `type` renamed) |
| `rank` | removed; use `callers`, `callees` or `discover` |
| - | `class-move-plan` (new) |
| `search`, `search-index` (undocumented) | documented in `agent-map help` and the README |

Exit codes are unchanged and uniform: a governed plan command exits `1` when the plan is `blocked`
and `0` otherwise.

## Optional semantic backends

`SemanticAnalyzer` now exposes `backend(): string`. Custom analyzer implementations must return a stable backend identity so generated maps can record which semantic capability produced their relations and incremental builds can reject cross-backend merges.

PHPStan is no longer a runtime dependency of `agent-map`. Projects that require PHPStan-backed semantic enrichment must install `phpstan/phpstan` themselves; otherwise builds use the structural-only backend. PHPStan-specific build options fail explicitly when that capability is unavailable rather than being ignored.

## Standalone state remains below `.agent-map/`

`agent-map` keeps its standalone generated state below the package-owned
`.agent-map/` directory:

```text
.agent-map/php-symbols.json
.agent-map/php-symbols.toon
.agent-map/search.sqlite
.agent-map/history.sqlite
.agent-map/structural-cache.json
.agent-map/phpstan-cache/
```

The unreleased experiment that moved some defaults to `.agent-loop/map/` is not
a public migration contract and has been removed. `agent-map` does not need to
know the layout policy of an embedding package.

Embedding applications may instead construct the public CLI application with a
map artifact root. That mount point changes the defaults for all generated map
state while explicit `--out`, `--index`, and `--database` options remain
authoritative.
