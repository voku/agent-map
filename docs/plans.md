# Governed plans

Rename, move and removal plans are read-only evidence: they publish exact, hash-bound edits, and [`agent-edit`](https://github.com/voku/agent-edit) (or another mutation host) must revalidate them before writing.

## Plan safe PHP renames

Renaming a declaration with `sed` is how a repository acquires a half-renamed identity. The governed
rename family resolves one explicitly requested target and publishes exact, hash-bound byte edits
instead:

```bash
vendor/bin/agent-map class-rename-plan 'App\Service\OldName' NewName --format=json
vendor/bin/agent-map rename-plan 'App\Service\UserService::save' store --format=json
vendor/bin/agent-map parameter-rename-plan 'App\Service\UserService::save' '$old' '$new' --format=json
vendor/bin/agent-map property-rename-plan 'App\Service\UserService::$old' '$new' --format=json
vendor/bin/agent-map class-constant-rename-plan 'App\Service\UserService::OLD' NEW --format=json
vendor/bin/agent-map function-rename-plan 'App\old_helper' new_helper --format=json
```

Every plan in the family shares the same shape: a versioned contract type, a `safe` /
`review_required` / `blocked` status, `provenance` (map digest, effective backend, analysis
fingerprint), exact edits, blind spots, stale evidence, blockers, and an explicit `not_observable`
boundary. A `blocked` plan publishes no edits.

Which map a contract needs differs. Static class-name tokens are name-resolvable, so class renaming,
class-constant renaming and class moves work on a structural-only map. Method, parameter, property and
renaming of PHP functions, and every removal contract, need semantic evidence and therefore a PHPStan-backed
map. Ask the registry rather than guessing - it covers all three families, and routing and discovery
read the same list, so an advertised contract is always routable:

```bash
vendor/bin/agent-map plan-capabilities --format=json
```

`function-rename-plan` also plans functions of other languages, on a map with them. Their own tool finds the places there:
`blood rewrite` for [Blood](building-a-map.md#rename-a-function), the compiler's language service for
[TypeScript and JavaScript](building-a-map.md#rename-a-function-of-typescript-or-javascript), and the
[language server](building-a-map.md#language-servers) for Go, Python, Rust and others.

See [class rename](class-rename.md) and [method rename](method-rename.md) for the full
evidence, status and mutation-host validation semantics.

## Plan a class namespace move

Moving a class is not a rename: the file has to land where the autoloader expects the new identity,
and every reference that resolved through the old namespace changes meaning.

```bash
vendor/bin/agent-map class-move-plan 'App\Legacy\UserService' 'App\Service\UserService' --format=json
```

The destination path is derived from the project's declared Composer PSR-4 mappings and the manifest
identity is recorded as evidence; `composer.json` itself is never rewritten. The plan publishes the
namespace declaration edit, the affected imports and references, and one preconditioned file move.

References that resolved through the enclosing namespace are pinned to fully qualified names and
reported for review rather than by synthesizing new imports. Ambiguous autoload layouts, destination
collisions, grouped imports of the moved class, multi-symbol or multi-namespace files and namespaced
function fallbacks fail closed.

See [class move](class-move.md) for the complete contract.

## Plan safe PHP removals

Avoid line-oriented `sed` edits when deleting PHP declarations. A PHPStan-backed map can produce a
whole-node, hash-guarded deletion for an unused private method:

```bash
vendor/bin/agent-map method-removal-plan 'App\Worker::obsolete' --format=json
vendor/bin/agent-map property-removal-plan 'App\Worker::$obsolete' --format=json
vendor/bin/agent-map class-constant-removal-plan 'App\Worker::OBSOLETE' --format=json
```

The plan includes the exact byte range and expected source, including associated PHPDoc and attributes,
but remains read-only. Observed calls, public/protected contracts, stale files, conflicting parser
evidence, traits, magic methods/dispatch, unresolved class-string static calls anywhere in indexed
source, and unsafe same-line source fail closed. Typed dynamic dispatch and method attributes are
surfaced for review rather than promoted to certainty.

The same read-only contract now covers unused private properties and class constants. Class-constant
plans adapt Rector's `RemoveUnusedPrivateClassConstantRector`: only a single private declaration can
be deleted, every indexed PHP file is AST-scanned for static fetches, and the plan includes the whole
declaration (PHPDoc and attributes included) rather than asking an agent to splice lines with `sed`.
Stale files and observed fetches fail closed. Attributes and PHPDoc require review. So does a call in
the indexed source that names the member as a text, for a rename as for a removal: `constant('Order::OPEN')`,
`property_exists($order, 'total')`, `new ReflectionMethod(Order::class, 'close')`. Names that are put together
while the program runs, inherited or late-static lookup, and source outside the indexed map are not observable;
the plan lists them as explicit boundaries instead of proving them absent.

## Plan status semantics

Every governed plan - rename, removal, move - reports exactly one status, and a host must branch on
it before doing anything:

| status | meaning | edits and moves | exit code |
| --- | --- | --- | --- |
| `safe` | Every consequence agent-map can observe maps to an exact byte range. | published | `0` |
| `review_required` | The exact edits are published, and bounded evidence remains that PHP source alone cannot settle - listed in `blind_spots`. | published | `0` |
| `blocked` | The plan cannot be proven. | **none** | `1` |

A blocked plan never publishes apparently applicable edits. That is the single rule the whole family
is built around: a partial mutation is worse than no mutation.

Alongside the status, every plan carries:

- `provenance` - map digest, effective backend, analysis fingerprint;
- `stale_evidence` - source that moved since the map was built, kept machine-distinct from semantic
  blockers because the recovery differs (refresh the map, versus rethink the change);
- `blockers` - why the plan is not safe;
- `not_observable` - what the contract structurally cannot see, stated rather than implied.

Every edit carries the pre-edit source SHA-256 and an exact byte range; every move carries the same
hash and requires the destination to be absent. Validate the complete precondition set against one
pre-edit snapshot before applying anything.
