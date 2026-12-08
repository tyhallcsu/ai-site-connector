# Release notes — v0.17.0

The round-3 release after v0.16.1: new MCP tools and prompts, WP-CLI
commands, content-change webhook events, admin accessibility work and another
round of security fixes (#226–#237, #239, #241, #242).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **New MCP read tools:** `wp_list_menus`, `wp_list_revisions`,
  `wp_get_blocks`, `wp_list_comments`, `wp_list_users`,
  `wp_list_block_parts`, `wp_list_blocks`, `wp_network_sites`,
  `wp_network_site`, and `wp_acf_fields` / `wp_woocommerce_products` when
  those plugins are active (#231, #232).
- **Safer editing:** batch content updates and single-block edits, dry run
  first, with rollback (#232). MCP prompts walk an agent through the same
  flow (#231).
- **WP-CLI:** `wp ai-connector cache-purge`, `media-sideload`,
  `recent-changes`, `site-report`, `stuck-snapshots`, and
  `generate-password --scopes=preset:mcp_all_tools` (#233, #235).
- **Webhooks:** opt-in events for content an AI publishes, updates, trashes,
  restores, rolls back or search-replaces (#229).
- **Admin accessibility:** dismissible notices, fieldset legends, no inline
  scripts or styles (webhook card styles excepted), high-contrast support
  (#229, #233).
- **SEO:** `noindex` writes for Rank Math, Yoast and SEOPress (#236).

## Security

- Replay-resistant webhook signatures (#229).
- Per-form admin nonces, except the two webhook forms (#233).
- Raw client IPs are no longer stored by default (#230).
- URL guard blocks more IPv6 forms of private addresses; IPv4 allowlists
  match IPv4-mapped clients (#230).
- Internal MCP errors, backup audit rows and webhooks no longer expose
  exception text or server paths (#230, #231).

## Upgrade notes

No breaking changes to existing routes are intended. Check these:

- **429 `Retry-After` on cache purge.** A second agent purge (REST or MCP)
  within 30 seconds gets 429 with a `Retry-After` header. The admin button
  and WP-CLI are not limited. Change the window with
  `ai_site_connector_cache_purge_cooldown` (0 turns it off) (#230).
- **Webhook signature headers.** With a shared secret set, each delivery
  attempt adds:
  - `X-AISC-Timestamp`: Unix time of the attempt.
  - `X-AISC-Nonce`: 32 random hex characters.
  - `X-AISC-Signature-V2`: `sha256=` + hex HMAC-SHA256 of
    `timestamp + "." + nonce + "." + raw body`.

  `X-AISC-Signature` (body only) is unchanged, so existing receivers keep
  working. Move them to V2, reject timestamps more than 300 seconds off, and
  reject repeated nonces. See [`WEBHOOKS.md`](WEBHOOKS.md) (#229).
- **Existing "MCP (all tools)" passwords** keep their stored scopes. Create a
  new one to use the new tools (#231, #232).
- **Audit IPs.** To keep raw IPs, return true from
  `ai_site_connector_store_raw_ip` (#230).
- **Export bundle.** REST and MCP calls may return `complete: false` with a
  `pending` list after 45 seconds; `time_budget=0` removes the limit (#228).
- **Audit digest sender.** The forced `From` header is gone; your mail
  settings choose the sender (#228).

## Developer

REST controller split into `includes/rest/` with unchanged routes (#241);
admin page split into `includes/admin/` (#242). Coverage floors, dependency
audits, `bin/ci-local.sh` and a report-only axe check (#233, #237). Release
ZIP budget raised to 640 KiB (#239).

## Upgrade and rollback

Download `ai-site-connector-v0.17.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.16.1 ZIP from the Releases page. Settings
and data are kept.
