# AI Site Connector — Security Model

This document explains the security posture of the AI Site Connector plugin and the assumptions behind it. Read this before deploying to production.

## Trust boundaries

| Boundary                                   | Trust level | Notes                                                        |
| ------------------------------------------ | ----------- | ------------------------------------------------------------ |
| WordPress administrator (`manage_options`) | Trusted     | Only this role can use the wizard, mint App Passwords, or revoke. |
| AI service user (`ai_site_operator` etc.)  | Limited     | Capability set defined by `ai_site_connector_operator_caps`. |
| Application Password holder (the AI tool)  | Untrusted   | Same authority as the user it belongs to, no more.           |
| Public REST consumers                      | Untrusted   | Minimal `/health`, `/openapi.json`, and discovery are public. The connection-pack download uses a secret single-use token rather than user authentication. |

## Threat model — what the plugin defends against

- **Credential storage.** WordPress core stores a hash of the Application Password. The plugin temporarily stores the plaintext connection pack in an admin flash transient (60 seconds) and, for optional one-time downloads, a site transient (five minutes). These may be stored in the database or object cache. Display/download consumption deletes the corresponding transient; expiration is not a secure-erasure guarantee for storage or backups.
- **CSRF on credential mint/revoke.** Every form posts through `admin-post.php` with a nonce verified by `check_admin_referer()`.
- **Privilege escalation through endpoints.** Authenticated routes declare capability checks. Public health/OpenAPI routes and the token-protected connection-pack download intentionally have public callbacks; the download handler validates and consumes the token. Plugin tool permissions add checks on the routes that use the permission guard, not on every WordPress REST route.
- **Credential creation over HTTP.** `create_for_user()` uses `AI_Site_Connector_Plugin::require_https()`: the request must satisfy `is_ssl()` or a true `FORCE_SSL_ADMIN`, unless `AI_SITE_CONNECTOR_ALLOW_HTTP` is explicitly set to `true` for local development. `WP_DEBUG` does not permit credential creation over HTTP. Configure HTTPS detection correctly behind a trusted reverse proxy; `FORCE_SSL_ADMIN` is a configuration signal, not proof that the client connection is encrypted.
- **Username collision / impersonation.** `create_user()` rejects existing usernames and emails.
- **Audit gap.** Activation, deactivation, user creation, password creation, password revocation, and authenticated health access are all logged to `{prefix}ai_site_connector_log`.

## Threat model — what the plugin does NOT defend against

- A compromised WordPress administrator can do anything a WP admin can do — including deleting the audit log table. The plugin assumes the admin is trusted.
- Server-level RCE, host filesystem compromise, or database compromise. If the host is owned, all bets are off.
- WAF / Cloudflare misconfiguration that strips `Authorization` headers. The plugin reports symptoms but cannot fix the upstream config.
- A leaked Application Password — the plugin makes revoke easy but cannot retroactively un-leak.

## Route scope semantics

Per-password scopes, expiry and IP allowlists are extras this plugin stores for an Application Password. What they do and do not mean:

- **Scopes are a REST route allowlist**, each entry a method plus a route. A trailing `*` matches that path and everything below it. They narrow which requests a password may make; they never grant a capability, and they do not replace tool permissions or read-only mode.
- **No scopes means no restriction.** The password can call whatever its user can.
- **They cover plugin and core REST routes**, including the internal requests MCP tools make, so an MCP password needs the scopes of the routes its tools call (the “MCP (all tools)” preset).
- **They do not restrict what a route does.** A password allowed to update posts can change any field that route accepts on any post the user may edit.
- **XML-RPC has no REST route.** A scoped password is refused there unless one of its scopes is a bare `/*` (method `*` or `POST`). A password without scopes works over XML-RPC with the user's full capabilities, where tool permissions do not apply.
- **WP-CLI is not scoped.** Anyone with shell access to the site is already trusted.
- **Where the plugin is not running, the must-use site guard enforces them.** WordPress core knows nothing about these extras. The plugin installs `wp-content/mu-plugins/ai-site-connector-site-guard.php` (single-site and multisite), which stays after the plugin is deactivated or deleted and, wherever the connector is not loaded, refuses a password that has expired (`401 rest_application_password_expired`), whose IP allowlist does not contain `REMOTE_ADDR` (`403 rest_forbidden_ip`; proxy headers are not parsed there, so behind a reverse proxy, or for a forwarded request when `WP_TRUSTED_PROXIES` is set, it fails closed unless the `ai_site_connector_request_ip` filter maps the client IP), that has any route scopes (`403 rest_forbidden_scope`: scopes are matched per REST route, which only the connector can do, so a scoped password works only where the connector runs), or that is limited to other sites of a network (`403 rest_forbidden_site`). It also refuses, with `403 rest_forbidden_app_password_auth`, a non-read request to core's `/wp/v2/users/<id>/application-passwords` routes, or one that sets `password`, `email` or `roles` on `/wp/v2/users`, from an AI credential or a password with any of these extras, as the connector does where it runs; otherwise such a password could mint an unrestricted replacement or take over the login from a site without the connector. The plugin refreshes the guard on the first request after its version changes (including updates by WP-CLI, cron or auto-update), not only in wp-admin. The guard writes no audit row. Passwords without these extras keep working. If the guard file cannot be written, the stored hashes of restricted passwords are wrapped so core alone cannot verify them (fail closed) whenever the connector is not running everywhere; reactivating the connector unwraps them. Deleting the guard by hand while the plugin is inactive removes this protection, so revoke passwords when removing access.

## XML-RPC

Core accepts Application Passwords over XML-RPC. At sign-in the plugin enforces expiry, scopes (as above), the IP allowlist and, for AI credentials, the disable switch and read-only mode. It does not filter individual XML-RPC methods, apply tool permissions or rate-limit XML-RPC calls. Sites that do not need XML-RPC should disable it at the host or with a security plugin.

## Multisite

- Application Passwords, and their scopes, expiry and IP allowlist, belong to the **user** and are network-wide. The same password signs in on every site of the network the user can access.
- Tool permissions, read-only mode and the disable switch are **per site**. Disabling the connector on one site does not disable it on another.
- Scopes, expiry and IP allowlists are enforced by the connector where it is active and by the must-use site guard elsewhere (see Route scope semantics). With per-site activation, a scoped password is refused on sites that do not run the connector. Network-activate the plugin, or keep AI users members of one site.
- A super admin's password carries super admin authority on every site. Use a dedicated AI user that is not a super admin.
- **Site allowlist.** A per-credential `blog_ids` list (set at creation, or with the `--sites=<blog_ids>` option of the WP-CLI credential-creation command) limits a password to those sites; empty means every site the user can access. A refusal is `403 rest_forbidden_site` and, where the connector is active, a `site_allowlist_denied` audit row (the must-use guard denies without writing one; `includes/class-permissions.php`, `includes/class-app-password-meta.php`). The plugin also installs a must-use site guard so the allowlist (and expiry, scopes and IP allowlist) holds on sites where the connector is not active; if the file cannot be written, restricted passwords stay wrapped and fail closed.
- **Discovery is not switching.** `GET /network/sites`, `GET /network/sites/<id>` (MCP `wp_network_sites`, `wp_network_site`) list the sites the caller can reach with each site's REST base and MCP URL (`includes/class-network.php`). Super admins and users with `manage_sites` see every site; other users see only sites they are a member of, minus sites flagged deleted, spam or archived; anything else answers 404. The plugin never dispatches a request or operation to another site and writes nothing here (it only switches blogs briefly to read each site's name, URL and active plugins). To act on another site, an agent calls that site's own URL, where that site's roles, tool permissions, read-only mode and disable switch apply. The list does not itself grant access, and it does not apply the allowlist: a credential limited to some sites still sees the others listed but is refused on them.

## Outbound requests and redirects

The URL guard covers the two places where a user-influenced URL is fetched: media sideload and the audit-log webhook. It refuses non-HTTP(S) schemes and private, loopback, link-local and reserved addresses, checks every redirect hop of a download (webhook delivery does not follow redirects), and pins the connection to the checked IP.

It does **not**:

- block public addresses, including this server's own public IP, or restrict ports;
- apply to hosts an operator allows through `ai_site_connector_url_guard_allow_host` (those are not checked or pinned);
- keep DNS-rebinding protection if `ai_site_connector_url_guard_pinning_unavailable` is used to send unpinned requests;
- cover other outbound traffic: the plugin's updater, Cloudflare purge and self-checks, or requests made by WordPress core, themes and other plugins (for example embeds of URLs that an agent wrote into content).

**Redirect rules** are a different thing. A caller with `manage_redirects` (default off) and `manage_options` may point a path on this site at **any** absolute `http(s)` URL, including another domain. Protected paths (the site root, `wp-admin`, `wp-login.php`, REST, XML-RPC and cron) cannot be redirected, but an external target is an intentional feature: review redirects an agent creates.

## WordPress Abilities API and the official MCP adapter

On WordPress 6.9+ every catalog tool is also a core ability (`ai-site-connector/<tool>`). An ability runs the tool's REST route in-process, so WordPress capabilities, tool permissions, read-only mode, per-password scopes and dry-run defaults apply, and each execution writes an `ability_executed`, `ability_denied` or `ability_error` audit row (argument names only). The official WordPress MCP adapter serves its own endpoint, where this plugin's MCP Origin check and `mcp_tool_*` audit rows do not apply, so only read-only tools are published to it (`meta.mcp.public`) by default. Write tools reach the adapter only when the site opts in with the `ai_site_connector_ability_mcp_public` filter. Turn abilities off entirely with `ai_site_connector_register_abilities`.

What is registered (`includes/class-abilities.php`): one ability per tools-catalog entry, in the `ai-site-connector` category, with `show_in_rest` on, so Abilities API clients (REST `/wp-abilities/v1`, `wp_get_ability()->execute()`) can reach them in addition to this plugin's own REST namespace. Gates that apply: the ability's permission callback returns the `GET /tools` verdict (`tool_access`), and execution dispatches the tool's REST route in-process (`rest_do_request`), so that route's capability checks, tool permissions, read-only mode, the disable switch, per-password scopes, IP and site allowlists, argument validation and dry-run defaults all run. Gates that do not apply: the plugin's MCP Origin check and the `mcp_tool_*` audit rows (abilities write `ability_*` rows instead), and any per-tool logic that lives only in the MCP server. The rate limiter counts the outer request to the Abilities or adapter route for AI credentials, and when that outer request was already counted, the inner dispatch counts only against the expensive bucket; an uncounted outer request (cookie session, direct PHP call) leaves the inner dispatch to use the request bucket (see below). Abilities are registered on every site where the plugin is active, including each site of a network; nothing is shared across sites. Use `ai_site_connector_ability_args` to alter or drop a single ability.

## Capability-to-endpoint matrix

| Endpoint                            | Required capability   | Method |
| ----------------------------------- | --------------------- | ------ |
| `/wp-json/ai-site-connector/v1/health`             | none (caller's own user and roles if signed in; WordPress/PHP versions, theme, plugin count and multisite flag only with `edit_posts`) | GET    |
| `/wp-json/ai-site-connector/v1/me/capabilities`    | any logged-in user (returns ONLY caller's caps) | GET |
| `/wp-json/ai-site-connector/v1/site-info`          | `edit_posts`          | GET    |
| `/wp-json/ai-site-connector/v1/plugins`    | `manage_options`      | GET    |
| `/wp-json/ai-site-connector/v1/themes`     | `manage_options`      | GET    |
| `/wp-json/ai-site-connector/v1/pages`      | `edit_pages`          | GET    |
| `/wp-json/ai-site-connector/v1/posts`      | `edit_posts`          | GET    |

The table above covers the original read endpoints. The plugin also registers POST routes for MCP, cache purge, media sideload, credential rotation, and safe content update / rollback (`/content/update`, `/content/rollback`; dry-run by default, real writes need the default-off `write_content` permission, SEO fields also `update_seo`), plus `GET /content/snapshots/<id>`. MCP `wp_create_post` / `wp_update_post` also require `write_content` and honour read-only mode. Content-update rollback snapshots store full copies of the changed fields (including post content) as non-autoloaded `wp_options` rows; they are deleted with the post and by the opt-in uninstall wipe. See the [current endpoint reference](../README.md#rest-endpoints-added-by-this-plugin) for authentication and tool-permission requirements. Agents can also write through core REST routes (`/wp-json/wp/v2/posts`, `/media`, etc.) and XML-RPC under the user’s capabilities. Tool permissions do not cover those. The disable switch and read-only mode do cover **AI credentials** there (Application Passwords minted by this plugin, `app_id` `ai-site-connector`, and those of AI Site Operator users) while the Permissions tab setting “Apply the disable switch and read-only mode to AI credentials everywhere” is on (default): disabled answers `503 ai_site_connector_disabled` on every core route and refuses XML-RPC sign-in; read-only refuses non-GET/HEAD/OPTIONS core routes with `403 ai_site_connector_read_only` and refuses XML-RPC sign-in. Other Application Passwords and cookie sessions are not affected; filter `ai_site_connector_is_ai_credential` to widen or narrow the set. AI credentials, and any Application Password with an expiry, route scopes, IP allowlist or site allowlist, also cannot create, change or delete Application Passwords through core's `/wp/v2/users/<id>/application-passwords` routes (`403 rest_forbidden_app_password_auth`, audited as `application_password_management_refused`), so a leaked or time-boxed credential cannot mint an unrestricted replacement or revoke the user's other passwords; reads stay allowed. Manage passwords from wp-admin or WP-CLI. The same credentials also cannot set a login `password`, `email` or `roles` through core's `/wp/v2/users`, `/wp/v2/users/me` or `/wp/v2/users/<id>` routes (same `403 rest_forbidden_app_password_auth` and `application_password_management_refused` audit row, with the refused fields in its meta), so a leaked or time-boxed credential cannot turn itself into a wp-admin sign-in or a password-reset email that outlives its expiry, allowlists or revocation; other profile fields stay editable. Filter `ai_site_connector_block_app_password_management` (return true) to refuse every Application Password there, or false to allow these changes.

**Commenter personal data.** The AI Site Operator role has `moderate_comments` by default and the “MCP (all tools)” preset allows `GET /wp/v2/comments`, where core adds each commenter's `author_email`, `author_ip` and `author_user_agent` for `context=edit`. For AI clients (AI credentials as above, and OAuth Bearer AI clients) the plugin removes those three fields, and the Gravatar `author_avatar_urls` core adds in every context (a hash of the commenter's email, R29SEC-01), from every comment core's comments routes return (`rest_prepare_comment`), refuses the `author_email` filter of `GET /wp/v2/comments` with `403 ai_site_connector_comment_pii_filter`, and makes a `search` there also match the comment text or author name, so result counts cannot confirm an email address or IP either (the same rule the `wp_list_comments` tool follows). XML-RPC is covered too: an AI credential that signs in to `xmlrpc.php` gets `wp.getComment` and `wp.getComments` results without `author_email` and `author_ip` (`xmlrpc_prepare_comment`, R28SEC-01). Cookie sessions, WP-CLI and other Application Passwords still see them as core allows (`includes/class-permissions.php`, R27SEC-01).

**User personal data.** The “MCP (all tools)” preset allows `GET /wp/v2/users`, and an AI credential on an Administrator (or on the AI Site Operator role given `list_users`) may ask it for `context=edit`, where core adds each user's login name, email, first and last name, nickname and registration date. For AI clients (AI credentials and OAuth Bearer AI clients) the plugin removes `username`, `email`, `first_name`, `last_name`, `nickname`, `registered_date` and the Gravatar `avatar_urls` (a hash of the email, every context) from every user core's users routes return (`rest_prepare_user`), except the client's own user (`/wp/v2/users/me`). Core's user `search` for them runs only over the ID, slug and display name, never `user_email` or `user_login` (`rest_user_query`; with `list_users` core would otherwise match `user_email` for any search containing `@`), and ordering by email or login falls back to display name, so result counts and order cannot confirm an address or login name either. That is the same set the `wp_list_users` tool returns. XML-RPC is covered too: an AI credential that signs in to `xmlrpc.php` gets `wp.getUsers` and `wp.getUser` results without `username`, `email`, `first_name`, `last_name`, `nickname` and `registered` (`xmlrpc_prepare_user`), except for its own user (`wp.getProfile`). Cookie sessions, WP-CLI and other Application Passwords still see them as core allows (`includes/class-permissions.php`, R30SEC-01).

**Avatars and the block renderer.** Core's block renderer (`/wp/v2/block-renderer/<name>`, GET or POST) needs only `edit_posts`, and `core/avatar` draws `get_avatar()` for any `attributes.userId` (or a `post_id`'s author), with the user's display name, which defaults to the login name, as alt text; `core/post-author` does the same for a post's author. For AI clients without `list_users` (the AI Site Operator role by default) the plugin refuses both blocks with a 403 (`ai_site_connector_user_pii_block`) unless the user they would draw is the client's own (`rest_pre_dispatch`); `core/post-author-name` and `core/post-author-biography` count too. The same blocks nested in any other block (`core/post-content` of the client's own draft, a pattern, a group) or in a post's `content.rendered` render empty for that client (`render_block`). And while an AI client is served, every avatar but its own user's resolves to Gravatar's default image with no email hash in the URL (`pre_get_avatar_data`), so no rendered block, comment list or other markup hands it a hash to confirm a guessed address against. Cookie sessions, WP-CLI and other Application Passwords get core's avatars (`includes/class-permissions.php`, R32SEC-01).

Per-credential usage counters key on the matched route pattern (`/wp/v2/types/{type}`), not the raw request path, and keep at most 50 routes per day per credential; further routes count under `(other)`.

## Rate limits and audit flood control

- **Per-credential rate limits (SEC-19).** Authenticated requests to this plugin's REST namespace (MCP included, `/health` excluded) are counted per credential (Application Password UUID, otherwise user) in fixed one-minute windows: 120 requests per minute, and 10 per minute for expensive routes (every tools-catalog entry flagged `expensive`: `/media/duplicates`, `/media/audit`, `/media/sideload`, `/content/broken-links`, `/content/batch-update`, `/content/search-replace`, `/export/bundle`, `/export/site-manifest`, `/export/content-inventory`, `/diagnostics/self-test`; also when reached through MCP). Over the limit the answer is `429 ai_site_connector_rate_limited` with `Retry-After`, and the first refusal per window is audit-logged (`rate_limited`). Tune with the `ai_site_connector_rate_limits` filter (0 turns a bucket off) or `ai_site_connector_rate_limit_enabled`. WP-CLI is not limited. Counters use the persistent object cache when present, otherwise short-lived transients.
- **Coverage (`includes/class-rate-limiter.php`).** Limited: every authenticated request to this plugin's namespace except `/health`; an MCP JSON-RPC batch counts once per message; `expensive` routes also count in their own bucket whenever dispatched, including through MCP and abilities. Core routes (`/wp/v2/*`, `/batch/v1`, `/wp-abilities/v1`, the MCP adapter) are limited **only for AI credentials** (plugin-minted Application Passwords and those of AI Site Operator users), against the shared request bucket and never the expensive bucket; `/batch/v1` counts once per sub-request. **Not limited:** core routes called with cookie sessions or ordinary Application Passwords, unauthenticated requests, XML-RPC, WP-CLI, and `/health`. Core's own heavy routes (for example media uploads through `/wp/v2/media`) have no expensive bucket. Put a host or WAF limit in front for those.
- **Denial rows (SEC-18).** Within a minute an identical denial (same action, tool, actor, IP and detail) is written to the audit log once, and one actor+IP gets at most 30 denial rows (`ai_site_connector_audit_denial_limits`). Webhook delivery already queues rows behind a single cron drain event rather than one event per row.
- **Audit-log read tool meta (R5SEC-02).** REST `/diagnostics/audit-log` and MCP `wp_audit_log` return only allow-listed meta keys (error ids, codes, reasons, routes, counts and similar scalars). Exception text, exception class, file:line, Application Password UUIDs, IP hashes and raw non-JSON meta are dropped and named under `meta.redacted`; the admin screen and CSV export keep the full row. Extend the list with `ai_site_connector_audit_public_meta_keys`.

## Things this plugin will never add

- Arbitrary PHP / shell command execution endpoints
- Direct SQL execution endpoints
- Plugin or theme installer endpoints
- File editor endpoints
- Endpoints that bypass `current_user_can()`
- Hidden admin users
- Cron-based callbacks to external command-and-control servers
- Reverse-shell helpers
- Telemetry or analytics
- Pingbacks to a vendor service

If a fork or PR adds any of those, reject it.

## Operational checklist

- [ ] HTTPS enforced site-wide.
- [ ] `ai_site_operator` role used (not Administrator) unless required.
- [ ] Connection pack stored in a password manager, **not** in git, Slack, email, or wiki.
- [ ] Audit log reviewed weekly.
- [ ] Application Password revoked when AI engagement ends.
- [ ] Plugin removed from sites that no longer need AI access.
- [ ] Behind a reverse proxy or CDN with per-password IP allowlists: define `WP_TRUSTED_PROXIES` as a comma-separated list of the proxy IPs/CIDRs (for example `define( 'WP_TRUSTED_PROXIES', '10.0.0.0/8' );`), not `true`. With `true`, `X-Forwarded-For` is trusted from any peer, so a client that reaches the origin directly can claim an allowlisted IP. The self-test (`trusted_proxies` check) warns about this.
