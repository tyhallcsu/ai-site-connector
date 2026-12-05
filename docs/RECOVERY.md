# Recovering from a broken update

How to put a previous version of AI Site Connector back when the plugin
itself cannot help: it causes a fatal error, WordPress paused it in recovery
mode, or wp-admin does not load at all. In all of these cases the plugin's
**Rollback** button (Tools → AI Site Connector → Overview → Updates) is gone,
because the plugin's code is not running.

Settings, the audit log, the AI user and its Application Passwords live in
the database. Replacing the plugin files never touches them.

## What happens automatically

- **"Update now" in the plugin** probes the site through a loopback request
  before and after the update. When the new version fails to re-activate or
  stops the site from answering, the previous version is restored from its
  pre-update backup and the Installed Plugins screen explains why. Hosts that
  block loopback requests skip this check (it never rolls back on a host
  where the probe already failed before the update). Turn it off with
  `define( 'AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK', false );`.
- **WordPress automatic updates** (WordPress 6.6 and later) run WordPress's
  own fatal-error check and restore the previous version on failure.
- **Dashboard → Updates, the Plugins screen and `wp plugin update`** have no
  automatic rollback. Use the steps below if the new version breaks the site.

## Where the backups are

Before every update the plugin copies the installed version to:

```
wp-content/upgrade-backups/ai-site-connector/<version>/
```

The last three versions are kept (at most 50 MB in total). Each complete
backup contains `.asc-backup-manifest.json`, which lists every file's
SHA-256. A directory whose name starts with `.partial-` is an unfinished
copy: never restore it.

## Option 1: restore a backup over SFTP or SSH

Replace `0.14.0` with the version you want back.

```bash
cd /path/to/wordpress/wp-content
ls upgrade-backups/ai-site-connector/          # pick a version directory

# 1. Move the broken copy aside (keep it until the site works again).
mv plugins/ai-site-connector plugins/ai-site-connector.broken

# 2. Copy the backup into place. Copy, do not move, so the backup survives.
cp -a upgrade-backups/ai-site-connector/0.14.0 plugins/ai-site-connector
rm -f plugins/ai-site-connector/.asc-backup-manifest.json

# 3. Confirm the version, then re-activate.
grep -m1 'Version:' plugins/ai-site-connector/ai-site-connector.php
wp plugin activate ai-site-connector            # or Plugins → Activate in wp-admin

# 4. Once the site works, delete the broken copy.
rm -rf plugins/ai-site-connector.broken
```

With SFTP only (no shell): rename `wp-content/plugins/ai-site-connector` to
`ai-site-connector.broken`, download
`wp-content/upgrade-backups/ai-site-connector/<version>/`, upload it as
`wp-content/plugins/ai-site-connector/`, then activate the plugin in wp-admin.

On multisite with network activation, use `wp plugin activate
ai-site-connector --network` (or Network Admin → Plugins).

## Option 2: reinstall a previous release with WP-CLI

Every release on
[GitHub Releases](https://github.com/tyhallcsu/ai-site-connector/releases)
keeps its ZIP and `.sha256`. Verify the checksum, then install over the
broken copy:

```bash
V=0.14.0
curl -fLO "https://github.com/tyhallcsu/ai-site-connector/releases/download/v${V}/ai-site-connector-v${V}.zip"
curl -fLO "https://github.com/tyhallcsu/ai-site-connector/releases/download/v${V}/ai-site-connector-v${V}.zip.sha256"
sha256sum -c "ai-site-connector-v${V}.zip.sha256"      # macOS: shasum -a 256 -c

# --skip-plugins keeps the broken copy from loading while WP-CLI runs.
wp --skip-plugins=ai-site-connector plugin install "./ai-site-connector-v${V}.zip" --force
wp plugin activate ai-site-connector
```

Without WP-CLI, upload the same ZIP under **Plugins → Add New → Upload
Plugin**; WordPress offers to replace the installed copy.

To stay on that version until a fix ships, pin it in `wp-config.php`:

```php
define( 'AI_SITE_CONNECTOR_UPDATE_PIN', '0.14.0' );
```

Remove the line once a fixed release is out.

## Option 3: switch the plugin off

If you only need the site back, rename
`wp-content/plugins/ai-site-connector` (for example to
`ai-site-connector.off`). WordPress deactivates a plugin whose folder is
missing. Rename it back, or follow Option 1 or 2, to restore the AI
connection.

## Keeping the backups private

The plugin writes `index.php` files and an Apache `.htaccess` deny rule into
the backup directory. Nginx ignores `.htaccess`; add an equivalent rule to
the server block:

```nginx
location ^~ /wp-content/upgrade-backups/ {
    deny all;
}
```

A wipe uninstall (`AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL`, or the Audit tab
toggle on a single site) removes `wp-content/upgrade-backups/ai-site-connector`.
A default uninstall keeps it, so the versions above stay available for a
reinstall.

## When a release is withdrawn

If the maintainer withdraws the release you run, the Updates card and the
Installed Plugins row say so with the reason. The updater offers the next
release that is not withdrawn; until a fix is published, roll back with the
**Rollback** button or the steps above. See the withdraw procedure in
[RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md#4-withdraw-yank-a-broken-release).
