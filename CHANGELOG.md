# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## 0.26.42 - 2027-01-02

### Fixed

- `function-rename-plan` was `safe` for TypeScript and JavaScript if the program uses the name of the function while it runs: `total.name`, also through a variable or a list that holds the function, `const { name } = total`, `'total' in cart` and `cart.hasOwnProperty('total')`. The rename changes what these give, and the plan now shows such a place. This changes agent-map's own analysis, so an existing map is renewed once.
- The plans that rename a private property or a class constant, and those that remove a private method, property or class constant, were `safe` if another place looks for it by its name: `new ReflectionProperty(Order::class, 'total')`, `property_exists($order, 'total')`, `constant('Order::OPEN')`, `new ReflectionMethod(Order::class, 'close')`. Tests reach a private member like this, and they failed afterwards. The plan now shows such a place (`property_name_text`, `class_constant_name_text`, `method_name_text`).
- `rename-plan` knows the class of an object that the same function creates: after `$invoice = new Invoice();`, `method_exists($invoice, 'save')` no longer needs a review for `Order::save`. This holds only if nothing else can get into the variable, such as through a parameter by reference. In the same way `$this` in a method is the class around it, or one of its heirs.

## 0.26.41 - 2027-01-02

### Added

- A program of the project can answer `callers` and `function-rename-plan` for its language: `new ToolLanguage($language, ['tools/my-uses'])`. It gets one JSON object and writes one. The scripts for TypeScript are asked in the same way.
- `callers` and `callees` work for a PHP function, as they do for a function of every other language. Before, they only took `Class::method`.

### Changed

- `function-rename-plan` plans a function of PHP through the same interface as one of every other language (`RenamesFunctions`), so a plan reads the same everywhere. For PHP this changes: `role` is `reference` for a use and no longer `call`, `resolution` is `phpstan`, the lines of an edit are those of the name, and `kind` of a blind spot is `unresolved_use`. `non_php_references` lists the comments, strings and Markdown documents with the old name now, such as `array_map('old_name', ...)`. When a file changed since the build, only that is said. A program with its own `RenamesFunctions` gets the function as one `Declaration` and says with `isSameName()` which names mean the same.
- PHP answers `callers` through the same interface as every other language. `FindsCallers::callersOf()` takes a `Declaration` and returns `CallEdges`. `CallSites` and `ConstructorSites` are in `voku\AgentMap\Language` now. The JSON of `callers` and `callees` always has `call_edges_message`. For a type or a value of another language, `target` is its id in the map now, such as `class:cart.py#Cart`.

### Fixed

- `function-rename-plan` of a PHP function said `safe` although uses were missing that PHPStan does not report: a call behind a `return` or in a trait that no class uses, and the name as a text that can become a call, as in `function_exists('total')`, `array_map('total', ...)` or `$by = 'total'`. The plan is `review_required` now and names each one. It is `blocked` when the file declares the function twice, when a qualified call stands on the same line as the plain one, when the caller's namespace has a function with the new name, when a call already has the new name but no known function, and when a library has a function of the new name that the project calls.
- `callers` of a PHP function names the calls that PHPStan did not analyse, instead of `No matches`, and says when a call through a variable could reach it. Before, both were only in the rename plan.
- `new cart()` counts as a use of the class `Cart`.
- `\total`, `\Cart` and `\Cart::add` mean what is in no namespace when a namespace has the same name too. Before, no name selected it.
- `function-rename-plan` of a PHP function said `safe` for plans that break the program. A call in other letter case (`TOTAL()`) and a closure of the function (`total(...)`) were missing; the map has them now. The plan is `blocked` when the new name already means something else: a file that changes imports a function of this name, a calling namespace has one, PHP itself has one, or calls of a global function would reach the renamed one. Words of PHP such as `print` are refused as names.

## 0.26.40 - 2027-01-02

### Added

- `callers` and `function-rename-plan` work for Go, Python and Rust with the language server of the language: `gopls`, `pyright-langserver` or `rust-analyzer`. It finds the places. agent-map asks it about every other place with the old name, because a server says nothing of code that it does not understand, and once more with the new name in place. Any other language gets the same when a program declares it as `new ServerLanguage($language, ['its-server'])`.

### Fixed

- `function-rename-plan` refused a Go function `genMan` as ambiguous when there is a `GenMan` too. Only PHP takes both for one function.

## 0.26.39 - 2027-01-02

### Fixed

- Maps, `callers` and `function-rename-plan` work for TypeScript and JavaScript too when agent-map runs from inside an archive, such as the standalone distribution of agent-loop. Before, the build of such a map failed there with `TypeScript extraction helper is missing from the agent-map package`.

## 0.26.38 - 2027-01-01

### Added

- `function-rename-plan` plans the rename of a Blood function. The places are those that Blood's own `blood rewrite` finds in a temporary copy, also for a private function, for which the command finds nothing by itself. Everything that Blood only notes, such as a new name that is taken already, is `blocked`, and so is the entry point of a package. `non_php_references` lists the comments, strings and Markdown documents that keep the old name.
- `function-rename-plan` plans the rename of a TypeScript or JavaScript function with the compiler of the project, up to version 6. It is `blocked` when the new name would mean something else or brings an error, and `review_required` for uses that the compiler cannot see: on a value of the type `any`, in an import that it cannot follow, in the mock of a module, and in a `.vue`, `.svelte`, `.astro` or `.html` file.

### Fixed

- The map has no files below `.agent-edit` and `.agent-loop` any more. agent-edit keeps a copy there of every file as it was before an edit. So after the first rename, a map of the whole project had such a class twice: a second rename was only `review_required`, and renaming the class back was `blocked`.

## 0.26.37 - 2027-01-01

### Added

- `refresh`, `watch` and the repair of a stale map on read work for maps of every language, not only of PHP. When a file changed, came or went, the recorded build runs again with the same languages and paths, so the result is that of a new build. Before, they refused and named a build to run by hand.
- `MapPreparationRequest` takes the languages a project adds (`known`).
- `callers` names who uses a declaration in Blood, TypeScript and JavaScript. It asks the compiler about the files as they are now: `blood show --callers`, or the language service of the project's TypeScript up to version 6. When the compiler is missing or gives no whole answer, the callers are unknown (`tool_failed`, with the reason), never none. Another language gets this by implementing `FindsCallers`.

### Fixed

- The warning about a stale map named a `build` without the paths and languages of the map, which would have replaced it by another one. It names `refresh` now, which takes them from the map.
- `changed` lists the changed files of every language of the map. It looked at PHP files alone, so for a changed Blood or TypeScript file it said that nothing changed.

## 0.26.36 - 2027-01-01

### Changed

- `rename-plan` renames a method of a trait. It was always `blocked`. The methods of the classes that use the trait go with it, and those that an interface or a parent class has for the same call, so that a class never keeps one of them under the old name. It is still `blocked` if `use Saves { save as …; }` or `insteadof` names the method, if a class that uses the trait has the new name already, if one file declares such a class twice and the map has the declaration without the trait, or if an interface or a parent class outside the map has the method.
- A method that hides one of a trait is renamed together with it. This was `blocked` too.

### Fixed

- `rename-plan` was `safe` if the program asks for the new name with `method_exists($order, 'store')` or `hasMethod('store')`. After the rename the answer is yes, and the code behind it runs. The plan now shows such a place (`method_name_text`, `review_required`).
- It was `safe` too for `static::save()` on a private method if an anonymous child class has its own `save()`. This is `blocked` now, as it is for a child class with a name.
- `rename-plan` was `safe` for most constructors. `new Order()` is no call of `__construct` in the map, so the plan only changed the declaration, and the constructor no longer ran. An old or a new name that PHP itself calls (`__construct`, `__destruct`, `__toString`, `__invoke` and the others) is `blocked` now.
- It was `safe` if a child class is declared in two files and one of the declarations has the new name, or if it is a child only in the declaration that the map does not have. Both are `blocked` now, also with a comment between `class` and the name.

## 0.26.35 - 2027-01-01

### Added

- `build --languages=blood` (also together with `php` and `typescript`) indexes the top-level declarations of `.blood` files: functions with their parameters and return type, constants, structs, enums, traits, types, services and layers, each with its lines. agent-map reads them itself, so neither the Blood compiler nor a build of the project is needed. `symbols` finds them by `insert`, `Field.insert` or `shop.form.Field`.
- `build --languages=go,python,rust,java,kotlin` indexes the declarations of these languages with Universal Ctags, which has to be installed. `symbols` finds them like all others: `Order.Total`.
- Any other language: `Languages::known()->with(new CtagsLanguage('ruby', ['.rb']))`, or with a command of the project that writes the same JSON lines. agent-loop takes them from `map.readers` of a project.

### Changed

- `symbols` no longer calls its answer partial (`structural_only_map`) for a map without PHP: for the other languages no other backend knows more.
- Everything that depends on the language of a file stands behind one interface, `voku\AgentMap\Language\Language`, and `Languages` lists what there is. PHP, TypeScript and Blood are implementations of it, and a map of them is as it was. In the fingerprint `tool_versions` (by language) replaces `typescript_version`. `SourceLanguage` stays until 0.27 for programs that were written for an older 0.26.
- `AgentMapBuilder`: `forLanguages()` also takes a `Languages`, and the constructor takes one in place of a list of names. The argument for the TypeScript compiler is gone: it belongs to `TypeScriptLanguage`. `LanguageRoutingSymbolExtractor` is now `Language\LanguageRouter`.

### Fixed

- `query`, `file` and the other commands that print a declaration show the parameters of a language other than PHP as its source has them, `input: string`. Before, they were printed as PHP, `string $input`. PHP is printed as before.

## 0.26.34 - 2027-01-01

### Fixed

- `rename-plan` was `safe` in seven cases in which the program broke afterwards. The first two now give a warning (`review_required`), the others are `blocked`:
  - A call with a name from a variable, `$item->$name()`, if `$item` is a parent, a child or an interface of the renamed class.
  - `self::save()` in a closure that is bound to the renamed class later. `callers` of the method now lists such a call as unresolved. This needs a new map.
  - An anonymous child class already has the new name.
  - An interface has the new name, and the class gets it only through another interface.
  - A parent class or an interface of PHP itself has the new name, for example `ArrayObject::count()`.
  - `static::save()` on a private method, if a child class has its own.
  - A class that one file declares twice. Only one of the two declarations was renamed.

  In seven open-source projects 2 of 307 plans that were `safe` now have a warning, and no other plan changed.

## 0.26.33 - 2027-01-01

### Fixed

- `loaded_by` of `file-links` (and `LoadedFiles::loadersOf()`) leaves out the files that Git ignores. Before, it read generated pages and the output of a build too: in a real project the question took 2.1 seconds per file and now takes 0.1, and a bundle could stand there as the loader of a source file. Without Git nothing changes.

## 0.26.32 - 2027-01-01

### Changed

- `rename-plan` is `review_required`, and no longer `safe`, if a mock or a reflection call names the method as a text, such as `$mock->method('save')`, `onlyMethods(['save'])` or `new ReflectionMethod($o, 'save')`. The rename does not change the text, and the test fails afterwards. `blind_spots` has every such place, with the kind `method_name_text`. A place that is about an unrelated class is left out if the map or the call says which class it is.
- `rename-plan` is `review_required`, and no longer `safe`, if the source has a call with the old name that the map does not have. PHPStan reports no call in code that it takes for unreachable and in a trait that no class uses, and the rename left such a call as it was. In PHPUnit the plan for `InvocationHandler::verify` was `safe`, and no mock worked after it. `blind_spots` has every such call, with the kind `call_not_in_map`. `method-removal-plan` is `blocked` for a private method if there is such a call of its name; before, it offered to delete a method that the source still calls.
- `rename-plan` and `method-removal-plan` parse only the files whose text can name the method, and each of them once for this search. Before, `rename-plan` parsed every PHP file of the map twice for every method of the family, which was more than 90 % of its time. The plans are the same.

## 0.26.31 - 2026-12-31

### Fixed

- `file-links` reads more of what a page or a component loads: the `<template src>` of a Vue component, what stands behind a `<style … />` or `<script … />` without a body in a component, and a script that holds a text such as `</scriptfoo>`.
- `loaded_by` names a loader whose ending is written in capitals (`INDEX.HTML`), and one that names the file through a symbolic link of the project.
- The address `0` is shown as it is, no longer as an empty text.

## 0.26.30 - 2026-12-31

### Added

- `file-links` reads pages, stylesheets and scripts too (HTML, Twig, Smarty, Vue, Svelte, CSS, SCSS, Less, JavaScript, TypeScript): `links` has the files that one loads or imports, `loaded_by` the files that load it, and `unresolved` every address without a file, with the reason. An address that fits several files has each of them in `links`, with `certain: false`. For a PHP page, `links` has the files its HTML loads. It needs neither a map nor Node.

## 0.26.29 - 2026-12-31

### Added

- TypeScript/JavaScript maps can be built with TypeScript 7.1 and later, through its `typescript/sync` API. The declarations and syntax errors are the same as with TypeScript 6. TypeScript 7.0 has no such API and is refused, like before.
- `symbols <name>` finds the declarations of TypeScript and JavaScript files too. In a file that changed since the map was built, the line is the nearest one that declares the name, for a method in its class. `src/cart.ts#total` finds only what that file declares.

### Fixed

- `build` in a project without a file of its languages says that the map is empty, and no longer that PHPStan is missing. `symbols` then gives the reason `empty_map`.
- `rename-plan` is `blocked` if the method hides one of a trait, or a trait alias, with the same name in its class, or in a parent or child of the class. Such a plan was `safe`, but without the old name PHP uses the method of the trait instead, and it refuses to load the class if that one clashes with another trait, a parent or a child.
- `overrides` has a relation from an abstract method of a class to every interface method and abstract trait method that it stands for. Before, it had only one of them, or none if the class inherits the method. A rename of one of two interface methods left out the other and was `safe`.

## 0.26.28 - 2026-12-30

### Added

- `symbols <name>` finds types, functions, methods, properties and constants by a part of their name (`UserServ`, `US`, `UserService::find`, `App\Service\User`), best match first and each with its current line, for a search that answers while somebody types. It never builds or refreshes the map.

### Changed

- `file-links --format=markdown` prints the links. It printed "No matches".

### Fixed

- `AgentMapIndex::symbolById('type:...')` finds a class whose name a function of the same namespace has too. Before, the one in the first file won, so `file-links` had no links to the members of such a class.

## 0.26.27 - 2026-12-30

### Fixed

- The search index no longer keeps old signatures. PHPStan resolves the types in a signature from other files, but `search-index refresh` renewed only files whose own source had changed, and `search-index doctor` then reported a match. The index now records per file and as a whole what its rows were made from: the source, the map entry with its types, and the code that cuts chunks. `refresh` renews every file where that differs, and still leaves the others alone.
- An index that differs only in this is `stale` with the reason `chunk_inputs_mismatch` (`SearchReadinessInspector`), fails `search-index doctor`, and gives `search` results without a matching `search_index_snapshot`. Every existing index is in this state once after this update; see `UPGRADING.md`.
- `search-index refresh` renews an index of another chunk policy. Before, only `SearchMaintenanceService` did.
- Vectors are cached by the whole text they are made from, the signature included. Before, a row whose signature changed while its body did not took the old vector from the cache.

## 0.26.26 - 2026-12-30

### Added

- `file-links <file.php>` lists what every name in a PHP file leads to, and where its own declarations are used, so that an editor or viewer can jump between files. It reads the names from the current text and says why an answer is `partial`, for example `file_changed_since_map` or `map_of_other_builder`. It never builds or refreshes the map.

## 0.26.25 - 2026-12-30

### Fixed

- A map that another version of the mapping code built counts as stale. Before, `stale` said `OK` as long as no source file changed, and `refresh` said "up to date" as long as `composer.lock` did not change either, so a rename plan on such a map could be `safe` although a call was missing. The map records a digest of the code and the parser versions that built it (`builder_digest`), and `staleEntries()` names every file with the reason `builder` if it differs. Every existing map is renewed once after this update; see `UPGRADING.md`.
- The cache of parsed symbols and PHPStan's result cache are bound to the same digest. A full build no longer takes symbols or relations from them that older code collected.

## 0.26.24 - 2026-12-30

### Added

- Per-command `--help` and `help <command>` for the core read commands (`query`, `scope`, `context`, `callers`, `callees`, `search`, `changed`, `related`, `stale`), including arguments, defaults, and a copy-pasteable example.
- `--json` as an alias for `--format=json` on commands parsed by `CliOptions`.
- `query`, `changed`, and `related` report `files_omitted` and the applied `limit` when `--limit` hides files, matching `callers` / `callees`.
- `stale --format=json|toon|markdown` emits a structured stale list. Text output stays `OK` or `STALE <path> <reason>`.
- Embedded hosts can pass a command prefix to `CliApplication`, `AgentMapApplication`, `DiscoveryCliApplication`, and `SearchReadinessInspector` so recovery hints use the real invocation, for example `agent-loop map build`.

### Changed

- Top-level `--help` documents the defaults for `--root`, `--paths`, `--out` / `--index`, `--database`, `--limit`, and `--base`, and examples omit redundant default `--index` flags.
- A missing index now names the `build` command for that path.
- `search --format=toon|markdown` is rejected with an error that names `text` and `json`.
- `changed` still exits 1 when Git reports zero changed PHP files; `changed --help` documents that status.
- Routed plan, temporal, workflow, tests, and definition-capability help use the configured command prefix.
- Discovery missing-index and stale recovery commands name `--root`, quote paths, and `impact` reports a missing index before the reader lock.
- Stale warnings name the configured `--root` and `--out`. Text omission notices include the applied `limit`.

## 0.26.23 - 2026-12-30

### Fixed

- Methods and constants that come from a trait are in the graph under the trait that declares them. Before, `$order->save()` pointed to `Order::save`, a method that no file declares, so `callers`, `impact` and `tests` of the trait method found nothing. This covers aliases, `insteadof`, nested traits, static calls, constants such as `Order::LIMIT`, and constructors. A map of Carbon had 9,639 relation ends without a declaration for this reason; 104 are left, all of them `@method` names.
- The body of a trait method is recorded once, in the file of the trait. Before, each class that uses the trait had its own copy, with the file of the class and the line of the trait. A call that reaches a different method per class lists all of them. Rename plans for a member that a trait calls or reads now work if only one class uses the trait, and otherwise say what else the call reaches; before, they failed with "Cannot map method call evidence".
- `overrides` covers every method that a class provides for something it promises. Before, the map knew only methods written in the class itself, and only one promise each. Now it also knows an inherited method or one of a trait that implements an interface, a second interface, a method that both a parent class and an interface declare, and an abstract method of a trait, also of one outside the map. `rename-plan` left these places behind and still said `safe`. `method-removal-plan` is `blocked` for a method that a trait requires.
- `rename-plan`, `property-rename-plan` and `class-constant-rename-plan` are `blocked` if a trait of the class, or a trait of that trait, already brings the new name. For methods this includes aliases, and for a constant of a trait the classes that use it. `class-constant-rename-plan` is also `blocked` if the class, or a class that uses the trait, inherits a constant of that name. The plan was `safe`, and the class did not load or ran another method afterwards.
- `build --merge` for a trait, or for a class that uses one, also rebuilds the trait and its other users. What the body of a trait reaches depends on all of them.
- `build --merge` with a new `--exclude` removes the files it matches from the map. The rule was recorded, but the files stayed in the map until the next full build.
- `rename-plan` and `property-rename-plan` report `$value::save()` and `$value::$label` on an unknown receiver as `unresolved_receiver`, and `static::save()` if only a subclass has `save()`. They were left out, so the plan was `safe`.
- `class-constant-rename-plan` no longer edits `self::NAME` in an anonymous class inside the class. It reads a constant of the anonymous class, so the edit broke it. The plan now reports it for review.
- `$this::NAME`, `(new static())::NAME` and `$object::NAME` are `dynamic` like `static::NAME`, because a subclass can declare its own constant. For a union such as `Leaf|Open`, each class has to rule that out. `@final` in a comment no longer makes such a read certain; only the keyword does.
- `$value->save()` and `$value::save()` on `A|B` are `dynamic` if one class has `save()` and the other answers it with `__call()` or `__callStatic()`. `rename-plan` of `A::save` is `blocked` there. It was `safe`, or left the static call out, and the magic method would have been asked for the new name. A call from outside to a private or protected method of a class with such a magic method is no longer a call of that method, so `rename-plan` does not edit it.
- `tests` lists a `new` once. For a file with a class and its subclass it could appear twice, and of several constructors only the first was named.

Run `build` once after the update, as for 0.26.22.

## 0.26.22 - 2026-12-30

### Added

- The map records reads of class constants and enum cases as `class_constant_access`, and the constants that a type declares as `declares_class_constant`. Before, a method that only read `Limits::MAX` or `Mode::On` had no relation to that type. The file impact of the PHP API (`ImpactAnalyzer::forFile()`) now reaches these readers. `static::NAME` is uncertain where a subclass can declare its own constant. A map of this repository has 3% more relations; the build takes the same time.
- `callers` names the methods outside the map that the target overrides or implements, for example `method:PhpParser\NodeVisitor::enterNode`, because a library can call the target through them. Before, it said only "No matches". JSON has them as `external_contracts`. The exit code stays 1 when the map records no caller.

### Fixed

- `new Dep()` in a parameter default, as in `__construct(private Dep $dep = new Dep())`, belongs to that method or function. It was recorded for the file, so `callers` named the file and `impact` left the method out. What a class declares outside its methods, such as an attribute or the value of a constant, now belongs to the class instead of the file.
- `impact`, `context` and `tests` of a constructor find the `new` that runs it, as `callers` already does, also through a subclass without its own constructor. Before, `impact 'App\Foo::__construct'` always said that nothing depends on it unless a subclass called `parent::__construct()`.
- `tests` finds the tests that call a function. It said "No tests found" for every function target unless a test file had a matching name.

Run `build` once after the update. As long as no source file changed, `refresh` says that the index is up to date and keeps the old relations; the first `refresh` after a change renews them all.

## 0.26.21 - 2026-12-25

### Fixed

- `tests` suggests `--filter` only for methods that every supported PHPUnit version runs as tests: public methods that start with `test` or have `#[Test]`, also from a trait in the map. Before, it also suggested data providers and helpers that call the target, for example `vendor/bin/phpunit tests/ArrayyTest.php --filter lazyArrayyProvider`. PHPUnit then ran no test, and up to version 11 it still exited 0. For such callers `suggested_test_commands` now holds only the command for the test file. The same holds for a method that is a test only through an `@test` comment, because PHPUnit 12 ignores this comment.
- `query` without a match on a map that does not cover the whole root, and `tests` without a found test on a structural-only map, now name the limit of the map. `query` adds the covered paths to "No matches". `tests` prints "Tested: Unknown" with the reason, because such a map holds no calls. Before, both answered as if nothing existed. Only the text and Markdown output change: JSON, TOON and the exit codes stay the same.
- A structural map no longer reports PHPDoc types as declared types. For `/** @return static */ public function two($a)` it said `native_return_type: "static"`; now the native field is `null` and `phpdoc_return_type` holds `static`. The same holds for parameters, and for functions in a PHPStan-backed map. `params` and `return_type` in the output and the plans of `method-copy-plan` stay the same. A stored map stays readable, but `refresh` keeps the old values of unchanged files: run `build` once to correct them.

## 0.26.20 - 2026-12-25

### Fixed

- `context` shows the constructor of a type that the target signature references, if the type declares one itself. The excerpt of a type ends before its first method, so a class with promoted properties was shown without them. An excerpt that is cut after 31 lines now says so in its reason; before, a long list of properties or enum cases ended without a sign.
- The refusal of an index whose root is not the selected one names the two ways out: select the root that the index was built for, or rebuild the index.

## 0.26.19 - 2026-12-22

### Fixed

- `--format=json` names the file when the text for it is not UTF-8, for example `src/Customer.php` in Latin-1; a plan names the file that it would edit. JSON cannot hold such text, and it is not converted, because an edit or a hash needs the exact bytes. Before, `context` and `scope` said only "Unable to encode output JSON.", the removal, move, copy and scaffold plans "Malformed UTF-8 characters", and `workflow` printed an empty line with exit 0. `--format=toon` prints the bytes unchanged, as before.

- `scope` and `workflow` no longer cut the label of a long inline template inside a UTF-8 character. `--format=json` failed for such a method although its file was valid UTF-8.

- `changed` lists PHP files whose names are not plain ASCII, for example `src/Größe.php`. It left them out without a warning. `history coupling` and `history claims` now find the commits of such files as well. The same holds for names with a double quote or a control character, and for a path that starts with a space. A changed PHP file whose name is not UTF-8 is listed too, so `changed --format=json` exits 1 and names it; it was left out before.

- The documentation of `stale` says that it covers the indexed files only: `OK` does not mean that the map holds a PHP file added since the build. It also says where `refresh` looks for new files.

## 0.26.18 - 2026-12-22

### Fixed

- A heredoc or nowdoc with bytes that are not UTF-8 no longer stops the build when an attribute combines it with something else, for example `#[Rule(<<<'TEXT' … TEXT . Example::NAME)]` in a Latin-1 file. The map holds it as a double-quoted PHP string with escapes, like every other such text since 0.26.17.

## 0.26.17 - 2026-12-22

### Fixed

- An attribute with bytes that are not UTF-8 no longer stops the build with "Unable to encode index JSON." One such attribute, for example `#[TestWith(["\x82\n"])]` in the tests of `symfony/console`, was enough. The map now holds this text as a PHP string with escapes, `"\x82\n"`. All other attributes are written as before.

- When a name, a type or a file name is not UTF-8, the build still stops, but the error now names the file and the text, and says what to do. Such a build no longer replaces an existing TOON map with a broken one, and no longer leaves a temporary file behind.

## 0.26.16 - 2026-12-22

### Changed

- Require `voku/simple-php-code-parser ^0.22.17`. **A PHP file with a syntax error now always fails the build**, as documented. Older parsers hid errors that they could recover from, such as `$value = ;`: the file was indexed as if it were complete. Fix the file, or leave it out with `--exclude`; see [UPGRADING.md](UPGRADING.md). Maps of code without syntax errors are unchanged. The first build after the update reads every PHP file again, because results cached with an older parser are not reused.

## 0.26.15 - 2026-12-22

### Changed

- `search-index build`, `refresh` and `doctor` no longer decode the relations file, which they never used. A broken or missing relations file therefore no longer blocks the refresh that `search` asks for, for JSON and TOON maps.

### Fixed

- An interrupted `search-index refresh` no longer passes as current. It committed the new rows first and recorded their map snapshot later. If it stopped in between and the source went back to the old state, every later refresh answered "up to date" while `search` returned wrong line numbers. The recorded snapshot is now dropped in the same transaction that changes the rows. An index that an earlier version left in this state needs one `search-index build`.

- `search` reads its hits and their map snapshot from one state of the index. Before, a refresh could commit between the two reads, and the result then named the new snapshot for old line numbers. `SearchIndexStore::readConsistently()` does the same for other callers.

- A map read that meets a build between the publication of its two files reads again. Before, it could be refused with the advice to rebuild, although the build had just finished.

- When `search` refuses a missing, interrupted or WAL-mode index, it prints the complete command for that index, with `--root`, `--index` and `--database`.

- `search-index refresh` also embeds chunks that an interrupted refresh left without vectors. Before, it answered "up to date", and semantic search did not find these chunks until their file changed again.

## 0.26.14 - 2026-12-22

### Fixed

- A build no longer indexes agent-map's own PHPStan cache. With the default `--paths`, every further PHPStan-backed `build` added the PHP files that PHPStan had written into `phpstan-cache` below the map folder: a project with one PHP file had 1, 3 and then 4 files in its map, and 4, 924 and 1,844 relations. A folder named `phpstan-cache` is now skipped like `vendor` and `var/cache`. The next full `build` removes such files from an existing map.

## 0.26.13 - 2026-12-22

### Changed

- `related`, `search` and `search benchmark` no longer decode the relations file, which they never used. On a PHPStan-backed map of agent-loop (869 files, 132,542 relations, 86 MB relations file), `search` fell from 1.45 s and 528 MB to 0.12 s and 70 MB, and `related` from 1.75 s and 527 MB to 0.17 s and 69 MB. The output is byte-identical.

- The reader pauses PHP's cycle collection while it loads a map. On the same map, `callers`, `callees`, `scope` and `context` take 34–51 % less time (for example `callers`: 1.98 s, now 1.31 s). Peak memory and output did not change.

### Fixed

- A symbols file and a relations file from two builds are refused, with exit 1 and the advice to rebuild. A partial copy or restore could leave such a pair while every source hash still matched: `callers` then missed real callers, and `rename-plan` returned `safe` without the edit for them. The reader compares the backend and the fingerprint that both files record; the recorded scope may differ, because it only says how to rebuild. A build that publishes while a map is being read is not an error: the reader then reads the new pair.

  Commands that need no relations, such as `query`, `file`, `stale` and a `refresh` without changes, do not read the relations file and still answer. Run a full `build` to repair the map.

- A relations file that cannot be decoded is refused. Before, a truncated file counted as a map without relations, and `callers` answered "No matches".

- `search` and `search benchmark` open the search index read-only. Before, they waited for a process that was writing the index and then failed with "database is locked". Without an index, `search` created an empty one and answered "no matching chunk" with exit 0; it now names `agent-map search-index build` and exits 1. A search no longer converts an index in SQLite's WAL mode from an early version, or repairs one whose last write was killed: it exits 1 and asks for one `search-index refresh`.

- Search hits with the same rank keep a fixed order. Before, a refresh moved the hits of a changed file behind equal hits of other files, so one could drop out of the first `--limit` results.

## 0.26.12 - 2026-12-21

### Fixed

- A map that was patched keeps the scope of everything it holds. A structural `refresh` and `build --merge` recorded only the paths of that one run, although the map kept all its other files. Every rebuild that starts from the recorded scope then lost them:
  - After `build --merge --paths=<one file>`, a PHPStan-backed `refresh` cut the map down to that one file, without an error.
  - After a structural `refresh`, the full build that a refusal suggests named only the last changed files, and a read could not repair any other file and answered from the old content.
  - A structural `refresh` forgot the recorded `--exclude` rules and added the excluded files to the map.

  `build --merge` now applies the recorded exclude rules too. A file that `--paths` names itself is still indexed.

  A structural refresh, a structural read repair or a merge also extends a scope that an earlier version recorded too narrowly. Lost exclude rules cannot be recovered: run a full `build` with `--exclude` once. A PHPStan-backed map whose scope an earlier `build --merge` narrowed needs a full `build` with its original paths. The suggested build commands now carry the exclude rules. The map format is unchanged.

## 0.26.11 - 2026-12-21

### Fixed

- A readiness check hashes each indexed file once instead of twice (Refs #257). `MapReadinessInspector` checked every file and then `SearchReadinessInspector` checked them all again. `SearchReadinessInspector::inspect()` takes the caller's `staleEntries()` result as an optional fourth argument; without it, it still checks the files itself. In one of agent-loop's tests, a closing `finish` makes 12 such checks, so it hashed every file 24 times. On a map of agent-loop (864 files), one check now opens 864 files instead of 1,728 and takes about 65 ms instead of 88 ms.

- `MapPreparationService::prepare()` no longer decodes the relations of the existing map before it refreshes it. It needs only the recorded backend, and `refresh()` already avoided that read, but `prepare()` did it first and the reader's cache then held the whole old map during the rebuild (Refs #258). On a PHPStan-backed map of agent-loop's `src` (416 files), peak memory of a refresh after a docblock edit fell from 388 MB to 329 MB. Published files are byte-identical, bytes written did not change, and no wall-clock gain is claimed: the saved read (about 0.3 s of about 5.8 s) is within the spread between runs.

  When the relations file of a JSON map is missing, a PHPStan-backed `prepare()` that rebuilds the map anyway now restores it instead of refusing. Where the old relations are needed, it still refuses with the full-build command; the exception's `reason` is then `refresh_failed` instead of `invalid_index`. A TOON map without its relations file is refused as before.

## 0.26.10 - 2026-12-20

### Changed

- PHPStan semantic collection writes its temporary export without indentation. Collected facts and published Map formats are unchanged.

### Fixed

- An incremental refresh publishes relations, diagnostics, local bindings and local exits in the order a full build gives them (by id). Before, it ordered them by file and line, so the first refresh after a full build reordered every relation. The graph's ordered relation digest then no longer matched, and `graph.sqlite` was replaced in full even when no relation had changed (Refs #257). No format change; a full build's output is unchanged.

  On a structural map of agent-loop (857 PHP files), a refresh after a docblock edit of the same byte length wrote 39.3 MB on the first refresh after a build and now writes 14.2 MB. A refresh after a docblock edit that adds a line wrote 36.9–39.3 MB and now writes 34.7 MB. Wall-clock time (about 0.9 s) and peak memory (107 MB) did not change measurably. A PHPStan-backed map re-analyses its whole scope on refresh, and there neither bytes written nor time changed. Persisting less is tracked in #258.

- An incremental refresh resolves an `extends`, `implements` or trait-use target declared in an unchanged file as a full build does: a parent class `B` in another file is `class:B`, not `type:B`. The refresh resolves against the symbols of the unchanged files it keeps and of the files it re-analyses, without deleted files, and derives the structural relations of the unchanged files again, so a child of a deleted or renamed parent no longer keeps a `class:B` target that no longer exists. A refresh that only drops deleted files still re-analyses no file, but derives these relations of the remaining files again the same way. A docblock-only edit of such a child now keeps the graph instead of replacing it (#260).

## 0.26.9 - 2026-12-18

### Changed

- The Composer dist archive ships only what an installed package uses: `src/`, `bin/`, `resources/`, `scripts/install-bin-proxy.php` (named by `composer.json`), `docs/reference/third-party-notices.md` (the MIT notice for code adapted from Rector), `README.md`, `CHANGELOG.md`, `UPGRADING.md`, `LICENSE` and `composer.json`. Agent instructions (`AGENTS.md`, `.claude/`), contributor and security policies, the rest of `docs/`, `tools/`, `phpstan-stubs/`, `.release/` and `renovate.json` are no longer installed into `vendor/`.

## 0.26.8 - 2026-12-12

### Fixed

- A PHP file reached through a symlink keeps its call relations in a semantic build (#249). PHPStan reports the file under the path it traversed; the map indexes it under its resolved path. Semantic facts for a reported path that the index does not hold, including `file:` source and owner ids of top-level code, are now attached to the indexed path it resolves to. Before, they were dropped and the file's class was flagged `symbol_conflict`.

## 0.26.7 - 2026-12-12

### Changed

- A narrowed semantic build with `--phpstan-config` analyses only `--paths`. Before the build, agent-map reads the configuration's own `paths` from PHPStan (`dump-parameters`) and replaces them with `paths!:`. It hands them to PHPStan as `scanDirectories` / `scanFiles`, so their types still resolve. On agent-loop, `build --paths=src/Edit --phpstan-config=phpstan.neon.dist`:
  - cold: 23.9–34.2 s → 3.3–3.9 s;
  - warm: 4.2–4.9 s → 1.7 s;
  - largest process: 625 MB → 218 MB;
  - the map is identical: 1,312 relations, 314 local bindings, 249 local exits.

  If PHPStan cannot report the configuration's paths, the merged, slower scope stays. A class that resolves neither through Composer autoload, the configuration's paths nor `--scan` is reported as a `phpstan_finding` diagnostic, as before; `docs/building-a-map.md` describes when to pass `--scan`.

### Added

- The JSON output of `callers` and `callees` names the `limit` that applied next to `relations_omitted`. In the V2-07 run (voku/agent-loop docs/dogfood/2026-12-12-v2-07-native-vs-map) an agent reading JSON saw `relations_omitted: 71` with nothing naming the cap, had to find `--limit` through `--help`, and re-checked the result with grep. Text output already said `raise --limit`.

## 0.26.6 - 2026-12-12

### Fixed

- `callers` of a constructor lists the `new` sites. `new Foo()` is stored as an `instantiates` relation to the class, and `callers 'Foo::__construct'` read only `calls`, so it answered "No matches" for a constructor with real call sites. It now includes instantiations of the class and of subclasses that inherit the constructor (a subclass whose own methods or used traits, traits of traits included, supply a constructor does not inherit it); `callees` of a method includes the classes it instantiates.
- A semantic build no longer stores facts from files outside the map scope. With `--phpstan-config`, NEON merges the project's own `paths` into the analysis, and relations, local bindings and local exits from those files were kept although the files are not indexed and have no source hash, so `stale` could never report them. On agent-loop, `build --paths=src/Edit` held 106,051 relations, 104,739 of them from unindexed files; it now holds 1,312. Types from those files still resolve. PHPStan still analyses the project's whole `paths`, so the build is not faster.

Both were found by the installed-consumer semantic readiness check for #242.

## 0.26.5 - 2026-12-06

### Fixed

- agent-map run from outside the analysed project, such as from a PHAR or a global Composer install, now uses the project's PHPStan. Before, PHPStan was looked up only in the Composer packages of the running process, which there never include the project. So `build` silently wrote a structural-only map: in an agent-loop PHAR run on agent-ui, 0 of 153 files were analysed against 109 with the project install, and the command still exited `0`. Now the lookup falls back to the analysed root's `vendor/composer/installed.json`, honouring a relative `config.vendor-dir` inside the project; an absolute `vendor-dir`, or one containing `..`, is not followed and `vendor` is used instead. The file is read as JSON, so no project PHP runs. The process installation still wins when it has a PHPStan PHAR. The map fingerprint records the version and `phpstan_reference` of the PHPStan installation that produced the records, captured when it was located. `PhpStanSemanticAnalyzer::isAvailable()` and `PhpStanInstallation::locate()` take an optional project root; existing callers keep their behaviour.
- `build` with the default `auto` backend now says on stderr when it writes a structural-only PHP map because no PHPStan was found. Before, the only signal was a `no_semantic_records` diagnostic per file, whose message reads as if PHPStan had run.

## 0.26.4 - 2026-12-06

### Fixed

- A call or property access on a receiver PHPStan cannot resolve (an untyped parameter, `mixed`) is no longer invisible to plans and `callers`. Before, such a call was recorded as `dynamic` without the name written at the site, and the planners only checked whether the receiver type named the owner class. So `$greeter->greet()` on an untyped `$greeter` was left out: `rename-plan` for `Greeter::greet` returned `safe` and left that call unchanged. Now the relation keeps the literal name as `member_name`. Method rename, method removal, and property rename and removal plans report every such site with the same name as an `unresolved_receiver` blind spot (`review_required`). Parameter rename reports such a call as `dynamic_parameter_call` when it passes named or unpacked arguments; a call with positional arguments only needs no edit and is not reported. `callers` lists those calls in a separate `unresolved_receiver_calls` section. An existing map gets `member_name` on its next rebuild; a Composer upgrade changes `composer.lock` and so the fingerprint.
- A property access on a receiver with no known class is no longer recorded as `phpstan_resolved` to `property:stdClass::$<name>`. PHPStan answers such an access with a stand-in `stdClass` property. Recording it presented an unknown access as a resolved one, and property rename planned `$other->label` on an untyped `$other` as outside the target. It is now a `dynamic` access with `member_name`.
- PHPStan findings in the map no longer include PHPStan's instructions for coding agents. PHPStan 2.3+ prints that prose when it detects an agent (`AI_AGENT`, `CLAUDECODE`), and every line of it became a `phpstan_finding` diagnostic, mixed in with the real findings. agent-map now reads PHPStan's JSON report (`--error-format=json`), which sends that prose to stderr. Each finding is `path:line:message [identifier=…]` with a project-relative path instead of an absolute one. Output that is not a JSON report, such as a crash, is still kept line by line.

## 0.26.3 - 2026-12-02

### Added

- A PHPStan build with an explicit `--phpstan-config` inside the project root records the configuration's project-relative path in the map fingerprint as `phpstan_config_path` (`AnalysisFingerprint::$phpStanConfigPath`). Default-configuration and structural maps keep their previous fingerprint shape, and a configuration outside the root records no path, so the index carries no absolute host path. The path tells a caller which file to select again; agent-map never selects or executes it on its own (voku/agent-loop#1403).

### Fixed

- Without `--phpstan-config`, a PHPStan map built with an explicit or unknown configuration is no longer rebuilt on the default configuration (voku/agent-loop#1403). Before, `refresh` and `watch` already refused such a map (#237, #239), but with a plain `RuntimeException`, even when the map was current. Two paths still replaced the map with a default-configuration map, and the fingerprint silently lost the explicit configuration: read commands that repair a map before answering rebuilt it, even when no file was stale; and `prepare()` reported the refusal as `refresh_failed` with a full `build` recovery without `--phpstan-config`. Now:
  - A refresh or `prepare()` answers "up to date" without writing or executing anything when no source file, `composer.lock` or semantic scope changed and the recorded `phpstan_config_path` exists with the recorded `phpstan_config_sha256`. agent-map only hashes that file. This currentness check compares the recorded top-level configuration file only; included and bootstrap files are not checked, matching the existing rule that an explicit refresh always rebuilds because those inputs are not fingerprinted. So `prepare()` without a configuration succeeds again after the recovery below has refreshed the map.
  - Otherwise it refuses with a typed `MapPreparationException` reason `phpstan_config_required` and leaves the map untouched. The message says when the recorded configuration changed since the build or no longer exists. The recovery command is an `agent-map refresh` for the same root, index and output that names `--phpstan-config=<recorded path>`. When the map records no path, or the recorded file is gone, the message says that the original configuration must be selected explicitly and the recovery names `--phpstan-config` with a `<original-phpstan-config>` placeholder.
  - For a map that indexes more languages than PHP, which `refresh`, `prepare()` and `watch` do not cover, every refusal (their unsupported-languages refusal, `backend_mismatch` from `prepare()`, and a read command's `phpstan_config_required` refusal) names the full `agent-map build` with the map's recorded scope, its `--languages` option, `--backend=phpstan` and the same `--phpstan-config`, so it is one step. Before, the `refresh`, `prepare()` and `watch` recovery for such a map was a build without `--phpstan-config`.
  - `watch` refuses such a map at start-up with the same reason and recovery, because every later change would be refused.
  - Read commands that repair a stale map before answering (`scope`, `context`, `related`, `callers`, `callees`) follow the same rule without `--phpstan-config`: they read a current map as is and refuse a map that needs repair with the same message and recovery (exit 1). With `--phpstan-config` the repair works as before.
  - The CLI prints the recovery command of every typed preparation refusal below its message.

- `watch` refuses at start-up, before its first poll, a PHPStan map built with an explicit or unknown configuration when `--phpstan-config` is omitted. Before, it started, then failed the same refusal on every change while reporting that it would retry (follow-up to #237).

## 0.26.2 - 2026-12-02

### Fixed

- Refresh refuses to replace an explicitly configured or unknown PHPStan map with the default configuration when `--phpstan-config` is omitted. Explicitly configured refreshes rebuild because included and executable inputs are not covered by the stored fingerprint. Watch refuses explicit PHPStan configurations until their complete inputs can be monitored; use explicit refresh instead (#234).

## 0.26.1 - 2026-12-02

### Fixed

- `IndexReader::readForRoot()` accepts a map built under another mount of the same checkout, such as a container path, when it is read from the host. It rebinds the map to the selected project root when the index file lives inside that root and the recorded root holds no index at the same relative path. Before, it refused with "Agent-map index source root does not match the selected project root.", so every host-side reader (for example a control plane) reported the map as invalid. A map copied from another checkout that still holds it, or stored outside the selected root, is still refused. Every entry is still contained against the selected root, and changed sources still report as stale. `AgentMapIndex::withRoot()` returns the same map bound to another root.

## 0.26.0 - 2026-12-01

### Added

- `agent-map refresh --if-exists` exits `0` without building when `--index` is absent, and `MapPreparationService::refreshIfExists()` returns `null` instead of failing on a missing map, so Git hooks and automation can opt into refreshing existing maps without shell existence checks.
- `agent-map refresh --backend=existing` and `agent-map watch --backend=existing` preserve the semantic backend already recorded in the index (`structural` or `phpstan`) instead of refusing a structural-only map when PHPStan is available.
- `agent-map refresh --with-search` and `agent-map watch --with-search` reconcile an existing derived search index (`--database` or default sibling `search.sqlite`) in the same PHP process via `SearchMaintenanceService`, leaving it untouched when absent and failing closed on search errors. `SearchMaintenanceRequest` accepts an optional explicit `$databasePath`.
- `MapPreparationRequest::$includeRelationsInResult` (default `true` for library callers) lets CLI `refresh` and `watch` skip reading and decoding the `php-relations` companion file on no-op checks and PHPStan-backed rebuilds. `MapWatcher::watch()` accepts optional `$withSearch` and `$databasePath` parameters.
- Extracted `SearchVectorSync` as the shared vector embedding synchronization path used by `search-index` and `SearchMaintenanceService::refreshIfPresent()`.

### Fixed

- `bin/agent-map` only raises `memory_limit` to `4G` when the active limit is positive and below `4G`, instead of downgrading higher caller limits such as `8G`.
- `SearchIndexStore::deleteWhere()` removes matching `rowid`s from `code_chunks_vec` when vector support is active and the table exists, and `SearchMaintenanceService::refreshIfPresent()` keeps an active fitted vector model in sync during incremental refreshes without refitting.
- Structural missing-file pruning in `MapPreparationService::refresh()` preserves `localBindings` and `localExits` for surviving files.

### Changed

- `resources/make/agent-map.mk` passes `--with-search` in `ai-map-refresh`.
- `callers` and `callees` on a structural-only map (built without PHPStan) no longer print a bare `No matches`, which read as "nothing calls this". Such a map records no call edges, so the text output now says "No call edges: this map was built structural-only" and how to get them, and the JSON payload carries `"call_edges": false` (`true` on a PHPStan-backed map) with `"call_edges_unknown_reason": "structural_only"`. A TypeScript/JavaScript target has no call edges on any backend, because PHPStan analyses PHP only; it reports `"non_php_target"` and says so in text. The exit code stays 1.
- The Composer package description says that TypeScript/JavaScript declarations are an opt-in next to the PHP default, instead of describing the package as PHP-only (voku/agent-loop#1155).

## 0.25.4 - 2026-11-29

### Fixed

- `agent-map changed` works in a linked Git worktree and in a submodule checkout. It used to refuse with "Changed requires a Git repository at index root" because it checked that `.git` is a directory, and in those checkouts `.git` is a file. It now asks Git whether the index root is the top of a work tree (`git rev-parse --is-inside-work-tree --show-cdup`), so a directory that is not a work tree root is still refused, and git's own error is appended to the refusal. The git calls of `changed` no longer inherit `GIT_DIR`, `GIT_WORK_TREE`, `GIT_COMMON_DIR` or `GIT_OBJECT_DIRECTORY` (`GIT_INDEX_FILE` is kept, so a hook during `git commit -a` still reads the commit's index), so a hook or wrapper that exports them cannot make an unrelated directory pass as a work tree (#223).

## 0.25.3 - 2026-11-29

### Added

- `AgentMapIndex::resolveMethod()` throws the new `voku\AgentMap\Index\AmbiguousTargetException` when a short method target matches several declarations, so consumers such as `voku/agent-loop` can branch on a type instead of the message (voku/agent-loop#1212). It extends `RuntimeException` and keeps the existing message with the sorted fully-qualified candidates, so existing `RuntimeException` handlers are unaffected. A target that matches nothing still throws a plain `RuntimeException`.

### Fixed

- `agent-map callers` and `agent-map callees` say how many relations `--limit` (default 20) left out: the text output ends with `... N more not shown; raise --limit to list them`, and JSON carries `relations_omitted`. Before, the list was cut silently, so a partial answer looked complete. For `Arrayy\Arrayy::create` in `voku/arrayy`, the default output showed 20 of 366 callers with no marker.

- The PHPStan semantic backend refuses a project root, analysed path, configuration file or autoloader whose POSIX path contains a literal backslash, before PHPStan runs, with a message that names the path, the cause (PHPStan normalizes `\` to `/`) and `--backend=structural` as the explicit structural-only option (#216). Before, PHPStan analysed the normalized sibling path and the build failed with "PHPStan semantic export was not created". Windows is unaffected.
- The PHPStan semantic backend finds `phpstan/phpstan` in a process where PHPStan's own PHAR autoloader is registered, for example next to a `PHPStan\Testing\RuleTestCase` or inside a PHPStan extension (#214). Composer's `InstalledVersions::getInstallPath()` returned the PHAR's root package entry, which lists `phpstan/phpstan` without an install path, so `analyse()` threw "Unable to locate phpstan/phpstan installation", `isAvailable()` fell back to structural, and the analysis fingerprint recorded `phpstan_reference: unknown`. The new internal `PhpStanInstallation` resolver walks every Composer data set and uses the first one that installs the package.

## 0.25.2 - 2026-11-27

### Fixed

- An installed TypeScript 7 is reported as `(version 7.x could not be loaded: …)` instead of `(not found)`, and the install hint names `typescript@6`. TypeScript 7 exports only its version and `unstable/*` modules, so the syntax-only extractor cannot use it, and the old hint installed exactly that version. (`TypeScriptSupportTest`)

## 0.25.1 - 2026-11-22

### Fixed

- `AgentMapIndex::resolveMethod()` resolves a path-qualified method target such as `src/a.ts#Foo::run`. It treated only namespaced (`\\`) names as qualified, so the exact target it suggested for an ambiguous TypeScript method was reported as not found. (`TypeScriptSupportTest::testPathQualifiedMethodTargetResolvesWhenTwoFilesDeclareTheSameClass`)

## 0.25.0 - 2026-11-22

### Added

- Opt-in TypeScript/JavaScript declarations in the map: `agent-map build --languages=php,typescript` (or `--languages=typescript`). Top-level classes, interfaces, enums, functions, type aliases (`type_alias`) and `const` declarations (`constant`), with class/interface methods, parameter and return types as written, exact line ranges, `export` state in `attributes`, and `extends`/`implements` resolved where the declaration is provable from syntax (same file, or a relative import of a project file that declares and exports the name). Symbols are named `<file path>#<Name>`. `query`, `file`, `scope`, `related`, `summary` and the search index read them like PHP symbols. One Node process runs the TypeScript compiler API in syntax-only mode (`resources/typescript/extract-symbols.mjs`); it needs Node.js and the `typescript` npm package from `AGENT_MAP_TYPESCRIPT_PATH` or, only when no path is configured, the analysed project's `node_modules` (which executes that project's copy; a configured path that cannot be loaded fails the build instead of falling back), and the build fails with the reason when either is missing. The compiler version is recorded in the fingerprint (`typescript_version`). An unprovable `extends`/`implements` name targets `unresolved:extends`/`unresolved:implements` and never a symbol of another language or an incompatible kind. `.d.ts` files and the top-level `dist/` and `build/` directories are skipped; a `--paths` scope naming them is indexed. (`TypeScriptSupportTest`)
- `FileEntry::$language` (`php` or `typescript`). It is serialized only for non-PHP files, and a map built with a non-PHP language carries schema version `2.1` and a backend identity containing `typescript-compiler`, so it cannot be merged incrementally with a PHP-only map. Maps built without `--languages` are unchanged: same bytes, schema `2.0`, same backend string. TypeScript files get `semantic_status: structural_only`; PHPStan is never handed them.
- New library surface: `SourceLanguage`, `TypeScriptSymbolExtractor`, `LanguageRoutingSymbolExtractor`, `ProjectRootAware`, `AgentMapBuilder::forLanguages()`, and a constructor argument on `PhpFileFinder` for the indexed suffixes (default unchanged).

### Changed

- `query` reports a function and a type that share one FQN as two symbols instead of one; they were keyed by FQN and the later one replaced the earlier.

### Not included

- No call relations and no rename/removal/move plans for TypeScript or JavaScript. `function-rename-plan` refuses a TypeScript target explicitly; the other planners stay blocked on such a map. `refresh`, `watch` and stale-map repair on read do not rebuild a map that indexes TypeScript; they refuse up front and name the `build --languages=...` command with the map's recorded paths.

## 0.24.2 - 2026-11-20

### Fixed

- Parameter rename plans accept anonymous implementations of the interface, as method rename plans do since 0.24.1. Before, `new class implements Provider` blocked the plan as "crosses an unindexed method contract". The anonymous member joins `family` with exact declaration, reference and named-argument edits. If no anonymous class, or more than one, declares the method at its recorded lines, the plan blocks. It also blocks when the parameter at that position has another name, or when another parameter already uses the replacement name. Dynamic dispatch on the anonymous receiver keeps the plan `review_required`. The anonymous-owner lookup is now shared by both planners (`AnonymousMethod`). (`AnonymousClassParameterRenameTest`)

## 0.24.1 - 2026-11-20

### Fixed

Found while preparing route-experiment Run 2 in voku/agent-edit. Each one blocked or downgraded a rename that the map can prove; each has a regression test that fails without the fix.

- A nullsafe call `$repo->maybe()?->amount()` resolves on the non-null receiver. The call was projected with the receiver `Product|null`, which has no class reflection of its own, so it was recorded as a dynamic call next to the resolved one, and every rename of `Product::amount()` came back `review_required` with a false `dynamic_method_name` blind spot. Nullsafe property fetches resolve the same way. (`NullsafeCallRenameTest`)
- First-class callables `$bundle->amount(...)` and `Bundle::make(...)` are recorded as resolved call relations with their byte range. PHPStan replaces them with callable nodes, so they used to leave no relation, and any first-class callable of the method's name blocked the rename ("building a callable is not a call relation"). The rename now rewrites a resolved one. An unresolved one (for example on a `mixed` receiver) and every other callable shape, `[$o, 'name']` or `'Class::name'`, still block. Callers queries now list these references too; method removal still refuses a method that a callable names. (`FirstClassCallableRenameTest`)
- An interface method implemented by an anonymous class (`new class implements Provider`, common in test doubles) joins the rename family instead of blocking it as "crosses an unindexed method contract". PHPStan records the anonymous method's override with its file and lines, so the plan gets an exact declaration edit, rewrites calls on the anonymous object, and lists the `method:AnonymousClass…` member in `family`. The owner is the one anonymous class that directly declares the target at its recorded lines; no such class, or more than one, blocks. A replacement name that the anonymous class declares, or inherits from a type it extends, implements or uses, is a collision blocker, and a related type outside the index blocks because the collision cannot be ruled out. Dynamic dispatch on an anonymous family receiver (`$this->{$name}()`) keeps the plan `review_required`. On voku/agent-recall-compiler, `RecallProvider::collect` → `gather` is now a safe plan of 62 edits in 25 files. It applies with agent-edit 0.8.1, verifies, and keeps the suite green. (`AnonymousClassRenameFamilyTest`)

## 0.24.0 - 2026-11-19

### Added

- Plain PHP templates (`.phtml`) are indexed as PHP source next to `.php`: the structural map records them, the PHPStan backend analyses them (the generated configuration adds `fileExtensions: [php, phtml]`), and `changed` picks them up from Git. Their calls are real call sites, so a rename or removal plan now covers a template that calls the target, for example `<?= page_title('home') ?>` or `<?= $view->heading() ?>` with a `/** @var \App\View $view */` hint, instead of publishing a plan that leaves the template calling a name that no longer exists. Calls the planner cannot pin to one exact token fail closed as before. `PhpFileFinder::EXTENSIONS` and `PhpFileFinder::isPhpSource()` name the indexed suffixes.

### Documentation

- Real-world validation of the experimental Smarty API on Piwigo and PrestaShop's classic theme (pinned commits), in `docs/experiments/template-engine-evidence.md`. On Piwigo all 3,207 references have exact byte ranges and match a comment-aware grep, all 44 `registerPlugin()` calls resolve, and plain grep would report 42 more live call sites that are commented out. The run also shows the gaps: render context hidden behind a project's own Smarty wrapper class, plugins registered outside the analysed tree or through a project helper around `registerPlugin()`, and dynamic layouts. `SmartyLegacyIdiomsTest` covers the legacy idioms the run exercised.

### Fixed

- Method and function rename plans no longer block when one line holds two calls of the same name, such as `$invoice->total() + $cart->total()` or `fee(1) + fee(2)`. Call relations now keep their byte range in their identity, so two call sites on one line stay two relations instead of being merged into one, and the planners use that range to pick the exact token. Before, the line alone was ambiguous and the whole plan was blocked. Without a recorded range, the line must still be unambiguous, as before. Relation IDs of PHPStan-backed maps change; rebuild maps to compare them. Found by the agent-edit route benchmark.
- Release tag workflow: capture the target `CHANGELOG.md` once and match in-shell instead of `git show | grep -Fq` under `pipefail`. That pipeline fails with SIGPIPE (141) as soon as `grep` matches early in a changelog larger than the pipe buffer, reporting a present release section as missing. It failed 6/6 locally from 100 KB up and already blocked a voku/agent-learning release check at 75 KB (lesson from voku/agent-loop finding `2026-09-19.95209d`). `tests/ReleaseTagWorkflowTest.php` runs the real workflow script against a real repository with a local bare `origin`.

## 0.23.0 - 2026-11-19

### Added

- Template reference scanning is now pluggable through `voku\AgentMap\Reference\Template\TemplateDialect`. `NonPhpReferenceScanner` takes an optional list of dialects (default: Blade, Twig, Smarty) so projects with other engines, file suffixes or Smarty delimiters (`new SmartyDialect('<{', '}>')`) can plug in their own. See `docs/experiments/template-engine-evidence.md`.
- Experimental Smarty 5 evidence API in `voku\AgentMap\Reference\Template\Smarty`: `SmartyEvidenceBuilder` joins template facts (`{include}` / `{extends}`, `$var->member`, modifiers, tags, static references) with the PHP that renders templates (`assign()` + `display()` / `fetch()`, `createTemplate()`) and registers plugins (`registerPlugin()`, `registerClass()`, `addExtension()`), and reports typed references such as `{$user->getName()}` → `App\Model\User::getName()` together with explicit gaps for everything it cannot resolve. Static types only; not part of the Map schema, CLI or plan contracts. See `docs/experiments/template-engine-evidence.md`.

### Fixed

- Smarty template boundaries now follow the Smarty 5 lexer: `{* ... *}` comments and `{literal}...{/literal}` blocks are no longer reported as template references, nested tags (`{$a[{$b}]}`, `{"x{$y}"}`) and quoted delimiters no longer end a tag early, and auto-literal (`{ ` followed by whitespace) is respected.
- Smarty `.name` (array access) and Blade `->name` (a property) are no longer reported as a possible call of the getter `getName()` / `isName()` / `hasName()`; only Twig's attribute lookup reaches getters.

## 0.22.7 - 2026-11-19

### Fixed

- Require `voku/agent-graph ^0.3.3`, which opens read-only graphs with `Pdo\Sqlite::*` constants on PHP 8.4+. This removes the two PHP 8.5 deprecations (`PDO::SQLITE_ATTR_OPEN_FLAGS` / `PDO::SQLITE_OPEN_READONLY`) every read-only graph open triggered in this suite.

### Changed

- Answer `AgentMapIndex::incoming()`, `outgoing()`, `resolvedMethodById()`, `symbolById()`, `file()`, `bindingsFor()`, `exitsFor()` and `mapDigest()` from lookup tables built once per immutable index instead of rescanning every relation/file (and re-serialising the whole map for the digest) on each call. Tables live in a `WeakMap` and never change index state, equality or serialisation. On a 376-file / 29,473-relation self map, 400 sequential `EditContextPlanner::plan()` calls in one process went from 286 ms to 54 ms per plan (PHP 8.3, single local run) with byte-identical JSON output; a single cold plan is unchanged because it still builds the tables and the digest once. The tables add about 5.2 MB to a 39 MB loaded index; peak memory for the 400-plan run is unchanged at 114 MB.
- Record the map digest at build time in a `map-digest.json` sidecar (`<name>.map-digest.json` for custom index names) together with xxh128 hashes of the published symbols and relations files. A full index read reuses the recorded digest only when both hashes match the bytes it decoded; older maps without the sidecar, edited or copied artifacts, symbols/relations pairs from different builds, malformed markers and partial reads all compute the digest as before. The recorded value is the digest a reader computes from the published bytes: the writer reads the artifacts back, because canonical normalisation (for example sorted template keys) can make the in-memory index hash differently. The graph generation marker and graph revision now use that same published digest. This costs each write roughly 0.5 s and 50 MB extra peak memory on the self map; unchanged maps are not rewritten. The digest formula and the map schema are unchanged. A single `agent-map context` call on the 378-file / 29,746-relation self map went from about 640 ms to about 410 ms (median of five local runs, PHP 8.3) with byte-identical output.

## 0.22.6 - 2026-11-05

### Fixed

- Preserve the project's own PHPStan `excludePaths` (both keyed and legacy flat forms) when generating the agent-map analysis overlay; generated exclusions must not accidentally expose project-excluded paths. Add a real PHPStan regression covering both configuration forms.
- Avoid generating invalid PHP `use` declarations when method-copy and method-scaffold type expressions contain unions, intersections, nullable types, builtin/pseudo-types, or generic annotations. Extract importable class names individually and cover nullable/builtin and generic cases.

### Changed

- Prune default-excluded directories when discovering PHPStan analysis scope instead of traversing their PHP sources, with dedicated exclusion-pruning regression coverage.

## 0.22.5 - 2026-10-29

### Changed

- Speed up deterministic PHPStan collected-record export with native `array_multisort()` on precomputed typed sort keys, preserving the original five-key ordering and stable ties ([#180](https://github.com/voku/agent-map/pull/180)). On paired real changed-source PHPStan builds, median wall-time improved by 2.7% (PHP 8.4) and 3.4% (PHP 8.5); the result is workload-specific.

### Tests

- Add exact-order and byte-identical JSON regression coverage for mixed numeric-looking sort keys, missing fields and 200 equal-key ties. A separate research-only memory experiment ([#182](https://github.com/voku/agent-map/pull/182)) verified identical output at 5k/50k/100k records and found no meaningful increase in the maximum PHPStan child-process RSS on the tested real project. Large collector populations can still require more transient PHP memory.

## 0.22.4 - 2026-10-29

### Changed

- Require `voku/agent-graph ^0.3.2` and reuse an existing SQLite graph when the complete ordered relations are unchanged but canonical map evidence changes. Guarded provenance advancement verifies the previous canonical byte fingerprint under the existing writer lock; changed relations, missing digests and stale generations fall back to a full rebuild. Failed rebuilds cannot make an older graph appear current ([#171](https://github.com/voku/agent-map/pull/171)).
- Prune default-excluded directory subtrees during PHP file discovery, instead of traversing their contents and rejecting the files afterwards. Preserve lexical/resolved-path exclusion and symlink safety ([#168](https://github.com/voku/agent-map/pull/168)).

### Tests

- Add cross-repository guarded SQLite reuse integration tests for PHP 8.3, 8.4 and 8.5, including changed-source PHPStan-backed builds, stale-canonical checks and explicit full-replacement fallback.
- Cover excluded directory aliases, symlinks and normalized traversal paths.

## 0.22.3 - 2026-10-24

### Security

- Require explicit trust before executing project PHPStan configuration and bind persisted indexes to the selected project root.

### Fixed

- `method-copy-plan`, `method-scaffold-plan` and `method-move-plan` wrote their inserted text with hard-coded `\n` line breaks, so applying them to a CRLF file left it with mixed line endings (bare LF inside CRLF), and `method-scaffold-plan` hard-coded four-space indentation (wrong in a tab-indented file). The inserted declaration and `use` import now follow the destination file's line ending, and the scaffolded method its indentation unit (tab or space width, including the docblock and body prefix); copied or moved text from a file with another line ending is converted. Found by running the plans end to end on CRLF and tab-indented projects.
- `method-scaffold-plan` left a blank line between the new method and the class's closing brace.
- `method-copy-plan` now blocks when the copied body uses a name (an alias such as `Fmt` from `use Lib\Formatter as Fmt`, an unimported class, or a same-named class from a different import) that the destination file resolves differently, judged against the destination as it will look after the plan's own `use` insertions. Previously such a plan was `safe` and produced a method that failed at runtime or changed meaning; the planner only imported parameter and return types, and under their real name. The check also covers explicit `use function` / `use const` imports (including aliases and group imports), which the shared name-resolution check used to skip, so `method-move-plan` benefits too. A same-class copy is unaffected, and type-only imports the plan inserts stay `safe` ([#158](https://github.com/voku/agent-map/issues/158)).

## 0.22.2 - 2026-10-09

### Changed

- Replace six hand-rolled recursive AST walkers in the method, property and class-constant removers and the method-move locator with `PhpParser\NodeFinder` and the new `AstDeclarationFinder` (`voku/simple-php-code-parser ^0.22.15`); no behavior change. Remove the unused `UseStatementLocator::importedTypes()`.

## 0.22.1 - 2026-10-09

### Fixed

- `method-move-plan` now blocks when the moved body uses a name (class, type or constant owner) that the destination file resolves differently from the source file because of its namespace or `use` imports. Previously such a plan was `safe` and produced a destination method that failed at runtime (for example `Class "Demo\Formatter" not found`). The plan still never invents an import; add the import to the destination first, then re-plan.

### Changed

- Require `voku/simple-php-code-parser ^0.22.14` (`ImportContext` now resolves written class names for the move planner) and `voku/agent-graph ^0.3.1` (a rejected read-only open of a legacy graph no longer leaves a lock that blocks the owner's writable upgrade; fixes `AgentGraphIntegrationTest::testLegacyVersionOneGraph…` on a clean install).

## 0.22.0 - 2026-10-08

### Added

- `MapPreparationService::rebuild()`: the owner's full-rebuild operation. It builds the requested scope from scratch and publishes it only after the build succeeded, so a build failure leaves an existing map and its relations companion untouched (`build_failed` with a recovery command; publication is `IndexWriter`'s per-file atomic rename, not a transaction across both files). `prepare()` uses it for a missing map. Consumers that need an explicit rebuild no longer have to construct `AgentMapBuilder` and `IndexWriter`.

### Changed

- Require `voku/agent-graph ^0.3.0` for the SQLite schema-v2, graph-read, traversal and rebuild performance improvements, and `voku/simple-php-code-parser ^0.22.13` for PHPDoc memoization and fewer AST traversals.
- Preserve fail-closed read-only graph access: legacy schema-v1 graphs require an explicit owner rebuild (or writable upgrade) before read-only inspection. The open path now reports actionable rebuild guidance with the original error as its cause. See `UPGRADING.md`.
- Add an installed-consumer regression proving a real schema-v1 graph remains byte-for-byte unchanged on read rejection, then recovers through the owning graph rebuild with canonical query order and integrity preserved.
- `MapPreparationService::refresh()` and `agent-map refresh --out` now materialize an up-to-date source index into a separate output path, including its relations companion, instead of leaving the output absent. The source index is never rewritten. This lets a consumer that verifies into a bundle-local copy rely on one owner call instead of copying `php-symbols.json` alone.

## 0.21.0 - 2026-10-08

### Added

- `agent-map watch`: a long-running refresh that builds a missing map and then keeps it current. It polls file mtimes and sizes (content-fingerprinting files touched within two seconds, so same-size edits in the same second are not missed) every `--interval` milliseconds (default 500, minimum 50), waits for a save burst to settle, and runs the normal `refresh` once; a failing refresh (for example a half-typed file) is reported and retried on the next change. Polling works the same on native Linux paths, WSL2 `/mnt/c` and containers. The owner is `MapWatcher`, on top of `MapPreparationService`.

## 0.20.0 - 2026-10-06

### Added

- `method_rename_plan`, `class_rename_plan` and `method_removal_plan` carry an optional `non_php_references` block that lists Markdown and Twig / Smarty / Blade template mentions of the planned symbol, with a confidence grade, exact byte ranges and a `historical` flag for changelog-style files. It is residue evidence for a separate cleanup stage and never changes plan status, edits, blind spots or blockers; a symbol without mentions produces no key. See `docs/stability.md`.

## 0.19.1 - 2026-10-06

### Fixed

- Make `class_removal_plan@1.0` reject top-level `declare` statements with statement bodies when proving whole-file ownership, so executable work in block/colon-form `declare` syntax cannot be silently deleted with the class file.

## 0.19.0 - 2026-10-05

### Added

- Add `class_removal_plan@1.0`: a PHPStan-backed, fail-closed plan for deleting one unused namespaced class only when it exclusively owns its source file; live type evidence blocks, while class PHPDoc, class attributes and exact string/PHPDoc references require review.

## 0.18.4 - 2026-10-05

### Changed

- Method, property and class-constant removal now take the declaration range, including its PHPDoc comment and attributes, from `voku/simple-php-code-parser` (`AstNodeInspector::ownedRange()`, 0.22.12) instead of reconstructing it from the AST in three places. Removal plans and their byte ranges are unchanged; a node without source positions now fails closed with a clear error. Requires `voku/simple-php-code-parser` `^0.22.12`.

### Fixed

- Method, property and class-constant removal plans now also delete the one blank separator line that the removal would otherwise leave behind (a double blank line, or a blank line before the closing brace), so an applied plan matches what a maintainer would write. Found by replaying a real maintainer method removal through the full agent-edit path.

## 0.18.3 - 2026-09-30

### Fixed

- Keep AST-only attribute extraction source-bound when process-global constants exist, consuming the upstream `voku/simple-php-code-parser` 0.22.7 fix instead of leaking runtime constant values into repository maps.
- Preserve associative and coerced PHP array keys when rendering structured attribute arguments; unresolved array-key expressions remain intact as source expressions.

### Changed

- Require `voku/simple-php-code-parser ^0.22.7` for the AST-only constant-expression and array-key correctness fixes.

## 0.18.2 - 2026-09-27

### Added

- Add `SearchIndexStore::openReadOnly()` as the owner boundary for querying an existing Search index without creating directories, migrating schema, or producing SQLite WAL/SHM sidecars; legacy WAL snapshots are rejected with an explicit refresh requirement (#117).

### Changed

- Consume `voku/agent-graph` 0.2.3 through `GraphStore::openReadOnly()` when opening/verifying the derived graph, so read-only Map inspection no longer mutates graph storage (#118).
- Persist writable Search indexes in single-file `DELETE` journal mode so a published Search snapshot can be consumed read-only without hidden sidecar state (#117).

## 0.18.1 - 2026-09-23

### Added

- `MapReadiness::$searchRecoveryCommand` exposes the owner's Search recovery command (`agent-map search-index build|refresh ...`) from `SearchReadinessInspector`, so hosts show the owner's action instead of composing their own recovery prose (#96).

## 0.18.0 - 2026-09-20

### Added

- Add the typed `SearchReadinessInspector` owner projection for fail-closed Search capability, currentness, metadata recovery, and non-empty-index readiness checks.

### Changed

- Keep Search readiness and metadata repair semantics in Map so consumers can decide whether Search is usable without reconstructing Search storage or snapshot policy.

## 0.17.0 - 2026-09-20

### Added

- Add the typed `SearchMaintenanceRequest -> SearchMaintenanceService::refreshIfPresent() -> SearchMaintenanceResult` owner boundary for optional Search reconciliation. Consumers can observe absent, unavailable, refused, stale, failed, refreshed, and current states without reconstructing Search storage, chunk, snapshot, or pruning semantics.
- Reconcile removed paths and replacement chunks transactionally, and force reconciliation when the stored chunk policy no longer matches the owner policy.

## 0.16.1 - 2026-09-19

### Fixed

- Preserve the bounded preparation request in owner-produced recovery commands, including excludes, scan paths, output format, backend, and PHPStan configuration, so a fail-closed full rebuild cannot silently widen or otherwise change the requested observation scope.

## 0.16.0 - 2026-09-19

### Added

- Add `MapPreparationService::prepare()` for bounded consumer preparation: it builds a missing map, refreshes an existing map with its recorded reproducible backend, and returns a typed `MapPreparationException` with an executable recovery command when the state cannot be prepared safely.

## 0.15.0 - 2026-09-19

### Added

- Add the typed Map preparation owner boundary `MapPreparationRequest -> MapPreparationService::refresh() -> MapPreparationResult`. The CLI now delegates map refresh/currentness semantics to this PHP API, including stored semantic scope reuse, changed/new/removed file reconciliation, structural-only removal pruning, PHPStan full-scope refresh, semantic input drift, backend compatibility, and index persistence (#96, #97).

### Changed

- Raise the runtime floor from PHP 8.2 to PHP 8.3. The first-party agent-* consumers already require PHP ^8.3, so the pre-1.0 Map line now uses the same baseline instead of carrying a compatibility-only syntax restriction (#98, #99).
- Require `voku/simple-php-code-parser ^0.22.4`, the first release that provides the `ParserOptions::astOnly()` API used by Map's structural extractor (#98, #99).

## 0.14.0 - 2026-09-17

### Added

- Parallel symbol extraction in `SimplePhpParserSymbolExtractor` and `AgentMapBuilder`: uncached files are extracted concurrently across available CPU cores via `pcntl_fork` (when available) or `proc_open` child workers, dramatically reducing indexing wall-clock time.
- `extract-worker` subcommand in `AgentMapApplication` to support multi-process batch extraction across process boundaries and environments without `pcntl`.

### Changed

- Use `ParserOptions::astOnly()` from upstream `voku/simple-php-code-parser` 0.22.4, restricting symbol extraction strictly to source file declarations and eliminating vendor reflection, parent class autoloading, and inherited member explosion (18x-280x extraction speedup).

### Fixed

- Bound `IndexReader` static cache with LRU eviction to `MAX_CACHE_ENTRIES` (4) to prevent unbounded memory growth during repeated index queries.

## 0.13.1 - 2026-09-14

### Added

- Make missing polyglot definition providers actionable: `DefinitionEvidence` and `DefinitionCapabilityReport` project `missing_executables` (list of missing binary names) and `next_action` (`manual_setup_required`) so coding agents and callers can self-diagnose and resolve missing toolchains without string scraping (#95).

### Changed

- Set Composer `process-timeout` to 900 seconds so full test suites with static analysis dogfood pass without hitting the default 300s process timeout in `composer ci`.

## 0.13.0 - 2026-09-12

### Added

- `tests` command (`agent-map tests <target>`) discovers direct test callers (via incoming `calls` and `instantiates` relations), companion test files, and synthesized runner commands across PHPUnit and Codeception. Supports methods, classes, source files, and keywords with text, json, markdown, and toon output formats.
- Intelligent symbol resolution suggestions: when a method or class is not found on `scope` or `resolveMethod`, `agent-map` suggests similar symbol names ("Did you mean: ...") and lists available methods on the matched class to enable fast self-correction for coding agents.
- Clean separation of production controllers/views vs. test classes in `WorkflowReport`: tests referencing templates are now partitioned into a dedicated `testSymbols` section instead of cluttering production controllers and views.
- `likelyTestFiles()` recognizes Codeception conventions (`_UnitCest`, `_ApiCest`, `_AcceptanceCest`) in addition to PHPUnit `*Test` classes.
- Stale-index read repair unified across read commands (`callers`, `callees`, `related`) via `currentIndexForRead`.

## 0.12.2 - 2026-09-12

### Added

- `WorkflowDiscovery` reverse-links templates and entrypoint views when querying AJAX handler classes (`xajax_*`) or form action targets.

## 0.12.1 - 2026-09-12

### Fixed

- `TemplateScanner` ignores hidden directory hierarchies (e.g. `.agent-loop-runner`, `.git`, `.idea`) avoiding duplicate templates from temporary worktrees or cache dirs.

## 0.12.0 - 2026-09-12

### Added

- `workflow` command discovers full web workflows across PHP controllers, Smarty/Twig/Blade templates, form actions, and AJAX handlers. Traces bidirectional workflow chains between PHP views and templates with text, json, markdown, and toon output formatting.
- `ScopeAstVisitor` detects and resolves templates across `render_with_data`, `render_only_data`, `display_string`, `fetch_string`, method returns (`$this->getTemplate*()`), class constants, local variables, named arguments, and inline Smarty templates.
- Native SCIP polyglot definition routing for repositories without a PHP map, enabling exact queries across JavaScript, TypeScript, Python, and Go (#90).
- Definition capability probe and `definition-capabilities` command reporting operational routing readiness (#92).

## 0.11.6 - 2026-09-09

### Changed

- `scope` and `context` bring a stale index current before answering, when that is safe. A stale index used to end the conversation: `scope` threw `Agent map is stale. Rebuild it before inspecting a scope.` with no index path, no stale count and no command, so the host had to remember `stale` -> `refresh` -> re-issue the original question. Editing an unrelated Markdown file was enough to trigger it, and a tool that answers a maintenance errand instead of the question loses to text search, which has no freshness concept and always answers something. Repair is deliberately narrow: it runs only when the index and the current run resolve the same backend, which is the guard `refresh` already applies before merging, so PHPStan evidence is never quietly downgraded to structural-only; and it builds against the scope the index recorded rather than the files that happened to change, so a repair cannot shrink indexed coverage to whatever was edited last. Currentness means the same thing a `refresh` means by it: source hashes, and for a PHPStan-backed index also its configuration and `composer.lock`, because those move while every indexed file's hash stays identical and the callers and types a read reports would otherwise belong to the previous observation envelope. The repair always uses the scope the index recorded and never this command's `--paths`, `--exclude` or `--scan`: those flags exist so `build` and `refresh` can change what is observed, and a question must not smuggle a reconfiguration into persistent derived state. Every observation input comes from the index: its recorded root, scope, excludes and scan directories, for both backends. `--root` is the directory the question was asked from, so a stale read issued elsewhere would otherwise rebuild the index against the wrong project - and because the repair quietly did nothing in exactly that case, `scope` still refused a stale map and the suite still passed. The serialization the index is written in is preserved through `IndexReader::detectFormat()` rather than guessed from the filename, so a TOON index living under a `.json` name is not silently converted. A deleted file counts as stale in the announcement. A repair that fails reports why - a parse failure, a PHPStan failure and an I/O failure are different problems - instead of collapsing every fault into the same maintenance errand. It is never silent - the note goes to STDERR before the work starts, because a PHPStan-backed repair re-analyses the recorded semantic scope and can take tens of seconds. That is the same work a manual `refresh` would do, so the cost is unchanged; only the round trip disappears. Anything the repair cannot do safely still fails closed, and now names the index it judged, how many files are stale, and the exact command to run. Reported as #86.

### Fixed

- `refresh --index=<path>` writes the refreshed map back to that index. It resolved its output to the artifact root's default filename instead, so a project whose index is not named `php-symbols.json` had every refresh written to a second file while the named index stayed stale: the command reported `Refreshed 1 changed ... file(s)` and the next run read the same unchanged source again. An explicit `--out` still wins, and a `.toon` index keeps the TOON serializer without being told twice.

### Added

- `AgentMapBuilder::backend()` reports the backend identity a build by that instance would write, so a caller can test an index for mergeability before attempting an incremental merge rather than reading it out of the exception afterwards.
- A refresh that cannot merge two semantic backends now refuses with the full build command - root, paths, output and, for a structural-only index, `--backend=structural` - instead of prose describing that a full build is needed. The refusal already knew every argument; a host following the prescribed next action literally would otherwise loop `refresh` -> refusal -> `refresh` forever. The command rebuilds the scope the index recorded rather than the wider search scope a refresh uses, keeps a structural-only index structural-only, and quotes any value that would not survive being copied into a shell. Reported as `voku/agent-loop#404`.

## 0.11.5 - 2026-09-09

### Added

- `ImpactAnalyzer::forFile()` answers what can notice a change to one indexed file, returning a typed `FileImpactReport`. Impact was reachable only from a single method or node id, so a consumer holding a path - a Contract scope entry, a changed file - had to pick one declaration out of the file and accept a narrower answer, or union several traversals itself and get the shared bound and the uncertainty composition wrong. Every declaration in the file seeds one traversal, the node bound applies to their union, and the file's own declarations are excluded because changing a file is not something that file notices.

## 0.11.4 - 2026-09-09

### Fixed

- Declare `nikic/php-parser:^5.0` as a direct runtime dependency because agent-map production code directly consumes php-parser 5 APIs. Lowest-dependency consumers can no longer resolve php-parser 4.x and then type-error in class move/rename planning despite satisfying the published Composer metadata.

### Validation

- Add a dedicated `--prefer-lowest` dependency-floor check that asserts php-parser 5.x and exercises the class-move and class-rename planner regressions. Exact-head PHP 8.2, 8.3, 8.4 and 8.5 `composer ci`, structural/temporal checks, and rename/removal/class-move dogfood are green.

## 0.11.3 - 2026-09-09

### Fixed

- Make incremental `search-index refresh` preserve the same deterministic duplicate canonical-chunk winner as a clean full build. When a refresh introduces an earlier path while a later duplicate claimant remains in the existing index, the retained row no longer wins merely because it survived the partial delete. Refresh now compares retained and incoming paths using the existing path-ordered first-wins rule, removes a later retained claimant together with its external FTS row inside the existing transaction when necessary, and otherwise skips the later incoming duplicate. The one-sided refresh regression verifies identical searchable results and `chunk_id@content_sha256` state against a clean rebuild while preserving deleted-path pruning, transaction rollback, schema, and chunk-id semantics.

## 0.11.2 - 2026-09-08

### Performance

- Cache parsed `AgentMapIndex` instances in `IndexReader` across repetitive queries within a process when mtime and filesize are unchanged, avoiding duplicate JSON decoding and object hydration.
- In `IndexReader::read()`, pre-filter unneeded top-level sections (such as `diagnostics`, `local_bindings`, `local_exits`) before invoking `AgentMapIndex::fromArray()`, avoiding construction of thousands of diagnostic and entry objects during partial section reads.
- Clear `IndexReader` cache and PHP stat cache in `IndexWriter::write()` to maintain immediate read-after-write consistency.

## 0.11.1 - 2026-09-08

### Fixed

- Stop `search-index refresh` aborting on a canonical symbol id that is declared more than once in the repository. A full build deletes every row before inserting, so the only duplicates it can meet are inside its own batch, which it resolves by keeping the first and reporting a skipped count. A refresh deletes only the paths it replaces, so a row belonging to an untouched file could still hold a chunk id the incoming batch was about to insert, and the whole transaction died on `UNIQUE constraint failed: code_chunks.chunk_id`. Repositories with any duplicated canonical symbol id - legacy duplication, fixtures, vendored copies - could therefore build a search index but never refresh one. `replaceChunks()` now seeds its seen set from the ids that survived the delete, so a refresh skips exactly what a build skips.

### Added

- Add `SearchIndexStore::semanticProvider()`, the typed way to obtain the embedding provider an index's vectors were actually written with, and `SearchIndexStore::storeEmbeddingState()` to record it. Restoration was previously implemented only in a private CLI method reading the store's own metadata keys, so an embedding host that wanted the semantic channel had to reproduce which key holds the fitted weighting, how it is shaped, and what makes it valid - a second definition of the vector space living outside the package that owns it. The factory refuses rather than refits: it returns `null` when sqlite-vec is unavailable, when nothing is embedded, when the recorded state is unusable, or when the restored model no longer matches the fingerprint the stored vectors belong to. The CLI and the navigation-replay dogfood are now callers of it rather than second copies of it.

### Changed

- Support skipping companion relation decoding in `MapReadinessInspector::inspect(MapArtifactPaths $artifacts, bool $loadRelations = true)` so callers inspecting map file freshness can avoid parsing relations payloads.

## 0.11.0 - 2026-09-07

### Added

- Add local semantic understanding inside methods and functions (#61):
  - Flow-sensitive `LocalSemanticFrame` capturing ordered execution checkpoints (`LocalBindingCheckpoint`, `LocalGuardCheckpoint`, `LocalUseCheckpoint`, `LocalExitCheckpoint`).
  - Byte-exact source coordinates (`startFilePos`, `endFilePos`) across relations, variable bindings, and exit statements.
  - PHPStan collectors for assignments (`Assign`, `AssignOp`, `AssignRef`, `Foreach_`, `Catch_`) and exit points (`Return_`, `Throw_`).
  - Index schema 2.0 extension persisting `local_bindings` and `local_exits` in companion relations file with backward compatibility.
  - Flow reconstruction via `LocalSemanticFrameBuilder` extracting variable narrowing (e.g. `excludes false`, `excludes null`, `instanceof`), semantic method/property uses on locals, and exit reasons.
  - Integrated into `ScopeInspector`, `ScopeInspection`, `EditContextPlanner`, `EditContextPlan`, and CLI `scope` command output.
- Unify machine-readable envelope structure across all fourteen governed plan contracts: add explicit `target_id` property and output key to `MethodMovePlan`, `MethodCopyPlan`, `MethodScaffoldPlan`, `ClassScaffoldPlan` and their planners.
- Pin envelope invariants across all 14 governed plan contracts across all 5 families (`rename`, `removal`, `move`, `copy`, `scaffold`) in `tests/PlanContractShapeTest.php`.
- Complete pre-1.0 stability policy and public surface classification in `docs/stability.md` classifying all 14 plan contracts as stable at contract version 1.0 with exit code 1 on blocked.
- Require released `voku/agent-graph` `^0.2.0` and consume graph relation contracts and SQLite runtime (#63, #65, #71, #73).

## 0.10.0 - 2026-09-04

### Fixed

- Reading a split index whose relations companion is missing now fails loudly
  instead of returning an empty relation graph. An incomplete copy was
  indistinguishable from a map with no relations, so `map history diff` reported
  every relation on the other side as newly added against an unchanged tree. A
  renamed symbols file beside the companion it names now resolves it; legacy
  single-file indexes are unaffected.

### Changed

- Move package Make include from root `Makefile.agent-map.mk` to `resources/make/agent-map.mk`, and move `THIRD_PARTY_NOTICES.md` to `docs/reference/third-party-notices.md` following the shared repository layout convention. Introduce `PackageResources` as the single owner of package-shipped asset paths.
- Split the persisted index into primary symbol definitions (`php-symbols.json` or `.toon`) and a companion relations file (`php-relations.json` or `.toon`). This decouples large call/override relation graphs (often 80-90% of index size) from core symbol definitions, enabling direct fast reads (~60ms vs 1.4s) for file, symbol, stats, and changed lookups while preserving full relations on-demand or transparently via `IndexReader::read()`.
- Optimize `changed` and `stats` CLI commands to use `IndexReader::readSections(['files'])` instead of a full `read()`. This skips decoding >70MB (87% of the index payload) of relations data when only file hashes, file metadata, and symbol counts are needed, reducing command execution time from >1.1s to ~0.4s and significantly lowering peak memory usage on large indexes.

## 0.9.0 - 2026-08-31

### Added

- Add typed consumer accessors to `MapArtifactPaths` for the canonical index, relations, graph, search, temporal, source-cache, and lock artifacts.

### Changed

- Move the graph runtime behind `GraphIndexStore` so graph-specific storage and validation details remain owner-owned.

## 0.8.0 - 2026-08-29

### Added

- Add graph-backed impact traversal and source materialization contracts.

## 0.7.0 - 2026-08-26

### Added

- Add typed map/search projection contracts for downstream consumers.

## 0.6.0 - 2026-08-23

### Added

- Add incremental map freshness and changed-path inspection support.

## 0.5.0 - 2026-08-15

### Added

- Add persisted code-search chunks, lexical search, and optional semantic vector projection.

## 0.4.1 - 2026-08-06

### Changed

- Load stop words from `voku/stop-words` instead of copying the package data into source. The package already caches its per-language arrays in process; keeping a second 1,300-word source constant added maintenance cost without avoiding runtime work. The code-domain additions remain local and lookups use a hash set rather than a linear `in_array()` scan.

## 0.4.0 - 2026-08-05

### Added

- Add the initial hybrid search-index surface with canonical chunk identities and FTS-backed lexical search.
