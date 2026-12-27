**The exact first failure is a database immutability assertion; the log does not establish who deleted the rows.** It provides no evidence of an infrastructure outage or a PR594 product regression. A test isolation race remains plausible but unproven.

- The job checked out **8535ab429edef7d0b02bcb922cb98195956fbecc** and successfully installed WordPress **5.6** with PHP **7.4.33**, activated the plugin, and completed the preceding runtime checks.
- At **06:35:40.141984 UTC**, the FEAT-09 `wp_resolve_url` case failed at [test-mcp-read-tools.php:158](https://github.com/tyhallcsu/ai-site-connector/blob/8535ab429edef7d0b02bcb922cb98195956fbecc/tests/integration/test-mcp-read-tools.php#L158). Every preceding resolver behavior assertion in that case passed.
- Only the **postmeta** fingerprint changed: `4:7613640961` → `2:2404293529`. Posts, term relationships, and tracked options remained identical. The [fingerprint implementation](https://github.com/tyhallcsu/ai-site-connector/blob/8535ab429edef7d0b02bcb922cb98195956fbecc/tests/integration/bootstrap.php#L52) records aggregates, so it cannot identify the missing rows or deleting process.
- The suite finished **501 passed, 1 failed**. “Runtime smoke failed at line 15” is the WP-CLI wrapper propagating that failure, not another root cause. See [failed-job log excerpt, original line 828](../tests/ci-incident-excerpt.txt).

There is concrete evidence of concurrent activity: the server log records **`POST /wp-cron.php` running during 06:35:39–06:35:40**, overlapping the failing case. The harness disables automatic updates but leaves cron enabled. That supports investigating test isolation; it does **not** prove cron deleted those two rows. PR594 changes only block outline traversal and its PHPUnit tests, not the resolver, fingerprint, or runtime harness. The earlier passes are reassuring but do not resolve this attribution gap.

**Next step:** reproduce the full WP5.6/PHP7.4 runtime job on this exact commit in a disposable environment, capturing row-level postmeta changes and their originating process/query around this case, including cron. Preserve the immutability assertion and CI gate. A green rerun alone would not explain this failure.

No files modified, authentication attempted, or remote actions taken.
