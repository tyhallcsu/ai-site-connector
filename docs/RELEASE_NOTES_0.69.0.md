# Release notes — v0.69.0

The round 56 release after v0.68.0: AI credentials can no longer
rebuild hidden login names from user search or sort (#639), MCP catalog
tools accept a JSON null for an optional argument (#637), media
listings stop loading attachment parents one at a time (#638), and the
audit digest email gets its day count right (#636).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Hidden login names stay hidden:** user search and name sorts for
  AI credentials with `list_users` run on the same masked display name
  the responses show (R56SEC-01, #639).
- **Null arguments accepted:** MCP catalog tools treat a JSON `null`
  argument as not provided instead of returning 400 (R56API-01, #637).
- **Fewer queries:** the media manifest, media audit and duplicate scan
  load attachment parents in one query per page (R56QA-01, #638).

## Upgrade notes

No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Check this:

- **User search and sort.** For AI credentials with `list_users`, a
  display-name search on core `GET /wp/v2/users` and `wp_list_users`
  no longer finds a user whose display name is their login and who has
  no public posts, and name sorts (also XML-RPC `wp.getUsers`) order
  that user as an empty name. These queries skip core's user-query
  cache. Sign-ins without `list_users` are unchanged (#639).
- **Null MCP arguments.** A `null` value of a declared catalog tool
  argument, also inside nested objects and list items, is dropped
  before the REST call. Nulls inside free-form objects such as
  `wp_update_content` `changes` are kept, so `changes.meta`
  `{key: null}` still deletes a meta key (#637).
- **Translations.** The digest summary line uses a new
  `%1$s in the last %2$s.` template and a `%d day` / `%d days` plural
  (#636).

## Security

- An AI client with `list_users` could confirm substrings of hidden
  login names with wildcard display-name searches or the row order of
  a name sort. Search and ORDER BY now use
  `AI_Site_Connector_Permissions::masked_display_name_sql()`, which
  blanks the name exactly where the response does (R56SEC-01, #639).

## Fixed

- `dispatch_tool()` forwarded null arguments that validation had
  already treated as absent, so core REST sanitisation refused them
  with `rest_invalid_param` (R56API-01, #637).
- `can_read_attachment()` loaded each attachment's parent post with
  its own query. A new `AI_Site_Connector_Export::prime_attachment_parents()`
  primes them per page; in the large-library test the completing
  duplicate-scan call fell from 5251 queries to 252 (R56QA-01, #638).
- The digest read "5 events in the last 1 days." and "1 event in the
  last 7 day."; each count is now pluralised on its own (R56UX-01,
  #636).

## Upgrade and rollback

Download `ai-site-connector-v0.69.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.69.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.69.0
```

To roll back, use **Rollback to v0.68.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.68.0 ZIP
from the Releases page. Settings and data are kept.
