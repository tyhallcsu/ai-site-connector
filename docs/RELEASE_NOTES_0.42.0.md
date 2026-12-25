# Release notes — v0.42.0

The round 30 release after v0.41.0: AI clients no longer get other
users' email address, login name, real name or Gravatar hash from
core's `/wp/v2/users` routes or XML-RPC, and their user searches cannot
match an email or login name; `wp_list_block_parts` reads at most 12200
synced patterns per call whatever the page; and two screen-reader fixes
land in the Setup Wizard and on the Plugins screen (#471–#474).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **User personal data:** for AI credentials and OAuth Bearer AI
  clients, `/wp/v2/users` drops `username`, `email`, `first_name`,
  `last_name`, `nickname`, `registered_date` and `avatar_urls` for every
  user but the client's own. XML-RPC `wp.getUsers` and `wp.getUser` drop
  the same data, and `wp.getAuthors` blanks other users' login names.
  User searches (core and `wp_list_users`) match only ID, slug and
  display name (#473).
- **Bounded block-parts listing:** `wp_list_block_parts` (MCP and
  WP-CLI) reads at most 12200 `wp_block` posts per call. `page` is
  capped at 122, and a listing the cap cuts short returns
  `scan_limit_reached: true` with `next_page` null (#472).
- **Wizard accessibility:** the Role select and the Administrator
  confirmation field are described by their help text, the DANGER
  notice and the exact phrase to type (#474).
- **New-tab cue:** the Installed Plugins row's "GitHub release" link
  says it opens a new tab and sends no referrer (#471).

## Security

- AI clients read every user's email address, login name, real name,
  nickname, registration date and Gravatar hash from `/wp/v2/users` and
  XML-RPC, and could confirm an email or login name through user search
  counts. These are now removed or restricted for AI requests, except on
  the client's own user (#473).

## Upgrade notes

No routes or tools are removed. Check these:

- **User fields for AI clients.** Integrations that read other users'
  `email`, `username`, names or `avatar_urls` through an AI credential
  get users without them; `name`, `slug`, `url` and `roles` remain, and
  `/wp/v2/users/me` and `wp.getProfile` are unchanged. Searches by email
  or login return nothing, and `orderby=email` or `login` sorts by
  display name. Cookie sessions, WP-CLI and other Application Passwords
  are unchanged (#473).
- **`wp_list_users` search.** With `list_users`, `search` no longer
  matches login names (#473).
- **`wp_list_block_parts` pages.** MCP clients that send a `page` above
  122 are refused with `asc_invalid_arguments`. Watch for
  `scan_limit_reached: true` (#472).

## Fixed

- A huge `page` on `wp_list_block_parts` scanned the whole `wp_block`
  table and returned nothing (#472).
- The wizard's Role help, DANGER notice and confirmation phrase were not
  tied to their fields for screen readers (#474).
- The Plugins-row "GitHub release" link opened a new tab without saying
  so (#471).

## Upgrade and rollback

Download `ai-site-connector-v0.42.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.42.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.42.0
```

To roll back, use **Rollback to v0.41.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.41.0 ZIP
from the Releases page. Settings and data are kept. v0.41.0 returns
other users' email addresses and login names to AI clients and lets
`wp_list_block_parts` scan the whole `wp_block` table for a huge page.
