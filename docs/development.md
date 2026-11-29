# Development

```bash
composer install
composer ci   # composer validate --strict, PHPUnit, PHPStan
```

CI validates Composer metadata, PHPUnit, and PHPStan on supported PHP versions. See [CONTRIBUTING.md](../CONTRIBUTING.md).

## Where to work in this repository

Map is the read-only navigation and planning owner. Open the files for the specific question rather than treating one generated index as all repository truth:

| Concern | Source of truth |
| --- | --- |
| Structural and semantic extraction | [`src/Extract/`](../src/Extract/) and [`src/PhpStan/`](../src/PhpStan/) |
| Indexing, provenance and reconciliation | [`src/Index/`](../src/Index/), [`src/Evidence/`](../src/Evidence/) and [`src/Reconcile/`](../src/Reconcile/) |
| Known-symbol context and discovery | [`src/Context/`](../src/Context/), [`src/Discovery/`](../src/Discovery/) and [`src/Search/`](../src/Search/) |
| Explicit refactoring plans | [`src/Plan/`](../src/Plan/), [`src/Rename/`](../src/Rename/), [`src/Move/`](../src/Move/) and [`src/Removal/`](../src/Removal/) |
| Supported behavior and limits | [Stability policy](stability.md), [navigation dogfood](dogfood/map-navigation-evidence.md) and [`tests/`](../tests/) |

A Map plan records bounded source evidence. It never approves a mutation; stale or ambiguous facts must remain explicit.
