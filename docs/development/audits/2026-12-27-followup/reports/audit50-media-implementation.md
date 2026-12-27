Implemented the immediate DB-error check in `scan_stat_window()`. It returns a sanitized `asc_scan_query_failed` error with HTTP 500 through the existing abandonment path, preventing false completion.

Added regressions for initial and resumed query failures, scan cleanup, genuine empty-library completion, and export bundle `ok=false` propagation.

Verification:

- Before fix: 4 focused cases, 3 expected failures; empty-library control passed.
- After fix: 4 cases / 21 assertions passed.
- Entire `MediaAuditTest`: 13 tests / 88 assertions passed.
- Changed-file PHP lint, scoped PHPCS with PHP 7.4/WP 5.6 compatibility rules, and `git diff --check` passed.

No translatable strings added; POT unchanged. No full suites, agents, commits, GitHub writes, or deployment. Runtime compatibility was not tested on PHP 7.4/WordPress 5.6.
