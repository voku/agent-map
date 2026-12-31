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
- `class_constant_access`: a read of a class constant or an enum case; `Foo::class` reads none. A read that depends on the class that runs, `static::NAME` or `$object::NAME`, is `dynamic`, because a subclass can declare its own constant. Its target is still the constant that the known class sees, or `unresolved:class_constant_access` if that class has none. It is certain only if the constant is `final` or the class cannot have subclasses, such as a `final` class or an enum; `@final` does not count, because PHP does not enforce it

The source of a relation is the method or function whose body or parameter default holds the code. Outside of them it is the type that declares the code, for example with an attribute or a constant value, else the file. `new Foo()` is an `instantiates` relation to the class, not a call of `Foo::__construct`; `callers`, `impact`, `context` and `tests` count it for the constructor that runs.

A method or constant that comes from a trait has one identity, the one of the trait, whichever class it is reached through. `$order->save()` targets `method:App\Saves::save` if `Order` uses `Saves`, also under an alias or through a nested trait, and `Order::LIMIT` targets `class_constant:App\Saves::LIMIT`. If the class declares the member itself, that declaration is the target. A property of a trait stays a property of each class that uses the trait, `property:App\Order::$saved`.

The body of a trait method runs in every class that uses the trait. It is recorded once, in the file of the trait. If `$this->hook()` reaches a different method per class, the relation lists all of them, as `multiple_targets`; it is `dynamic` as soon as one class leaves the target open. Variables and returns in the body have every type they have in one of the classes. PHPStan reads a trait body only through a class that uses it, so the code of a trait without such a class has no relations. The same holds for the few trait methods that PHPStan skips although a class uses the trait: a nested method that `insteadof` excludes and only an alias keeps, and a method whose alias is also the name of a method of the class.

Relations record source locations and one of these resolution states:

- `structural_only`
- `phpstan_resolved`
- `multiple_targets`
- `dynamic`

Dynamic facts stay visible, but they are never promoted into imaginary certainty.

A method `overrides` what its class promises: the method of an interface or of a parent class, and an abstract method of a trait. The method can come from elsewhere, for example `class Order extends Base implements Labelled` with `label()` in `Base`, or in a trait. Then the source is the method that does the work, `method:App\Base::label`, and `file` is the file of the class that makes the promise. An abstract method that a class declares has a relation to each of these contracts as well, because none of them can be renamed or removed without the others.

A `dynamic` call, property access or class-constant read whose name is written literally (`$value->save()`, `$value->label`, `$value::LABEL`) carries that name as `member_name`, because its receiver type names no class. The same holds for `$value::save()` and `$value::$label`, and for `static::save()` if the class itself has no `save()`. Rename and removal plans report such a site with the same name as a blind spot, `unresolved_receiver`. For constants the plans read the source instead: `$value::LABEL` is a `dynamic_class_constant_fetch` and `static::LABEL` a `late_static_class_constant_fetch`. Relations whose receiver is known, and maps written before `member_name` existed, have no `member_name` key. In a trait body, the receiver can be known in one using class and unknown in another; such a relation has both targets and a `member_name`.

## Reconciliation

Comparable parser and PHPStan facts are classified as:

- `confirmed`
- `semantic_enrichment`
- `structural_only`
- `phpstan_only`
- `conflict`

Conflicted symbols cannot be used as edit targets.
