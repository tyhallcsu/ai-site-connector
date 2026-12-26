# Release notes — v0.51.0

The round 39 release after v0.50.0: the must-use site guard takes
`unfiltered_html` and `unfiltered_upload` from AI credentials on sites
without the connector; AI edits of classic posts with large inline
scripts no longer time out; the Application Passwords blocker notice
names the real blocker; plain-HTTP sites are told the real fix; and
user creation measures values as core stores them (#521, #522, #523,
#524).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Site guard filters AI writes:** on sites where the connector is
  not running (for example another site of a network), the must-use
  site guard removes `unfiltered_html` and `unfiltered_upload` from AI
  credentials, super admins included, so core's kses filters what they
  save through REST and XML-RPC. Fields they submit unchanged keep
  their stored markup (#524).
- **No more keep-markup timeouts:** AI edits of classic posts with a
  large inline script, many comments or an unterminated tag find the
  stored markup to keep in one scan instead of rescanning
  quadratically (#522).
- **The right blocker name:** the Application Passwords blocker notice
  names AIOS or Solid Security on its button and documentation link
  instead of always saying Wordfence (#523).
- **The real plain HTTP fix:** when WordPress turns Application
  Passwords off on a plain-HTTP site, Credentials and Get Started
  step 1 name HTTPS, or for local development `WP_ENVIRONMENT_TYPE`
  `'local'` plus `AI_SITE_CONNECTOR_ALLOW_HTTP` (#523).
- **Lengths as stored:** the Setup Wizard and `wp ai-connector
  create-user` refuse an email or display name that core's save
  filters would lengthen past its column (for example `&` becoming
  `&amp;`) instead of failing in the database (#521).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check these:

- **Site guard version 5.** Installed copies resync on their own. An
  AI client that relied on saving scripts, iframes or event handlers on
  a site without the connector will now have them stripped. The
  existing filter `ai_site_connector_allow_ai_unfiltered_html` opts
  back in (#524).
- **Get Started CTA.** On plain HTTP where core refuses Application
  Passwords, step 1 links to **Credentials** even when
  `AI_SITE_CONNECTOR_ALLOW_HTTP` is defined (was Overview) (#523).
- **Translations.** The blocker labels and the plain HTTP cause and fix
  strings are new or reworded; update translations from the
  regenerated `.pot` (#523).

## Security

- On a network site without the connector, an AI credential on a super
  admin kept `unfiltered_html` and `unfiltered_upload`, so kses did not
  run on what it saved (R39SEC-01, #524).

## Fixed

- AI edits of classic posts with a large inline script, many comments
  or an unterminated tag could take seconds to minutes and time out
  (#522).
- An email or display name at the length limit containing `&` failed
  with `db_insert_error` (#521).
- The blocker notice said Wordfence for AIOS and Solid Security (#523).
- Plain-HTTP non-local sites were told to define
  `AI_SITE_CONNECTOR_ALLOW_HTTP`, which core ignores there (#523).

## Upgrade and rollback

Download `ai-site-connector-v0.51.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.51.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.51.0
```

To roll back, use **Rollback to v0.50.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.50.0 ZIP
from the Releases page. Settings and data are kept. The v0.50.0 site
guard lets AI credentials keep `unfiltered_html` on sites without the
connector.
