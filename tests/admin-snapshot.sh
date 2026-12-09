#!/usr/bin/env bash
# QAL-11: prove the admin screens render the same HTML before and after a
# refactor. Renders every admin tab and flash-notice shape through
# AI_Site_Connector_Admin_Page::render_page() on a disposable WordPress
# site and compares the normalised output with tests/admin-snapshots/html/.
#
# Usage:
#   bash tests/admin-snapshot.sh --install            # fresh pinned site, compare (CI)
#   bash tests/admin-snapshot.sh --install --update   # fresh pinned site, rewrite snapshots
#   WP_DIR=/path/to/wordpress bash tests/admin-snapshot.sh            # existing site, compare
#   WP_DIR=/path/to/wordpress bash tests/admin-snapshot.sh --update   # existing site, rewrite
#
# --install builds a throwaway site the same way every time, so local runs and
# CI produce the same bytes: WordPress $ASC_SNAPSHOT_WP_VERSION (default
# below), plain permalinks, an "admin" administrator, this checkout copied in
# and activated. It needs MySQL; it DROPS and recreates the database named by
# WP_DB_NAME (default asc_admin_snapshot). WP_DB_USER, WP_DB_PASSWORD and
# WP_DB_HOST (host or host:port) work as in tests/runtime-smoke.sh.
#
# Without --install the site needs an administrator named "admin" and this
# checkout active as the ai-site-connector plugin (a symlink in
# wp-content/plugins works). The harness adds an "ai-snapshot" user, one
# Application Password and a few audit rows the first time it runs; use a
# throwaway site. Output from another WordPress version or a site with other
# data will differ.
#
# Release- and machine-varying strings (plugin, WordPress, PHP and theme
# versions, PHP ini values, nonces, ids, dates) are replaced with
# placeholders in render.php, so a version bump does not change snapshots.
set -Eeuo pipefail

# WordPress version the committed snapshots were rendered on. Core markup
# (buttons, notices, the default theme) differs between releases, so the
# comparison only holds on this version.
ASC_SNAPSHOT_WP_VERSION="${ASC_SNAPSHOT_WP_VERSION:-6.9}"

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SNAP_DIR="$ROOT_DIR/tests/admin-snapshots/html"
WP_CLI_BIN="${WP_CLI_BIN:-$(command -v wp)}"

INSTALL=0
UPDATE=0
for arg in "$@"; do
	case "$arg" in
		--install) INSTALL=1 ;;
		--update) UPDATE=1 ;;
		*)
			echo "Unknown argument: $arg (expected --install and/or --update)" >&2
			exit 2
			;;
	esac
done

# Hide PHP deprecations from newer PHP releases: they come from WP-CLI and
# core, not the plugin, and would otherwise land in the rendered HTML.
wp_cli() {
	php -d error_reporting=24575 -d memory_limit=512M "$WP_CLI_BIN" "$@"
}

OUT_DIR="$(mktemp -d "${TMPDIR:-/tmp}/asc-admin-snap.XXXXXX")"
SITE_DIR=""
cleanup() {
	rm -rf "$OUT_DIR"
	if [ -n "$SITE_DIR" ]; then
		rm -rf "$SITE_DIR"
	fi
}
trap cleanup EXIT

if [ "$INSTALL" -eq 1 ]; then
	DB_NAME="${WP_DB_NAME:-asc_admin_snapshot}"
	DB_USER="${WP_DB_USER:-root}"
	DB_PASSWORD="${WP_DB_PASSWORD:-root}"
	DB_HOST="${WP_DB_HOST:-127.0.0.1}"
	mysql_args=(-h "${DB_HOST%%:*}" -u "$DB_USER")
	if [ "${DB_HOST#*:}" != "$DB_HOST" ]; then
		mysql_args+=(-P "${DB_HOST#*:}")
	fi
	if [ -n "$DB_PASSWORD" ]; then
		mysql_args+=("-p${DB_PASSWORD}")
	fi
	for _ in $(seq 1 30); do
		if mysqladmin "${mysql_args[@]}" ping --silent >/dev/null 2>&1; then
			break
		fi
		sleep 2
	done
	mysql "${mysql_args[@]}" -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`; CREATE DATABASE \`${DB_NAME}\` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

	SITE_DIR="$(mktemp -d "${TMPDIR:-/tmp}/asc-admin-snap-wp.XXXXXX")"
	WP_DIR="$SITE_DIR"
	echo "Installing WordPress ${ASC_SNAPSHOT_WP_VERSION} for the admin snapshots."
	wp_cli core download --path="$WP_DIR" --version="$ASC_SNAPSHOT_WP_VERSION" --locale=en_US --quiet --force
	wp_cli config create --path="$WP_DIR" --dbname="$DB_NAME" --dbuser="$DB_USER" \
		--dbpass="$DB_PASSWORD" --dbhost="$DB_HOST" --skip-check --quiet --extra-php <<'PHP'
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'AI_SITE_CONNECTOR_ALLOW_HTTP', true );
PHP
	wp_cli core install --path="$WP_DIR" --url="http://127.0.0.1:8799" \
		--title="AI Site Connector Admin Snapshots" --admin_user=admin \
		--admin_password='admin-password-please-ignore' --admin_email=admin@example.test \
		--skip-email --quiet
	mkdir -p "$WP_DIR/wp-content/plugins/ai-site-connector"
	rsync -a --exclude='.git' --exclude='vendor/' --exclude='node_modules/' --exclude='.tmp/' \
		--exclude='build/' --exclude='dist/' --exclude='tests/' \
		"$ROOT_DIR/" "$WP_DIR/wp-content/plugins/ai-site-connector/"
	wp_cli plugin activate ai-site-connector --path="$WP_DIR" --quiet
fi
WP_DIR="${WP_DIR:?Set WP_DIR to a disposable WordPress install with the plugin active, or pass --install}"

wp_cli eval-file "$ROOT_DIR/tests/admin-snapshots/render.php" "$OUT_DIR" --path="$WP_DIR"

if [ "$UPDATE" -eq 1 ]; then
	mkdir -p "$SNAP_DIR"
	rm -f "$SNAP_DIR"/*.html
	cp "$OUT_DIR"/*.html "$SNAP_DIR"/
	echo "Updated $(find "$SNAP_DIR" -name '*.html' | wc -l | tr -d ' ') snapshots in tests/admin-snapshots/html/."
	exit 0
fi

if diff -ru "$SNAP_DIR" "$OUT_DIR"; then
	echo "Admin HTML matches all $(find "$SNAP_DIR" -name '*.html' | wc -l | tr -d ' ') snapshots."
else
	echo "Admin HTML differs from tests/admin-snapshots/html/ (see diff above)." >&2
	echo "If the change is intended, regenerate: bash tests/admin-snapshot.sh --install --update" >&2
	exit 1
fi
