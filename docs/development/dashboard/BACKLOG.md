# AI Site Connector backlog (round 2, after v0.15.0)

Generated from `progress.json`. ⭐ = top 100 open items by score (severity + 6×value − effort). Effort: S <1h · M half-day · L multi-day. Round-1 items already shipped in v0.15.0 are listed at the end.

## 🚨 Ranks 1-25

| # | ⭐ | ID | Item | Type | Sev | Effort | Status |
|---:|---|---|---|---|---|---|---|
| 1 | ⭐ | FEAT-07 | wp_list_posts: add fields/compact mode (id,title,status,link,modified) | ⚡ | 🟠 P1 | S | running |
| 2 | ⭐ | OPS-02 | Add 'Update URI' header to GitHub build (strip it in --wporg build) | 🧩 | 🟠 P1 | S | running |
| 3 | ⭐ | OPS-05 | Run Plugin Check on the --wporg build and make it blocking with a baseline | 📦 | 🟠 P1 | S | running |
| 4 | ⭐ | FEAT-02 | Scheduled publishing: accept status=future + date_gmt in wp_update_content | ✨ | 🟠 P1 | M | running |
| 5 | ⭐ | FEAT-04 | Attachment metadata update tool (alt/caption/title on existing media, dry-run) | ✨ | 🟠 P1 | M | running |
| 6 | ⭐ | OPS-01 | Sign release ZIPs (Ed25519 key pinned in plugin or GitHub attestations); verify in updater | 🔒 | 🟠 P1 | M | running |
| 7 | ⭐ | OPS-03 | Post-update health check with automatic rollback for in-plugin 'Update now' | ✨ | 🟠 P1 | M | running |
| 8 | ⭐ | SEC2-01 | Kill switch and read-only mode don't stop AI App Passwords on /wp/v2 or XML-RPC | 🔒 | 🟠 P1 | M | running |
| 9 | ⭐ | FEAT-01 | Wire or hide the dead update_options / destructive_operations permission toggles | 🐛 | 🟠 P1 | S | running |
| 10 | ⭐ | FEAT-19 | Per-tool usage metrics for MCP (by tool name, not just /mcp route) | ✨ | 🟠 P1 | S | running |
| 11 | ⭐ | OPS-04 | Out-of-band rollback path when the plugin itself is fatal/paused | 📝 | 🟠 P1 | S | running |
| 12 | ⭐ | QAL-01 | Export .htaccess uses unguarded 'Header set' (500 without mod_headers) | 🐛 | 🟠 P1 | S | running |
| 13 | ⭐ | QAL-02 | WP-CLI JSON output via WP_CLI::log is swallowed by --quiet | 🐛 | 🟠 P1 | S | running |
| 14 | ⭐ | SEC2-03 | Repo-sync exports are publicly fetchable from uploads with guessable names | 🔒 | 🟠 P1 | M | running |
| 15 | ⭐ | FEAT-06 | Site-wide search-replace with mandatory dry-run, per-post diff and snapshots | ✨ | 🟠 P1 | L | running |
| 16 | ⭐ | FEAT-08 | wp_list_posts filters: categories, tags, author, after/before, orderby, slug | ✨ | 🟡 P2 | S | running |
| 17 | ⭐ | FEAT-09 | wp_resolve_url tool: permalink/slug → post ID, type and edit status | ✨ | 🟡 P2 | S | running |
| 18 | ⭐ | FEAT-10 | Return draft preview links from create/update (get_preview_post_link) | ✨ | 🟡 P2 | S | running |
| 19 | ⭐ | OPS-06 | Protect and clean up wp-content/upgrade-backups/ai-site-connector | 🔒 | 🟡 P2 | S | running |
| 20 | ⭐ | OPS-07 | Cache rest_reachable() and treat 401/403/WAF challenges as not reachable | ⚡ | 🟡 P2 | S | running |
| 21 | ⭐ | OPS-09 | Add PHP 8.5 to lint, PHPUnit and a WP 7.x runtime row | 🧩 | 🟡 P2 | S | running |
| 22 | ⭐ | OPS-12 | Cron health: report overdue plugin events, not just next prune time | ✨ | 🟡 P2 | S | running |
| 23 | ⭐ | OPS-15 | Post-publish verification job: download assets, check sha256, rebuild tag, compare | 📦 | 🟡 P2 | S | running |
| 24 | ⭐ | QAL-03 | MCP tool errors drop WP_Error data (param/params/reason) from REST routes | 🛠️ | 🟡 P2 | S | running |
| 25 | ⭐ | QAL-05 | Consolidate 8 copy-pasted flash-transient writers onto Admin_Page::flash_public | 🛠️ | 🟡 P2 | S | running |

## 🔥 Ranks 26-50

| # | ⭐ | ID | Item | Type | Sev | Effort | Status |
|---:|---|---|---|---|---|---|---|
| 26 | ⭐ | SEC2-04 | URL guard pinning silently off on non-cURL transport or HTTP proxy | 🔒 | 🟡 P2 | S | running |
| 27 | ⭐ | SEC2-05 | Escape Slack/Discord webhook text (mentions, links) from audit rows | 🔒 | 🟡 P2 | S | running |
| 28 | ⭐ | SEC2-06 | Webhook secret is mangled by sanitize_text_field on save | 🐛 | 🟡 P2 | S | running |
| 29 | ⭐ | FEAT-03 | Safe trash/restore tool gated on destructive_operations with snapshot + untrash | ✨ | 🟡 P2 | M | running |
| 30 | ⭐ | FEAT-05 | Bulk alt-text workflow: return image URL+context per missing_alt item for vision models | ✨ | 🟡 P2 | M | running |
| 31 | ⭐ | FEAT-11 | Declare MCP resources capability: site manifest, page export, media manifest | ✨ | 🟡 P2 | M | running |
| 32 | ⭐ | FEAT-14 | Allowlisted post-meta read/write in wp_update_content (registered show_in_rest meta) | ✨ | 🟡 P2 | M | running |
| 33 | ⭐ | FEAT-23 | Idempotency-Key for write tools (create_post, sideload) to survive client retries | ✨ | 🟡 P2 | M | running |
| 34 | ⭐ | FEAT-24 | Inline image upload for MCP (base64 content block) when no public URL exists | ✨ | 🟡 P2 | M | running |
| 35 | ⭐ | OPS-08 | Media audit flags all offloaded media (S3/WP Offload/LargeFS) as missing_file | 🧩 | 🟡 P2 | M | running |
| 36 | ⭐ | OPS-11 | WordPress Site Health integration (debug_information + site_status_tests) | ✨ | 🟡 P2 | M | running |
| 37 | ⭐ | OPS-13 | Updater rollout control: delay/soak window and version pin constant | ✨ | 🟡 P2 | M | running |
| 38 | ⭐ | QAL-12 | Add tests for Audit_Digest (zero coverage today) | 🧪 | 🟡 P2 | M | running |
| 39 | ⭐ | FEAT-13 | Expose export_page_content / media_manifest / site_manifest as MCP tools | ✨ | 🟡 P2 | S | running |
| 40 | ⭐ | FEAT-21 | wp_audit_log read tool (admin, filterable by tool/actor/since) | ✨ | 🟡 P2 | S | running |
| 41 | ⭐ | OPS-10 | Add a MariaDB row (10.6/11.x) to runtime/compat CI | 🧩 | 🟡 P2 | S | running |
| 42 | ⭐ | OPS-16 | Serialize Audit_Log::install_table on version bump (lock option) | ⚡ | 🟡 P2 | S | running |
| 43 | ⭐ | OPS-23 | WP.org variant: drop load_plugin_textdomain, scripts/*.sh, dev docs; variant readme | 📦 | 🟡 P2 | S | running |
| 44 | ⭐ | QAL-04 | Admin 'Export to disk' silently writes only the first 1000 media items | 🐛 | 🟡 P2 | S | running |
| 45 | ⭐ | QAL-08 | Shared paging_args() for limit/offset/after_id REST schemas; add bounds | 🛠️ | 🟡 P2 | S | running |
| 46 | ⭐ | QAL-16 | SECURITY_MODEL.md still says WP_DEBUG permits minting over HTTP | 📝 | 🟡 P2 | S | running |
| 47 | ⭐ | QAL-23 | Pin wp-cli phar in runtime/compat/multisite/zip jobs (only the POT step is pinned) | 📦 | 🟡 P2 | S | running |
| 48 | ⭐ | SEC2-07 | 'Send test webhook' never delivers with the default event filter | 🐛 | 🟡 P2 | S | running |
| 49 | ⭐ | SEC2-09 | WP_TRUSTED_PROXIES=true lets direct-to-origin clients spoof the IP allowlist | 🔒 | 🟡 P2 | S | running |
| 50 | ⭐ | SEC2-11 | Snapshot GET_LOCK breaks content updates on SQLite/Playground; 0s timeout | 🧩 | 🟡 P2 | S | running |

## 👍 Ranks 51-75

| # | ⭐ | ID | Item | Type | Sev | Effort | Status |
|---:|---|---|---|---|---|---|---|
| 51 | ⭐ | COMPAT-06 | Multisite: run activation per site and handle wp_initialize_site | 🧩 | 🟡 P2 | M | running |
| 52 | ⭐ | FEAT-15 | SEO: add focus_keyword and Twitter fields; support AIOSEO v4 table writes | ✨ | 🟡 P2 | M | running |
| 53 | ⭐ | OPS-14 | Release 'yank' procedure + updater honours a withdrawn/min-safe marker | 📦 | 🟡 P2 | M | running |
| 54 | ⭐ | QA-15 | Tests for Usage_Tracker sampling, buffer flush and rollup | 🧪 | 🟡 P2 | M | running |
| 55 | ⭐ | QAL-09 | Normalize and document REST error codes (asc_ vs ai_site_connector_ vs bare) | 🛠️ | 🟡 P2 | M | running |
| 56 | ⭐ | QAL-18 | Test: every plugin route appears in OpenAPI, README table and route docblock | 🧪 | 🟡 P2 | M | running |
| 57 | ⭐ | QAL-19 | Raise PHPStan to level 6 for new/small classes (per-path level or bleedingEdge) | 🛠️ | 🟡 P2 | M | running |
| 58 | ⭐ | QAL-29 | Static test: every admin_post_* handler checks capability and nonce first | 🧪 | 🟡 P2 | M | running |
| 59 | ⭐ | SEC-11 | Don't store plaintext pack in DB; store encrypted or re-derive | 🔒 | 🟡 P2 | M | running |
| 60 | ⭐ | SEC-18 | Rate-limit / dedupe denial audit rows and per-row webhook cron events | 🔒 | 🟡 P2 | M | running |
| 61 | ⭐ | SEC-19 | Add per-credential rate limiting for REST/MCP | ✨ | 🟡 P2 | M | running |
| 62 | ⭐ | SEC-24 | Scoped MCP-only passwords break: inner rest_do_request hits scope gate | 🐛 | 🟡 P2 | M | running |
| 63 | ⭐ | SEC-28 | Multisite uninstall: iterate sites for tables/options/roles | 🐛 | 🟡 P2 | M | running |
| 64 | ⭐ | SEC2-08 | Webhook queue read-modify-write races drop security alerts | 🐛 | 🟡 P2 | M | running |
| 65 | ⭐ | SEC2-25 | Test: pin is applied through real Requests/cURL, fails closed otherwise | 🧪 | 🟡 P2 | M | running |
| 66 | ⭐ | UX-19 | Plaintext app password stored in a DB transient for the flash round-trip | 🔒 | 🟡 P2 | M | running |
| 67 | ⭐ | UX-26 | 11 nav tabs with no grouping; nav lacks aria-current | 🎨 | 🟡 P2 | M | running |
| 68 | ⭐ | API-29 | MCP auth: WWW-Authenticate + OAuth protected-resource metadata for remote connectors | 🧩 | 🟡 P2 | L | running |
| 69 | ⭐ | FEAT-17 | Redirect create/delete for Redirection & Rank Math (dry-run, admin-only) | ✨ | 🟡 P2 | L | running |
| 70 | ⭐ | FEAT-26 | Integrate with WordPress Abilities API / official MCP adapter when present | 🧩 | 🟡 P2 | L | running |
| 71 | ⭐ | TEST-01 | Add large-library perf fixtures (10k posts/attachments) with query-count asserts | 🧪 | 🟡 P2 | L | running |
| 72 | ⭐ | API-28 | Streamable HTTP: GET/DELETE /mcp should return 405, validate Origin | 🧩 | ⚪ P3 | S | running |
| 73 | ⭐ | API-31 | MCP audit: log denied and isError tool calls, not just successes | 🔒 | ⚪ P3 | S | running |
| 74 | ⭐ | API-32 | REST /posts and /pages: add pagination, post_type, totals | ✨ | ⚪ P3 | S | running |
| 75 | ⭐ | API-35 | Richer initialize instructions (site name, read-only mode, safe-write flow) | 🎨 | ⚪ P3 | S | running |

## 📌 Ranks 76-100

| # | ⭐ | ID | Item | Type | Sev | Effort | Status |
|---:|---|---|---|---|---|---|---|
| 76 | ⭐ | FEAT-18 | Auto-suggest a redirect when wp_update_content changes a published slug | ✨ | ⚪ P3 | S | running |
| 77 | ⭐ | FEAT-20 | Record latency and response status per call in usage/audit | ✨ | ⚪ P3 | S | running |
| 78 | ⭐ | OPS-17 | Redirect listing: keyset pagination and explicit columns instead of SELECT * OFFSET | ⚡ | ⚪ P3 | S | running |
| 79 | ⭐ | OPS-19 | Bound synchronous GitHub calls inside pre_set_site_transient_update_plugins | ⚡ | ⚪ P3 | S | running |
| 80 | ⭐ | OPS-21 | Pre-backup disk-space check and size-aware retention | ⚙️ | ⚪ P3 | S | running |
| 81 | ⭐ | OPS-24 | dev-site: ASC_DEV_PHP/ASC_DEV_WP and MariaDB options | 🛠️ | ⚪ P3 | S | running |
| 82 | ⭐ | OPS-25 | HOSTING_LIMITS: per-host playbook (SiteGround SG Security, Cloudflare WAF/Bot Fight, WPE, Kinsta) | 📝 | ⚪ P3 | S | running |
| 83 | ⭐ | QA-18 | Tests for Cache purge (Cloudflare call shape, admin handler nonce/cap) | 🧪 | ⚪ P3 | S | running |
| 84 | ⭐ | QA-20 | Generate package-smoke required-file list from includes/ instead of hardcoding | 📦 | ⚪ P3 | S | running |
| 85 | ⭐ | QA-21 | CI check: every require_once include in main file exists and every includes/*.php is required | 🧪 | ⚪ P3 | S | running |
| 86 | ⭐ | QA-22 | Updater prerelease channel: pick highest version, skip drafts | 🐛 | ⚪ P3 | S | running |
| 87 | ⭐ | QA-23 | Updater: restrict zip_url host to github.com/objects.githubusercontent.com | 🔒 | ⚪ P3 | S | running |
| 88 | ⭐ | QA-27 | Release workflow: wait/poll for in-progress CI checks before failing | 📦 | ⚪ P3 | S | running |
| 89 | ⭐ | QA-28 | Pin GitHub Actions to SHAs and add dependabot for actions + composer | 🔒 | ⚪ P3 | S | running |
| 90 | ⭐ | QA-34 | zip-upgrade-smoke: also run integration suite and mcp-self-test after upgrade | 🧪 | ⚪ P3 | S | running |
| 91 | ⭐ | QAL-06 | Replace 12 hand-built tools.php?page=…&tab= URLs with Admin_Page::tab_url | 🛠️ | ⚪ P3 | S | running |
| 92 | ⭐ | QAL-07 | Extract shared list_arg()/invalid() param helpers into one class/trait | 🛠️ | ⚪ P3 | S | running |
| 93 | ⭐ | QAL-22 | Extend check-version.sh to Requires at least/PHP parity across all configs | 📦 | ⚪ P3 | S | running |
| 94 | ⭐ | QAL-24 | Cache composer deps and the WP core download across the CI matrix | ⚡ | ⚪ P3 | S | running |
| 95 | ⭐ | QAL-28 | CONTRIBUTING.md: test layers and how to write an asc_it() integration case | 📝 | ⚪ P3 | S | running |
| 96 | ⭐ | SEC-26 | Mask webhook secret in admin form; keep on blank submit | 🔒 | ⚪ P3 | S | running |
| 97 | ⭐ | SEC-30 | Record App Password uuid on every audit row | ✨ | ⚪ P3 | S | running |
| 98 | ⭐ | SEC2-12 | recent-changes accepts any post_types, including internal types | 🔒 | ⚪ P3 | S | running |
| 99 | ⭐ | UX-14 | Onboarding step 1 can never complete on local HTTP dev sites | 🎨 | ⚪ P3 | S | running |
| 100 | ⭐ | UX-22 | Times shown in UTC raw format instead of site timezone | 🎨 | ⚪ P3 | S | running |

## 💤 Not starred (roadmap)

| # | ⭐ | ID | Item | Type | Sev | Effort | Status |
|---:|---|---|---|---|---|---|---|
| 101 |  | UX-34 | Docs tab: hardcoded English links to GitHub main; add in-app quick-start per client | 📝 | ⚪ P3 | S | proposed |
| 102 |  | PERF-14 | Export bundle runs every section synchronously in one HTTP request | ⚡ | 🟡 P2 | L | proposed |
| 103 |  | QA-11 | Expand phpcs ruleset to WordPress-Extra (or WordPress-Core) incrementally | 🛠️ | 🟡 P2 | L | proposed |
| 104 |  | QA-17 | Unit/integration tests for WP-CLI commands (1.3k lines) | 🧪 | 🟡 P2 | L | proposed |
| 105 |  | QAL-10 | Split class-rest-controller.php (2464 lines) into route-group controllers | 🛠️ | 🟡 P2 | L | proposed |
| 106 |  | QAL-11 | Split class-admin-page.php (2731 lines) into per-tab renderers + handlers | 🛠️ | 🟡 P2 | L | proposed |
| 107 |  | API-23 | WP-CLI: cache purge, media sideload, recent-changes, site-report commands | ✨ | ⚪ P3 | M | proposed |
| 108 |  | API-25 | New read tools: navigation menus, revisions, block tree (parse_blocks) | ✨ | ⚪ P3 | M | proposed |
| 109 |  | API-30 | wp_create_post: validate status and support excerpt/terms/featured image | ✨ | ⚪ P3 | M | proposed |
| 110 |  | FEAT-12 | MCP prompts: 'SEO audit', 'fix broken links', 'safe content edit' templates | ✨ | ⚪ P3 | M | proposed |
| 111 |  | FEAT-16 | Safe noindex writes via per-plugin robots encoders | ✨ | ⚪ P3 | M | proposed |
| 112 |  | FEAT-22 | Content-change webhook events (post published/updated/rolled back by AI) | ✨ | ⚪ P3 | M | proposed |
| 113 |  | QA-19 | Tests for Onboarding, User_Manager, App_Password_Resolver, API_Explorer | 🧪 | ⚪ P3 | M | proposed |
| 114 |  | QA-30 | Add PHPUnit coverage report (pcov) and per-class coverage floor | 🧪 | ⚪ P3 | M | proposed |
| 115 |  | QA-36 | Document and script a one-command local CI (gates parity) | 📝 | ⚪ P3 | M | proposed |
| 116 |  | UX-24 | Inline scripts and onclick/confirm handlers; move them into admin.js | 🛠️ | ⚪ P3 | M | proposed |
| 117 |  | UX-36 | Automated a11y check (axe/pa11y) on each admin tab in CI | 🧪 | ⚪ P3 | M | proposed |
| 118 |  | API-16 | OpenAPI: describe /mcp JSON-RPC body and copy minimum/maximum/pattern | 📝 | ⚪ P3 | S | proposed |
| 119 |  | API-34 | Discovery: conflicting cache headers; advertise MCP protocol + capabilities URL | 📝 | ⚪ P3 | S | proposed |
| 120 |  | API-38 | Docs: generated REST↔MCP↔CLI parity matrix in FEATURES.md | 📝 | ⚪ P3 | S | proposed |
| 121 |  | COMPAT-08 | Uninstall loops get_users() over all users to clear flash transients | ⚡ | ⚪ P3 | S | proposed |
| 122 |  | COMPAT-09 | Uninstall wipe misses usage/expiry user_meta and per-password extras | 🐛 | ⚪ P3 | S | proposed |
| 123 |  | COMPAT-10 | Add an explicit WP 7.1 CI row to match 'Tested up to: 7.1' | 🧩 | ⚪ P3 | S | proposed |
| 124 |  | OPS-18 | Clear orphaned update_check cron + remote_release transient when updater file is absent | 🐛 | ⚪ P3 | S | proposed |
| 125 |  | OPS-20 | Replace in-request wp_update_plugins() in handle_run_update | ⚡ | ⚪ P3 | S | proposed |
| 126 |  | OPS-22 | Don't log absolute server paths in backup audit rows / webhooks | 🔒 | ⚪ P3 | S | proposed |
| 127 |  | PERF-13 | Link scanner: resolve() rebuilds uploads/home/post-type data for every link | ⚡ | ⚪ P3 | S | proposed |
| 128 |  | QA-24 | Updater: handle 429 and secondary rate limits; honor Retry-After for error TTL | 🐛 | ⚪ P3 | S | proposed |
| 129 |  | QA-25 | Fix multibyte truncation and translator comment in updater messages | 🐛 | ⚪ P3 | S | proposed |
| 130 |  | QA-26 | Stale defaults in build_plugin_info (tested '6.5') | 🐛 | ⚪ P3 | S | proposed |
| 131 |  | QA-29 | Add composer audit + npm audit step for examples/mcp-server | 🔒 | ⚪ P3 | S | proposed |
| 132 |  | QA-31 | Sync PHPUnit bootstrap AI_SITE_CONNECTOR_VERSION with plugin header | 🧪 | ⚪ P3 | S | proposed |
| 133 |  | QA-32 | Integration test for updater source_selection folder rename | 🧪 | ⚪ P3 | S | proposed |
| 134 |  | QA-33 | Add CI concurrency cancel-in-progress for PR runs | 🛠️ | ⚪ P3 | S | proposed |
| 135 |  | QA-35 | package-smoke: clean up mktemp listing and verify header/constant inside ZIP | 📦 | ⚪ P3 | S | proposed |
| 136 |  | QAL-13 | Audit_Digest: dead weekly-schedule branch (wp_get_schedules() never empty) | 🐛 | ⚪ P3 | S | proposed |
| 137 |  | QAL-14 | Digest log message: translator comment lists 3 placeholders, string has 4 | 🐛 | ⚪ P3 | S | proposed |
| 138 |  | QAL-15 | Digest silently truncates to 1000 events; From header spoofs admin_email | 🐛 | ⚪ P3 | S | proposed |
| 139 |  | QAL-17 | REST controller header docblock lists ~half of the registered routes | 📝 | ⚪ P3 | S | proposed |
| 140 |  | QAL-20 | Fix the undefined $data path in handle_export_write and drop its baseline entry | 🐛 | ⚪ P3 | S | proposed |
| 141 |  | QAL-25 | Deactivation leaves the webhook drain cron event scheduled | 🐛 | ⚪ P3 | S | proposed |
| 142 |  | QAL-26 | Export bundle 400 messages are untranslated, unlike sibling endpoints | 🎨 | ⚪ P3 | S | proposed |
| 143 |  | QAL-27 | Stale TESTING_CHECKLIST ("All four tabs") and README doc library gaps | 📝 | ⚪ P3 | S | proposed |
| 144 |  | SEC-12 | Make pack-token consume atomic (delete-then-check) | 🔒 | ⚪ P3 | S | proposed |
| 145 |  | SEC-21 | Limit admin_email in /site-info to manage_options | 🔒 | ⚪ P3 | S | proposed |
| 146 |  | SEC-27 | Add timestamp + nonce to webhook HMAC to prevent replay | 🔒 | ⚪ P3 | S | proposed |
| 147 |  | SEC-29 | Don't store raw IP in audit log by default | 🔒 | ⚪ P3 | S | proposed |
| 148 |  | SEC-32 | Document threat model gaps in SECURITY_MODEL.md | 📝 | ⚪ P3 | S | proposed |
| 149 |  | SEC2-13 | Webhook delivery: cap response size and resolve DNS once per batch | 🔒 | ⚪ P3 | S | proposed |
| 150 |  | SEC2-14 | URL guard: unwrap 6to4/Teredo/local-NAT64 and block 2001:db8::/32 | 🔒 | ⚪ P3 | S | proposed |
| 151 |  | SEC2-15 | Updater: reject dot-segments and encoded chars in release URLs | 🔒 | ⚪ P3 | S | proposed |
| 152 |  | SEC2-16 | MCP leaks raw Exception messages to clients and webhooks | 🔒 | ⚪ P3 | S | proposed |
| 153 |  | SEC2-17 | Add cooldown to cache purge (Cloudflare purge_everything per call) | 🔒 | ⚪ P3 | S | proposed |
| 154 |  | SEC2-18 | IPv4 allowlist never matches IPv4-mapped REMOTE_ADDR (::ffff:a.b.c.d) | 🐛 | ⚪ P3 | S | proposed |
| 155 |  | SEC2-20 | Uninstall leaves export JSON files in uploads | 🔒 | ⚪ P3 | S | proposed |
| 156 |  | SEC2-26 | Tests: webhook Slack/Discord/Datadog payload shape and escaping | 🧪 | ⚪ P3 | S | proposed |
| 157 |  | SEC2-27 | Tests: taxonomy/term access control and recent-changes post_type limits | 🧪 | ⚪ P3 | S | proposed |
| 158 |  | UX-15 | Onboarding markers ✓/○ convey status only by glyph and colour | 🎨 | ⚪ P3 | S | proposed |
| 159 |  | UX-20 | Flash notices are not dismissible and lose the 'warning' type | 🎨 | ⚪ P3 | S | proposed |
| 160 |  | UX-25 | Inline style attributes throughout; move them to admin.css | 🛠️ | ⚪ P3 | S | proposed |
| 161 |  | UX-27 | Unknown ?tab= silently falls back to Overview; ?tab=onboarding works after completion | 🐛 | ⚪ P3 | S | proposed |
| 162 |  | UX-29 | API Explorer route description is the first argument's description, not the route's | 🎨 | ⚪ P3 | S | proposed |
| 163 |  | UX-30 | Snippet quoting breaks for usernames containing ' or " | 🐛 | ⚪ P3 | S | proposed |
| 164 |  | UX-32 | Wizard: no live username availability check; email required with no hint | 🎨 | ⚪ P3 | S | proposed |
| 165 |  | UX-33 | Webhook events fieldset lacks a legend; format select shows raw slugs | 🎨 | ⚪ P3 | S | proposed |
| 166 |  | API-27 | Comments and users read tools (moderation queue, author list) | ✨ | ⚪ P3 | M | proposed |
| 167 |  | DIST-06 | Add Upgrade Notice, Screenshots and Domain Path/i18n assets | 📦 | ⚪ P3 | M | proposed |
| 168 |  | DOCS-01 | Refresh or retire docs/FEATURES.md (describes v0.2.0) | 📝 | ⚪ P3 | M | proposed |
| 169 |  | FEAT-29 | Reusable blocks / patterns (wp_block) and FSE template parts read tool | ✨ | ⚪ P3 | M | proposed |
| 170 |  | FEAT-30 | Declare tools.listChanged and notify when permissions/read-only toggle | ✨ | ⚪ P3 | M | proposed |
| 171 |  | SEC-25 | Per-action nonces instead of one shared NONCE_ACTION | 🔒 | ⚪ P3 | M | proposed |
| 172 |  | SEC2-19 | Stuck recovery snapshots can fill the 100 quota; add discard + warning | 🎨 | ⚪ P3 | M | proposed |
| 173 |  | API-26 | Optional ACF + WooCommerce read tools (fields, products) when plugins active | ✨ | ⚪ P3 | L | proposed |
| 174 |  | API-33 | Dead/inconsistent disabled branch in handle_tool_call returns HTTP 503 | 🐛 | ⚪ P3 | S | proposed |
| 175 |  | API-36 | Snapshots route: declare id arg as integer for schema/OpenAPI | 📝 | ⚪ P3 | S | proposed |
| 176 |  | DX-01 | Remove untracked root duplicates of docs/development prompt files | 🛠️ | ⚪ P3 | S | proposed |
| 177 |  | FEAT-25 | Batch content updates: apply N reviewed dry-runs in one call with all-or-report | ✨ | ⚪ P3 | L | proposed |
| 178 |  | FEAT-27 | Multisite: network-level tool to list sites and target a blog_id | ✨ | ⚪ P3 | L | proposed |
| 179 |  | FEAT-28 | Block-level edit op: replace/insert a single block by path instead of full content | ✨ | ⚪ P3 | L | proposed |
| 180 |  | QAL-21 | tests/phpstan/README baseline count stale (says 107; file has 106) | 📝 | ⚪ P3 | S | proposed |
| 181 |  | SEC2-21 | Unschedule the webhook drain event on deactivation | 🐛 | ⚪ P3 | S | proposed |
| 182 |  | SEC2-22 | Cache purge: wrap WP Rocket call like other adapters | 🐛 | ⚪ P3 | S | proposed |
| 183 |  | SEC2-23 | Taxonomy error message enumerates admin-only taxonomy names | 🔒 | ⚪ P3 | S | proposed |
| 184 |  | SEC2-24 | API Explorer allowlist prefix lacks a path boundary | 🔒 | ⚪ P3 | S | proposed |

## ✅ Shipped in v0.15.0 (round 1)

API-01, API-02, API-03, API-04, API-05, API-06, API-07, API-08, API-09, API-10, API-11, API-12, API-13, API-14, API-15, API-17, API-18, API-19, API-20, API-21, API-22, API-24, API-37, COMPAT-01, COMPAT-02, COMPAT-03, COMPAT-04, COMPAT-05, COMPAT-07, COMPAT-11, DIST-01, DIST-02, DIST-03, DIST-04, DIST-05, DOCS-02, PERF-01, PERF-02, PERF-03, PERF-04, PERF-05, PERF-06, PERF-07, PERF-08, PERF-09, PERF-10, PERF-11, PERF-12, QA-01, QA-02, QA-03, QA-04, QA-05, QA-06, QA-07, QA-08, QA-09, QA-10, QA-12, QA-13, QA-14, QA-16, SEC-01, SEC-02, SEC-03, SEC-04, SEC-05, SEC-06, SEC-07, SEC-08, SEC-09, SEC-10, SEC-14, SEC-15, SEC-16, SEC-17, SEC-22, SEC-23, SEC-31, UX-01, UX-02, UX-03, UX-04, UX-05, UX-06, UX-07, UX-08, UX-09, UX-10, UX-11, UX-12, UX-13, UX-16, UX-17, UX-18, UX-21, UX-23, UX-28, UX-31, UX-35
