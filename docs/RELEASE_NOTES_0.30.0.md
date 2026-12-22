# Release notes — v0.30.0

The round 18 release after v0.29.0: the single-post export and the ACF
fields reader honour the post-type allowlist, the Setup Wizard requires
`create_users`, and setting a featured image from an upload needs the
update content switch. Where the connector is inactive, the site guard's
own refusal codes now reach clients, and a refusal inside `/batch/v1` on
WordPress 5.6 is no longer a fatal error. `recent-changes` rejects an
unparseable `since`, OpenAPI documents `GET`/`DELETE /mcp` as 405, MCP
audit rows name the right object and the tool catalog is built once per
request. wp-admin now shows when the connector is disabled with WP-CLI
(#383–#390).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Kill switch in wp-admin:** while `wp ai-connector disable` is in
  effect, every tab shows a notice with who turned it off, when, and the
  `wp ai-connector enable --user=<administrator>` command to undo it.
  Overview and Connection Test get a red row, the Permissions tab shows
  the switch state and Diagnostics gains `rest_mcp.disabled` (#387).
- **Site guard codes:** where the connector is inactive, clients get
  `rest_application_password_expired`, `rest_forbidden_scope`,
  `rest_forbidden_ip` or `rest_forbidden_site` instead of 401
  `rest_not_logged_in`. The known gap from 0.28.0 and 0.29.0 is closed
  (#388).
- **WordPress 5.6:** a guard refusal inside `/batch/v1` is a 403 response,
  not a fatal error (#388).
- **recent-changes:** an unparseable `since` is a 400
  `rest_invalid_param` on REST, MCP and WP-CLI instead of being ignored
  (#389).
- **OpenAPI:** `GET`/`DELETE /mcp` are documented as 405 with an `Allow`
  header, and the `POST /mcp` reply lists `text/event-stream`
  (`SPEC_REVISION` 6) (#383).
- **MCP:** audit rows name the created attachment, the redirect or the
  updated attachment instead of a post; a request or batch builds the
  tool catalog once (#385).
- **Admin fixes:** the Permissions intro no longer reverses the logic
  (#387); a filter-locked audit retention form disables its input and the
  filter is not re-run (#386); the API Explorer announces its first Try
  it status (#386); Setup Wizard email errors mark the Email field
  (#390).
- **Tests:** real-HTTP checks that the guard refuses AI credential
  management, also through `/batch/v1`, single-site and multisite (#388),
  and glued `?rest_route=` queries over HTTP (#383).

## Security

- `export_page_content` and `acf_fields` skipped the post-type allowlist,
  so a user with `edit_post` could read privacy requests and hidden plugin
  types through REST, MCP, the `wp://post/{id}` resource and WP-CLI. They
  now refuse them with the same 404 as an unknown id (#389).
- On multisite, a site administrator without `create_users` could create
  network users through the Setup Wizard. The wizard and `create_user()`
  now require `create_users`; WP-CLI stays trusted (#390).
- `set_featured_image` on a media upload changed a post's thumbnail
  without the update content switch. It now needs `write_content`, and
  the previous thumbnail is recorded in the `media_uploaded` audit row
  (#384).

## Upgrade notes

No routes or tools are removed. Check these:

- **Post-type allowlist.** Export one post and `acf_fields` return 404
  `rest_post_invalid_id` for types outside the content inventory
  allowlist (#389).
- **Setup Wizard on multisite.** Site admins without `create_users` see a
  notice instead of the create form; ask a network admin, or enable "Add
  New Users" in Network Settings (#390).
- **Featured image on upload.** Without the update content switch the
  upload succeeds with a `Featured image not set` warning and the
  thumbnail is left alone. Restoring an old image is manual: read
  `previous_thumbnail` from the audit row and set it with
  `wp_update_content featured_image`; no snapshot is taken (#384).
- **recent-changes.** A bad `since` is now a 400, not a full listing
  (#389).
- **MCP audit targets.** Consumers that read `target_type`/`target_id`
  from `mcp_tool_called` rows see attachments and redirects where they
  used to see a post (#385).
- **OpenAPI.** Cached documents are rebuilt (`SPEC_REVISION` 6) (#383).

## Fixed

- Guard refusals reached clients as `rest_not_logged_in` where the
  connector was inactive; a guard refusal in `/batch/v1` was fatal on
  WordPress 5.6 (#388).
- `recent-changes` ignored an unparseable `since` (#389).
- MCP audit rows logged redirect ids and upload parents as posts (#385).
- OpenAPI listed `GET`/`DELETE /mcp` as 200; glued queries with a
  mixed-case namespace were not split (#383).
- The kill switch was invisible in wp-admin; the Permissions intro said
  the reverse of what the switches do (#387).
- The audit retention form re-ran its filter; the first Try it status was
  not announced (#386).
- Wizard email errors were not tied to the Email field (#390).

## Upgrade and rollback

Download `ai-site-connector-v0.30.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.30.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.30.0
```

To roll back, use **Rollback to v0.29.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.29.0 ZIP
from the Releases page. Settings and data are kept. v0.29.0 reinstalls
its own Version 3 site guard, which refuses the same requests but reports
them as 401 `rest_not_logged_in` where the connector is inactive. v0.29.0
also lets single-post export and `acf_fields` read types outside the
allowlist, and lets multisite site admins without `create_users` create
users in the Setup Wizard.
