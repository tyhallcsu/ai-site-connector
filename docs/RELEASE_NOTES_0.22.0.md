# Release notes — v0.22.0

The round 10 release after v0.21.0: a web-port policy for outbound sideload
and webhook URLs, an option to send only the v2 webhook signature, the same
post-type and scope rules for both block readers, disabled sites hidden from
network members, accurate WooCommerce product totals, `tools.listChanged`
that follows credential expiry and allowlist edits, WP-CLI commands for the
remaining agent tools and the MCP read tools, and admin accessibility and
error-reporting fixes (#299–#305).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **WP-CLI parity:** 16 new `wp ai-connector` subcommands:
  `batch-update-content`, `edit-block`, `list-blocks`, `network-sites`,
  `network-site`, `site-manifest`, `media-manifest`, `export-page`,
  `acf-fields`, `woocommerce-products`, `list-menus`, `list-revisions`,
  `get-blocks`, `list-comments`, `list-users` and `list-block-parts`. They
  run the same REST route or MCP read-tool code as the `--user`, so
  permissions, the tool gate, kill switch, read-only mode, dry-run default
  and audit entries all apply. `GET /tools` shows their `cli_command`
  (#305).
- **v2-only webhook signatures:** a new Audit tab setting ("Send only
  X-AISC-Signature-V2", option `ai_site_connector_webhook_v2_only`) or the
  `AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY` constant drops the replayable v1
  `X-AISC-Signature` header. Off by default (#302).
- **API Explorer:** results are announced to screen readers and get focus,
  Try it is disabled while a request runs, and requests time out after 30
  seconds (#304).
- **Docs tab:** links the Cookbook, Error codes, Hosting limits, Webhooks
  and Recovery guides (#304).

## Security

- Media sideload, webhook save and webhook delivery (each redirect hop
  included) refuse ports other than 80, 443, 8080 and 8443 with 400
  `asc_url_port_not_allowed`, so a fetch cannot be pointed at mail, Redis,
  Elasticsearch, SSH or database ports on a public host (#302).
- `GET /content/blocks/<id>` (`wp_list_blocks`) refuses post types without
  `show_in_rest` and posts outside the Application Password's route scope,
  matching `wp_get_blocks` (#300).
- Network members who cannot see the whole network no longer list or look
  up deleted, spam or archived sites (#301). New multisite CI tests check
  that a credential minted on one site obeys the other site's kill switch,
  read-only mode and tool permissions (#301).
- MCP clients get `notifications/tools/list_changed` when an admin edits the
  calling Application Password's expiry, IP allowlist or site allowlist, as
  well as its scopes (#299).

## Upgrade notes

No routes are removed. Check these:

- **Webhook and sideload ports.** A webhook receiver or sideload URL on a
  port other than 80, 443, 8080 or 8443 is refused after the upgrade, and
  deliveries to such a saved receiver stop. Allow the port with the
  `ai_site_connector_allowed_ports` filter (`$ports, $host, $context`)
  before updating, or trust the host with
  `ai_site_connector_url_guard_allow_host`, which skips the port check too
  (#302).
- **v1 webhook signature deprecated.** Both headers are still sent by
  default. Move receivers to `X-AISC-Signature-V2`; `docs/WEBHOOKS.md` has
  the timeline (#302).
- **Block outline.** `GET /content/blocks/<id>` returns 400
  `asc_unsupported_post_type` for non-REST post types, 404 for revisions and
  403 `rest_forbidden_scope` for posts outside a scoped password's routes
  (#300).
- **Network sites.** Non-super-admin callers no longer see deleted, spam or
  archived sites; a lookup returns 404 `asc_site_not_found` (#301).
- **WooCommerce totals.** Product `total`, `total_pages` and `has_more` count
  only products the caller can read, so they may be lower than before
  (#303).

## Fixed

- WooCommerce product listings no longer come back short, because the read
  rule is applied in the query (#303).
- A failed audit log prune writes the database error to the PHP error log
  and shows it in the admin notice (#304).

## Upgrade and rollback

Download `ai-site-connector-v0.22.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.22.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.22.0
```

To roll back, reinstall the v0.21.0 ZIP from the Releases page. Settings
and data are kept. v0.21.0 ignores the `ai_site_connector_webhook_v2_only`
option and sends both signature headers again, and it does not apply the
port policy. The option row stays until an opt-in uninstall wipe.
