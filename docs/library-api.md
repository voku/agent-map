# Library API

The CLI is an inspection layer. Other `agent-*` packages should compose PHP objects directly:

```php
use voku\AgentMap\Context\EditContextPlanner;
use voku\AgentMap\Index\IndexReader;

$map = (new IndexReader())->read('.agent-map/php-symbols.json');
$plan = (new EditContextPlanner())->plan(
    map: $map,
    target: 'App\\Service\\UserService::save',
);
```

`agent-loop` should not shell out to `agent-map` and scrape formatted text. Humans have invented enough avoidable protocols already.

The supported consumer boundary is:

- `Index\IndexReader` / `Index\AgentMapIndex` for map reads and exact identity resolution;
- `Context\EditContextPlanner` for bounded edit context;
- the planners under `Rename\`, `Removal\` and `Move\`, all returning a `Plan\GovernedPlan`;
- `Plan\PlanCapability` via `agent-map plan-capabilities` to discover which contracts this version
  proves and which map backend each needs;
- `Cli\CliApplication` when a host genuinely needs to embed the command line.

Files below `.agent-map/` are package-owned state, not an interface. A consumer that reads them, or
parses CLI text, is depending on something that is free to change in a patch release.

## Makefile integration & PackageResources

The package includes a ready-to-use Makefile helper at `resources/make/agent-map.mk`. You can include it directly in your project's `Makefile`:

```makefile
-include vendor/voku/agent-map/resources/make/agent-map.mk
```

PHP tools and host integrations can resolve that resource path programmatically via `voku\AgentMap\PackageResources`:

```php
use voku\AgentMap\PackageResources;

$makeIncludePath = PackageResources::makeInclude();
// returns /path/to/vendor/voku/agent-map/resources/make/agent-map.mk
```
