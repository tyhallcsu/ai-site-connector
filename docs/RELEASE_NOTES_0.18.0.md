# Release notes — v0.18.0

The round 4–6 release after v0.17.0: tighter MCP write scopes, one access
model for tool lists, a refresh for older "MCP (all tools)" passwords, a
safer audit-log read tool, and CI on a committed lock file and WordPress 7.2
(#247–#253, #255–#259, #261–#265).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Preset refresh:** passwords saved with an older "MCP (all tools)"
  preset are flagged on the Credentials tab. **Update MCP preset scopes** or
  `wp ai-connector refresh-mcp-preset [--dry-run]` brings them up to date;
  hand-edited passwords are never touched (#251, #262).
- **One tool access model:** MCP `tools/list`, `resources/list`,
  `wp_whoami`, `GET /tools` and the Abilities API share one check that
  applies route scopes, read-only mode and the disable switch. `wp_whoami`
  adds `route_scoped` and a per-tool `tools` map (#261).
- **Block tools:** `wp_list_blocks` is the canonical reader for
  `wp_edit_block`; `wp_get_blocks` returns the same paths as a tree (#249).
- **Error codes:** every `asc_*` code has a canonical
  `ai_site_connector_*` alias (#263).
- **Admin:** the diagnostic report redaction filter covers every entry
  point, and the Connection tab prompt names the AI user, not the signed-in
  admin (#265).
- **Smaller ZIP:** about 595 KB to 538 KB (#256).

## Security

- MCP write proxies and the preset no longer reach templates, template
  parts, global styles, navigation, fonts, reusable blocks or attachments
  (#262).
- The audit-log read tool drops exception text, file:line, credential UUIDs
  and IP hashes from meta (#264).
- Heavy routes (batch update, search-replace, media audit, sideload,
  inventory export) count against the expensive rate-limit bucket (#264).
- Webhook forms verify their own nonces (#247).

## Upgrade notes

No routes are removed. Check these:

- **Structural post types.** `wp_create_post` / `wp_update_post` return 400
  `asc_unsupported_post_type` for non-content types; a preset password gets
  403 on `POST /wp/v2/templates`, `/global-styles`, `/navigation`, `/blocks`
  and `/media`. Older preset passwords keep those scopes until refreshed
  (#262).
- **Scoped tool lists.** A route-scoped password now sees out-of-scope tools
  as unavailable (`reason=scope_off`) in `tools/list` and `wp_whoami` (#261).
- **`GET /tools` verdicts.** Dry-run tools with write permission off report
  `allowed=true, dry_run_only=true`; admin-only tools report
  `allowed=false, reason=wp_cap` (#261).
- **Audit-log meta.** Non-allow-listed keys are listed under
  `meta.redacted`. Add keys with `ai_site_connector_audit_public_meta_keys`
  (#264).
- **Rate limits.** If agents run many batch updates or search-replaces,
  check the expensive bucket limit; `ai_site_connector_rate_limits` still
  overrides the defaults (#264).
- **Diagnostic redaction.** An `ai_site_connector_diagnostic_report` filter
  now also changes REST, MCP and WP-CLI site reports (#265).

## Developer

Tested up to WordPress 7.2, with CI runtime rows for 7.2 and PHPStan clean on
`wordpress-stubs` 7.2 (#253). CI installs a committed `composer.lock` and a
weekly drift workflow checks the latest dependencies (#255); runners pinned
to `ubuntu-24.04` (#259). The axe check is blocking and admin snapshots are
compared in CI (#248); coverage floors reset (#250); PHPCS excludes anchored
and WP-CLI deprecation noise filtered in smoke tests (#252); dev stack on
WordPress 7.2 (#257); Plugin Check and PHPStan baseline debt reduced (#258).

## Upgrade and rollback

Download `ai-site-connector-v0.18.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.17.0 ZIP from the Releases page. Settings
and data are kept.
