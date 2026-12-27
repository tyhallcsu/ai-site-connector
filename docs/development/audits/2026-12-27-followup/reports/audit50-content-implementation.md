Implemented both restore fixes with targeted changes.

- Expired schedules now return the established `asc_schedule_date` error in dry-run and apply, using rollback’s validator.
- Failed restores preserve missing recovery metadata while the post remains trashed, retain newer metadata, and remove the temporary filter through `finally`.

Before/after evidence: the final focused regressions produced **4 failures before the fix**, then **6 tests / 36 assertions passed** afterward. Combined restore/rollback checks passed **11 tests / 56 assertions**.

Scoped coding standards, PHP 7.4 compatibility, syntax, and whitespace checks passed. No translated strings were added.

Real WordPress integration cases were added for expired/still-future schedules and failed restore/retry, but remain unexecuted: no disposable WordPress runtime was found.

No full suites, commits, GitHub writes, deployments, or agents were used.
