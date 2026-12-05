# AI Site Connector backlog

Generated from `progress.json` by hand-run script. ⭐ = top 100 by score (severity + 6×value − effort). Effort: S <1h · M half-day · L multi-day.

## 🚨 Tier 1: ranks 1-25

| # | ⭐ | ID | Item | Type | Sev | Effort |
|---:|---|---|---|---|---|---|
| 1 | ⭐ | SEC-01 | Check edit_user on target before mint/rotate/revoke of App Passwords | 🔒 | 🔴 P0 | S |
| 2 | ⭐ | SEC-02 | Sideload SSRF: disable redirects or re-run URL guard on each hop | 🔒 | 🔴 P0 | M |
| 3 | ⭐ | API-01 | GET /posts lists other authors' drafts/private posts to contributors | 🔒 | 🟠 P1 | S |
| 4 | ⭐ | API-02 | MCP: answer notifications (notifications/initialized) with 202 and no body | 🐛 | 🟠 P1 | S |
| 5 | ⭐ | PERF-01 | Stop running SHOW TABLES on every request in Audit_Log::maybe_upgrade | ⚡ | 🟠 P1 | S |
| 6 | ⭐ | PERF-02 | Throttle last_request_at update_option (1 DB write per REST call) | ⚡ | 🟠 P1 | S |
| 7 | ⭐ | QA-02 | Updater: refuse zipball fallback when release has no ZIP asset | 🔒 | 🟠 P1 | S |
| 8 | ⭐ | QA-04 | Webhook delivery: disable redirects or use wp_safe_remote_post after URL guard | 🔒 | 🟠 P1 | S |
| 9 | ⭐ | SEC-04 | Enforce read_content on /posts,/pages,/site-info,/plugins,/themes and MCP reads | 🔒 | 🟠 P1 | S |
| 10 | ⭐ | UX-01 | IP allowlist: invalid CIDRs silently dropped; all-invalid input leaves no IP restriction | 🔒 | 🟠 P1 | S |
| 11 | ⭐ | UX-02 | Expiry datetime-local parsed as UTC, not site timezone | 🐛 | 🟠 P1 | S |
| 12 | ⭐ | UX-03 | Webhook secret from wp-config constant rendered in HTML and copied to DB on save | 🔒 | 🟠 P1 | S |
| 13 | ⭐ | COMPAT-01 | Add PHP 7.4 and 8.4 runtime rows to CI (today lint-only) | 🧪 | 🟠 P1 | M |
| 14 | ⭐ | COMPAT-04 | Add SiteGround, Super Cache, Breeze, Nginx Helper, Kinsta and WPE purge adapters | ✨ | 🟠 P1 | M |
| 15 | ⭐ | DIST-01 | Rewrite readme.txt description and FAQ to match v0.14 features | 📝 | 🟠 P1 | M |
| 16 | ⭐ | QA-01 | Updater: verify release ZIP against published .sha256 before install | 🔒 | 🟠 P1 | M |
| 17 | ⭐ | QA-03 | Updater: report requires_php/tested of the NEW release, not the local readme | 🐛 | 🟠 P1 | M |
| 18 | ⭐ | QA-05 | PHPUnit tests for Updater parse_release/fetch_from_github via pre_http_request | 🧪 | 🟠 P1 | M |
| 19 | ⭐ | SEC-05 | Make one-time pack link survive link-preview bots (GET shows page, POST consumes) | 🔒 | 🟠 P1 | M |
| 20 | ⭐ | API-03 | MCP: negotiate protocolVersion instead of always returning 2025-06-18 | 🧩 | 🟠 P1 | S |
| 21 | ⭐ | API-04 | MCP: unknown tool / bad args return -32603 internal error | 🐛 | 🟠 P1 | S |
| 22 | ⭐ | DIST-02 | Add an 'External services' section to readme.txt (GitHub, Cloudflare, webhooks) | 📦 | 🟠 P1 | S |
| 23 | ⭐ | PERF-08 | Add a wall-clock budget to the dup-scan hash phase and media_manifest sha256 | ⚡ | 🟠 P1 | S |
| 24 | ⭐ | SEC-06 | Check edit_post on post_id before set_post_thumbnail / SEO image meta | 🔒 | 🟠 P1 | S |
| 25 | ⭐ | SEC-08 | Block REST rotate-password when called with an App Password; gate on read-only | 🔒 | 🟠 P1 | S |

## 🔥 Tier 2: ranks 26-50

| # | ⭐ | ID | Item | Type | Sev | Effort |
|---:|---|---|---|---|---|---|
| 26 | ⭐ | SEC-09 | Fix scope prefix match to respect path boundary | 🔒 | 🟠 P1 | S |
| 27 | ⭐ | API-05 | MCP: validate tools/call arguments against each tool's inputSchema | 🐛 | 🟠 P1 | M |
| 28 | ⭐ | DIST-03 | WP.org build variant: strip the self-updater and backup-manager | 📦 | 🟠 P1 | M |
| 29 | ⭐ | PERF-05 | Batch audit webhook delivery instead of one cron event per audit row | ⚡ | 🟠 P1 | M |
| 30 | ⭐ | QA-06 | Integration test for admin-post handle_run_update single-site reactivation (#44) | 🧪 | 🟠 P1 | M |
| 31 | ⭐ | SEC-03 | Pin the resolved IP for outbound fetches (DNS rebinding TOCTOU) | 🔒 | 🟠 P1 | M |
| 32 | ⭐ | SEC-07 | Apply App Password scopes/IP allowlist/expiry outside REST (XML-RPC) | 🔒 | 🟠 P1 | M |
| 33 | ⭐ | UX-04 | API Explorer 'Try it' fires POST on write-only routes with one click, no confirm | 🔒 | 🟠 P1 | M |
| 34 | ⭐ | UX-10 | Add a Claude Code CLI format: claude mcp add --transport http with header | ✨ | 🟡 P2 | S |
| 35 | ⭐ | PERF-06 | Move content-update snapshots out of wp_options, or add a global cap | ⚡ | 🟠 P1 | L |
| 36 | ⭐ | QA-07 | Add PHPStan (level 5+) with szepeviktor/phpstan-wordpress to CI | 🛠️ | 🟡 P2 | M |
| 37 | ⭐ | API-07 | MCP tools: add annotations (readOnly/destructive/idempotent) and titles | ✨ | 🟡 P2 | S |
| 38 | ⭐ | API-11 | MCP list tools drop X-WP-Total/X-WP-TotalPages; add page/offset | 🐛 | 🟡 P2 | S |
| 39 | ⭐ | API-12 | wp_get_post: request context=edit so raw content/blocks are returned | ✨ | 🟡 P2 | S |
| 40 | ⭐ | API-21 | MCP parity: add wp_whoami (/me/capabilities) tool | ✨ | 🟡 P2 | S |
| 41 | ⭐ | COMPAT-03 | Cache purge: on multisite/shared Redis, don't flush the whole network's object cache | 🧩 | 🟡 P2 | S |
| 42 | ⭐ | PERF-03 | Gate Roles::ensure_role behind a caps hash instead of running on every init | ⚡ | 🟡 P2 | S |
| 43 | ⭐ | QA-08 | Run PHPUnit on a PHP matrix (7.4, 8.1, 8.4), not just 8.1 | 🧩 | 🟡 P2 | S |
| 44 | ⭐ | QA-09 | Runtime smoke on PHP 7.4 + WP 5.6 and PHP 8.4 + latest WP | 🧩 | 🟡 P2 | S |
| 45 | ⭐ | QA-10 | Add WP 7.1 compat row and assert matrix contains readme 'Tested up to' | 📦 | 🟡 P2 | S |
| 46 | ⭐ | QA-12 | Integration tests for Connection_Pack_Token mint/consume single-use + expiry | 🧪 | 🟡 P2 | S |
| 47 | ⭐ | SEC-14 | Remove sslverify=false from the credentialed auth probe | 🔒 | 🟡 P2 | S |
| 48 | ⭐ | UX-12 | Onboarding step 3 ignores AI users created with non-Operator roles | 🐛 | 🟡 P2 | S |
| 49 | ⭐ | UX-16 | Wizard success leaves you on the Wizard; send the user to Credentials with the new user preselected | 🎨 | 🟡 P2 | S |
| 50 | ⭐ | API-08 | MCP: return structuredContent + outputSchema for JSON tool results | ✨ | 🟡 P2 | M |

## 👍 Tier 3: ranks 51-75

| # | ⭐ | ID | Item | Type | Sev | Effort |
|---:|---|---|---|---|---|---|
| 51 | ⭐ | API-10 | REST/MCP/CLI parity test (catalog vs tools/list vs WP-CLI commands) | 🧪 | 🟡 P2 | M |
| 52 | ⭐ | API-14 | OpenAPI: POST args emitted as query params, no requestBody | 🐛 | 🟡 P2 | M |
| 53 | ⭐ | API-15 | OpenAPI: add operationId, summaries, response schemas, 400/404/429/503 | ✨ | 🟡 P2 | M |
| 54 | ⭐ | API-20 | MCP parity: expose cache purge, media sideload, recent changes, site report | ✨ | 🟡 P2 | M |
| 55 | ⭐ | API-24 | New read tools: taxonomies/terms list and term lookup | ✨ | 🟡 P2 | M |
| 56 | ⭐ | API-37 | MCP protocol conformance test suite (notifications, errors, negotiation) | 🧪 | 🟡 P2 | M |
| 57 | ⭐ | COMPAT-05 | Detect more App Password/REST blockers beyond Wordfence | 🧩 | 🟡 P2 | M |
| 58 | ⭐ | DIST-05 | Run the official Plugin Check (PCP) in CI | 🛠️ | 🟡 P2 | M |
| 59 | ⭐ | PERF-04 | Usage counters: read-modify-write user_meta loses increments under concurrency | 🐛 | 🟡 P2 | M |
| 60 | ⭐ | PERF-07 | Dup-scan state: whole state blob reloaded and saved on every call (O(N²)) | ⚡ | 🟡 P2 | M |
| 61 | ⭐ | PERF-10 | Switch list endpoints from OFFSET to keyset (after_id) pagination | ⚡ | 🟡 P2 | M |
| 62 | ⭐ | QA-14 | Integration tests for Audit_Webhook deliver: HMAC, url guard, failure logging | 🧪 | 🟡 P2 | M |
| 63 | ⭐ | QA-16 | MCP tools/call integration cases for error, permission-denied and read-only | 🧪 | 🟡 P2 | M |
| 64 | ⭐ | SEC-31 | Tests: XML-RPC scope bypass, batch route, redirect-SSRF, rotate edit_user | 🧪 | 🟡 P2 | M |
| 65 | ⭐ | UX-05 | API Explorer dispatches regex routes literally (always 404) | 🐛 | 🟡 P2 | M |
| 66 | ⭐ | UX-06 | Ship i18n: load_plugin_textdomain, Domain Path, languages/*.pot and a make-pot CI step | 🧩 | 🟡 P2 | M |
| 67 | ⭐ | UX-08 | Format picker: invalid ARIA tabs and focus ring that never renders | 🎨 | 🟡 P2 | M |
| 68 | ⭐ | UX-11 | ChatGPT / claude.ai web connector guide (and an explicit 'not supported yet' with OAuth note) | 📝 | 🟡 P2 | M |
| 69 | ⭐ | UX-13 | Onboarding: step 5 duplicates step 4; no 'verify the AI tool connected' step | 🎨 | 🟡 P2 | M |
| 70 | ⭐ | UX-18 | Credentials table hides each password's scopes, IP allowlist and expiry | ✨ | 🟡 P2 | M |
| 71 | ⭐ | UX-35 | Integration tests: format/CSS parity, onboarding progress, expiry timezone, CIDR rejection, Explorer method | 🧪 | 🟡 P2 | M |
| 72 | ⭐ | API-06 | MCP: catch Throwable so PHP Errors stay JSON-RPC responses | 🐛 | 🟡 P2 | S |
| 73 | ⭐ | API-09 | Single source of truth for tools: build MCP descriptors from tools_catalog() | 🛠️ | 🟡 P2 | L |
| 74 | ⭐ | API-13 | /tools catalog: empty input_schema encodes as JSON [] not {} | 🐛 | 🟡 P2 | S |
| 75 | ⭐ | API-17 | OpenAPI CI: validate generated spec with an offline validator | 🧪 | 🟡 P2 | S |

## 📌 Tier 4: ranks 76-100

| # | ⭐ | ID | Item | Type | Sev | Effort |
|---:|---|---|---|---|---|---|
| 76 | ⭐ | API-18 | /site-info exposes admin_email to any edit_posts user | 🔒 | 🟡 P2 | S |
| 77 | ⭐ | API-19 | tools/list: filter out or flag tools the caller cannot use | 🎨 | 🟡 P2 | S |
| 78 | ⭐ | API-22 | WP-CLI: add list-snapshots command | ✨ | 🟡 P2 | S |
| 79 | ⭐ | COMPAT-02 | Pass an explicit $escape to fputcsv (PHP 8.4 deprecation) | 🧩 | 🟡 P2 | S |
| 80 | ⭐ | COMPAT-07 | Multisite uninstall: loop get_sites() when wiping | 🧩 | 🟡 P2 | S |
| 81 | ⭐ | COMPAT-11 | Updater sends site URL to GitHub in User-Agent | 🔒 | 🟡 P2 | S |
| 82 | ⭐ | DIST-04 | Trim readme.txt tags to 5 and cap the changelog length | 📦 | 🟡 P2 | S |
| 83 | ⭐ | DOCS-02 | Document hosting limits: timeouts, budgets and filters for large sites | 📝 | 🟡 P2 | S |
| 84 | ⭐ | PERF-09 | media_manifest: no total/next_offset, and include_sha256 is on by default | ⚡ | 🟡 P2 | S |
| 85 | ⭐ | PERF-11 | Content inventory: prime featured-image caches (N+1 queries) | ⚡ | 🟡 P2 | S |
| 86 | ⭐ | PERF-12 | Batch audit-log prune DELETE to avoid long table locks | ⚡ | 🟡 P2 | S |
| 87 | ⭐ | QA-13 | Make connection-pack token consume atomic (delete-then-check) | 🔒 | 🟡 P2 | S |
| 88 | ⭐ | SEC-10 | Uninstall misses _site_transient_ pack tokens (plaintext passwords) | 🐛 | 🟡 P2 | S |
| 89 | ⭐ | SEC-15 | Don't treat WP_DEBUG as permission to mint passwords over HTTP | 🔒 | 🟡 P2 | S |
| 90 | ⭐ | SEC-16 | Use rightmost untrusted X-Forwarded-For hop for IP allowlist | 🔒 | 🟡 P2 | S |
| 91 | ⭐ | SEC-17 | Audit CSV export: neutralize formula injection | 🔒 | 🟡 P2 | S |
| 92 | ⭐ | SEC-22 | Cap sideload download size and timeout memory | 🔒 | 🟡 P2 | S |
| 93 | ⭐ | SEC-23 | Block IPv4-mapped IPv6, CGNAT 100.64/10, 0.0.0.0 explicitly in URL guard | 🔒 | 🟡 P2 | S |
| 94 | ⭐ | UX-07 | Untranslated UI strings: usage column, webhook format names, audit statuses, Docs links, JS 'Copied!' | 🎨 | 🟡 P2 | S |
| 95 | ⭐ | UX-09 | Format CSS hard-codes the 8 format IDs; a new format renders no panel | 🛠️ | 🟡 P2 | S |
| 96 | ⭐ | UX-17 | Rotate skips the pre-flight check and one-time download URL that Generate provides | 🎨 | 🟡 P2 | S |
| 97 | ⭐ | UX-21 | Copy button: no failure handling, no feedback on fallback, no aria-live | 🎨 | 🟡 P2 | S |
| 98 | ⭐ | UX-23 | Overview runs a synchronous GitHub update check during page render | ⚡ | 🟡 P2 | S |
| 99 | ⭐ | UX-28 | 'Status for you' and API Explorer reflect the admin, not the AI user | 🎨 | 🟡 P2 | S |
| 100 | ⭐ | UX-31 | MCP snippet: Windows npx/space-in-arg pitfalls undocumented; add env-var header variant | 📝 | 🟡 P2 | S |

## 💤 Not starred

| # | ⭐ | ID | Item | Type | Sev | Effort |
|---:|---|---|---|---|---|---|
| 101 |  | COMPAT-06 | Multisite: run activation per site and handle wp_initialize_site | 🧩 | 🟡 P2 | M |
| 102 |  | QA-15 | Tests for Usage_Tracker sampling, buffer flush and rollup | 🧪 | 🟡 P2 | M |
| 103 |  | SEC-11 | Don't store plaintext pack in DB; store encrypted or re-derive | 🔒 | 🟡 P2 | M |
| 104 |  | SEC-18 | Rate-limit / dedupe denial audit rows and per-row webhook cron events | 🔒 | 🟡 P2 | M |
| 105 |  | SEC-19 | Add per-credential rate limiting for REST/MCP | ✨ | 🟡 P2 | M |
| 106 |  | SEC-24 | Scoped MCP-only passwords break: inner rest_do_request hits scope gate | 🐛 | 🟡 P2 | M |
| 107 |  | SEC-28 | Multisite uninstall: iterate sites for tables/options/roles | 🐛 | 🟡 P2 | M |
| 108 |  | UX-19 | Plaintext app password stored in a DB transient for the flash round-trip | 🔒 | 🟡 P2 | M |
| 109 |  | UX-26 | 11 nav tabs with no grouping; nav lacks aria-current | 🎨 | 🟡 P2 | M |
| 110 |  | API-29 | MCP auth: WWW-Authenticate + OAuth protected-resource metadata for remote connectors | 🧩 | 🟡 P2 | L |
| 111 |  | TEST-01 | Add large-library perf fixtures (10k posts/attachments) with query-count asserts | 🧪 | 🟡 P2 | L |
| 112 |  | API-28 | Streamable HTTP: GET/DELETE /mcp should return 405, validate Origin | 🧩 | ⚪ P3 | S |
| 113 |  | API-31 | MCP audit: log denied and isError tool calls, not just successes | 🔒 | ⚪ P3 | S |
| 114 |  | API-32 | REST /posts and /pages: add pagination, post_type, totals | ✨ | ⚪ P3 | S |
| 115 |  | API-35 | Richer initialize instructions (site name, read-only mode, safe-write flow) | 🎨 | ⚪ P3 | S |
| 116 |  | QA-18 | Tests for Cache purge (Cloudflare call shape, admin handler nonce/cap) | 🧪 | ⚪ P3 | S |
| 117 |  | QA-20 | Generate package-smoke required-file list from includes/ instead of hardcoding | 📦 | ⚪ P3 | S |
| 118 |  | QA-21 | CI check: every require_once include in main file exists and every includes/*.php is required | 🧪 | ⚪ P3 | S |
| 119 |  | QA-22 | Updater prerelease channel: pick highest version, skip drafts | 🐛 | ⚪ P3 | S |
| 120 |  | QA-23 | Updater: restrict zip_url host to github.com/objects.githubusercontent.com | 🔒 | ⚪ P3 | S |
| 121 |  | QA-27 | Release workflow: wait/poll for in-progress CI checks before failing | 📦 | ⚪ P3 | S |
| 122 |  | QA-28 | Pin GitHub Actions to SHAs and add dependabot for actions + composer | 🔒 | ⚪ P3 | S |
| 123 |  | QA-34 | zip-upgrade-smoke: also run integration suite and mcp-self-test after upgrade | 🧪 | ⚪ P3 | S |
| 124 |  | SEC-26 | Mask webhook secret in admin form; keep on blank submit | 🔒 | ⚪ P3 | S |
| 125 |  | SEC-30 | Record App Password uuid on every audit row | ✨ | ⚪ P3 | S |
| 126 |  | UX-14 | Onboarding step 1 can never complete on local HTTP dev sites | 🎨 | ⚪ P3 | S |
| 127 |  | UX-22 | Times shown in UTC raw format instead of site timezone | 🎨 | ⚪ P3 | S |
| 128 |  | UX-34 | Docs tab: hardcoded English links to GitHub main; add in-app quick-start per client | 📝 | ⚪ P3 | S |
| 129 |  | PERF-14 | Export bundle runs every section synchronously in one HTTP request | ⚡ | 🟡 P2 | L |
| 130 |  | QA-11 | Expand phpcs ruleset to WordPress-Extra (or WordPress-Core) incrementally | 🛠️ | 🟡 P2 | L |
| 131 |  | QA-17 | Unit/integration tests for WP-CLI commands (1.3k lines) | 🧪 | 🟡 P2 | L |
| 132 |  | API-23 | WP-CLI: cache purge, media sideload, recent-changes, site-report commands | ✨ | ⚪ P3 | M |
| 133 |  | API-25 | New read tools: navigation menus, revisions, block tree (parse_blocks) | ✨ | ⚪ P3 | M |
| 134 |  | API-30 | wp_create_post: validate status and support excerpt/terms/featured image | ✨ | ⚪ P3 | M |
| 135 |  | QA-19 | Tests for Onboarding, User_Manager, App_Password_Resolver, API_Explorer | 🧪 | ⚪ P3 | M |
| 136 |  | QA-30 | Add PHPUnit coverage report (pcov) and per-class coverage floor | 🧪 | ⚪ P3 | M |
| 137 |  | QA-36 | Document and script a one-command local CI (gates parity) | 📝 | ⚪ P3 | M |
| 138 |  | UX-24 | Inline scripts and onclick/confirm handlers; move them into admin.js | 🛠️ | ⚪ P3 | M |
| 139 |  | UX-36 | Automated a11y check (axe/pa11y) on each admin tab in CI | 🧪 | ⚪ P3 | M |
| 140 |  | API-16 | OpenAPI: describe /mcp JSON-RPC body and copy minimum/maximum/pattern | 📝 | ⚪ P3 | S |
| 141 |  | API-34 | Discovery: conflicting cache headers; advertise MCP protocol + capabilities URL | 📝 | ⚪ P3 | S |
| 142 |  | API-38 | Docs: generated REST↔MCP↔CLI parity matrix in FEATURES.md | 📝 | ⚪ P3 | S |
| 143 |  | COMPAT-08 | Uninstall loops get_users() over all users to clear flash transients | ⚡ | ⚪ P3 | S |
| 144 |  | COMPAT-09 | Uninstall wipe misses usage/expiry user_meta and per-password extras | 🐛 | ⚪ P3 | S |
| 145 |  | COMPAT-10 | Add an explicit WP 7.1 CI row to match 'Tested up to: 7.1' | 🧩 | ⚪ P3 | S |
| 146 |  | PERF-13 | Link scanner: resolve() rebuilds uploads/home/post-type data for every link | ⚡ | ⚪ P3 | S |
| 147 |  | QA-24 | Updater: handle 429 and secondary rate limits; honor Retry-After for error TTL | 🐛 | ⚪ P3 | S |
| 148 |  | QA-25 | Fix multibyte truncation and translator comment in updater messages | 🐛 | ⚪ P3 | S |
| 149 |  | QA-26 | Stale defaults in build_plugin_info (tested '6.5') | 🐛 | ⚪ P3 | S |
| 150 |  | QA-29 | Add composer audit + npm audit step for examples/mcp-server | 🔒 | ⚪ P3 | S |
| 151 |  | QA-31 | Sync PHPUnit bootstrap AI_SITE_CONNECTOR_VERSION with plugin header | 🧪 | ⚪ P3 | S |
| 152 |  | QA-32 | Integration test for updater source_selection folder rename | 🧪 | ⚪ P3 | S |
| 153 |  | QA-33 | Add CI concurrency cancel-in-progress for PR runs | 🛠️ | ⚪ P3 | S |
| 154 |  | QA-35 | package-smoke: clean up mktemp listing and verify header/constant inside ZIP | 📦 | ⚪ P3 | S |
| 155 |  | SEC-12 | Make pack-token consume atomic (delete-then-check) | 🔒 | ⚪ P3 | S |
| 156 |  | SEC-21 | Limit admin_email in /site-info to manage_options | 🔒 | ⚪ P3 | S |
| 157 |  | SEC-27 | Add timestamp + nonce to webhook HMAC to prevent replay | 🔒 | ⚪ P3 | S |
| 158 |  | SEC-29 | Don't store raw IP in audit log by default | 🔒 | ⚪ P3 | S |
| 159 |  | SEC-32 | Document threat model gaps in SECURITY_MODEL.md | 📝 | ⚪ P3 | S |
| 160 |  | UX-15 | Onboarding markers ✓/○ convey status only by glyph and colour | 🎨 | ⚪ P3 | S |
| 161 |  | UX-20 | Flash notices are not dismissible and lose the 'warning' type | 🎨 | ⚪ P3 | S |
| 162 |  | UX-25 | Inline style attributes throughout; move them to admin.css | 🛠️ | ⚪ P3 | S |
| 163 |  | UX-27 | Unknown ?tab= silently falls back to Overview; ?tab=onboarding works after completion | 🐛 | ⚪ P3 | S |
| 164 |  | UX-29 | API Explorer route description is the first argument's description, not the route's | 🎨 | ⚪ P3 | S |
| 165 |  | UX-30 | Snippet quoting breaks for usernames containing ' or " | 🐛 | ⚪ P3 | S |
| 166 |  | UX-32 | Wizard: no live username availability check; email required with no hint | 🎨 | ⚪ P3 | S |
| 167 |  | UX-33 | Webhook events fieldset lacks a legend; format select shows raw slugs | 🎨 | ⚪ P3 | S |
| 168 |  | API-27 | Comments and users read tools (moderation queue, author list) | ✨ | ⚪ P3 | M |
| 169 |  | DIST-06 | Add Upgrade Notice, Screenshots and Domain Path/i18n assets | 📦 | ⚪ P3 | M |
| 170 |  | DOCS-01 | Refresh or retire docs/FEATURES.md (describes v0.2.0) | 📝 | ⚪ P3 | M |
| 171 |  | SEC-25 | Per-action nonces instead of one shared NONCE_ACTION | 🔒 | ⚪ P3 | M |
| 172 |  | API-26 | Optional ACF + WooCommerce read tools (fields, products) when plugins active | ✨ | ⚪ P3 | L |
| 173 |  | API-33 | Dead/inconsistent disabled branch in handle_tool_call returns HTTP 503 | 🐛 | ⚪ P3 | S |
| 174 |  | API-36 | Snapshots route: declare id arg as integer for schema/OpenAPI | 📝 | ⚪ P3 | S |
| 175 |  | DX-01 | Remove untracked root duplicates of docs/development prompt files | 🛠️ | ⚪ P3 | S |

## ♻️ Duplicates (not ranked)

- SEC-13 Webhook: disable redirects and set reject_unsafe_urls (Duplicate of QA-04)
- SEC-20 /posts leaks other authors' private/draft titles to contributors (Duplicate of API-01)
