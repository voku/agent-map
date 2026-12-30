# agent-map documentation

## Using agent-map

| Page | Covers |
| --- | --- |
| [When to use agent-map](when-to-use.md) | Good and bad fits, and why an empty answer from a structural-only map is not absence |
| [Build a map](building-a-map.md) | `build`, every build option, PHPStan scope and configuration, opt-in TypeScript/JavaScript, generated files |
| [What the map contains](map-model.md) | Files, symbols, relations, resolution states, reconciliation |
| [Commands](cli.md) | `query`, `callers`/`callees`, `file-links`, `symbols`, `search`, `discover`/`impact`, `context`, `refresh`/`watch`, `stale`, output formats |
| [Governed plans](plans.md) | Rename, class move and removal plans, `plan-capabilities`, `safe`/`review_required`/`blocked` and exit codes |
| [Library API](library-api.md) | Typed consumer boundary for PHP hosts, Makefile include, `PackageResources` |
| [Boundaries](boundaries.md) | What agent-map owns and what it never does |
| [Stability policy](stability.md) | Tier of every public surface and what 1.0 freezes |

## Plan contracts and features in depth

- [Architecture discovery](architecture-discovery.md): `discover` and `impact`
- Plan contracts: [class rename](class-rename.md), [method rename](method-rename.md), [class move](class-move.md), [property removal](property-removal.md)
- [Temporal evolution](temporal-evolution.md): the `history` commands (`agent-map help history`)
- ADRs: [hybrid search is a derived index](adr/0001-hybrid-search-is-a-derived-index.md), [temporal history is derived evidence](adr/0002-temporal-history-is-derived-evidence.md)
- Experiments: [polyglot evidence providers](experiments/polyglot-evidence-providers.md), [template engine evidence](experiments/template-engine-evidence.md)

## Evidence

[Does bounded Map navigation reduce LLM reading?](dogfood/map-navigation-evidence.md) replays
three already-solved PHP issues against a grep/read baseline, the projection from pinned `agent-loop`
revision `3b7190d`, and agent-map's existing exact surfaces, and records where each one helps, where it
costs more than it returns, and which capabilities nothing consumes. The harness is in `tools/dogfood/`.

Those per-capability verdicts feed the [stability policy](stability.md), which is where a
capability's tier and its 1.0 direction are recorded. See also [rename plan provenance size](dogfood/rename-plan-provenance-size.md).

## Project

[Development](development.md), [Third-party notices](reference/third-party-notices.md), [Changelog](../CHANGELOG.md), [Upgrading](../UPGRADING.md), [Contributing](../CONTRIBUTING.md), [Security](../SECURITY.md)
