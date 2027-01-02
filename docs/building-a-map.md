# Build a map

JSON remains the default interoperable storage format:

```bash
vendor/bin/agent-map build \
  --root=. \
  --paths=src,tests \
  --out=.agent-map/php-symbols.json
```

TOON is an optional compact serialization of the same model:

```bash
vendor/bin/agent-map build \
  --root=. \
  --paths=src,tests \
  --out=.agent-map/php-symbols.toon \
  --format=toon
```

There is one analysis path and one map model. JSON and TOON are serializers, not competing architectures.

## Build options

- `--root`: repository root, default current directory;
- `--paths`: comma-separated PHP files or directories, default `.`; directories contribute `.php` and `.phtml` (plain PHP template) files;
- `--out`: map file, default `.agent-map/php-symbols.json`;
- `--format`: `json` or `toon`, default `json`;
- `--languages`: comma-separated languages to index, `php` (default), `typescript`, `blood`, `go`, `python`, `rust`, `java`, `kotlin`; see [TypeScript and JavaScript](#typescript-and-javascript-opt-in), [Blood](#blood-opt-in) and [Go, Python, Rust, Java, Kotlin and any other](#go-python-rust-java-kotlin-and-any-other-opt-in);
- `--phpstan-config`: explicit PHPStan configuration when the PHPStan backend is available;
- `--phpstan-memory-limit`: explicit positive PHPStan memory limit, for example `512M` or `2G`;
- `--scan`: comma-separated directories that only have to resolve symbols and are never indexed;
- `--merge`: patch the existing `--out` map instead of replacing it; its recorded scope grows by what the new `--paths` add. What a trait of the map connects with these paths is rebuilt as well: the trait and every class that uses it, so a syntax error in one of these files stops the build;
- `--exclude`: repeatable PHP regular expression applied to normalized paths. With `--merge`, a new expression also removes the files it matches from the map, wherever they are. Relations of the other files may still name a removed class until the next full build.

Keep `--paths` on directories when you can. PHPStan turns its result cache off as soon as it is
handed individual files, so a file-list scope re-analyses everything on every build, while a
directory scope makes an unchanged rebuild close to free. `--exclude` stays exact without losing
that cache: agent-map derives PHPStan `excludePaths` from the files the map excludes and keeps
PHPStan on the original directory scope.

Code outside `--paths` is still needed to resolve types. Three sources provide it, and none of them is
analysed:

- classes Composer can autoload in the project PHPStan is installed in (normally your project) resolve
  without any option;
- the analysed `paths` of a selected `--phpstan-config` are scanned, see below;
- anything else needs `--scan`.

Use `--scan` when the analysed scope references classes that none of these covers, for example a
directory missing from Composer's autoload. Without it PHPStan cannot resolve those types and
reports `Class X was not found ... discovering symbols is probably not configured properly`. The
call edges into them are lost, but not silently: the build reports the finding as a
`phpstan_finding` diagnostic.

```bash
vendor/bin/agent-map build --paths=src --scan=lib,vendor/acme
```

With `--phpstan-config`, a narrowed build analyses only `--paths`. Before the build, agent-map asks
PHPStan for the configuration's own `paths` (`phpstan dump-parameters`) and replaces them in the
generated configuration (`paths!:`). It passes them to PHPStan as `scanDirectories` / `scanFiles`,
so their types still resolve without PHPStan analysing them. On agent-loop, `build --paths=src/Edit
--phpstan-config=phpstan.neon.dist` took 23.9–34.2 s cold and 4.2–4.9 s warm with a 625 MB PHPStan
process before this change. It now takes 3.3–3.9 s cold and 1.7 s warm with 218 MB, and the map is
identical. If PHPStan cannot report the configuration's paths, the build keeps the merged scope: it
is slower, but no fact is lost.

PHPStan configuration is executable project input: it can load bootstrap files and extensions. A build uses a generated level-0 configuration by default. Select a project configuration explicitly with `--phpstan-config` when you trust it:

```bash
vendor/bin/agent-map build --paths=src --phpstan-config=phpstan.neon
```

Project PHPStan findings are stored as diagnostics when the semantic export itself succeeds. Parse failures, internal PHPStan failures, or a missing semantic export fail the build.

## TypeScript and JavaScript (opt-in)

By default only PHP is indexed, and a PHP-only map is byte-identical to what earlier releases wrote. `--languages` adds TypeScript/JavaScript declarations to the same map:

```bash
vendor/bin/agent-map build --root=. --languages=php,typescript   # mixed project
vendor/bin/agent-map build --root=. --languages=typescript       # TypeScript/JavaScript only
vendor/bin/agent-map query matchGesture
vendor/bin/agent-map query 'src/recognition/matcher.ts#matchGesture'
```

`typescript` covers `.ts .tsx .mts .cts .js .jsx .mjs .cjs`. Declaration files (`.d.ts`) are skipped, next to the default excludes (`vendor`, `node_modules`, `.git`, `var/cache`, agent-map's own `phpstan-cache` and the copies of agent-edit and agent-loop in `.agent-edit` and `.agent-loop`). The top-level `dist/` and `build/` directories are skipped as compiled output unless `--paths` names them or something inside them (`--paths=src,build`); a `dist` or `build` directory deeper in the tree is indexed like any other.

Requirements: Node.js on `PATH` and the `typescript` npm package, up to version 6 or from 7.1 on (7.0 has no stable API). When `AGENT_MAP_TYPESCRIPT_PATH` names a directory, only that compiler is used: if it cannot be loaded the build fails and names the path and the reason, and nothing else is tried. Only when no path is configured is the analysed project's own copy (`<root>/node_modules/typescript`) used. **Using the project's copy executes code from the analysed project.** Set `AGENT_MAP_TYPESCRIPT_PATH` to a compiler you trust to avoid that for a project whose dependencies you do not trust:

```bash
AGENT_MAP_TYPESCRIPT_PATH=/opt/tools/node_modules/typescript vendor/bin/agent-map build --languages=typescript
```

The compiler's version is recorded in the map fingerprint (`tool_versions.typescript`), like PHPStan's. One Node process only parses all files, with `ts.createSourceFile` or, from TypeScript 7.1 on, with `typescript/sync`, which starts the package's native compiler: no program, no type checker, no `tsconfig.json`. If Node or the compiler is missing the build fails and says so; nothing falls back to another parser.

What the map gets in this first slice:

- top-level `class`, `interface`, `enum`, `function`, plus the kinds `type_alias` and `constant` (top-level `const`; a `const` holding an arrow function or function expression is a `function`);
- class and interface methods with visibility, `static`/`abstract`, parameter names, and parameter and return types as written in the source;
- `extends` / `implements` and the matching structural relations. A name is resolved to a symbol only when it is declared in the same file, or imported through a relative import from a project source file that declares and exports it, and only to a kind the clause can name: a class extends a class; `implements` and an interface's `extends` take an interface or a class. Everything else (package imports, globals, re-exporting barrels, mixin expressions, a type alias or constant of that name) keeps the name as written in the symbol, and its relation targets `unresolved:extends` / `unresolved:implements` with the written name in `receiver_type`. It never resolves to a PHP symbol of the same name;
- exact 1-based line ranges;
- `export` / `export default` in the symbol's `attributes`.

Symbols are named `<project-relative file path>#<Name>`, for example `src/recognition/matcher.ts#matchGesture`, and methods `src/shapes/circle.ts#Circle::area`. A file's `namespace` is its directory. Files carry `language: typescript` and `semantic_status: structural_only`; the map's schema version is `2.1` and its backend identity contains `typescript-compiler` (for example `simple-php-code-parser+typescript-compiler+phpstan`), so it never merges incrementally with a map built without the option.

Not supported in this slice:

- call relations, callers/callees and types resolved by a checker: PHPStan is never handed these files, and no TypeScript program is created;
- plans, except for the [rename of a function](#rename-a-function-of-typescript-or-javascript): they are PHP contracts and stay blocked for TypeScript symbols;
- HTML and CSS;
- a file with syntax errors fails the build, like a PHP parse error. Exclude files you do not want parsed with `--exclude`.

Not extracted (these declarations are simply absent from the map):

- anything inside `namespace`, `declare module` or `declare global` bodies, and any other nested declaration;
- `let` and `var` declarations, and destructured `const` (`const { a, b } = ...`);
- getters and setters, properties (except a property holding an arrow function or function expression), decorators;
- members with computed names (`[Symbol.iterator]()`, `['name']()`);
- `export default` of an anonymous arrow function or other expression (`export default function () {}` and `export default class {}` are extracted under the name `default`);
- CommonJS exports (`module.exports = ...`, `exports.x = ...`): the declarations they refer to are extracted, but not marked exported;
- re-exports (`export { a } from './b'`, `export * from './b'`) and export aliases (`export { a as b }` marks `a` exported; the name `b` is not recorded);
- members of merged interface declarations after the first: of several declarations with one kind and name one is kept, the implementation for overloaded functions and the first otherwise.

### Rename a function of TypeScript or JavaScript

```bash
vendor/bin/agent-map function-rename-plan 'src/cart.ts#total' sum --format=json
```

The places are those that the language service of TypeScript (up to version 6) finds, as in an editor: through renamed imports, re-exports and the paths of every `tsconfig.json`. Where other code needs the old name, the replacement is longer: `export { sum as total }`, `{ total: sum }`. agent-map adds what the compiler does not say:

- **`blocked` when the new name is taken.** The compiler renames without looking. So it is asked again with the new text in memory: the function must be used at the same places, and no file of the project may have an error that it did not have before. So a type elsewhere that asks for the old name blocks the plan too.
- **`review_required` for uses that the compiler cannot see or does not rename:** the name on a value of the type `any` or of a table with any names, also when it is taken out of it (`const { total } = shop`), in an import that the compiler cannot follow, in `require()` of a module in a JavaScript file, in the mock of a module (`vi.mock`, `jest.mock`), as a text beside the object that has the function (`spyOn(cart, 'total')`; where a type asks for a key of `cart`, this is an error and the plan is `blocked`), a question for the name while the program runs (`total.name`, `'total' in cart`, `cart.hasOwnProperty('total')`), and in a `.vue`, `.svelte`, `.astro` or `.html` file: an import, an export, a call, or the name behind a dot or in brackets, such as `cart.total`.
- **Where the old name stays:** comments and strings of the files of the map and code in Markdown documents, as `non_php_references`. They do not change the status.

Checked with an application of 247 files: 40 of its 680 functions renamed (494 places) still compiled. Two of them needed a review, both for a real use, in a mock and through a module that is loaded at run time. One plan takes about 10 seconds there, most of it for the types of the whole project.


## Blood (opt-in)

```bash
vendor/bin/agent-map build --root=. --paths=app --languages=blood
```

`blood` covers `.blood`. agent-map reads the top-level declarations itself: functions with their parameters and return type, constants, structs, enums, traits, types, services and layers, each with its first and last line (from the declaring word, without the comment and the attributes above it). The Blood compiler is not needed and nothing of the project runs. The compiler knows the same names, but `blood map` prints no lines, and `blood lsp` checks the whole workspace before it answers for one file.

Symbols are named `<project-relative file path>#<Name>`, with the type of a function that belongs to one: `app/field.blood#Field.insert`. A file's `namespace` is the one it declares. The backend identity contains `blood-declarations`.

Not in the map: who calls what, the functions inside `trait`, `impl`, `service` and `layer`, fields, and tests. An `impl` is an `implements` of its type only when both are in one file; a trait of another file keeps its name as it is written. The plans cover PHP only, except for the rename of a function. A file with a bracket or a string that is not closed fails the build.

To check the reader against a compiler, run `tools/blood-evidence/compare.php`. With Blood 0.0.28 and the 2,606 files of its own packages and of one application, both had the same 72,575 declarations and the same 53,452 function signatures.

### Rename a function

```bash
vendor/bin/agent-map function-rename-plan old_name new_name --format=json
```

The places are those that `blood rewrite` finds, so the Blood compiler has to be on the `PATH`. It runs in a temporary copy of the `.blood` files, and no file of the project changes. agent-map adds what the command does not do:

- **Private functions.** For a `priv fn` the command finds nothing and reports success. In the copy the function is public.
- **`blocked` in place of a note.** When the new name is taken already, the command moves the calls to the other function and only prints a note. Everything that Blood notes or refuses is a blocker here, such as a function that may be called as a method (`order.cost()`).
- **The entry point.** `entry: "shop.main"` in `package.blood` keeps the old name, so the plan is `blocked`.
- **The bytes.** What the command wrote into the copy is compared with the sources. If anything but the name differs, or a use is in a file that the map does not have, the plan is `blocked`.
- **Where the old name stays:** comments and strings of the `.blood` files and code in Markdown documents, as `non_php_references`. They do not change the status.

A replacement can be longer than the new name: where a variable has that name already, Blood writes the function with its namespace (`shop.cart.sum`).

Checked with Blood 0.0.28 and an application of 125 files: all 2,600 functions renamed at once (20,463 places) still compiled, and no use was missed. One plan takes about 6 seconds there, nearly all of it in Blood.

## Go, Python, Rust, Java, Kotlin and any other (opt-in)

```bash
vendor/bin/agent-map build --root=. --languages=go,python
```

[Universal Ctags](https://ctags.io/) reads these. It has to be on `PATH` as `ctags`: packages are named `universal-ctags` (Debian, Ubuntu, Homebrew) or `ctags` (Fedora, Arch). The `ctags` of macOS and of BSD is another program and cannot do it. Nothing of the project runs, and no option file of the project or the user is read.

| Name | Files | Left out |
| --- | --- | --- |
| `go` | `.go` | |
| `python` | `.py` `.pyi` | `venv`, `.venv`, `site-packages`, `__pycache__`, `.tox` |
| `rust` | `.rs` | `target` |
| `java` | `.java` | `target`, `build`, `out`, `.gradle`, except below `src` |
| `kotlin` | `.kt` `.kts` | the same |

The map has types, functions, and constants and variables outside of a type, each with its lines, and functions with their parameters as they are written and their return type. A function of a type has its name in front, in all of these languages: `shop/order.go#Order.Total`, `order.py#Order.total`. A file's `namespace` is its package, or its directory where the language has none in the file. Fields, local names and a second function of the same name in the same type are not in it, and neither is who calls what: that is asked for with `callers`.

Measured with real sources against the parser of each language:

| Language | Sources | The same in both | Different |
| --- | --- | --- | --- |
| Java | Guava, Jackson, Commons Lang | 3,097 | 0 |
| Python | the standard library | 15,264 | 3 missing |
| Go | 9 packages of the standard library | 21,637 | 41 missing; most are methods of a generic type, which get the type parameter as their owner |
| Rust | Tokio, Serde, Regex, Clap | 7,666 | 540 functions stand without their type, or are missing, mostly after an `impl` with a `where` |

Go was read by ctags 6.2 (5.9 misses 184), Rust by 5.9 (6.2 misses more). There is no such number for Kotlin.

### A language that is not in the list

ctags knows more than a hundred. A program that uses agent-map adds one with its name and its files, or a program of its own that reads it better:

```php
$languages = Languages::known()
    ->with(new CtagsLanguage('ruby', ['.rb']), new CtagsLanguage('mine', ['.my'], ['tools/my-declarations']))
    ->only(['php', 'ruby', 'mine']);
AgentMapBuilder::forLanguages($languages)->build($root, ['.'], []);
```

agent-loop does this with the `map.readers` of a project.

Such a command runs in the project root with every build, without a shell. It reads the files from its standard input, one path a line, and writes one JSON object a line for every declaration, as ctags does. `name`, `path`, `line` and `kind` are needed, the rest helps:

```json
{"name": "Total", "path": "shop/order.go", "line": 13, "end": 16, "kind": "func", "scope": "shop.Order", "scopeKind": "struct", "signature": "(tax float64)", "typeref": "typename:float64"}
```

Without `end`, a declaration reaches as far as the lines that are indented more. Any other exit code than 0, or a line that is not JSON, fails the build and is shown. Another command makes another backend (`ctags:mine@3f2a91c0`), so a map is never repaired by a different reader.

### A program for callers and renames

A project can have a program that knows more about its language than a language server, or a language without one. agent-map asks it for `callers` and `function-rename-plan`:

```php
Languages::known()->with(new ToolLanguage(new CtagsLanguage('mine', ['.my']), ['tools/my-uses']));
```

It runs in the project root, without a shell, once for every question. It gets one JSON object on its standard input and writes one to its standard output. agent-map asks its own scripts for TypeScript in the same way, so `resources/typescript/find-callers.mjs` and `rename-function.mjs` are examples.

```json
{"do": "callers", "root": "/home/me/shop", "file": "cart.my", "name": "total", "files": ["cart.my", "page.my"]}
{"uses": [{"file": "page.my", "line": 7}]}
```

```json
{"do": "rename", "root": "/home/me/shop", "file": "cart.my", "name": "total", "newName": "sum", "files": ["cart.my", "page.my"]}
{"places": [{"file": "cart.my", "at": 3, "text": "sum"}, {"file": "page.my", "at": 120, "text": "sum"}], "unclear": [], "problems": []}
```

- `name` of a member has its type in front, as in `Cart.total`. `at` is then the byte where `total` starts, and `newName` is only the last part.
- `uses` are all uses, without the declaration itself.
- `places` are all places that change, the declaration too: `at` is the byte where the old name starts, `text` is what takes its place.
- `unclear` are places that can mean the function and keep the old name: `{"file": "page.my", "line": 9, "why": "..."}`. They make the plan `review_required`.
- `problems` are sentences that say why the function cannot get this name. They make the plan `blocked`.

The program changes no file. When it has no whole answer, it ends with another exit code than 0 and says why on stderr: a use that it does not know about must not be left out without a word. After 300 seconds it is stopped; what it started itself is not, so leave nothing running. agent-map checks that the old name stands at every place and that the declaration is one of them, and nothing else of the answer.

### Language servers

Editors ask a language server who uses a declaration and what a new name changes. So do `callers` and `function-rename-plan`. The build of the map does not need it.

| Name | Server on `PATH` |
| --- | --- |
| `go` | [`gopls`](https://go.dev/gopls/) |
| `python` | [`pyright-langserver`](https://github.com/microsoft/pyright) |
| `rust` | [`rust-analyzer`](https://rust-analyzer.github.io/), without build scripts and procedural macros, because both run code of the project |

Another language gets one when it is declared, here Ruby:

```php
Languages::known()->with(new ServerLanguage(new CtagsLanguage('ruby', ['.rb']), ['ruby-lsp']));
```

The other arguments say what a server cannot know: which names the language calls by itself, which ones are reserved, and what a comment or a string looks like.

The server runs in the project root, without a shell, for one question at a time. It answers for the files as they are now, once it says that it has read the project and has given the same answer twice. It changes no file: what it would change becomes the plan. Every server can do something else of its own there, such as `rust-analyzer`, which writes a missing `Cargo.lock`.

A server answers for the code that it understands and says nothing of the rest. So agent-map asks it about every other place in the project with the old name, also in files that the map does not have.

A rename is `blocked` when

- the server refuses it, changes more than the name, or knows a use outside of the project,
- a use is in a file that the map does not have,
- the new name is taken: in the same file, in a type that inherits from this one or the other way round, or because the server finds other uses after the rename than before,
- the language or its tools call a function by its name, such as `main`, `test_total` or `setUp`, and only one of the two names is one of those.

It is `review_required` when

- the server does not know what the name is at some place: behind a value without a type, in an import that it cannot follow, in a macro, or in code that this build leaves out, such as a Go file for another system or a Rust feature that is off,
- the name at one place can be two declarations, and one of them keeps its name,
- another type has a method or field of the name that stays, or the type inherits from one that the map does not have. One of them can stand for the other. `gopls` and `rust-analyzer` take care of that themselves, so for Go and Rust it is not said,
- something else finds the function by its name: a fixture of pytest, a command of Click, an endpoint of Flask, an example of Go or in the documentation of Rust, a symbol for the linker, `getattr(shop, "total")`, `#[serde(default = "total")]`, or a text like `"shop.cart.total"`,
- a method fits an interface that keeps its name, in a library or in the project, also when the new name makes it fit. Go asks for such a method only at run time (`String`, `MarshalJSON`),
- the new name is already in a file that is left out, in one that imports the function or both names, in another module of the same file, or in any file when a file imports everything of another (`use cart::*`).

These uses are not found, and the plan can be `safe` all the same: a name that is put together at run time, files without the suffix of the language such as scripts and templates, a Go function that is written in assembler, and a type switch on a Go interface without a name.

The other names in strings and comments keep the old name and are listed in `non_php_references`.

`callers` lists what the server knows. Where it knows nothing, as at the places above, a use is missing without a word, so ask for a rename plan to see them.

Tried with 55 functions and methods of Cobra, Flask and aho-corasick. The plans that were not `blocked` were applied:

| Project | Server | `safe` | `review_required` | `blocked` | Afterwards |
| --- | --- | --- | --- | --- | --- |
| Cobra | `gopls` | 21 | 1 | 2 | `go vet` passes |
| Flask | `pyright` | 10 | 5 | 2 | the same 204 type errors as before |
| aho-corasick | `rust-analyzer` | 7 | 1 | 6 | `cargo check` passes |

Most of the `blocked` ones in Rust are in code that the build on this computer leaves out, and a plan took 1 to 10 seconds.

A language that needs more than this, like TypeScript and Blood, is a class that implements `voku\AgentMap\Language\Language`.

## Generated files

Recommended `.gitignore` entry:

```gitignore
.agent-map/
```

Commit a map only when a repository explicitly wants a versioned snapshot.

Keeping a built map current: [Keep a map current](cli.md#keep-a-map-current).
