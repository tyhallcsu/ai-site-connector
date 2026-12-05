# WordPress integration tests

`tests/runtime-smoke.sh` creates a disposable WordPress site and runs every
`test-*.php` case through `run.php`. The existing CI runtime and compatibility
jobs include these tests, including WordPress 5.6 with PHP 7.4.

To repeat only the large-library case in an already prepared **disposable**
runtime-smoke site:

```sh
ASC_IT_FILTER='large library:' wp eval-file \
  wp-content/plugins/ai-site-connector/tests/integration/run.php --user=admin
```

`test-large-library-performance.php` seeds 10,000 posts in a temporary visible
post type and 10,000 unattached JPEG records. Each post has a distinct featured
image, and each attachment has file, dimensions, and alt metadata. No media files
are created. Batches of 250 posts / 1,000 metadata rows keep setup inexpensive;
cleanup removes only the uniquely marked fixture's rows, even after partial
setup failure, and restores the timestamp and screen context.

The case exercises the real REST inventory and media-audit routes, backed by
the same services as MCP and WP-CLI. It flushes object caches before each measured
request and checks exact item IDs, thumbnail mappings, totals, and cursors at
10- and 500-item limits, including pages after 9,000 and 9,500 records. Setup,
cache flushing, and cleanup are outside the measurement.

Each request permits at most 25 SQL queries and three metadata reads. A 500-item
or deep page may use at most five more queries than the 10-item page. Counts
are printed in CI; these allowances accommodate supported WordPress versions
while detecting per-item queries. Removing thumbnail cache priming (PERF-11)
violates these budgets. Reintroducing frontend schema probes (PERF-01) fails the
zero-schema-query assertion. Removing timestamp throttling (PERF-02) fails the
zero-write assertion; an expired timestamp must still produce exactly one write
before subsequent requests return to zero writes.

This is a deterministic SQL regression test, not a wall-clock benchmark.
It does not measure file hashing or attached-media parent permission queries.
Unattached media intentionally isolates attachment metadata reads. Query counts
come from `wpdb::num_queries` and a scoped `query` filter, without retaining SQL
via `SAVEQUERIES`.
