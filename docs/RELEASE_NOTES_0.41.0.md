# Release notes — v0.41.0

The round 29 release after v0.40.0: AI clients no longer get the
Gravatar avatar URLs (a hash of the commenter's email address) from
core's `/wp/v2/comments` routes, `wp_list_comments` reads at most 12200
comments per call whatever the offset or page, "Find another user" says
what a search matched, and the Export tab lists every `/export` REST
route (#465–#468).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Commenter avatars:** for AI credentials and OAuth Bearer AI
  clients, `author_avatar_urls` is removed from `/wp/v2/comments`
  responses in edit and view context, alongside the email, IP and user
  agent removed in 0.39.0 (#465).
- **Bounded comment listing:** `wp_list_comments` (MCP and WP-CLI)
  reads at most 12200 comments per call. `offset` and `page` are capped
  at 12200, and a listing the cap cuts short returns
  `scan_limit_reached: true` with `has_more` false (#466).
- **User search feedback:** "Find another user" says how many users a
  search matched, that none matched, or that the matches are users whose
  Application Passwords you may not manage. The Credentials tab
  preselects a single manageable match (#467).
- **Export routes:** the Export tab's REST routes table lists all six
  `/export` routes, including `content-inventory` and `bundle`, and
  says which need an administrator (#468).

## Security

- AI clients received `author_avatar_urls` from `/wp/v2/comments`. The
  Gravatar URLs carry a hash of the commenter's email address, bypassing
  the 0.39.0 email strip; view context was not stripped at all. They
  are now removed for AI requests (#465).

## Upgrade notes

No routes or tools are removed. Check these:

- **Comment avatars for AI clients.** Integrations that read
  `author_avatar_urls` through an AI credential get comments without
  them. Cookie sessions, WP-CLI and other Application Passwords are
  unchanged (#465).
- **`wp_list_comments` offsets.** MCP clients that send an `offset` or
  `page` above 12200 are refused with `asc_invalid_arguments`. Watch for
  `scan_limit_reached: true` and narrow by `status`, `post_id` or
  `search` to reach older comments (#466).

## Fixed

- A huge `offset` or `page` on `wp_list_comments` scanned the whole
  comment table (#466).
- A user search gave no result feedback, and the Connection tab could
  preselect a lone match it did not list (#467).
- The Export tab's REST routes table omitted `/export/content-inventory`
  and `/export/bundle` (#468).

## Upgrade and rollback

Download `ai-site-connector-v0.41.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.41.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.41.0
```

To roll back, use **Rollback to v0.40.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.40.0 ZIP
from the Releases page. Settings and data are kept. v0.40.0 returns
commenter avatar URLs to AI clients and lets `wp_list_comments` scan the
whole comment table for a huge offset.
