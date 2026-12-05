#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ZIP_PATH="$("$ROOT_DIR/bin/build-release-zip.sh" "${1:-}")"
LISTING="$(mktemp)"

unzip -Z1 "$ZIP_PATH" > "$LISTING"

require_file() {
	local path="$1"
	if ! grep -Eq "^${path}$" "$LISTING"; then
		echo "Release ZIP missing required file: $path" >&2
		exit 1
	fi
}

forbid_path() {
	local pattern="$1"
	if grep -Eq "$pattern" "$LISTING"; then
		echo "Release ZIP contains forbidden path matching: $pattern" >&2
		grep -E "$pattern" "$LISTING" >&2
		exit 1
	fi
}

require_file 'ai-site-connector/ai-site-connector.php'
require_file 'ai-site-connector/uninstall.php'
require_file 'ai-site-connector/includes/class-plugin.php'
require_file 'ai-site-connector/includes/class-roles.php'
require_file 'ai-site-connector/includes/class-user-manager.php'
require_file 'ai-site-connector/includes/class-application-passwords.php'
require_file 'ai-site-connector/includes/class-app-password-meta.php'
require_file 'ai-site-connector/includes/class-app-password-resolver.php'
require_file 'ai-site-connector/includes/class-connection-pack-token.php'
require_file 'ai-site-connector/includes/class-usage-tracker.php'
require_file 'ai-site-connector/includes/class-audit-webhook.php'
require_file 'ai-site-connector/includes/class-rate-limiter.php'
require_file 'ai-site-connector/includes/class-openapi.php'
require_file 'ai-site-connector/includes/class-idempotency.php'
require_file 'ai-site-connector/includes/class-discovery.php'
require_file 'ai-site-connector/examples/mcp-server/package.json'
require_file 'ai-site-connector/examples/mcp-server/index.mjs'
require_file 'ai-site-connector/examples/mcp-server/README.md'
require_file 'ai-site-connector/includes/class-rest-controller.php'
require_file 'ai-site-connector/includes/class-audit-log.php'
require_file 'ai-site-connector/includes/class-audit-digest.php'
require_file 'ai-site-connector/includes/class-permissions.php'
require_file 'ai-site-connector/includes/class-diagnostics.php'
require_file 'ai-site-connector/includes/class-seo-abstraction.php'
require_file 'ai-site-connector/includes/class-content-inventory.php'
require_file 'ai-site-connector/includes/class-media-audit.php'
require_file 'ai-site-connector/includes/class-link-scanner.php'
require_file 'ai-site-connector/includes/class-export-bundle.php'
require_file 'ai-site-connector/includes/class-content-update.php'
require_file 'ai-site-connector/includes/class-taxonomies.php'
require_file 'ai-site-connector/includes/class-cache.php'
require_file 'ai-site-connector/includes/class-media.php'
require_file 'ai-site-connector/includes/class-export.php'
require_file 'ai-site-connector/includes/class-admin-page.php'
require_file 'ai-site-connector/includes/class-connection-formats.php'
require_file 'ai-site-connector/includes/class-updater.php'
require_file 'ai-site-connector/includes/class-backup-manager.php'
require_file 'ai-site-connector/includes/class-api-explorer.php'
require_file 'ai-site-connector/includes/class-onboarding.php'
require_file 'ai-site-connector/includes/class-access-preview.php'
require_file 'ai-site-connector/includes/class-mcp-server.php'
require_file 'ai-site-connector/includes/class-wp-cli.php'
require_file 'ai-site-connector/assets/admin.css'
require_file 'ai-site-connector/assets/admin.js'
require_file 'ai-site-connector/assets/ai-site-connector-mark-128.png'
require_file 'ai-site-connector/scripts/diagnose-hosting-auth.sh'
require_file 'ai-site-connector/readme.txt'
require_file 'ai-site-connector/README.md'
require_file 'ai-site-connector/LICENSE'
require_file 'ai-site-connector/languages/ai-site-connector\.pot'

forbid_path 'ai-site-connector/\.git'
forbid_path 'ai-site-connector/\.github/'
forbid_path 'ai-site-connector/bin/'
forbid_path 'ai-site-connector/scripts/runtime-test-local\.sh$'
forbid_path 'ai-site-connector/tests/'
forbid_path 'ai-site-connector/vendor/'
forbid_path 'ai-site-connector/node_modules/'
forbid_path 'ai-site-connector/build/'
forbid_path 'ai-site-connector/dist/'
forbid_path 'ai-site-connector/composer\.(json|lock)$'
forbid_path 'ai-site-connector/phpcs\.xml'
forbid_path 'ai-site-connector/TESTING_CHECKLIST\.md$'
forbid_path 'ai-site-connector/assets/brand/'
forbid_path 'ai-site-connector/(connection-pack\.json|[^/]+-connection-pack\.json|.*\.connection-pack\.json)$'
forbid_path 'ai-site-connector/\.env'
forbid_path 'ai-site-connector/handoff\.md$'
forbid_path 'ai-site-connector/progress\.json$'
forbid_path 'ai-site-connector/\.review/'

# Allowlist of top-level entries: anything else (stray scratch files, logs,
# local directories) fails the build.
unexpected="$(awk -F/ 'NF >= 2 && $2 != "" { print $2 }' "$LISTING" | sort -u \
	| grep -vxE 'ai-site-connector\.php|uninstall\.php|readme\.txt|README\.md|CHANGELOG\.md|SECURITY\.md|LICENSE|assets|docs|examples|includes|languages|scripts' || true)"
if [ -n "$unexpected" ]; then
	echo "Release ZIP contains unexpected top-level entries:" >&2
	printf '%s\n' "$unexpected" >&2
	exit 1
fi
forbid_path 'ai-site-connector/docs/development/'
# Maintainer-only docs stay in the repo; they cost ZIP budget (#125).
forbid_path 'ai-site-connector/CONTRIBUTING.md'
forbid_path 'ai-site-connector/docs/BRAND_ASSETS.md'
forbid_path 'ai-site-connector/docs/ICON_ARTWORK.md'
forbid_path 'ai-site-connector/docs/README_ARTWORK.md'
forbid_path 'ai-site-connector/docs/RELEASE_CHECKLIST.md'

# Size budget (#125): brand sources once made the ZIP 4x larger. Raised
# from 400 to 512 KiB once the security and updater lanes (code, docs, POT)
# took the ZIP to ~408 KB; a 4x blowup still trips it.
ZIP_BYTES="$(wc -c < "$ZIP_PATH" | tr -d '[:space:]')"
if [ "$ZIP_BYTES" -gt 524288 ]; then
	echo "Release ZIP is $ZIP_BYTES bytes; the budget is 512 KiB (#125)." >&2
	exit 1
fi
MARK_BYTES="$(unzip -p "$ZIP_PATH" ai-site-connector/assets/ai-site-connector-mark-128.png | wc -c | tr -d '[:space:]')"
if [ "$MARK_BYTES" -gt 20480 ]; then
	echo "Admin header mark is $MARK_BYTES bytes; the budget is 20 KiB (#125)." >&2
	exit 1
fi

VERSION="$(
	grep -E '^[[:space:]]*\*[[:space:]]*Version:' "$ROOT_DIR/ai-site-connector.php" \
		| head -1 \
		| sed -E 's/.*Version:[[:space:]]*//' \
		| tr -d '[:space:]'
)"

if ! grep -q "Stable tag: ${VERSION}" "$ROOT_DIR/readme.txt"; then
	echo "readme.txt Stable tag does not match plugin version ${VERSION}." >&2
	exit 1
fi

# WordPress.org variant (directory guideline 8): the same package minus the
# GitHub self-updater and the backup/rollback manager, with no code path
# that updates the plugin from outside WordPress.org.
WPORG_ZIP="$("$ROOT_DIR/bin/build-release-zip.sh" --wporg "${1:-}")"
WPORG_LISTING="$(mktemp)"
unzip -Z1 "$WPORG_ZIP" > "$WPORG_LISTING"
if ! diff <(grep -vxE 'ai-site-connector/includes/class-(updater|backup-manager)\.php' "$LISTING") "$WPORG_LISTING" >&2; then
	echo "WordPress.org ZIP must equal the release ZIP minus class-updater.php and class-backup-manager.php." >&2
	exit 1
fi
if grep -qxE 'ai-site-connector/includes/class-(updater|backup-manager)\.php' "$WPORG_LISTING"; then
	echo "WordPress.org ZIP contains the self-updater or backup manager." >&2
	exit 1
fi
if unzip -p "$WPORG_ZIP" 'ai-site-connector/*.php' | grep -nE "pre_set_site_transient_update_plugins|upgrader_pre_download|upgrader_pre_install|api\.github\.com/repos|/releases/download/" >&2; then
	echo "WordPress.org ZIP still contains self-update code." >&2
	exit 1
fi

# OPS-02: the GitHub build pins updates to this repository; the
# WordPress.org build must not carry the header (the directory rejects it).
UPDATE_URI_RE='^[[:space:]]*\*[[:space:]]*Update URI:[[:space:]]*https://github\.com/tyhallcsu/ai-site-connector$'
if ! unzip -p "$ZIP_PATH" ai-site-connector/ai-site-connector.php | grep -qE "$UPDATE_URI_RE"; then
	echo "Release ZIP main file has no 'Update URI: https://github.com/tyhallcsu/ai-site-connector' header." >&2
	exit 1
fi
if unzip -p "$WPORG_ZIP" ai-site-connector/ai-site-connector.php | grep -q 'Update URI:'; then
	echo "WordPress.org ZIP main file still declares an Update URI header." >&2
	exit 1
fi
if ! unzip -p "$WPORG_ZIP" ai-site-connector/ai-site-connector.php | grep -qE '^[[:space:]]*\*[[:space:]]*Version:'; then
	echo "WordPress.org ZIP main file lost its plugin header." >&2
	exit 1
fi

echo "Release ZIP smoke test passed: $ZIP_PATH"
echo "WordPress.org ZIP smoke test passed: $WPORG_ZIP"
