#!/usr/bin/env bash
# Verify canonical versions and minimum WordPress/PHP requirements agree.
#
#   bin/check-version.sh            # header == constant == readme Stable tag == MCP example package.json
#   bin/check-version.sh --release  # also: CHANGELOG.md "## [X.Y.Z] - YYYY-MM-DD" and readme.txt "= X.Y.Z =" entries
#   bin/check-version.sh --release --expect X.Y.Z   # also: equals the tag being released
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RELEASE=0
EXPECT=""
while [ $# -gt 0 ]; do
	case "$1" in
		--release) RELEASE=1 ;;
		--expect) EXPECT="${2:-}"; shift ;;
		*) echo "Unknown argument: $1" >&2; exit 2 ;;
	esac
	shift
done

fail=0
header="$(grep -E '^[[:space:]]*\*[[:space:]]*Version:' "$ROOT_DIR/ai-site-connector.php" | head -1 | sed -E 's/.*Version:[[:space:]]*//' | tr -d '[:space:]')"
constant="$(grep -E "define\(\s*'AI_SITE_CONNECTOR_VERSION'" "$ROOT_DIR/ai-site-connector.php" | sed -E "s/.*'AI_SITE_CONNECTOR_VERSION',[[:space:]]*'([^']+)'.*/\1/")"
stable="$(grep -E '^Stable tag:' "$ROOT_DIR/readme.txt" | sed -E 's/Stable tag:[[:space:]]*//' | tr -d '[:space:]')"
package="$(sed -nE 's/^[[:space:]]*"version":[[:space:]]*"([^"]+)".*/\1/p' "$ROOT_DIR/examples/mcp-server/package.json" | head -1)"

echo "plugin header Version:        ${header:-<missing>}"
echo "AI_SITE_CONNECTOR_VERSION:    ${constant:-<missing>}"
echo "readme.txt Stable tag:        ${stable:-<missing>}"
echo "examples/mcp-server version:  ${package:-<missing>}"

if [ -z "$header" ]; then
	echo "Could not read the plugin header version." >&2
	exit 1
fi
for pair in "AI_SITE_CONNECTOR_VERSION:$constant" "readme.txt Stable tag:$stable" "examples/mcp-server/package.json:$package"; do
	name="${pair%%:*}"
	value="${pair#*:}"
	if [ "$value" != "$header" ]; then
		echo "MISMATCH: $name is '$value', plugin header is '$header'." >&2
		fail=1
	fi
done

# Minimum support is a contract shared by metadata, static analysis and CI.
requires_wp="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Requires at least:[[:space:]]*([^[:space:]]+).*/\1/p' "$ROOT_DIR/ai-site-connector.php")"
requires_php="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Requires PHP:[[:space:]]*([^[:space:]]+).*/\1/p' "$ROOT_DIR/ai-site-connector.php")"
if ! [[ "$requires_wp" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ && "$requires_php" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]]; then
	echo "Missing or invalid Requires at least / Requires PHP in the plugin header." >&2
	exit 1
fi

check_requirement() {
	local name="$1" actual="$2" expected="$3"
	if [ "$actual" != "$expected" ]; then
		echo "MISMATCH: $name is '$actual', expected '$expected'." >&2
		fail=1
	fi
}

readme_wp="$(sed -nE 's/^Requires at least:[[:space:]]*([^[:space:]]+).*/\1/p' "$ROOT_DIR/readme.txt")"
readme_php="$(sed -nE 's/^Requires PHP:[[:space:]]*([^[:space:]]+).*/\1/p' "$ROOT_DIR/readme.txt")"
composer_php="$(php -r '$c = json_decode(file_get_contents($argv[1]), true); echo $c["require"]["php"] ?? "";' "$ROOT_DIR/composer.json")"
composer_lock_php="$(php -r '$c = json_decode(file_get_contents($argv[1]), true); echo $c["platform"]["php"] ?? "";' "$ROOT_DIR/composer.lock")"
phpcs_wp="$(sed -nE 's/.*<config name="minimum_supported_wp_version" value="([^"]+)".*/\1/p' "$ROOT_DIR/phpcs.xml.dist")"
phpcs_php="$(sed -nE 's/.*<config name="testVersion" value="([^"]+)".*/\1/p' "$ROOT_DIR/phpcs.xml.dist")"
phpstan_php="$(sed -nE 's/^[[:space:]]*phpVersion:[[:space:]]*([0-9]+).*/\1/p' "$ROOT_DIR/tests/phpstan/phpstan.neon")"
IFS=. read -r php_major php_minor php_patch <<< "$requires_php"
php_version_id="$((10#$php_major * 10000 + 10#$php_minor * 100 + 10#${php_patch:-0}))"
check_requirement 'readme.txt Requires at least' "$readme_wp" "$requires_wp"
check_requirement 'readme.txt Requires PHP' "$readme_php" "$requires_php"
check_requirement 'composer.json require.php' "$composer_php" ">=$requires_php"
check_requirement 'composer.lock platform.php' "$composer_lock_php" ">=$requires_php"
check_requirement 'PHPCS minimum_supported_wp_version' "$phpcs_wp" "$requires_wp"
check_requirement 'PHPCS testVersion' "$phpcs_php" "$requires_php-"
check_requirement 'PHPStan phpVersion' "$phpstan_php" "$php_version_id"

# Each matrix starts at the supported floor. Scope the read to its job so
# incidental version strings elsewhere in the workflow cannot satisfy it.
for job in php-lint phpunit wordpress-version-compat; do
	matrix_line="$(awk -v job="$job" '
		$0 == "  " job ":" { active = 1; next }
		active && /^  [[:alnum:]_-]+:/ { exit }
		active && /^[[:space:]]*(php|wp): \[/ { print; exit }
	' "$ROOT_DIR/.github/workflows/ci.yml")"
	minimum="$(printf '%s\n' "$matrix_line" | sed -nE "s/.*\\[[[:space:]]*['\"]([^'\"]+)['\"].*/\\1/p")"
	if [ "$job" = 'wordpress-version-compat' ]; then
		check_requirement "CI $job minimum" "$minimum" "$requires_wp"
	else
		check_requirement "CI $job minimum" "$minimum" "$requires_php"
	fi
done
echo "Minimum requirements: WordPress $requires_wp / PHP $requires_php"

if [ -n "$EXPECT" ] && [ "$EXPECT" != "$header" ]; then
	echo "MISMATCH: expected version '$EXPECT' (tag), plugin header is '$header'." >&2
	fail=1
fi

if [ "$RELEASE" -eq 1 ]; then
	escaped="${header//./\\.}"
	if ! grep -qE "^## \[${escaped}\] - [0-9]{4}-[0-9]{2}-[0-9]{2}$" "$ROOT_DIR/CHANGELOG.md"; then
		echo "MISSING: CHANGELOG.md heading '## [$header] - YYYY-MM-DD'." >&2
		fail=1
	fi
	if ! grep -qE "^= ${escaped} =$" "$ROOT_DIR/readme.txt"; then
		echo "MISSING: readme.txt changelog entry '= $header ='." >&2
		fail=1
	fi
fi

if [ "$fail" -ne 0 ]; then
	exit 1
fi
echo "Version fields consistent: $header"
