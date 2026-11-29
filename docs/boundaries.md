# Boundaries

`agent-map` owns:

```text
repository analysis
→ reconciled symbols, types, and relations
→ deterministic queries
→ EditContextPlan
```

It does not:

- call an LLM;
- write the final implementation prompt;
- modify source code;
- execute tests;
- store durable project learning.

Those responsibilities belong to the surrounding `agent-*` packages.

[Stability policy](stability.md) classifies every public surface - stable, supported-conditional,
experimental, diagnostic or subtraction candidate - and states what 1.0 freezes. Read it before
depending on a command.
