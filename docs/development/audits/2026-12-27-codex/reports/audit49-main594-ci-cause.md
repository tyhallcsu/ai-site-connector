**The evidence supports a `do_pings` cron race deleting publication markers—not trash cleanup.** I reproduced both postmeta fingerprints exactly using the harness’s CRC32 formula:

| Row (`post_id\|meta_key\|meta_value`) | CRC32 |
|---|---:|
| `2\|_wp_page_template\|default` | 1,919,238,253 |
| `3\|_wp_page_template\|default` | 485,055,276 |
| `20636\|_pingme\|1` | 2,748,884,735 |
| `20636\|_encloseme\|1` | 2,460,462,697 |

All four sum to **7,613,640,961**. Removing the last two leaves **2,404,293,529**—the exact logged transition, including count **4 → 2**.

WordPress 5.6’s `_publish_post_hook()` creates `_pingme=1` and `_encloseme=1`, then schedules `do_pings`. Its registered callback chain runs `do_all_pingbacks()` and `do_all_enclosures()`. The locally cached core source confirms those callbacks delete their respective markers before processing them. This explains metadata disappearing while posts remain unchanged. [WP 5.6 publication hook](https://raw.githubusercontent.com/WordPress/WordPress/5.6/wp-includes/post.php), [WP 5.6 cron callbacks](https://raw.githubusercontent.com/WordPress/WordPress/5.6/wp-includes/default-filters.php)

The [failed-job log excerpt](../tests/ci-incident-excerpt.txt) records the fingerprint change during the overlapping cron POST. The resolver case creates a published post immediately before taking its baseline. The preceding performance fixture inserts 20,000 objects, explaining why fixture IDs have reached the 20,000s.

**Trash and fixture findings:**

- `wp_scheduled_delete()` **does** remove `_wp_trash_meta_status` and `_wp_trash_meta_time` when the associated post is missing or no longer trashed—but only for timestamps older than the trash-retention cutoff. [Exact WP 5.6 implementation](https://raw.githubusercontent.com/WordPress/WordPress/5.6/wp-includes/functions.php)
- The earlier trash/restore and link-scanner cases force-delete their fixtures in `finally`. Their trash timestamps are fresh.
- No expired edit-lock fixture was found; `_edit_lock` appears only as a rejected metadata-write input.
- Tests execute sequentially. Cron snapshots/restoration do not isolate the suite from the separate HTTP worker.
- The [harness configuration](https://github.com/tyhallcsu/ai-site-connector/blob/8535ab429edef7d0b02bcb922cb98195956fbecc/tests/runtime-smoke.sh#L159) disables automatic updates but leaves automatic cron enabled.

**Minimal isolation correction:** add `define( 'DISABLE_WP_CRON', true );` to the disposable site’s generated configuration **before starting the HTTP server or making requests**. Keep explicit cron scheduling and callback tests, and retain the full immutability assertion. Setting it only when the integration runner starts could leave an already spawned worker running.

The exact checksum reconstruction and core behavior strongly support this attribution; the log still lacks row-level SQL tracing proving the executing callback. No code or GitHub changes made.
