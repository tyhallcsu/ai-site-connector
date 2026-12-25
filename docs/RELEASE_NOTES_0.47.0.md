# Release notes — v0.47.0

The round 35 release after v0.46.0: AI clients can no longer install
plugins or change the status of any plugin through core's plugins
route, and MCP `tools/list` marks the two tools that reach other hosts
as open-world (#499, #503).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **No plugin management by AI clients:** AI credentials and OAuth
  Bearer AI clients get 403 `ai_site_connector_plugin_protected` for
  any non-read request to core's `/wp/v2/plugins` routes: installing a
  plugin (`POST /wp/v2/plugins`, which with `status=active` also
  activates it) and activating, deactivating or deleting any plugin,
  including inside a `/batch/v1` sub-request. Each refusal is written
  to the audit log as `ai_credential_blocked`, reason
  `plugin_management` (or `connector_plugin_change` for AI Site
  Connector itself) (#499).
- **Opt-in filter:** `ai_site_connector_allow_ai_plugin_management`
  (return true; receives route, method and params) lets AI clients
  manage other plugins under core's own capability checks. AI Site
  Connector stays protected either way (#499).
- **Honest MCP hints:** `wp_upload_media` (downloads any public
  http(s) URL) and `wp_purge_cache` (calls third-party purge APIs such
  as Cloudflare when configured) now report `openWorldHint: true`;
  every other tool stays false (#503).

## Security

- The v0.46.0 guard covered only the connector's own plugin entry. An
  AI client on an Administrator could still install and activate a
  plugin, for example one that runs supplied PHP, and use it to
  deactivate or unhook the connector (#499).

## Upgrade notes

No routes, tools or commands are removed. Check these:

- **Plugin installs and status changes by AI clients.** Automations
  that install, activate, deactivate or delete plugins through an AI
  credential must use wp-admin or WP-CLI, or a site owner can opt other
  plugins back in with the filter above. Reads, cookie sessions and
  WP-CLI are unchanged (#499).
- **MCP tool list.** Clients see `openWorldHint` change for
  `wp_upload_media` and `wp_purge_cache`, and the tool-list signature
  changes. Clients that auto-approve closed-world tools may ask before
  running these two (#503).

## Fixed

- MCP `tools/list` reported every tool as closed-world, including the
  URL downloader and the third-party cache purge (#503).

## Upgrade and rollback

Download `ai-site-connector-v0.47.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.47.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.47.0
```

To roll back, use **Rollback to v0.46.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.46.0 ZIP
from the Releases page. Settings and data are kept. v0.46.0 lets AI
clients with plugin capabilities install plugins and activate,
deactivate or delete plugins other than the connector through core's
plugins route.
