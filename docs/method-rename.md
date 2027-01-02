# Method rename planning

`agent-map rename-plan` turns a current PHPStan-backed map into a deterministic, read-only plan for renaming one PHP method family.

It does **not** modify source code. The map owns semantic identity and evidence; a surrounding coding agent or host owns source mutation and validation.

```bash
vendor/bin/agent-map rename-plan \
  'App\Service\UserService::save' \
  persist \
  --format=json
```

## Evidence model

The planner combines two existing authorities:

1. PHPStan-backed `agent-map` relations decide which declaration or call target a source expression refers to.
2. `voku/simple-php-code-parser` supplies the names-resolved php-parser AST and exact identifier byte positions.

Each planned edit records:

- repository-relative file;
- indexed source SHA-256;
- exact inclusive byte range;
- source line range;
- expected current identifier;
- replacement identifier;
- declaration/call role;
- semantic target and resolution.

A mutation host must re-check the file hash and expected token before applying any edit. Edits should be applied from the highest byte offset to the lowest within each file, then the map, PHPStan and project tests should be rebuilt/run.

## Public plan contract

`MethodRenamePlan` and its JSON/TOON representation are the public, typed consumption boundary. Machine output contains `type: method_rename_plan` and `contract_version: 1.0`. Consumers should reject a contract version they do not support rather than infer compatibility.

The `provenance` object identifies all evidence used by the plan:

- `map_digest`: deterministic digest of the complete indexed map;
- `backend`: the effective structural or PHPStan backend recorded by that map;
- `analysis_fingerprint`: PHPStan version/reference, configuration and lock hashes, and source digest when the map carries semantic analysis provenance (otherwise `null`).

The pre-0.9 top-level `backend` and `map_digest` fields remain compatibility aliases for the corresponding provenance values. New consumers should use `provenance`; the aliases may be removed in a future major contract version.

The map digest and fingerprint source digest identify the complete snapshot without repeating every mapped path/hash pair in each plan. Each edit carries its own source hash for mutation-time validation. Before applying, a host must prove the map is still current through the owner readiness API, then validate every edited file's hash and expected token. `family`, `edits`, `blind_spots`, `stale_evidence`, `blockers`, and `not_observable` are always present, including when empty. Blocked plans never publish edits.

Staleness is not a semantic blocker. Source snapshot mismatches are emitted as typed `stale_evidence` entries with a path and reason (`missing`, `outside-root`, `hash`, or `builder` for a map that other mapping code built); semantic safety failures remain in `blockers`. Either makes the plan `blocked`, but consumers can respond to stale evidence by rebuilding instead of presenting it as a refactoring ambiguity.

## Status

### `safe`

Every observed declaration in the override/interface family and every PHPStan-resolved call into that family mapped to exactly one source identifier. No observable dynamic dispatch remains.

A method of a trait belongs to the family of every class that uses the trait, also through another trait: the method of the class that hides it, the one of a parent that it replaces, and the one of an interface that it fulfils are renamed together with it.

### `review_required`

All deterministic edits are available, but the map contains a concrete dynamic-dispatch blind spot on a receiver type belonging to the rename family. A human or coding agent must decide whether the dynamic use also carries the old method name.

With a method name that only the running program knows, as in `$item->$name()`, a parent, a child or an interface of the family counts as well, because the object can be one of the family. `self::save()` in a closure is shown as `unresolved_receiver` if the class around it has no `save`, because the closure can be bound to another class.

The same goes for a mock or a reflection call that names the method as a text (`method_name_text`): `$mock->method('save')`, `onlyMethods(['save'])`, `createPartialMock(Service::class, ['save'])`, `shouldReceive('save')`, `new ReflectionMethod($service, 'save')`, `getMethod('save')`, `method_exists($service, 'save')`. The plan does not rewrite the text, so change it together with the edits. If the call, its receiver type or the one `new Invoice()` that the function puts into the variable says that it is about a class that shares no object with the family, it is not listed. If the class is not known, it is.

A question for the new name is shown under the same kind: as long as the method is called `save`, `method_exists($service, 'store')` is false, and after the rename it is true.

A call that PHPStan did not analyse is shown too (`call_not_in_map`). PHPStan reports nothing for code that it takes for unreachable, such as the lines after `if (PHP_VERSION_ID >= 80000) { return; }` or after `trigger_error('…', E_USER_ERROR)`, for a trait that no class in the map uses, and for the second declaration of a class. The map has no receiver type for such a call, so every one with the old name is listed, and none is rewritten.

### `blocked`

No edits are published. Blocking conditions include:

- stale source/map evidence (reported separately in `stale_evidence`);
- structural-only map without PHPStan semantic call identity;
- an old or a new name that PHP itself calls, such as `__construct`, `__toString` or `__invoke`. `new Order()` is no call of `__construct` in the map;
- an override/prototype outside the indexed map;
- a `use Saves { … }` that names the old or the new name (`save as …`, `… as store`, `insteadof`), if the class shares an object with the family and the family has a method of a trait. The plan does not rewrite these lines;
- an alias of a trait that has the old name, if a class of the family, a parent or a child of it has it. The renamed method hides it, and without the old name PHP uses it or refuses to load the class;
- a replacement name that already collides in a related type, or with a method or alias that a trait brings. Related types are also an anonymous child class, an interface that another interface extends, and a parent class or interface of PHP itself, such as `ArrayObject`;
- a call such as `static::save()` if `save` is private and a parent or child class has its own. Which one runs depends on the object;
- a type of the family, or a parent or child of it, that is declared twice, in one file (`if (…) { class Foo {} } else { class Foo {} }`) or in two. This counts if one of the declarations has the old or the new name, or if only the other one is a parent or child. The map has the relations of one of them;
- a call that may target both a rename-family method and a method outside the family;
- semantic evidence that cannot be mapped to exactly one parser identifier token;
- overlapping edit ranges.

Failing closed is deliberate. A refactoring command that guesses which `save()` you meant is just search-and-replace wearing a tie.

## Observation boundary

The plan does not claim to rewrite what the map cannot prove. In particular, the following remain outside automatic mutation:

- string callbacks;
- reflection-driven method names, except for the texts listed above, which are blind spots;
- framework/container configuration that names methods outside PHPStan call relations;
- dynamically constructed names whose receiver cannot be tied to the rename family. `$value->$name()` with a `$value` that is only known as `object` or `mixed` can be any class of the project, so the plan does not list it;
- a replacement name that a parent class or an interface outside the map has already, for example one in `vendor/`. Only the types of PHP itself are checked;
- PHP source outside the indexed map scope.

These are either surfaced as concrete blind spots when observable or retained as explicit `not_observable` limitations in the plan.

## Why method rename comes first

Method calls already have strong PHPStan target identity and bounded source evidence. Class rename has a broader surface: imports and aliases, PHPDoc names, `::class`, attributes, serialized names, configuration, reflection and framework metadata. Keeping class rename as a later slice avoids pretending those extra surfaces are solved merely because method calls are.
