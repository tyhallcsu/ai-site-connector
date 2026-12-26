#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ZIP_PATH="$("$ROOT_DIR/bin/build-release-zip.sh" "${1:-}")"
LISTING="$(mktemp)"
WPORG_LISTING=""
trap 'rm -f "$LISTING" "${WPORG_LISTING:-}"' EXIT

unzip -Z1 "$ZIP_PATH" > "$LISTING"

require_file() {
	local path="$1"
	if ! grep -Fxq "$path" "$LISTING"; then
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
# R17QA-03: the site guard template. Without it ensure_site_guard() fails
# quietly on is_readable() and every restricted password falls back to
# hash wrapping, so the guard never installs on any site.
require_file 'ai-site-connector/mu-plugin/site-guard.php'
# New implementation files must automatically join the completeness check.
while IFS= read -r -d '' file; do
	require_file "ai-site-connector/${file#"$ROOT_DIR/"}"
done < <(find "$ROOT_DIR/includes" -type f -name '*.php' -print0)
require_file 'ai-site-connector/includes/class-plugin.php'
require_file 'ai-site-connector/includes/class-roles.php'
require_file 'ai-site-connector/includes/class-user-manager.php'
require_file 'ai-site-connector/includes/class-application-passwords.php'
require_file 'ai-site-connector/includes/class-app-password-meta.php'
require_file 'ai-site-connector/includes/class-app-password-resolver.php'
require_file 'ai-site-connector/includes/class-connection-pack-token.php'
require_file 'ai-site-connector/includes/class-secret-box.php'
require_file 'ai-site-connector/includes/class-usage-tracker.php'
require_file 'ai-site-connector/includes/class-audit-webhook.php'
require_file 'ai-site-connector/includes/class-rate-limiter.php'
require_file 'ai-site-connector/includes/class-openapi.php'
require_file 'ai-site-connector/includes/class-idempotency.php'
require_file 'ai-site-connector/includes/class-discovery.php'
require_file 'ai-site-connector/assets/admin.css'
require_file 'ai-site-connector/assets/admin.js'
require_file 'ai-site-connector/assets/ai-site-connector-mark-128.png'
require_file 'ai-site-connector/readme.txt'
require_file 'ai-site-connector/LICENSE'
# docs/RECOVERY.md: the updater's failed-rollback notice names that path,
# and a site that cannot reach wp-admin may need the local copy.
require_file 'ai-site-connector/docs/RECOVERY.md'
# ZIP-BUDGET: the POT is a release asset; index.php keeps the Domain Path
# folder (Plugin Check requires it to exist).
require_file 'ai-site-connector/languages/index.php'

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
# ZIP-BUDGET: developer material, the changelog, the security policy and
# the translation template stay in the repository (the POT is a release
# asset). CHANGELOG.md, SECURITY.md and examples/ are also kept out by the
# top-level allowlist below; these checks name the rule when they fail.
forbid_path 'ai-site-connector/languages/[^/]+\.pot$'
forbid_path 'ai-site-connector/(examples|scripts)/'
forbid_path 'ai-site-connector/(CHANGELOG|SECURITY)\.md$'

# Allowlist of top-level entries: anything else (stray scratch files, logs,
# local directories) fails the build.
unexpected="$(awk -F/ 'NF >= 2 && $2 != "" { print $2 }' "$LISTING" | sort -u \
	| grep -vxE 'ai-site-connector\.php|uninstall\.php|readme\.txt|LICENSE|assets|docs|includes|languages|mu-plugin' || true)"
if [ -n "$unexpected" ]; then
	echo "Release ZIP contains unexpected top-level entries:" >&2
	printf '%s\n' "$unexpected" >&2
	exit 1
fi
forbid_path 'ai-site-connector/docs/development/'
# Per-release notes stay on GitHub; CHANGELOG.md ships instead (size budget).
forbid_path 'ai-site-connector/docs/RELEASE_NOTES_'
# Maintainer-only docs stay in the repo; they cost ZIP budget (#125).
forbid_path 'ai-site-connector/CONTRIBUTING.md'
forbid_path 'ai-site-connector/docs/BRAND_ASSETS.md'
forbid_path 'ai-site-connector/docs/ICON_ARTWORK.md'
forbid_path 'ai-site-connector/docs/README_ARTWORK.md'
forbid_path 'ai-site-connector/docs/RELEASE_CHECKLIST.md'
# R5-09: the developer runtime-testing notes are not read at runtime. README.md
# (the GitHub landing page) is kept out by the top-level allowlist above;
# readme.txt and the admin Docs tab's GitHub links cover both.
forbid_path 'ai-site-connector/docs/RUNTIME_TESTING_REQUIRED\.md$'
# Size budget (#125): brand sources once made the ZIP 4x larger. Raised from
# 400 KiB to 512 KiB once the security, updater and integrations lanes (#208)
# took runtime code past 400 KiB, then to 640 KiB for the round 3 lanes (new
# MCP read tools, WP-CLI commands, webhook events). R5-09 stopped shipping
# README.md and the full CHANGELOG.md (538,475 bytes at 0.17.0), so the budget
# was 576 KiB. Round 11 runtime code took main to 587,979 bytes, so the budget
# is now 640 KiB (655,360 bytes): about 11% headroom over main plus room for the
# open round 11 PRs. A 4x blow-up still fails here.
# ZIP-BUDGET round 2 (v0.53.0 was 653,432 bytes, 99.7%): the build
# recompresses with zopfli (advzip) and readme.txt keeps only the five newest
# Changelog and Upgrade Notice entries. Round 45 (v0.55.0 was 628,127 bytes,
# 95.8%, growing about 3 KB a round): Tyler raised the budget to 768 KiB
# (786,432 bytes) rather than minify PHP.
ZIP_BYTES="$(wc -c < "$ZIP_PATH" | tr -d '[:space:]')"
if [ "$ZIP_BYTES" -gt 786432 ]; then
	echo "Release ZIP is $ZIP_BYTES bytes; the budget is 768 KiB (#125, R5-09)." >&2
	exit 1
fi
MARK_BYTES="$(unzip -p "$ZIP_PATH" ai-site-connector/assets/ai-site-connector-mark-128.png | wc -c | tr -d '[:space:]')"
if [ "$MARK_BYTES" -gt 20480 ]; then
	echo "Admin header mark is $MARK_BYTES bytes; the budget is 20 KiB (#125)." >&2
	exit 1
fi

# ZIP-BUDGET round 2: readme.txt keeps the five newest Changelog and Upgrade
# Notice entries (CHANGELOG.md on GitHub has the rest), so it stops growing.
for section in 'Changelog' 'Upgrade Notice'; do
	entries="$(awk -v want="== ${section} ==" '/^== .* ==$/ { on = ($0 == want); next } on && /^= .* =$/ { n++ } END { print n + 0 }' <<< "$(unzip -p "$ZIP_PATH" ai-site-connector/readme.txt)")"
	if [ "$entries" -gt 5 ]; then
		echo "Release ZIP readme.txt has $entries ${section} entries; keep the five newest (ZIP-BUDGET)." >&2
		exit 1
	fi
done

# QA-35: assert on what ships. Every version field is read from the ZIP,
# then compared with the version this tree (or the caller) asked for.
# Here-strings, not pipes: grep -q closing early would SIGPIPE unzip and
# trip pipefail.
header_version() {
	sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' <<< "$1" | head -n 1
}
ZIP_MAIN="$(unzip -p "$ZIP_PATH" ai-site-connector/ai-site-connector.php)"
ZIP_README="$(unzip -p "$ZIP_PATH" ai-site-connector/readme.txt)"
VERSION="$(header_version "$ZIP_MAIN")"
if [ -z "$VERSION" ]; then
	echo "Release ZIP main file has no plugin header Version." >&2
	exit 1
fi
EXPECTED_VERSION="${1:-}"
if [ -z "$EXPECTED_VERSION" ]; then
	EXPECTED_VERSION="$(header_version "$(cat "$ROOT_DIR/ai-site-connector.php")")"
fi
if [ "$VERSION" != "$EXPECTED_VERSION" ]; then
	echo "Release ZIP header Version is ${VERSION}; expected ${EXPECTED_VERSION}." >&2
	exit 1
fi
ZIP_CONSTANT="$(sed -nE "s/.*define\([[:space:]]*'AI_SITE_CONNECTOR_VERSION',[[:space:]]*'([^']+)'.*/\1/p" <<< "$ZIP_MAIN" | head -n 1)"
if [ "$ZIP_CONSTANT" != "$VERSION" ]; then
	echo "Release ZIP AI_SITE_CONNECTOR_VERSION is '${ZIP_CONSTANT}'; header Version is ${VERSION}." >&2
	exit 1
fi
if ! grep -qx "Stable tag: ${VERSION}" <<< "$ZIP_README"; then
	echo "Release ZIP readme.txt Stable tag does not match plugin version ${VERSION}." >&2
	exit 1
fi

# WordPress.org variant (directory guideline 8): the same package minus the
# GitHub self-updater, backup/rollback manager and development documentation.
# It must have no code path that updates from outside WordPress.org.
WPORG_ZIP="$("$ROOT_DIR/bin/build-release-zip.sh" --wporg "${1:-}")"
WPORG_LISTING="$(mktemp)"
unzip -Z1 "$WPORG_ZIP" > "$WPORG_LISTING"
if ! diff <(grep -vE '^ai-site-connector/(includes/class-(updater|backup-manager)\.php$|(scripts|docs|examples)/|(README|CHANGELOG|SECURITY)\.md$)' "$LISTING") "$WPORG_LISTING" >&2; then
	echo "WordPress.org ZIP differs from the expected release files after its variant exclusions." >&2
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
