# Release notes — v0.20.0

The round 8 release after v0.19.0: read-only abilities on the official
WordPress MCP adapter by default, webhook delivery health, idempotent inline
uploads, forms that keep their input, revision paging and leaner MCP
output, and build-provenance attestations for the release ZIPs (#278–#284).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Webhook delivery health:** the Audit tab webhook card shows the status,
  queued events, last success, last failure and its message. A failing
  receiver shows up on its first failed attempt (#279).
- **Idempotent inline uploads:** `POST /media/upload` and MCP
  `wp_upload_media_inline` accept an `idempotency_key` (or
  `Idempotency-Key` header), so a retried base64 upload returns the first
  attachment instead of a duplicate (#281).
- **Forms keep input:** after a validation error the Setup Wizard and
  Generate Application Password forms refill what you typed, once.
  Passwords and the Administrator confirmation phrase are never kept (#283).
- **Revision paging:** `wp_list_revisions` counts with one query and pages
  through a stable keyset `cursor` / `next_cursor` (#284).
- **Leaner MCP output:** `wp_get_post` accepts `fields` and `compact`, and
  MCP text blocks are compact JSON (#284).
- **Build provenance:** both release ZIPs carry a GitHub build-provenance
  attestation (#282).

## Security

- The Abilities API publishes only read-only tools to the official
  WordPress MCP adapter unless the site opts in with
  `ai_site_connector_ability_mcp_public`. Every ability execution, refusal
  and error is audited, with argument names only (#278).
- Tests lock in that the "MCP (all tools)" preset and the core proxies
  refuse non-public post types such as `wp_template` (#280).

## Verify a download

Each ZIP still ships with a `.sha256`. With gh 2.68 or later you can also
check its build provenance:

```bash
gh attestation verify ai-site-connector-v0.20.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.20.0
```

The same works for `ai-site-connector-wporg-v0.20.0.zip`. See
`docs/RELEASE_CHECKLIST.md` (Build provenance) (#282).

## Upgrade notes

No routes are removed. Check these:

- **WordPress MCP adapter.** Sites that use the official adapter lose the
  write tools (`update-content`, `trash-content`, `delete-redirect`,
  `search-replace-content`, batch updates and the rest) from its tool list.
  Restore them with
  `add_filter( 'ai_site_connector_ability_mcp_public', '__return_true' );`
  or opt in per tool (README). REST `/wp-abilities/v1` and
  `wp_get_ability()->execute()` are unchanged (#278).
- **Audit rows.** The audit log gains `ability_executed`,
  `ability_denied` and `ability_error` rows (#278).
- **Compact JSON.** MCP tool, error, paged and `resources/read` text blocks
  are no longer pretty-printed. They decode to the same value and
  `structuredContent` is unchanged; clients that matched the text layout
  must parse the JSON instead (#284).
- **Revisions.** `wp_list_revisions` adds `next_cursor`, `has_more` and
  `per_page`; a malformed `cursor` returns 400 `rest_invalid_param` (#284).

## Developer

The `admin-a11y` CI job installs lockfile-pinned axe-core and Playwright
with `npm ci` on Node 22.12, caches Chromium, is time-bounded, and retries
the WordPress login once with diagnostics (#282). The release workflow
attests both ZIPs before publishing and verifies the published assets with
`gh attestation verify` (#282).

## Upgrade and rollback

Download `ai-site-connector-v0.20.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.19.0 ZIP from the Releases page. Settings
and data are kept; the `ai_site_connector_webhook_health` option stays
until uninstall and is ignored by v0.19.0. v0.19.0 publishes every ability
to the MCP adapter again.
