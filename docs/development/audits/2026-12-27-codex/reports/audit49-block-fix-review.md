No blocking findings in the diff against local `origin/main`.

- Depth truncation sets the flag while preserving later siblings, including during recursive unwinding.
- The existing 500-row cap and exact-limit behavior remain intact.
- Ten path segments remain visible; omitted descendants set `truncated`.
- Path/tree depth and truncation semantics align; existing reader caps remain distinct (500 versus 2,000).

Both changed PHP files pass syntax checks. Runtime verification was blocked: all eight targeted PHPUnit cases errored during Mockery temporary-file setup under the read-only sandbox, before assertions ran.

No edits, GitHub writes, workers, or merges.
