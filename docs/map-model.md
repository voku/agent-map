# What the map contains

`agent-map` always records structural repository facts and enriches them when the PHPStan capability is installed:

- `voku/simple-php-code-parser` records physical declarations and source ranges;
- optional PHPStan 2.2 resolves PHPDoc types, generics, call targets, inheritance, and semantic relationships.

The results are reconciled into one map. The important output is not a grand graph for admiring in meetings. It is a bounded, source-backed edit context that `agent-loop` and `agent-recall-compiler` can use without asking an LLM to rediscover the repository first.

Plans are applied by [`agent-edit`](https://github.com/voku/agent-edit), relations are stored with [`agent-graph`](https://github.com/voku/agent-graph), and `agent-loop` and `agent-recall-compiler` consume the map.

## Files

- repository-relative path;
- SHA-256 source hash;
- namespace;
- structural and semantic status;
- language, for files that are not PHP.

## Symbols

- classes, interfaces, traits, enums, functions, and methods;
- exact declaration ranges;
- inheritance, interfaces, traits, and attributes;
- native, PHPDoc, and PHPStan-resolved parameter and return types;
- PHPStan template types and resolved generic ancestors;
- reconciliation state.

For example:

```text
native return:   Entity|null
PHPDoc return:   T|null
resolved return: User|null
```

Generics are regular PHPStan types. There is no separate ceremonial generic subsystem.

## Relations

- `defines`
- `declares_method`
- `extends`
- `implements`
- `uses_trait`
- `overrides`
- `calls`
- `instantiates`
- `references_type`
- `declares_property`
- `property_access`
- `declares_class_constant`: class constants and enum cases
- `class_constant_access`: a read of a class constant or an enum case; `Foo::class` reads none. `static::NAME` in a class that can have subclasses is `dynamic`, with the constant that the class itself sees as target, because a subclass can declare its own

The source of a relation is the method or function whose body or parameter default holds the code. Outside of them it is the type that declares the code, for example with an attribute or a constant value, else the file. `new Foo()` is an `instantiates` relation to the class, not a call of `Foo::__construct`; `callers`, `impact`, `context` and `tests` count it for the constructor that runs.

Relations record source locations and one of these resolution states:

- `structural_only`
- `phpstan_resolved`
- `multiple_targets`
- `dynamic`

Dynamic facts stay visible, but they are never promoted into imaginary certainty.

A `dynamic` call, property access or class-constant read whose name is written literally (`$value->save()`, `$value->label`, `$value::LABEL`) carries that name as `member_name`, because its receiver type names no class. Rename and removal plans report such a site with the same name as a blind spot: `unresolved_receiver`, for a constant `dynamic_class_constant_fetch`. Relations that resolved, and maps written before `member_name` existed, have no `member_name` key.

## Reconciliation

Comparable parser and PHPStan facts are classified as:

- `confirmed`
- `semantic_enrichment`
- `structural_only`
- `phpstan_only`
- `conflict`

Conflicted symbols cannot be used as edit targets.
