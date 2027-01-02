#!/usr/bin/env bash
# Install the built release ZIP into a fresh WordPress, then upgrade from the
# previous published release ZIP to it. Uses only the actual ZIP artifacts.
#
#   tests/zip-upgrade-smoke.sh <new-zip> [previous-version]
#
# previous-version defaults to the latest published GitHub release that is
# not the new version. Requires: php, wp, mysql client, curl, unzip, jq.
# Env: WP_DB_NAME WP_DB_USER WP_DB_PASSWORD WP_DB_HOST (host[:port]) WP_VERSION.
# Optional WPORG_ZIP: the WordPress.org variant (bin/build-release-zip.sh
# --wporg) is also installed clean and must work without the self-updater.
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
NEW_ZIP="${1:?usage: tests/zip-upgrade-smoke.sh <new-zip> [previous-version]}"
PREV_VERSION="${2:-}"
REPO="${GITHUB_REPOSITORY:-tyhallcsu/ai-site-connector}"
WP_VERSION="${WP_VERSION:-latest}"
WP_DB_NAME="${WP_DB_NAME:-asc_zip_smoke}"
WP_DB_USER="${WP_DB_USER:-root}"
WP_DB_PASSWORD="${WP_DB_PASSWORD:-root}"
WP_DB_HOST="${WP_DB_HOST:-127.0.0.1}"

log() { printf '[zip-upgrade-smoke] %s\n' "$*"; }
WORK="$(mktemp -d "${TMPDIR:-/tmp}/asc-zip.XXXXXX")"
SERVER_PID=""
cleanup() {
	if [ -n "$SERVER_PID" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
		kill "$SERVER_PID"
		wait "$SERVER_PID" 2>/dev/null || true
	fi
	rm -rf "$WORK"
}
trap cleanup EXIT

# shellcheck source=tests/wp-cli.sh
source "$ROOT_DIR/tests/wp-cli.sh"
wp_cli() { wp_cli_php --path="$WORK/wp" "$@"; }

mysql_args=(-h "${WP_DB_HOST%%:*}" -u "$WP_DB_USER")
if [ "${WP_DB_HOST#*:}" != "$WP_DB_HOST" ]; then
	mysql_args+=(-P "${WP_DB_HOST#*:}")
fi
if [ -n "$WP_DB_PASSWORD" ]; then
	mysql_args+=("-p${WP_DB_PASSWORD}")
fi

NEW_VERSION="$(unzip -p "$NEW_ZIP" ai-site-connector/ai-site-connector.php | grep -E '^[[:space:]]*\*[[:space:]]*Version:' | head -1 | sed -E 's/.*Version:[[:space:]]*//' | tr -d '[:space:]')"
test -n "$NEW_VERSION" || { echo "Could not read version from $NEW_ZIP" >&2; exit 1; }
log "New ZIP version: $NEW_VERSION"

if [ -z "$PREV_VERSION" ]; then
	auth=()
	if [ -n "${GITHUB_TOKEN:-}" ]; then
		auth=(-H "Authorization: Bearer ${GITHUB_TOKEN}")
	fi
	PREV_VERSION="$(curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 ${auth[@]+"${auth[@]}"} "https://api.github.com/repos/${REPO}/releases?per_page=20" \
		| jq -r --arg v "v$NEW_VERSION" '[.[] | select(.draft == false and .prerelease == false and .tag_name != $v)][0].tag_name' | sed 's/^v//')"
fi
test -n "$PREV_VERSION" && [ "$PREV_VERSION" != "null" ] || { echo "Could not resolve previous release." >&2; exit 1; }
PREV_ZIP="$WORK/prev.zip"
log "Downloading previous release v$PREV_VERSION."
curl -fsSL --retry 5 --retry-all-errors --retry-delay 5 -o "$PREV_ZIP" "https://github.com/${REPO}/releases/download/v${PREV_VERSION}/ai-site-connector-v${PREV_VERSION}.zip"

# Download hosts fail now and then; one 504 broke every WordPress job on
# 2026-10-09 (#170). Retry with backoff, then fail loudly.
retry() {
	local attempt=1
	until "$@"; do
		if [ "$attempt" -ge 4 ]; then
			echo "Giving up after $attempt attempts: $*" >&2
			return 1
		fi
		echo "Attempt $attempt failed; retrying in $((attempt * 10))s: $*" >&2
		sleep $((attempt * 10))
		attempt=$((attempt + 1))
	done
}

fresh_site() {
	mysql "${mysql_args[@]}" -e "DROP DATABASE IF EXISTS \`${WP_DB_NAME}\`; CREATE DATABASE \`${WP_DB_NAME}\`;" 2>/dev/null
	rm -rf "$WORK/wp"
	retry wp_cli core download --version="$WP_VERSION" --quiet --force
	wp_cli config create --dbname="$WP_DB_NAME" --dbuser="$WP_DB_USER" --dbpass="$WP_DB_PASSWORD" --dbhost="$WP_DB_HOST" --skip-check --quiet
	wp_cli core install --url=http://127.0.0.1 --title=zip-smoke --admin_user=admin --admin_password='zip-smoke-ignore' --admin_email=admin@example.test --skip-email --quiet
}

assert_active_version() {
	local expected="$1"
	wp_cli plugin is-active ai-site-connector || { echo "plugin not active" >&2; exit 1; }
	local v
	v="$(wp_cli eval 'echo AI_SITE_CONNECTOR_VERSION;' 2>/dev/null | tail -n 1)"
	[ "$v" = "$expected" ] || { echo "Expected AI_SITE_CONNECTOR_VERSION=$expected, got '$v'" >&2; exit 1; }
	wp_cli eval '
		$r = rest_do_request( new WP_REST_Request( "GET", "/ai-site-connector/v1/health" ) );
		if ( 200 !== $r->get_status() ) { fwrite( STDERR, "health returned " . $r->get_status() . "\n" ); exit( 1 ); }
	' --user=admin
}

log "Clean install of the new ZIP."
fresh_site
wp_cli plugin install "$NEW_ZIP" --activate --quiet
assert_active_version "$NEW_VERSION"
wp_cli ai-connector mcp-self-test --user=admin --format=json | jq -e '.overall != "fail"' >/dev/null \
	|| { echo "mcp-self-test failed on clean install" >&2; exit 1; }

log "Upgrade v$PREV_VERSION -> v$NEW_VERSION."
fresh_site
wp_cli plugin install "$PREV_ZIP" --activate --quiet
assert_active_version "$PREV_VERSION"
wp_cli ai-connector create-user --username=zip-smoke-agent --quiet >/dev/null
before_rows="$(wp_cli db query "SELECT COUNT(*) FROM wp_ai_site_connector_log" --skip-column-names)"
# Real update path: seed the previous release's updater cache with the new
# ZIP (a local path, which WP_Upgrader::download_package accepts) and its
# SHA-256 (checked by the updater's upgrader_pre_download hook), let its
# pre_set_site_transient_update_plugins hook inject the update, then run
# Plugin_Upgrader through `wp plugin update`.
NEW_ZIP_ABS="$(cd "$(dirname "$NEW_ZIP")" && pwd)/$(basename "$NEW_ZIP")"
ASC_NEW_VERSION="$NEW_VERSION" ASC_NEW_ZIP="$NEW_ZIP_ABS" wp_cli eval '
	set_site_transient(
		"ai_site_connector_remote_release",
		array(
			"version"       => getenv( "ASC_NEW_VERSION" ),
			"zip_url"       => getenv( "ASC_NEW_ZIP" ),
			"asset_name"    => basename( getenv( "ASC_NEW_ZIP" ) ),
			"sha256"        => hash_file( "sha256", getenv( "ASC_NEW_ZIP" ) ),
			"body"          => "",
			"published_at"  => gmdate( "c" ),
			"is_prerelease" => false,
			"html_url"      => "",
		),
		HOUR_IN_SECONDS
	);
	delete_site_transient( "update_plugins" );
	wp_update_plugins();
	$t = get_site_transient( "update_plugins" );
	$r = isset( $t->response[ AI_SITE_CONNECTOR_BASENAME ] ) ? $t->response[ AI_SITE_CONNECTOR_BASENAME ] : null;
	if ( ! $r || getenv( "ASC_NEW_VERSION" ) !== $r->new_version ) {
		fwrite( STDERR, "updater did not offer the new version\n" );
		exit( 1 );
	}
'
# R17QA-02: an update by WP-CLI (or cron/auto-update) never reaches
# admin_init. Remove the site guard and its state first, as on a site that
# never ran a release with a current guard, then check that the first
# request on the new version (a WP-CLI one, no wp-admin) installs it.
GUARD_FILE="$WORK/wp/wp-content/mu-plugins/ai-site-connector-site-guard.php"
rm -f "$GUARD_FILE"
wp_cli option delete ai_site_connector_site_guard --quiet >/dev/null 2>&1 || true
wp_cli option delete ai_site_connector_site_guard_version --quiet >/dev/null 2>&1 || true
wp_cli plugin update ai-site-connector
assert_active_version "$NEW_VERSION"
cmp -s "$GUARD_FILE" "$WORK/wp/wp-content/plugins/ai-site-connector/mu-plugin/site-guard.php" \
	|| { echo "site guard missing or stale after wp plugin update (no admin request)" >&2; exit 1; }
guard_state="$(wp_cli option get ai_site_connector_site_guard 2>/dev/null || true)"
[ "$guard_state" = "2:1" ] || { echo "site guard state after update is '$guard_state', expected 2:1" >&2; exit 1; }
[ -z "$(find "$WORK/wp/wp-content/mu-plugins" -name '*.tmp' -print -quit)" ] \
	|| { echo "site guard temp file left in mu-plugins" >&2; exit 1; }
wp_cli user get zip-smoke-agent --field=user_login >/dev/null || { echo "AI user lost on upgrade" >&2; exit 1; }
after_rows="$(wp_cli db query "SELECT COUNT(*) FROM wp_ai_site_connector_log" --skip-column-names)"
[ "${after_rows:-0}" -ge "${before_rows:-0}" ] || { echo "audit log rows lost on upgrade ($before_rows -> $after_rows)" >&2; exit 1; }

# Exercise the migrated database/options against the installed release bytes.
# The ZIP intentionally excludes tests. Add only the test harness so relative
# references (including uninstall.php) still resolve to the installed plugin.
log "Checking MCP and the integration suite after the previous-release upgrade."
wp_cli ai-connector mcp-self-test --user=admin --format=json | jq -e '.overall != "fail"' >/dev/null \
	|| { echo "mcp-self-test failed after upgrade" >&2; exit 1; }
UPGRADED_PLUGIN="$WORK/wp/wp-content/plugins/ai-site-connector"
mkdir -p "$UPGRADED_PLUGIN/tests"
cp -R "$ROOT_DIR/tests/integration" "$UPGRADED_PLUGIN/tests/integration"
# The suite needs the same site shape as runtime-smoke: Application Passwords
# over plain HTTP (local environment), pretty permalinks and a live server for
# the sign-in and link checks. The server keeps running for Update now, whose
# health check sends loopback requests to it (R60QA-03).
ZIP_SMOKE_PORT="${ZIP_SMOKE_PORT:-8766}"
ZIP_SMOKE_URL="http://127.0.0.1:${ZIP_SMOKE_PORT}"
wp_cli config set WP_ENVIRONMENT_TYPE local --type=constant --quiet
wp_cli config set AI_SITE_CONNECTOR_ALLOW_HTTP true --raw --type=constant --quiet
wp_cli option update home "$ZIP_SMOKE_URL" --quiet
wp_cli option update siteurl "$ZIP_SMOKE_URL" --quiet
wp_cli rewrite structure '/%postname%/' --quiet
wp_cli rewrite flush --hard --quiet
cat > "$WORK/wp/asc-router.php" <<'PHP'
<?php
$asc_path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $asc_path && file_exists( __DIR__ . $asc_path ) ) {
	return false;
}
require __DIR__ . '/index.php';
PHP
# No opcache: it could serve the old files for a moment after a swap made by
# another process (WP-CLI), which the health check would report as a failure.
# -t goes before the router: PHP ignores options after the script name, and
# wp-admin/admin-ajax.php would be a 404.
php -d opcache.enable=0 -S "127.0.0.1:${ZIP_SMOKE_PORT}" -t "$WORK/wp" "$WORK/wp/asc-router.php" >"$WORK/server.log" 2>&1 &
SERVER_PID="$!"
for _ in $(seq 1 30); do
	curl -fsS "$ZIP_SMOKE_URL/wp-json/ai-site-connector/v1/health" >/dev/null 2>&1 && break
	sleep 1
done
curl -fsS "$ZIP_SMOKE_URL/wp-json/ai-site-connector/v1/health" >/dev/null \
	|| { echo "local server did not answer health" >&2; cat "$WORK/server.log" >&2; exit 1; }
wp_cli eval-file "$UPGRADED_PLUGIN/tests/integration/run.php" --user=admin
wp_cli ai-connector enable --yes --user=admin >/dev/null
wp_cli config delete WP_ENVIRONMENT_TYPE --quiet
wp_cli config delete AI_SITE_CONNECTOR_ALLOW_HTTP --quiet
rm -rf "$UPGRADED_PLUGIN/tests"
assert_active_version "$NEW_VERSION"

# In-plugin "Update now" (admin-post handle_run_update) on a single site:
# the plugin must come back active after the swap (#44), and the
# package must match its SHA-256 and the release's Requires PHP before any
# file is touched. The targets are the new ZIP re-stamped as 99.0.x.
log "In-plugin Update now: v$NEW_VERSION -> 99.0.0 via handle_run_update."

# restamp <version> [php-line]: build $WORK/ai-site-connector-v<version>.zip
# from the new ZIP; php-line is added after the version constant.
restamp() {
	local version="$1" line="${2:-}" dir="$WORK/bump-$1" main
	main="$dir/ai-site-connector/ai-site-connector.php"
	mkdir -p "$dir"
	unzip -q "$NEW_ZIP" -d "$dir"
	ASC_V="$version" ASC_LINE="$line" php -r '
		$v    = getenv( "ASC_V" );
		$code = file_get_contents( $argv[1] );
		$code = preg_replace( "/^(\s*\*\s*Version:\s*)\S+/m", "\${1}" . $v, $code, 1, $header );
		$code = preg_replace_callback(
			"/^define\( .AI_SITE_CONNECTOR_VERSION., .*$/m",
			static function () use ( $v ) {
				return "define( \"AI_SITE_CONNECTOR_VERSION\", \"" . $v . "\" );\n" . getenv( "ASC_LINE" );
			},
			$code,
			1,
			$constant
		);
		if ( 1 !== $header || 1 !== $constant ) { exit( 1 ); }
		file_put_contents( $argv[1], $code );
	' "$main" || { echo "could not re-stamp the test ZIP as $version" >&2; exit 1; }
	(cd "$dir" && zip -q -r -X "$WORK/ai-site-connector-v${version}.zip" ai-site-connector)
}
restamp 99.0.0
BUMP_ZIP="$WORK/ai-site-connector-v99.0.0.zip"

# Count only rows written from here on: the integration suite above logs
# update and rollback rows of its own.
AUDIT_FROM="$(wp_cli db query "SELECT COALESCE(MAX(id), 0) FROM wp_ai_site_connector_log" --skip-column-names)"
audit_count() {
	wp_cli db query "SELECT COUNT(*) FROM wp_ai_site_connector_log WHERE id > $AUDIT_FROM AND action = '$1'" --skip-column-names
}

# Health probes the local server answered with 200.
probes_ok() {
	grep -c '\[200\]: POST /wp-admin/admin-ajax.php' "$WORK/server.log" || true
}

# seed_and_run <sha256> <requires_php> [version]: seed the release cache with
# the re-stamped ZIP (default 99.0.0), then call the admin-post handler as
# the admin with a valid nonce, exactly as the "Update now" button does.
seed_and_run() {
	local version="${3:-99.0.0}"
	ASC_VERSION="$version" ASC_ZIP="$WORK/ai-site-connector-v${version}.zip" ASC_SHA="$1" ASC_REQ_PHP="$2" wp_cli eval '
		set_site_transient(
			"ai_site_connector_remote_release",
			array(
				"version"       => getenv( "ASC_VERSION" ),
				"tag"           => "v" . getenv( "ASC_VERSION" ),
				"zip_url"       => getenv( "ASC_ZIP" ),
				"asset_name"    => basename( getenv( "ASC_ZIP" ) ),
				"sha256"        => getenv( "ASC_SHA" ),
				"requires"      => "",
				"tested"        => "",
				"requires_php"  => getenv( "ASC_REQ_PHP" ),
				"body"          => "",
				"published_at"  => gmdate( "c" ),
				"is_prerelease" => false,
				"html_url"      => "",
			),
			HOUR_IN_SECONDS
		);
		$_REQUEST["_wpnonce"] = wp_create_nonce( "ai_site_connector_run_update" );
		AI_Site_Connector_Updater::handle_run_update();
	' --user=admin
}

zip_sha() { php -r 'echo hash_file("sha256", $argv[1]);' "$1"; }
GOOD_SHA="$(zip_sha "$BUMP_ZIP")"
BAD_SHA="$(php -r 'echo hash("sha256", "not the package");')"

seed_and_run "$BAD_SHA" ""
assert_active_version "$NEW_VERSION"
[ "$(audit_count update_checksum_failed)" -ge 1 ] || { echo "checksum mismatch was not refused/audited" >&2; exit 1; }

failed_before="$(audit_count update_failed)"
checks_before="$(audit_count update_checksum_verified)"
seed_and_run "$GOOD_SHA" "99.0"
assert_active_version "$NEW_VERSION"
[ "$(audit_count update_failed)" -gt "$failed_before" ] || { echo "incompatible Requires PHP was not refused/audited" >&2; exit 1; }
[ "$(audit_count update_checksum_verified)" -eq "$checks_before" ] || { echo "incompatible release was downloaded" >&2; exit 1; }

probes_before="$(probes_ok)"
seed_and_run "$GOOD_SHA" ""
assert_active_version "99.0.0"
[ "$(audit_count update_checksum_verified)" -ge 1 ] || { echo "package checksum was not verified" >&2; exit 1; }
[ "$(audit_count update_completed)" -ge 1 ] || { echo "update_completed not audited" >&2; exit 1; }
[ "$(audit_count update_reactivated)" -ge 1 ] || { echo "plugin was not re-activated by handle_run_update (#44)" >&2; exit 1; }
# R60QA-03: the probe answered before and after the update, so the health
# check really ran, and it left the healthy version in place.
[ "$(probes_ok)" -ge "$((probes_before + 2))" ] || { echo "the health check got no valid answer around the update" >&2; cat "$WORK/server.log" >&2; exit 1; }
[ "$(audit_count update_health_failed)" -eq 0 ] || { echo "a healthy update failed its health check" >&2; exit 1; }

# R60QA-02: text printed during activation makes activate_plugin() return
# unexpected_output although the plugin is active. The update must stay.
log "Update now: 99.0.0 -> 99.0.1 while activation prints output."
restamp 99.0.1
NOISE_FILE="$WORK/wp/wp-content/mu-plugins/asc-zip-smoke-noise.php"
cat > "$NOISE_FILE" <<'PHP'
<?php
add_action( 'activate_ai-site-connector/ai-site-connector.php', static function () { echo 'zip-smoke activation output'; } );
PHP
seed_and_run "$(zip_sha "$WORK/ai-site-connector-v99.0.1.zip")" "" 99.0.1
rm -f "$NOISE_FILE"
assert_active_version "99.0.1"
[ "$(wp_cli db query "SELECT COUNT(*) FROM wp_ai_site_connector_log WHERE id > $AUDIT_FROM AND action = 'update_reactivated' AND message LIKE '%unexpected_output%'" --skip-column-names)" -eq 1 ] \
	|| { echo "activation output was not reported in the audit log" >&2; exit 1; }
[ "$(audit_count update_reactivation_failed)" -eq 0 ] || { echo "an active plugin was audited as not re-activated" >&2; exit 1; }
[ "$(audit_count update_health_failed)" -eq 0 ] || { echo "activation output rolled back a working update" >&2; exit 1; }

# R60QA-03: a release that breaks every web request is rolled back.
log "Update now: 99.0.1 -> broken 99.0.2, expecting an automatic rollback."
restamp 99.0.2 'if ( "cli" !== PHP_SAPI ) { http_response_code( 500 ); exit; }'
seed_and_run "$(zip_sha "$WORK/ai-site-connector-v99.0.2.zip")" "" 99.0.2
assert_active_version "99.0.1"
[ "$(audit_count update_completed)" -eq 3 ] || { echo "the broken release was never installed" >&2; exit 1; }
[ "$(audit_count update_health_failed)" -eq 1 ] || { echo "update_health_failed not audited once" >&2; exit 1; }
[ "$(audit_count update_auto_rollback)" -eq 1 ] || { echo "update_auto_rollback not audited once" >&2; exit 1; }
curl -fsS "$ZIP_SMOKE_URL/wp-json/ai-site-connector/v1/health" >/dev/null \
	|| { echo "the site does not answer after the automatic rollback" >&2; exit 1; }

# R63QA-01: the upgrader deactivates the plugin before it picks the source
# folder and swaps the files. A failure there must not leave it switched off.
restamp 99.0.3
FAIL_FILE="$WORK/wp/wp-content/mu-plugins/asc-zip-smoke-fail.php"
REDIRECT_FILE="$WORK/redirect.txt"

# run_failing_update <hook> <damage-php>: run Update now to 99.0.3 with <hook>
# returning a WP_Error after <damage-php>; the redirect goes to $REDIRECT_FILE.
run_failing_update() {
	cat > "$FAIL_FILE" <<PHP
<?php
add_filter( '$1', static function () { $2 return new WP_Error( 'zip_smoke_failure', 'zip-smoke upgrade failure' ); }, 20 );
add_filter( 'wp_redirect', static function ( \$url ) { file_put_contents( '$REDIRECT_FILE', \$url ); return \$url; } );
PHP
	rm -f "$REDIRECT_FILE"
	failed_before="$(audit_count update_failed)"
	reactivated_before="$(audit_count update_reactivated)"
	seed_and_run "$(zip_sha "$WORK/ai-site-connector-v99.0.3.zip")" "" 99.0.3
	rm -f "$FAIL_FILE"
	[ "$(audit_count update_failed)" -eq "$((failed_before + 1))" ] || { echo "$1 failure was not audited once" >&2; exit 1; }
}

# upgrader_source_selection fails with the old folder in place;
# upgrader_clear_destination fails after WordPress moved it aside.
for hook in upgrader_source_selection upgrader_clear_destination; do
	log "Update now: 99.0.1 -> 99.0.3 failing in $hook."
	run_failing_update "$hook" ""
	assert_active_version "99.0.1"
	[ "$(audit_count update_reactivated)" -eq "$((reactivated_before + 1))" ] || { echo "re-activation after a failure in $hook was not audited once" >&2; exit 1; }
	grep -q 'tab=overview' "$REDIRECT_FILE" || { echo "a failure in $hook did not return to the Overview tab" >&2; exit 1; }
done

log "Update now: failing with a plugin file lost, expecting the plugin to stay inactive."
LOST_FILE="$WORK/wp/wp-content/plugins/ai-site-connector/uninstall.php"
cp "$LOST_FILE" "$WORK/uninstall.php"
run_failing_update upgrader_source_selection "unlink( '$LOST_FILE' );"
if wp_cli plugin is-active ai-site-connector; then
	echo "a damaged plugin folder was re-activated" >&2
	exit 1
fi
[ "$(audit_count update_reactivated)" -eq "$reactivated_before" ] || { echo "a damaged plugin was audited as re-activated" >&2; exit 1; }
[ "$(audit_count update_reactivation_failed)" -eq 1 ] || { echo "update_reactivation_failed not audited once" >&2; exit 1; }
grep -q 'plugins.php?plugin_status=inactive' "$REDIRECT_FILE" || { echo "an inactive plugin did not redirect to the Plugins screen" >&2; exit 1; }
cp "$WORK/uninstall.php" "$LOST_FILE"
wp_cli plugin activate ai-site-connector --quiet
assert_active_version "99.0.1"

kill "$SERVER_PID"
wait "$SERVER_PID" 2>/dev/null || true
SERVER_PID=""

if [ -n "${WPORG_ZIP:-}" ]; then
	log "Clean install of the WordPress.org variant (no self-updater, no backup manager)."
	fresh_site
	wp_cli plugin install "$WPORG_ZIP" --activate --quiet
	assert_active_version "$NEW_VERSION"
	wp_cli eval '
		foreach ( array( "AI_Site_Connector_Updater", "AI_Site_Connector_Backup_Manager" ) as $c ) {
			if ( class_exists( $c ) ) { fwrite( STDERR, "$c is loaded in the WordPress.org build\n" ); exit( 1 ); }
		}
		if ( wp_next_scheduled( "ai_site_connector_update_check" ) ) { fwrite( STDERR, "update-check cron scheduled\n" ); exit( 1 ); }
		$_GET["tab"] = "overview";
		ob_start();
		AI_Site_Connector_Admin_Page::render_page();
		$html = (string) ob_get_clean();
		if ( false === strpos( $html, "does not include the GitHub self-updater" ) ) { fwrite( STDERR, "Updates card did not render the WordPress.org state\n" ); exit( 1 ); }
	' --user=admin
	wp_cli ai-connector mcp-self-test --user=admin --format=json | jq -e '.overall != "fail"' >/dev/null \
		|| { echo "mcp-self-test failed on the WordPress.org build" >&2; exit 1; }
fi

mysql "${mysql_args[@]}" -e "DROP DATABASE IF EXISTS \`${WP_DB_NAME}\`;" 2>/dev/null
log "ZIP install + upgrade smoke passed (v$PREV_VERSION -> v$NEW_VERSION, Update now -> 99.0.1, broken 99.0.2 rolled back, failed 99.0.3 kept 99.0.1 active)."
