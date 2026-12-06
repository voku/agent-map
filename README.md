# agent-map

[![Build Status](https://github.com/voku/agent-map/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-map/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-map/v/stable)](https://packagist.org/packages/voku/agent-map)
[![Total Downloads](https://poser.pugx.org/voku/agent-map/downloads)](https://packagist.org/packages/voku/agent-map)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-map/d/monthly)](https://packagist.org/packages/voku/agent-map)
[![License](https://poser.pugx.org/voku/agent-map/license)](https://packagist.org/packages/voku/agent-map)
[![PHP Version Require](https://poser.pugx.org/voku/agent-map/require/php)](https://packagist.org/packages/voku/agent-map)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-map?style=flat-square)](https://github.com/voku/agent-map/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/voku/agent-map?style=flat-square)](https://github.com/voku/agent-map/network/members)

**Stop letting your coding agent grep, guess and `sed` its way through PHP refactorings. `agent-map` gives it exact symbol locations, bounded edit context and fail-closed rename, move and removal plans, built from parser and optional PHPStan facts, never from a model.**

You get:

- **Exact, hash-bound answers.** Every symbol has its exact declaration range; `context` returns source slices with SHA-256 evidence and a deterministic map digest, and refuses to materialize source from a stale map.
- **Plans that fail closed.** 15 governed plan contracts report `safe`, `review_required` or `blocked`; a blocked plan publishes no edits and exits `1`. Class rename/move, class-constant rename and class scaffold work without PHPStan. Plans are evidence, not mutation authority: [`agent-edit`](https://github.com/voku/agent-edit) revalidates and applies them.
- **Uncertainty stays visible.** Dynamic and multiple-target calls are labelled, conflicted symbols cannot be edit targets, and a structural-only map (or a non-PHP target) answers `callers`/`callees` with "No call edges: ..." (JSON: `"call_edges": false`) instead of an empty list.

> Part of [Agent Loop](https://github.com/voku/agent-loop) — a deterministic, local-first workflow for coding agents: approved Contracts, explicit next actions, evidence before "done". This package owns read-only repository facts and typed edit plans.

## Quickstart

```bash
composer require --dev voku/agent-map
```

Requires PHP 8.3 or newer and Composer. Install PHPStan 2.2 too when semantic enrichment (call edges, resolved types, most refactoring plans) is wanted:

```bash
composer require --dev phpstan/phpstan:^2.2
```

Without PHPStan, map builds remain available with backend identity `simple-php-code-parser+structural-only`. When PHPStan is installed, the default backend remains `simple-php-code-parser+phpstan`. A selected PHPStan backend never falls back after an execution or configuration failure. PHPStan is found in the Composer packages of the running process first, then in the analysed project's own `vendor/composer/installed.json` (honouring `config.vendor-dir`), so agent-map run from a PHAR or a global install uses the project's PHPStan. That runs the project's vendored PHPStan PHAR. `--backend=structural` avoids running PHPStan but is not a sandbox; see `docs/cli.md` for untrusted repositories. When neither has it, `build` writes a structural-only map and says so on stderr.

Build a map, then ask focused questions about it:

```bash
vendor/bin/agent-map build --root=. --paths=src --out=.agent-map/php-symbols.json
vendor/bin/agent-map query UserService
vendor/bin/agent-map context 'App\Service\UserService::save'
```

```text
Wrote 2 file(s), 6 relation(s), and 2 diagnostic(s) to .agent-map/php-symbols.json

src/Service/UserService.php
  class App\Service\UserService  #L5-16
    + save(string $name): string  #L7-10
    - normalize(string $name): string  #L12-15

Edit context for App\Service\UserService::save
Map: sha256:906487f4310b766072a013b02ea96e41ad335946044ee344b3b86f70281aaef9
Source bytes: 99

src/Service/UserService.php:7-10 [primary]
  reason: requested edit target

    public function save(string $name): string
    {
        return $this->normalize($name);
    }
```

That output is from a structural-only map of a two-file project (no PHPStan installed; the build path is shortened). With PHPStan, the same map also answers relation questions and `context` adds callers, callees, contracts and tests:

```bash
vendor/bin/agent-map callers 'App\Service\UserService::save'
vendor/bin/agent-map callees 'App\Service\UserService::save'
vendor/bin/agent-map discover
vendor/bin/agent-map plan-capabilities        # which refactoring plans this version proves, and which backend each needs
```

Add `.agent-map/` to `.gitignore`.

## How it works

`voku/simple-php-code-parser` records declarations and source ranges; optional PHPStan 2.2 adds resolved types, generics, call targets and inheritance. Both are reconciled into one map (JSON, or TOON as a second serializer of the same model). Every governed plan reports exactly one status, and a host must branch on it:

| status | meaning | edits and moves | exit code |
| --- | --- | --- | --- |
| `safe` | Every consequence agent-map can observe maps to an exact byte range. | published | `0` |
| `review_required` | The exact edits are published, and bounded evidence remains that PHP source alone cannot settle - listed in `blind_spots`. | published | `0` |
| `blocked` | The plan cannot be proven. | **none** | `1` |

Not a fit for literal strings, config keys, templates or one obvious line in a repository without a map; `grep` wins there. See [When to use agent-map](docs/when-to-use.md).

## Documentation

| I want to… | Read |
| --- | --- |
| Decide whether the map helps for my task | [When to use agent-map](docs/when-to-use.md) |
| Build a map, scope PHPStan, index TypeScript/JavaScript | [Build a map](docs/building-a-map.md) |
| Know what a map records (symbols, relations, reconciliation) | [What the map contains](docs/map-model.md) |
| Look up symbols, callers, search, `context`, keep a map current | [Commands](docs/cli.md) |
| Plan a rename, class move or removal and read its status | [Governed plans](docs/plans.md) and the [plan contracts](docs/README.md#plan-contracts-and-features-in-depth) |
| Explore an unfamiliar codebase (`discover`, `impact`, experimental) | [Architecture discovery](docs/architecture-discovery.md) |
| Use the map from PHP instead of parsing CLI text | [Library API](docs/library-api.md) |
| Know which commands are stable before depending on them | [Stability policy](docs/stability.md) |
| See whether bounded navigation actually reduces reading | [Map navigation evidence](docs/dogfood/map-navigation-evidence.md) |
| Know what agent-map never does | [Boundaries](docs/boundaries.md) |
| Upgrade, contribute or report a vulnerability | [CHANGELOG](CHANGELOG.md), [UPGRADING](UPGRADING.md), [CONTRIBUTING](CONTRIBUTING.md), [SECURITY](SECURITY.md) |

All pages: [docs/README.md](docs/README.md).

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| [agent-loop](https://github.com/voku/agent-loop) | Task Contracts, lifecycle, next actions, validation and review gates |
| [agent-kanban](https://github.com/voku/agent-kanban) | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| **[agent-map](https://github.com/voku/agent-map)** | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans |
| [agent-graph](https://github.com/voku/agent-graph) | Deterministic SQLite graph index and runtime |
| [agent-recall-compiler](https://github.com/voku/agent-recall-compiler) | Bounded task context (Recall) and prompt recipes |
| [agent-learning](https://github.com/voku/agent-learning) | Reviewable findings, proposals and durable guidance |
| [agent-skills](https://github.com/voku/agent-skills) | Portable engineering skills for coding agents |
| [agent-ui](https://github.com/voku/agent-ui) | Local server-rendered control plane for humans |
| [agent-decision](https://github.com/voku/agent-decision) | Experimental bounded, advisory-only decision helper |
| [agent-dotfiles](https://github.com/voku/agent-dotfiles) | Shell dotfiles for non-interactive agent shells |


## Development

```bash
composer install
composer ci   # composer validate --strict, PHPUnit, PHPStan
```

CI validates Composer metadata, PHPUnit, and PHPStan on supported PHP versions. See [CONTRIBUTING.md](CONTRIBUTING.md) and [docs/development.md](docs/development.md) for where each concern lives.

## License

MIT, see [LICENSE](LICENSE).
