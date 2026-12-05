#!/usr/bin/env bash
# D1: on multisite, authorize_target() requires edit_user on the target. Core
# maps edit_user on any other user to do_not_allow unless the caller has
# manage_network_users (super admin), so a site administrator can no longer
# generate/rotate/revoke Application Passwords for the plugin's AI operator
# user on their own site. Exits 1 while the defect exists, 0 once fixed.
# Needs php (pdo_sqlite), wp-cli and network access (WordPress + SQLite drop-in).
set -euo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
BASE="${TMPDIR:-/tmp}/asc-d1"
rm -rf "$BASE"; mkdir -p "$BASE/wp"
WP="$BASE/wp"
WPBIN="$(command -v wp)"
wp() { php -d memory_limit=1024M -d error_reporting=24575 "$WPBIN" "$@"; }
wp core download --path="$WP" --quiet --force
SQ="$BASE/sqlite.zip"
curl -fsSL -o "$SQ" https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
unzip -q -o "$SQ" -d "$WP/wp-content/plugins"
SQDIR="$WP/wp-content/plugins/sqlite-database-integration"
sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQDIR#g" -e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#g" "$SQDIR/db.copy" > "$WP/wp-content/db.php"
wp config create --path="$WP" --dbname=asc_d1 --dbuser=x --dbpass=x --dbhost=localhost --skip-check --quiet
wp core multisite-install --path="$WP" --url=http://localhost --title=D1 --admin_user=admin --admin_password=d1-only --admin_email=admin@example.invalid --skip-email --skip-config --quiet
wp config set MULTISITE true --raw --path="$WP" --quiet
wp config set SUBDOMAIN_INSTALL false --raw --path="$WP" --quiet
wp config set DOMAIN_CURRENT_SITE localhost --path="$WP" --quiet
wp config set PATH_CURRENT_SITE / --path="$WP" --quiet
wp config set SITE_ID_CURRENT_SITE 1 --raw --path="$WP" --quiet
wp config set BLOG_ID_CURRENT_SITE 1 --raw --path="$WP" --quiet
wp site create --path="$WP" --slug=second --quiet
rsync -a --exclude='.git/' --exclude='vendor/' --exclude='build/' --exclude='.review/' "$REPO/" "$WP/wp-content/plugins/ai-site-connector/"
wp plugin activate ai-site-connector --network --path="$WP" --quiet
wp eval-file "$REPO/.review/repro/auth-D1-site-admin-check.php" --path="$WP" --user=admin
