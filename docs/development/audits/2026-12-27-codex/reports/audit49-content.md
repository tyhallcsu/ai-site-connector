Found **one actionable defect** at `56cf8b3`.

**P3 — Block outlines report complete results when the depth limit omits descendants.**

In [class-block-edit.php:396](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/includes/class-block-edit.php#L396), `walk()` returns `true` at `MAX_DEPTH`, even when the block has children. `outline()` therefore leaves `truncated=false`.

- **Safe synthetic reproduction executed:** Passed a parsed tree containing ten nested groups and one paragraph to the production outline handler, with in-memory WordPress stubs. Actual nodes: **11**; returned count: **10**; `truncated`: **false**. The last returned row still reports `inner_blocks=1`.
- **Impact:** REST block outlines, MCP `wp_list_blocks`, and CLI `list-blocks` falsely indicate completeness. The corresponding MCP tree view correctly reports `truncated=true` for the same tree and depth.
- **Suggested fix:** Track depth omissions separately from the traversal’s stop signal, preserving traversal of later siblings.
- **Suggested tests:** Extend [test-mcp-block-paths.php](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/tests/phpunit/test-mcp-block-paths.php) with 10-level and 11-level trees. Assert truncation only when descendants are omitted, agreement between readers, and inclusion of later top-level siblings.

Inspected the requested service implementations, shared adapters, relevant tests, local backlog, and Git history. No matching resolved finding appeared in that history; live GitHub issue status was not checked. No second defect met the evidence threshold.

Validation used the isolated synthetic check, not a full WordPress integration run. No edits, GitHub writes, agents, merges, or customer-site requests were performed.
