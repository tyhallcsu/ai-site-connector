Found **two verified functional defects** at pre-fix SHA `a8c4fa8ef1efe6bb7e2c5dd662679dce9abea97b`. Neither duplicates the prior content-review ledger or round 49 findings.

1. **P2 — Restoring an expired schedule publishes content despite previewing `future`.**

   **Location:** [class-content-trash.php:135](https://github.com/tyhallcsu/ai-site-connector/blob/a8c4fa8ef1efe6bb7e2c5dd662679dce9abea97b/includes/class-content-trash.php#L135), with the write at line 148.

   **Public trigger:** `POST /ai-site-connector/v1/content/trash` or MCP `wp_trash_content`, with `action=restore`, for a post trashed while scheduled whose publication date has since passed.

   **Reproduction:** An in-memory trashed post had `_wp_trash_meta_status=future` and `post_date_gmt=2001-01-01 00:00:00`. Calling the production REST adapter first with `dry_run=true`, then `false`, returned:
   
   - Preview: `status_after=future`; no mutation.
   - Apply: `applied=true`, `reason=ok`, actual `status=publish`, but `status_after=future`.

   **Expected:** Refuse the expired schedule consistently before writing, as schedule rollback already does. **Actual:** Content becomes public despite the preview promising a scheduled state. WordPress normalizes expired `future` dates to `publish`. [Core implementation](https://raw.githubusercontent.com/WordPress/WordPress/6.7/wp-includes/post.php)

   **Missing test:** Expired scheduled-post restoration in `tests/integration/test-content-trash.php`; a still-future control passed the synthetic check.

   **Minimal correction:** Validate the retained date before preview and apply; return a consistent schedule error when WordPress cannot preserve `future`.

2. **P2 — A failed restore destroys the metadata needed for a correct retry.**

   **Location:** [class-content-trash.php:148](https://github.com/tyhallcsu/ai-site-connector/blob/a8c4fa8ef1efe6bb7e2c5dd662679dce9abea97b/includes/class-content-trash.php#L148), failure handling at lines 152–154.

   **Public trigger:** The same restore endpoint/tool when the underlying post update fails.

   **Reproduction:** Start with a trashed formerly published post and its two trash metadata keys. Inject one `wp_update_post()` failure, then retry:
   
   - First call: `write_failed`, `applied=false`; post remains trashed.
   - Both `_wp_trash_meta_status` and `_wp_trash_meta_time` are gone.
   - Retry preview and apply restore it as `draft`, losing its original `publish` state.

   **Expected:** A failed restore preserves recovery information. **Actual:** The service returns failure without repairing metadata that core deletes before attempting the post update. [Core untrash ordering](https://raw.githubusercontent.com/WordPress/WordPress/6.7/wp-includes/post.php)

   **Missing test:** Failed untrash followed by retry, asserting metadata preservation and original-status restoration.

   **Minimal correction:** Capture the recovery metadata before untrashing and restore it if the operation fails while the post remains trashed, protecting against concurrent changes.

Validation used production service/REST code with in-memory stubs matching the cited core behavior; no full WordPress integration run is claimed. REST/MCP delegation was inspected. No edits, GitHub writes, customer operations, commits, merges, or agents were used.
