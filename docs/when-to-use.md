# When to use agent-map

- The PHP identity to change is already known and you want its exact location, contracts, callers and
  dependencies without reading whole files.
- A change is mechanical - a rename, a removal, a namespace move - and you want exact byte-range
  edits with preconditions instead of a text substitution that half-works.
- A question is about PHP structure: what calls this, what does this depend on, what breaks.

## When not to use it

- The answer is a literal string, a config key, a template, or a file name. That is a text-search
  shape, and `grep` wins; the map has nothing to add and costs a build.
- The repository has no map yet and the task touches one obvious file. Building a map to edit one
  known line is the expensive path.
- The question is about intent, design or history rather than structure. Map reports what the source
  says, not what it should have said.

Silence from a scoped query is scoped silence. "The map has no callers for this" is not "this has no
callers" - a structural-only map has no call edges at all. On such a map `callers` and `callees`
print "No call edges: this map was built structural-only" (JSON: `"call_edges": false`) instead of
`No matches`, and print "No call edges" for a TypeScript/JavaScript target on any map. `tests` prints
`Tested: Unknown` on a structural-only map when it finds no test file, and `query` without a match
names the paths of a map that does not cover the whole root; both say so in text and Markdown only.
Other surfaces do not, so check the map backend (`simple-php-code-parser+structural-only` versus
`+phpstan`) before reading an empty answer as absence.
