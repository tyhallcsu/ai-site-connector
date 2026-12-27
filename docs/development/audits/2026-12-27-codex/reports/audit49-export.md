Audited local HEAD and `origin/main` at `56cf8b3`. One concrete defect found:

- **P2 — Multi-page media audit exports undercount offloaded attachments.** [class-export-bundle.php:249](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/includes/class-export-bundle.php#L249) omits `offloaded` from the counters aggregated across pages. `collect()` retains the first page’s value while merging all items and summing `scanned`.

  **Verified synthetic reproduction:** Invoked the actual `collect()` method in memory with 501 offloaded items across pages of 500 and 1. Result: `items=501`, `scanned=501`, `offloaded=500`, `truncated=false`. Expected `offloaded=501`. No WordPress instance or writes were involved.

  **Fix and test:** Add `offloaded` to the aggregation keys. Extend [test-export-bundle.php](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/tests/integration/test-export-bundle.php) with a multi-page fixture asserting that the exported counter equals the total across pages, including when offloaded items occur only after page one.

No matching closed fix appeared in the local changelog or regression tests. No files, GitHub state, or sites were changed.
