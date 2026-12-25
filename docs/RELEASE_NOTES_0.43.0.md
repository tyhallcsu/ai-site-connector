# Release notes — v0.43.0

The round 31 release after v0.42.0: AI clients can no longer use the
audit-log tool to look up other users by login or email or to read
other users' login names; XML-RPC `wp.getUsers` no longer sorts by login
or email for AI clients; and a refused audit webhook save marks the
refused field inline and returns to the webhook card (#477–#480).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Audit-log tool privacy:** for AI credentials and OAuth Bearer AI
  clients, the audit-log tool (REST `/diagnostics/audit-log`, MCP
  `wp_audit_log`) filters `actor` only by user id or the caller's own
  login or email, blanks `actor_login` on other users' rows, and masks
  other users' logins and emails in `message` and `summary` as `[user]`.
  Every row now carries `actor_name`, the actor's display name (#478).
- **`wp.getUsers` ordering:** AI clients get XML-RPC `wp.getUsers`
  results ordered by display name, never by login name or email (#480).
- **Webhook form errors:** a refused webhook URL or secret shows its
  error under that field, marks it invalid for screen readers and
  returns to the webhook card (#479).
- **"Sign in as" regression tests:** the Connection tab already lists
  AI users without a connector password; tests now pin it (#477).

## Security

- AI clients could look up any user by login or email through the
  audit-log `actor` filter, learn the matching user id, and read or
  search other users' logins and emails in audit rows (#478).
- AI clients could infer where hidden logins and emails fell
  alphabetically from `wp.getUsers` ordering (#480).

## Upgrade notes

No routes or tools are removed. Check these:

- **Audit-log `actor` for AI clients.** Another user's login or email
  is refused with `asc_audit_unknown_actor` (400); use a user id. When
  `actor` was a login or email, `filters.actor_user_id` is not echoed.
  Read `actor_name` instead of `actor_login`, which is blank except on
  the caller's own rows. Free-text `search` no longer matches the text
  of rows that name another user. Cookie sessions, WP-CLI and other
  Application Passwords are unchanged (#478).
- **`wp.getUsers` for AI clients.** Results are in display-name order;
  `orderby=email` or `login` sorts by display name (#480).

## Fixed

- A refused audit webhook save showed its error away from the field
  and did not return to the webhook card (#479).

## Upgrade and rollback

Download `ai-site-connector-v0.43.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.43.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.43.0
```

To roll back, use **Rollback to v0.42.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.42.0 ZIP
from the Releases page. Settings and data are kept. v0.42.0 lets AI
clients look up users by login or email through the audit-log tool and
read other actors' login names there.
