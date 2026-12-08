#!/usr/bin/env bash
# QAL-11: prove the admin screens render the same HTML before and after a
# refactor. Renders every admin tab and flash-notice shape through
# AI_Site_Connector_Admin_Page::render_page() on a disposable WordPress
# site and compares the normalised output with tests/admin-snapshots/html/.
#
# Usage:
#   WP_DIR=/path/to/wordpress bash tests/admin-snapshot.sh            # compare
#   WP_DIR=/path/to/wordpress bash tests/admin-snapshot.sh --update   # rewrite snapshots
#
# The site needs an administrator named "admin" and this checkout active as
# the ai-site-connector plugin (a symlink in wp-content/plugins works). The
# harness adds an "ai-snapshot" user, one Application Password and a few
# audit rows the first time it runs; use a throwaway site.
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SNAP_DIR="$ROOT_DIR/tests/admin-snapshots/html"
WP_DIR="${WP_DIR:?Set WP_DIR to a disposable WordPress install with the plugin active}"
WP_CLI_BIN="${WP_CLI_BIN:-$(command -v wp)}"

OUT_DIR="$(mktemp -d "${TMPDIR:-/tmp}/asc-admin-snap.XXXXXX")"
trap 'rm -rf "$OUT_DIR"' EXIT

# Hide PHP deprecations from newer PHP releases: they come from WP-CLI and
# core, not the plugin, and would otherwise land in the rendered HTML.
php -d error_reporting=24575 -d memory_limit=512M "$WP_CLI_BIN" \
	eval-file "$ROOT_DIR/tests/admin-snapshots/render.php" "$OUT_DIR" --path="$WP_DIR"

if [ "${1:-}" = "--update" ]; then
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
	exit 1
fi
