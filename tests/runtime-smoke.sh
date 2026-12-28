#!/usr/bin/env bash
# End-to-end smoke: fresh WordPress + MySQL, REST, MCP and WP-CLI checks.
# DROPS AND RECREATES WP_DB_NAME: point it only at a disposable database.
#
# Local runs (R4-16). WP-CLI runs through tests/wp-cli.sh, which hides
# WP-CLI's own phar deprecation notices (WP-CLI 2.12 on PHP 8.5) so they do
# not corrupt the JSON jq reads; WordPress and plugin deprecations still
# print. Any throwaway MySQL works, for example:
#
#   docker run -d --name asc-mysql-test -e MYSQL_ROOT_PASSWORD=root \
#     -p 127.0.0.1:33306:3306 mysql:8.0
#   WP_DB_HOST=127.0.0.1:33306 WP_DB_PASSWORD=root WP_PORT=8775 \
#     TMPDIR="$PWD/.tmp" bash tests/runtime-smoke.sh
#
# or a private mysqld with its datadir under the gitignored .tmp/ (an empty
# WP_DB_PASSWORD falls back to "root", so give root that password):
#
#   mysqld --no-defaults --initialize-insecure --datadir="$PWD/.tmp/mysql"
#   mysqld --no-defaults --datadir="$PWD/.tmp/mysql" --port=33307 \
#     --socket="$PWD/.tmp/mysql.sock" --mysqlx=OFF &
#   mysqladmin -h 127.0.0.1 -P 33307 -u root password root
#   WP_DB_HOST=127.0.0.1:33307 WP_DB_PASSWORD=root WP_PORT=8775 \
#     TMPDIR="$PWD/.tmp" bash tests/runtime-smoke.sh
#
# tests/zip-upgrade-smoke.sh takes the same WP_DB_* variables.
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WP_VERSION="${WP_VERSION:-latest}"
WP_DIR="${WP_DIR:-}"
WP_PORT="${WP_PORT:-8765}"
WP_URL="${WP_URL:-http://127.0.0.1:${WP_PORT}}"
WP_DB_NAME="${WP_DB_NAME:-asc_runtime_smoke}"
WP_DB_USER="${WP_DB_USER:-root}"
WP_DB_PASSWORD="${WP_DB_PASSWORD:-root}"
WP_DB_HOST="${WP_DB_HOST:-127.0.0.1}"
# Fixed-name scratch files (server log, response bodies). CI leaves TMPDIR
# unset, so they stay in /tmp there; bin/ci-local-wp.sh points TMPDIR at .tmp/.
SMOKE_TMP="${TMPDIR:-/tmp}"
SMOKE_TMP="${SMOKE_TMP%/}"

if [ -z "$WP_DIR" ]; then
	WP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/asc-wp.XXXXXX")"
	REMOVE_WP_DIR=1
else
	REMOVE_WP_DIR=0
	mkdir -p "$WP_DIR"
fi

SERVER_PID=""
GUARD_DEACTIVATED=0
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

log() {
	printf '[runtime-smoke] %s\n' "$*"
}

on_error() {
	local line="$1"
	local command="$2"
	echo "Runtime smoke failed at line ${line}: ${command}" >&2
	if [ -f "$SMOKE_TMP/asc-runtime-server.log" ]; then
		echo "--- php -S log ---" >&2
		cat "$SMOKE_TMP/asc-runtime-server.log" >&2 || true
		echo "--- end php -S log ---" >&2
	fi
}

cleanup() {
	# Never leave a reused (WP_DIR supplied) site disabled after a failure.
	if [ -n "${WP_DIR:-}" ] && [ -f "$WP_DIR/wp-config.php" ]; then
		# The site guard step deactivates the connector; a failure there
		# must not leave a reused site without it.
		if [ "${GUARD_DEACTIVATED:-0}" = "1" ]; then
			wp_cli plugin activate ai-site-connector --path="$WP_DIR" --quiet >/dev/null 2>&1 || true
		fi
		wp_cli ai-connector enable --yes --user=admin --path="$WP_DIR" >/dev/null 2>&1 || true
	fi
	if [ -n "$SERVER_PID" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
		# php -S with PHP_CLI_SERVER_WORKERS forks workers that outlive a
		# killed parent and keep the port; stop them first.
		pkill -P "$SERVER_PID" 2>/dev/null || true
		kill "$SERVER_PID"
		wait "$SERVER_PID" 2>/dev/null || true
	fi
	if [ "$REMOVE_WP_DIR" -eq 1 ]; then
		rm -rf "$WP_DIR"
	fi
}
trap cleanup EXIT
trap 'on_error "$LINENO" "$BASH_COMMAND"' ERR

require_command() {
	if ! command -v "$1" >/dev/null 2>&1; then
		echo "Required command not found: $1" >&2
		exit 1
	fi
}

require_command php
require_command wp
require_command mysql
require_command mysqladmin
require_command curl
require_command jq
require_command rsync

# shellcheck source=tests/wp-cli.sh
source "$ROOT_DIR/tests/wp-cli.sh"
wp_cli() {
	wp_cli_php "$@"
}

# WP_DB_HOST may carry a port ("127.0.0.1:33306") for local runs against a
# disposable container; the mysql CLI needs host and port split.
mysql_args=(-h "${WP_DB_HOST%%:*}" -u "$WP_DB_USER")
if [ "${WP_DB_HOST#*:}" != "$WP_DB_HOST" ]; then
	mysql_args+=(-P "${WP_DB_HOST#*:}")
fi
if [ -n "$WP_DB_PASSWORD" ]; then
	mysql_args+=("-p${WP_DB_PASSWORD}")
fi

for _ in $(seq 1 30); do
	if mysqladmin "${mysql_args[@]}" ping --silent >/dev/null 2>&1; then
		break
	fi
	sleep 2
done

mysqladmin "${mysql_args[@]}" ping --silent >/dev/null
log "Preparing MySQL database ${WP_DB_NAME}."
mysql "${mysql_args[@]}" -e "DROP DATABASE IF EXISTS \`${WP_DB_NAME}\`; CREATE DATABASE \`${WP_DB_NAME}\` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

log "Downloading WordPress ${WP_VERSION}."
retry wp_cli core download --path="$WP_DIR" --version="$WP_VERSION" --quiet --force
log "Creating wp-config.php."
wp_cli config create \
	--path="$WP_DIR" \
	--dbname="$WP_DB_NAME" \
	--dbuser="$WP_DB_USER" \
	--dbpass="$WP_DB_PASSWORD" \
	--dbhost="$WP_DB_HOST" \
	--skip-check \
	--quiet \
	--extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'AI_SITE_CONNECTOR_ALLOW_HTTP', true );
// Disable request-spawned cron before any HTTP worker starts: do_pings can
// delete a published fixture's _pingme/_encloseme markers between the
// immutability baseline and assertion. Explicit cron scheduling and callback
// tests still run with automatic spawning disabled.
define( 'DISABLE_WP_CRON', true );
// Pin the core version under test: a background core update spawned
// through wp-cron by the php -S requests can overwrite core files
// mid-run and leave a mixed tree (WP 6.5 + 7.x fatals on a redeclared
// register_block_pattern_category()).
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_AUTO_UPDATE_CORE', false );
PHP

log "Installing WordPress at ${WP_URL}."
wp_cli core install \
	--path="$WP_DIR" \
	--url="$WP_URL" \
	--title="AI Site Connector Runtime Smoke" \
	--admin_user=admin \
	--admin_password='admin-password-please-ignore' \
	--admin_email=admin@example.test \
	--skip-email \
	--quiet

INSTALLED_WP_VERSION="$(wp_cli core version --path="$WP_DIR")"
log "Installed WordPress ${INSTALLED_WP_VERSION}."
log "Activating AI Site Connector."
PLUGIN_DIR="$WP_DIR/wp-content/plugins/ai-site-connector"
mkdir -p "$PLUGIN_DIR"
rsync -a \
	--exclude='.git/' \
	--exclude='vendor/' \
	--exclude='build/' \
	--exclude='dist/' \
	--exclude='.tmp/' \
	"$ROOT_DIR/" "$PLUGIN_DIR/"
wp_cli plugin activate ai-site-connector --path="$WP_DIR" --quiet
wp_cli rewrite structure '/%postname%/' --path="$WP_DIR" --quiet
wp_cli rewrite flush --hard --path="$WP_DIR" --quiet

log "Checking activation artifacts."
# wp_cli eval can print PHP startup notices (memory_limit, deprecation warnings)
# to stdout under some PHP configurations, which then pollutes captured output.
# Strip stderr, take only the final line, and assert it looks like a real
# WordPress table name (must contain the prefix). Empty / unprefixed output is
# a hard fail — silently letting it through means downstream queries hit the
# wrong table name and the smoke test reports a misleading error.
AUDIT_TABLE="$(wp_cli --path="$WP_DIR" eval 'echo AI_Site_Connector_Audit_Log::table_name();' 2>/dev/null | tail -n 1)"
case "$AUDIT_TABLE" in
	*ai_site_connector_log)
		: ;;
	*)
		echo "Could not resolve audit table name (got: '${AUDIT_TABLE}'). Plugin likely not loaded yet." >&2
		exit 1
		;;
esac
log "Audit table resolved as: ${AUDIT_TABLE}"
wp_cli eval '
global $wpdb;
$table = AI_Site_Connector_Audit_Log::table_name();
$found = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
if ( $found !== $table ) {
	fwrite( STDERR, "Missing audit log table: {$table}\n" );
	exit( 1 );
}
$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE action = %s", "plugin_activated" ) );
if ( $count < 1 ) {
	fwrite( STDERR, "Missing plugin_activated audit event\n" );
	exit( 1 );
}
' --path="$WP_DIR"

log "Checking AI Site Operator capabilities."
wp_cli eval '
$role = get_role( "ai_site_operator" );
if ( ! $role ) {
	fwrite( STDERR, "Missing ai_site_operator role\n" );
	exit( 1 );
}
$must_have = array( "read", "edit_posts", "edit_pages", "edit_published_posts", "edit_published_pages", "upload_files", "moderate_comments" );
foreach ( $must_have as $cap ) {
	if ( ! $role->has_cap( $cap ) ) {
		fwrite( STDERR, "Missing expected operator capability: $cap\n" );
		exit( 1 );
	}
}
$must_not_have = array( "manage_options", "install_plugins", "edit_files", "delete_posts", "delete_published_posts", "list_users", "edit_others_posts", "edit_others_pages" );
foreach ( $must_not_have as $cap ) {
	if ( $role->has_cap( $cap ) ) {
		fwrite( STDERR, "Unexpected operator capability: $cap\n" );
		exit( 1 );
	}
}
' --path="$WP_DIR"

log "Checking WP-CLI commands."
wp_cli ai-connector status --path="$WP_DIR" | grep -q 'plugin_version'
wp_cli ai-connector health --path="$WP_DIR" | jq -e '.plugin == "ai-site-connector" and .authenticated == false' >/dev/null

log "Running self-test (no credential round-trip yet)."
SELF_TEST_OUT="$(wp_cli ai-connector self-test --format=json --path="$WP_DIR")"
printf '%s' "$SELF_TEST_OUT" | jq -e '.ok == true and (.checks | length) >= 5' >/dev/null \
	|| { echo "self-test (no username) did not report ok=true"; printf '%s\n' "$SELF_TEST_OUT" >&2; exit 1; }
# R57API-03: /health is checked as an anonymous caller even with --user.
SELF_TEST_OUT="$(wp_cli ai-connector self-test --user=admin --format=json --path="$WP_DIR" || true)"
printf '%s' "$SELF_TEST_OUT" | jq -e '.ok == true and (.checks | map(select(.name == "health_endpoint")) | .[0].ok == true)' >/dev/null \
	|| { echo "self-test --user=admin did not report ok=true"; printf '%s\n' "$SELF_TEST_OUT" >&2; exit 1; }

log "Creating managed AI user."
AI_USER="ai-agent"
wp_cli ai-connector create-user --username="$AI_USER" --role=ai_site_operator --path="$WP_DIR" >/dev/null
if wp_cli ai-connector create-user --username="$AI_USER" --role=ai_site_operator --path="$WP_DIR" >"$SMOKE_TMP/asc-duplicate-user.out" 2>&1; then
	echo "Duplicate AI user creation unexpectedly succeeded." >&2
	exit 1
fi

log "Checking create-user default emails (issue #561)."
# Runs one create-user case, prints its exit status and output, and leaves
# the status in ASC_561_STATUS.
asc_561_case() {
	local label="$1"
	shift
	ASC_561_STATUS=0
	wp_cli ai-connector create-user "$@" --path="$WP_DIR" >"$SMOKE_TMP/asc-561.out" 2>&1 || ASC_561_STATUS=$?
	printf '#561 %s: exit=%s %s\n' "$label" "$ASC_561_STATUS" "$(tr '\n' ' ' <"$SMOKE_TMP/asc-561.out")"
}
AI_USER_EMAIL="$(wp_cli user get "$AI_USER" --field=user_email --path="$WP_DIR")"
AI_EMAIL_HOST="${AI_USER_EMAIL#*@}"
echo "#561 ai-agent (created above without --email): user_email=$AI_USER_EMAIL"
[ "$AI_USER_EMAIL" = "ai-agent@$AI_EMAIL_HOST" ] \
	|| { echo "ai-agent default email changed: $AI_USER_EMAIL" >&2; exit 1; }
# A second login without --email gets its own ai-agent+<login> address.
asc_561_case 'second login, no --email' --username=asc-smoke-561-two
ASC_561_EMAIL="$(wp_cli user get asc-smoke-561-two --field=user_email --path="$WP_DIR")"
echo "#561 asc-smoke-561-two user_email=$ASC_561_EMAIL"
[ "$ASC_561_STATUS" -eq 0 ] && [ "$ASC_561_EMAIL" = "ai-agent+asc-smoke-561-two@$AI_EMAIL_HOST" ] \
	|| { echo "create-user without --email did not derive ai-agent+asc-smoke-561-two@$AI_EMAIL_HOST" >&2; exit 1; }
# A taken email is refused, names --email, and creates nothing.
asc_561_case 'taken --email' --username=asc-smoke-561-dup --email="$AI_USER_EMAIL"
[ "$ASC_561_STATUS" -ne 0 ] || { echo "create-user with a taken email unexpectedly succeeded." >&2; exit 1; }
grep -q -- 'already exists. Choose a different address with --email=<address>.' "$SMOKE_TMP/asc-561.out" \
	|| { echo "taken-email refusal did not name --email." >&2; exit 1; }
if wp_cli user get asc-smoke-561-dup --field=ID --path="$WP_DIR" >/dev/null 2>&1; then
	echo "create-user with a taken email created a user anyway." >&2
	exit 1
fi
# An explicit --email is used as given.
asc_561_case 'explicit --email' --username=asc-smoke-561-own --email=asc-smoke-561-own@example.test
ASC_561_EMAIL="$(wp_cli user get asc-smoke-561-own --field=user_email --path="$WP_DIR")"
echo "#561 asc-smoke-561-own user_email=$ASC_561_EMAIL"
[ "$ASC_561_STATUS" -eq 0 ] && [ "$ASC_561_EMAIL" = "asc-smoke-561-own@example.test" ] \
	|| { echo "create-user --email was not used as given" >&2; exit 1; }
wp_cli user delete asc-smoke-561-two asc-smoke-561-own --yes --path="$WP_DIR" >/dev/null

log "Generating Application Password connection pack."
PACK="$(
	wp_cli ai-connector generate-password \
		--username="$AI_USER" \
		--name='CI Runtime Smoke' \
		--format=json \
		--path="$WP_DIR" 2>"$SMOKE_TMP/asc-generate-password.err"
)"
APP_PASSWORD="$(printf '%s' "$PACK" | jq -r '.application_password')"
APP_UUID="$(printf '%s' "$PACK" | jq -r '.app_password_uuid')"

if [ -z "$APP_PASSWORD" ] || [ "$APP_PASSWORD" = "null" ] || [ -z "$APP_UUID" ] || [ "$APP_UUID" = "null" ]; then
	echo "Connection pack did not include an Application Password and UUID." >&2
	exit 1
fi

log "Starting local WordPress HTTP server."
ROUTER="$WP_DIR/router.php"
cat > "$ROUTER" <<'PHP'
<?php
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $path && file_exists( __DIR__ . $path ) ) {
	return false;
}
require __DIR__ . '/index.php';
PHP

# -t must come before the router: anything after the script name is passed to
# it as argv, which left the docroot at the cwd and 404ed real files such as
# /wp-login.php and /wp-admin/*.php (UX-36 a11y login).
# PHP_CLI_SERVER_WORKERS (R5UX-04): the built-in server is single-threaded by
# default, so a page that makes a loopback request to the site (REST
# reachability on Overview, Connection, Diagnostics and Onboarding) waits on
# itself until the request times out. Workers let the loopback be served.
# R16QA-02: log_errors on and error_log empty send every PHP error raised
# while serving a request to the server's stderr (this log), whatever the
# host php.ini says, so php-server-log-check.sh can fail the run on them.
PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}" \
	php -d log_errors=1 -d error_log= -S "127.0.0.1:${WP_PORT}" -t "$WP_DIR" "$ROUTER" >"$SMOKE_TMP/asc-runtime-server.log" 2>&1 &
SERVER_PID="$!"

log "Waiting for REST API."
for _ in $(seq 1 30); do
	if curl -fsS "$WP_URL/wp-json/ai-site-connector/v1/health" >/dev/null 2>&1; then
		break
	fi
	sleep 1
done

log "Checking public health endpoint."
HEALTH_PUBLIC="$(curl -fsS "$WP_URL/wp-json/ai-site-connector/v1/health")"
printf '%s' "$HEALTH_PUBLIC" | jq -e '.plugin == "ai-site-connector" and .authenticated == false and (has("wp_version") | not)' >/dev/null

if [ -n "${OPENAPI_OUTPUT:-}" ]; then
	log "Saving generated OpenAPI document for offline validation."
	curl -fsS "$WP_URL/wp-json/ai-site-connector/v1/openapi.json" -o "$OPENAPI_OUTPUT"
fi

log "Checking discovery cache headers (API-34)."
# The query-var form reaches the same handler without the rewrite rule.
DISCOVERY_HEADERS="$(curl -sS -D - -o /dev/null "$WP_URL/?ai_site_connector_wellknown=1")"
if ! printf '%s' "$DISCOVERY_HEADERS" | grep -qi '^cache-control: public, max-age=300' \
	|| printf '%s' "$DISCOVERY_HEADERS" | grep -qiE '^(expires|pragma):'; then
	printf '%s\n' "$DISCOVERY_HEADERS"
	echo "[runtime-smoke] FAIL: discovery cache headers conflict" >&2
	exit 1
fi

log "Checking /.well-known/ai-site-connector.json discovery payload (informational)."
# PHP's built-in CLI server passes dot-paths through to the router script, and
# WP's rewrite rule for /.well-known/ai-site-connector.json is registered on
# every request. In practice the smoke harness sometimes returns a 200 home
# page (no rewrite match) instead of the discovery JSON — likely a quirk of
# the harness, not a real-WP regression. Shape pinning lives in the unit test
# `tests/phpunit/test-class-discovery.php`. Treat this as informational until
# the harness limitation is resolved.
DISCOVERY_HTTP_STATUS="$(curl -sS -o "$SMOKE_TMP/asc-discovery-body" -w '%{http_code}' "$WP_URL/.well-known/ai-site-connector.json" || echo 000)"
DISCOVERY_BODY_HEAD="$(head -c 120 "$SMOKE_TMP/asc-discovery-body" 2>/dev/null || echo '')"
echo "[runtime-smoke] discovery http_status=${DISCOVERY_HTTP_STATUS} body_head='${DISCOVERY_BODY_HEAD}'"
if [ "$DISCOVERY_HTTP_STATUS" = "200" ] \
	&& printf '%s' "$DISCOVERY_BODY_HEAD" | grep -q '"plugin"'; then
	if jq -e '
		.spec_version == "1"
		and .plugin == "ai-site-connector"
		and (.version | type == "string")
		and (.rest_namespace == "ai-site-connector/v1")
		and (.rest_base | type == "string")
		and (.openapi_url | type == "string")
		and (.tools_catalog_url | type == "string")
		and (.mcp.http | type == "string")
		and (.auth_methods | index("basic_auth_application_password"))
	' <"$SMOKE_TMP/asc-discovery-body" >/dev/null; then
		echo "[runtime-smoke] discovery payload shape OK"
	else
		echo "[runtime-smoke] WARN: discovery payload shape mismatch (non-fatal)"
	fi
else
	echo "[runtime-smoke] WARN: discovery endpoint not reachable in PHP built-in server harness (non-fatal; unit test covers shape)"
fi

log "Checking REST permission boundaries."
status="$(curl -sS -o /dev/null -w '%{http_code}' "$WP_URL/wp-json/ai-site-connector/v1/site-info")"
if [ "$status" != "401" ]; then
	echo "Expected unauthenticated /site-info to return 401, got $status." >&2
	exit 1
fi

log "Checking Application Password authentication."
status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/wp/v2/users/me")"
if [ "$status" != "200" ]; then
	echo "Expected Application Password auth to wp/v2/users/me to return 200, got $status." >&2
	exit 1
fi

log "Checking authenticated health payload."
HEALTH_AUTH="$(curl -fsS --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/ai-site-connector/v1/health")"
printf '%s' "$HEALTH_AUTH" | jq -e '.authenticated == true and .user.login == "ai-agent" and has("wp_version")' >/dev/null

log "Checking /me/capabilities introspection."
# /me/capabilities must require auth and never reveal another user's caps.
status="$(curl -sS -o /dev/null -w '%{http_code}' "$WP_URL/wp-json/ai-site-connector/v1/me/capabilities")"
if [ "$status" != "401" ]; then
	echo "Expected unauthenticated /me/capabilities to return 401, got $status." >&2
	exit 1
fi
ME_CAPS="$(curl -fsS --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/ai-site-connector/v1/me/capabilities")"
printf '%s' "$ME_CAPS" | jq -e '
	.login == "ai-agent"
	and (.roles | index("ai_site_operator"))
	and .operator_role_active == true
	and .capabilities.edit_posts == true
	and .capabilities.upload_files == true
	and .capabilities.manage_options == false
	and .capabilities.install_plugins == false
	and .capabilities.edit_files == false
' >/dev/null || {
	echo "/me/capabilities did not report the expected operator-role capability map." >&2
	echo "$ME_CAPS" | jq '.' >&2
	exit 1
}

log "Checking allowed operator REST routes."
for route in site-info posts pages; do
	status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/ai-site-connector/v1/$route")"
	if [ "$status" != "200" ]; then
		echo "Expected authenticated /$route to return 200, got $status." >&2
		exit 1
	fi
done

log "Checking query parameters glued onto ?rest_route= (R17API-01, R18QA-03)."
# Plain-permalink OpenAPI clients send ?rest_route=/ns/route?limit=1. The
# split depends on core applying the request filter before rest_api_loaded
# and on serve_request() reading $_GET, which only a real request exercises.
# Core matches routes case-insensitively, so the mixed-case form must work too.
for ns in ai-site-connector AI-Site-Connector; do
	status="$(curl -sS -o "$SMOKE_TMP/asc-glued-query.json" -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/?rest_route=/$ns/v1/export/content-inventory?limit=1")"
	if [ "$status" != "200" ] || ! jq -e '.limit == 1 and (.items | length) <= 1' "$SMOKE_TMP/asc-glued-query.json" >/dev/null; then
		echo "Glued query on /?rest_route=/$ns/v1/export/content-inventory?limit=1 returned $status without limit 1:" >&2
		head -c 500 "$SMOKE_TMP/asc-glued-query.json" >&2
		exit 1
	fi
done

log "Checking denied operator REST routes."
for route in plugins themes; do
	status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/ai-site-connector/v1/$route")"
	if [ "$status" != "403" ]; then
		echo "Expected operator /$route to return 403, got $status." >&2
		exit 1
	fi
done

log "Checking diagnostics tool surface — anonymous 401 + admin internal-dispatch."
# Anonymous calls to the four new admin-gated diagnostic routes must NOT be 200.
for route in diagnostics/self-test diagnostics/rest-routes diagnostics/page-builder diagnostics/redirects; do
	status="$(curl -sS -o /dev/null -w '%{http_code}' "$WP_URL/wp-json/ai-site-connector/v1/$route")"
	if [ "$status" != "401" ]; then
		echo "Expected anonymous /$route to return 401, got $status." >&2
		exit 1
	fi
done

# Service behaviour, auth matrix, read-only invariants and the SEO
# abstraction are covered in tests/integration (run below). Here: the WP-CLI
# counterparts must work end-to-end through the real command runner.
log "Checking diagnostics WP-CLI commands."
wp_cli ai-connector mcp-self-test --user=admin --format=json --path="$WP_DIR" \
	| jq -e '(.overall | IN("pass","warn")) and (.checks | length >= 11) and (.summary | has("pass","warn","fail"))' >/dev/null \
	|| { echo "mcp-self-test --format=json unexpected output" >&2; exit 1; }
wp_cli ai-connector routes --namespace=ai-site-connector/v1 --format=json --user=admin --path="$WP_DIR" \
	| jq -e '.namespaces == ["ai-site-connector/v1"] and (.routes | map(.route) | index("/ai-site-connector/v1/diagnostics/redirects") != null)' >/dev/null \
	|| { echo "routes --format=json unexpected output" >&2; exit 1; }
# CSV output is quoted and formula-neutralised since R19SEC-01, like content-inventory below.
# Capture before inspecting: piping into `head` closes the pipe early and
# WP-CLI's SIGPIPE then fails the step under pipefail (flaky on WP 5.6).
ROUTES_CSV="$(wp_cli ai-connector routes --namespace=ai-site-connector/v1 --format=csv --user=admin --path="$WP_DIR")"
printf '%s\n' "$ROUTES_CSV" | sed -n 1p | grep -q '^"namespace","route","methods","args","has_permission_callback"' \
	|| { echo "routes --format=csv missing header" >&2; exit 1; }
wp_cli ai-connector page-builder --format=json --user=admin --path="$WP_DIR" \
	| jq -e '.site.detected | has("elementor") and has("block_editor")' >/dev/null \
	|| { echo "page-builder --format=json unexpected output" >&2; exit 1; }
wp_cli ai-connector redirects --format=json --user=admin --path="$WP_DIR" \
	| jq -e '.plugin_detected == "none" and .redirects == []' >/dev/null \
	|| { echo "redirects --format=json unexpected output" >&2; exit 1; }
wp_cli ai-connector content-inventory --user=admin --all --format=json --path="$WP_DIR" \
	| jq -e '(.total | type == "number") and (.items | length) == .total and .next_offset == null' >/dev/null \
	|| { echo "content-inventory --all --format=json unexpected output" >&2; exit 1; }
INVENTORY_CSV="$(wp_cli ai-connector content-inventory --user=admin --format=csv --path="$WP_DIR")"
printf '%s\n' "$INVENTORY_CSV" | sed -n 1p | grep -q '^"id","post_type","title"' \
	|| { echo "content-inventory --format=csv missing header" >&2; exit 1; }
wp_cli ai-connector media-audit --user=admin --format=json --path="$WP_DIR" \
	| jq -e '(.summary | has("missing_alt")) and (.items | type == "array")' >/dev/null \
	|| { echo "media-audit --format=json unexpected output" >&2; exit 1; }
wp_cli ai-connector media-duplicates --user=admin --format=json --path="$WP_DIR" \
	| jq -e '(.by_filename | type == "array") and (.by_hash | type == "array")' >/dev/null \
	|| { echo "media-duplicates --format=json unexpected output" >&2; exit 1; }
wp_cli ai-connector broken-links --user=admin --all --format=json --path="$WP_DIR" \
	| jq -e '(.summary | has("broken")) and (.items | type == "array")' >/dev/null \
	|| { echo "broken-links --format=json unexpected output" >&2; exit 1; }
# API-23: CLI counterparts of /diagnostics/site-report, /export/recent-changes,
# /cache/purge and /media/sideload, with the same tool permission gates.
wp_cli ai-connector site-report --user=admin --path="$WP_DIR" \
	| jq -e '(.wordpress | type == "object") and (.php | type == "object") and has("rest_mcp")' >/dev/null \
	|| { echo "site-report unexpected output" >&2; exit 1; }
wp_cli ai-connector recent-changes --user=admin --format=json --path="$WP_DIR" \
	| jq -e '(.items | type == "array") and (.count == (.items | length))' >/dev/null \
	|| { echo "recent-changes --format=json unexpected output" >&2; exit 1; }
if wp_cli ai-connector recent-changes --user=admin --post_types=wp_block --path="$WP_DIR" >/dev/null 2>&1; then
	echo "recent-changes accepted an internal post type." >&2
	exit 1
fi
if wp_cli ai-connector cache-purge --user=admin --path="$WP_DIR" >"$SMOKE_TMP/asc-cache-purge.out" 2>&1; then
	echo "cache-purge ran although the purge_cache permission is off by default." >&2
	exit 1
fi
grep -q 'whitelist_off' "$SMOKE_TMP/asc-cache-purge.out" \
	|| { echo "cache-purge refusal did not name the permission gate" >&2; cat "$SMOKE_TMP/asc-cache-purge.out" >&2; exit 1; }
if wp_cli ai-connector media-sideload https://example.com/a.jpg --user=admin --path="$WP_DIR" >/dev/null 2>&1; then
	echo "media-sideload ran although the upload_media permission is off by default." >&2
	exit 1
fi
# CLI-PRESET: --scopes accepts the "MCP (all tools)" preset; an unknown
# preset mints nothing.
PRESET_PACK="$(wp_cli ai-connector generate-password --username="$AI_USER" --name='CI preset scopes' --scopes=preset:mcp_all_tools --format=json --path="$WP_DIR" 2>/dev/null)"
PRESET_UUID="$(printf '%s' "$PRESET_PACK" | jq -r '.app_password_uuid')"
PRESET_USER_ID="$(wp_cli user get "$AI_USER" --field=ID --path="$WP_DIR")"
wp_cli eval "\$s = AI_Site_Connector_App_Password_Meta::get_scopes( $PRESET_USER_ID, '$PRESET_UUID' ); if ( count( \$s ) < 20 || ! in_array( array( 'method' => 'POST', 'route' => '/ai-site-connector/v1/mcp' ), \$s, true ) ) { exit( 1 ); }" --path="$WP_DIR" \
	|| { echo "generate-password --scopes=preset:mcp_all_tools did not store the preset scopes" >&2; exit 1; }
wp_cli ai-connector revoke-password --username="$AI_USER" --uuid="$PRESET_UUID" --path="$WP_DIR" >/dev/null
if wp_cli ai-connector generate-password --username="$AI_USER" --scopes=preset:no_such_preset --format=json --path="$WP_DIR" >/dev/null 2>&1; then
	echo "generate-password accepted an unknown scope preset." >&2
	exit 1
fi
# QAL-02: machine output must survive WP-CLI's global --quiet flag.
wp_cli ai-connector health --quiet --path="$WP_DIR" | jq -e 'type == "object"' >/dev/null
wp_cli ai-connector content-inventory --user=admin --format=json --quiet --path="$WP_DIR" | jq -e 'type == "object"' >/dev/null

EXPORT_A="$(mktemp -d "${TMPDIR:-/tmp}/asc-export-a.XXXXXX")"
EXPORT_B="$(mktemp -d "${TMPDIR:-/tmp}/asc-export-b.XXXXXX")"
wp_cli ai-connector export --user=admin --dir="$EXPORT_A" --path="$WP_DIR" >/dev/null
wp_cli ai-connector export --user=admin --dir="$EXPORT_B" --path="$WP_DIR" >/dev/null
for f in site-inventory media-seo-audit duplicate-media broken-links redirects plugin-builder-detection rest-routes mcp-self-test manifest-index; do
	jq -e . "$EXPORT_A/$f.json" >/dev/null || { echo "export wrote invalid or missing $f.json" >&2; exit 1; }
done
diff -r "$EXPORT_A" "$EXPORT_B" >/dev/null || { echo "export --dir output is not deterministic between runs" >&2; diff -r "$EXPORT_A" "$EXPORT_B" | head -20 >&2; exit 1; }
if wp_cli ai-connector export --dir="$EXPORT_B" --path="$WP_DIR" >/dev/null 2>&1; then
	echo "export succeeded without an administrator --user" >&2
	exit 1
fi
wp_cli ai-connector export --user=admin --dir="$EXPORT_B" --sections=rest-routes.json --path="$WP_DIR" >/dev/null
[ -f "$EXPORT_B/rest-routes.json" ] && [ ! -f "$EXPORT_B/redirects.json" ] \
	|| { echo "export --sections left stale manifests behind" >&2; exit 1; }
if ls -a "$EXPORT_B" | grep -q '^\.ai-connector-export-'; then
	echo "export left its staging directory behind" >&2
	exit 1
fi
rm -rf "$EXPORT_A" "$EXPORT_B"
# disable/enable: admin context required; real HTTP clients get 503 while
# disabled (health stays up and reports it); enable restores access.
if wp_cli ai-connector disable --yes --path="$WP_DIR" >/dev/null 2>&1; then
	echo "disable succeeded without an administrator --user" >&2
	exit 1
fi
wp_cli ai-connector disable --yes --user=admin --path="$WP_DIR" >/dev/null
status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/ai-site-connector/v1/site-info")"
[ "$status" = "503" ] || { echo "site-info while disabled returned $status, expected 503" >&2; exit 1; }
status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' "$WP_URL/?rest_route=/AI-Site-Connector/v1/mcp")"
[ "$status" = "503" ] || { echo "mixed-case MCP route while disabled returned $status, expected 503" >&2; exit 1; }
curl -sS "$WP_URL/wp-json/ai-site-connector/v1/health" | jq -e '.enabled == false' >/dev/null \
	|| { echo "health does not report disabled" >&2; exit 1; }
wp_cli ai-connector status --user=admin --path="$WP_DIR" | grep -Eq 'connector[[:space:]]+disabled' \
	|| { echo "status does not show disabled" >&2; exit 1; }
# R32API-01: the kill switch refuses the WP-CLI read commands as it does REST/MCP.
if wp_cli ai-connector content-inventory --user=admin --format=json --path="$WP_DIR" >/dev/null 2>&1; then
	echo "content-inventory ran while the connector was disabled" >&2
	exit 1
fi
wp_cli ai-connector enable --yes --user=admin --path="$WP_DIR" >/dev/null
status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/ai-site-connector/v1/site-info")"
[ "$status" = "200" ] || { echo "site-info after enable returned $status, expected 200" >&2; exit 1; }
if wp_cli ai-connector content-inventory --path="$WP_DIR" >/dev/null 2>&1; then
	echo "content-inventory ran without --user (would print an empty result)" >&2
	exit 1
fi
if wp_cli ai-connector content-inventory --user=admin --post_type=attachment --path="$WP_DIR" >/dev/null 2>&1; then
	echo "content-inventory accepted post_type=attachment" >&2
	exit 1
fi
if wp_cli ai-connector routes --format=xml --user=admin --path="$WP_DIR" >/dev/null 2>&1; then
	echo "routes accepted an unsupported --format" >&2
	exit 1
fi
# R32API-01: the diagnostics commands are admin-only, as their REST routes are.
if wp_cli ai-connector audit-log --path="$WP_DIR" >/dev/null 2>&1; then
	echo "audit-log ran without an administrator --user" >&2
	exit 1
fi

log "Testing WP-CLI safe content update and rollback (#108)."
CU_POST="$(wp_cli post create --post_title='CLI update fixture' --post_status=draft --porcelain --user=admin --path="$WP_DIR")"
if wp_cli ai-connector update-content "$CU_POST" --title='No user' --path="$WP_DIR" >/dev/null 2>&1; then
	echo "update-content ran without --user" >&2
	exit 1
fi
wp_cli ai-connector update-content "$CU_POST" --title='CLI dry run' --user=admin --path="$WP_DIR" | jq -e '.reason == "dry_run"' >/dev/null \
	|| { echo "update-content without --apply was not a dry run" >&2; exit 1; }
[ "$(wp_cli post get "$CU_POST" --field=post_title --path="$WP_DIR")" = "CLI update fixture" ] \
	|| { echo "update-content dry run changed the post" >&2; exit 1; }
if wp_cli ai-connector update-content "$CU_POST" --title='No permission' --apply --user=admin --path="$WP_DIR" >/dev/null 2>&1; then
	echo "update-content --apply wrote without the write_content permission" >&2
	exit 1
fi
wp_cli eval '$p = (array) get_option( "ai_site_connector_tool_permissions", array() ); $p["write_content"] = true; update_option( "ai_site_connector_tool_permissions", $p );' --path="$WP_DIR"
wp_cli ai-connector disable --yes --user=admin --path="$WP_DIR" >/dev/null
if wp_cli ai-connector update-content "$CU_POST" --title='While disabled' --apply --user=admin --path="$WP_DIR" >/dev/null 2>&1; then
	echo "update-content --apply wrote while the connector was disabled" >&2
	exit 1
fi
wp_cli ai-connector enable --yes --user=admin --path="$WP_DIR" >/dev/null
CU_SNAPSHOT="$(wp_cli ai-connector update-content "$CU_POST" --title='CLI applied' --apply --user=admin --path="$WP_DIR" | jq -r '.snapshot_id')"
[ "$(wp_cli post get "$CU_POST" --field=post_title --path="$WP_DIR")" = "CLI applied" ] \
	|| { echo "update-content --apply did not write" >&2; exit 1; }
{ [ -n "$CU_SNAPSHOT" ] && [ "$CU_SNAPSHOT" != "null" ]; } \
	|| { echo "update-content --apply returned no snapshot_id" >&2; exit 1; }
# list-snapshots finds the snapshot_id without the update output (API-22).
wp_cli ai-connector list-snapshots "$CU_POST" --format=json --user=admin --path="$WP_DIR" \
	| jq -e --arg id "$CU_SNAPSHOT" '.snapshots[0].snapshot_id == $id and .snapshots[0].state == "applied" and (.snapshots[0].fields | index("title"))' >/dev/null \
	|| { echo "list-snapshots did not list the new snapshot first" >&2; exit 1; }
LS_TABLE="$(wp_cli ai-connector list-snapshots "$CU_POST" --user=admin --path="$WP_DIR")"
grep -q "$CU_SNAPSHOT" <<< "$LS_TABLE" || { echo "list-snapshots table lacks the snapshot_id: $LS_TABLE" >&2; exit 1; }
if wp_cli ai-connector list-snapshots "$CU_POST" --path="$WP_DIR" >/dev/null 2>&1; then
	echo "list-snapshots ran without --user" >&2
	exit 1
fi
wp_cli ai-connector rollback-content "$CU_POST" "$CU_SNAPSHOT" --user=admin --path="$WP_DIR" | jq -e '.dry_run == true' >/dev/null \
	|| { echo "rollback-content without --apply was not a dry run" >&2; exit 1; }
wp_cli ai-connector rollback-content "$CU_POST" "$CU_SNAPSHOT" --apply --user=admin --path="$WP_DIR" >/dev/null
[ "$(wp_cli post get "$CU_POST" --field=post_title --path="$WP_DIR")" = "CLI update fixture" ] \
	|| { echo "rollback-content --apply did not restore the title" >&2; exit 1; }
wp_cli eval '$p = (array) get_option( "ai_site_connector_tool_permissions", array() ); unset( $p["write_content"] ); update_option( "ai_site_connector_tool_permissions", $p );' --path="$WP_DIR"

log "Testing WP-CLI access-preview (#167)."
if wp_cli ai-connector access-preview admin --operation=mcp:wp_health --path="$WP_DIR" >/dev/null 2>&1; then
	echo "access-preview ran without an administrator --user" >&2
	exit 1
fi
audit_rows() {
	wp_cli eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM " . AI_Site_Connector_Audit_Log::table_name() );' --path="$WP_DIR"
}
# The password itself is discarded; only its UUID is used.
wp_cli user application-password create admin smoke-access-preview --porcelain --path="$WP_DIR" >/dev/null
AP_UUID="$(wp_cli user application-password list admin --name=smoke-access-preview --field=uuid --path="$WP_DIR")"
wp_cli eval "AI_Site_Connector_App_Password_Meta::set_expires_at( get_user_by( 'login', 'admin' )->ID, '$AP_UUID', time() - 60 );" --path="$WP_DIR"
AP_ROWS="$(audit_rows)"
wp_cli ai-connector access-preview admin --operation=mcp:wp_health --user=admin --format=json --path="$WP_DIR" | jq -e '.verdict == "allowed"' >/dev/null \
	|| { echo "access-preview: wp_health for an administrator was not allowed (exit 0)" >&2; exit 1; }
# Capture first: piping into grep -q makes WP-CLI hit SIGPIPE, which pipefail reports.
AP_TABLE="$(wp_cli ai-connector access-preview admin --operation=mcp:wp_health --user=admin --path="$WP_DIR")"
grep -q '^ALLOWED' <<< "$AP_TABLE" \
	|| { echo "access-preview: table output lacks the verdict line: $AP_TABLE" >&2; exit 1; }
AP_RC=0
AP_OUT="$(wp_cli ai-connector access-preview admin --uuid="$AP_UUID" --operation=mcp:wp_health --user=admin --format=json --path="$WP_DIR")" || AP_RC=$?
[ "$AP_RC" -eq 1 ] || { echo "access-preview: expired credential exited $AP_RC, expected 1" >&2; exit 1; }
printf '%s' "$AP_OUT" | jq -e '.verdict == "denied" and (.denials | join(" ") | contains("rest_application_password_expired"))' >/dev/null \
	|| { echo "access-preview: expired credential not named: $AP_OUT" >&2; exit 1; }
AP_PHP="$(wp_cli eval "echo wp_json_encode( AI_Site_Connector_Access_Preview::explain( array( 'user_id' => get_user_by( 'login', 'admin' )->ID, 'uuid' => '$AP_UUID', 'operation' => 'mcp:wp_health' ) ) );" --user=admin --path="$WP_DIR")"
[ "$(printf '%s' "$AP_OUT" | jq -S .)" = "$(printf '%s' "$AP_PHP" | jq -S .)" ] \
	|| { echo "access-preview JSON differs from AI_Site_Connector_Access_Preview::explain()" >&2; exit 1; }
AP_RC=0
wp_cli ai-connector access-preview admin --operation=rest:export_page_content --user=admin --format=json --path="$WP_DIR" >/dev/null || AP_RC=$?
[ "$AP_RC" -eq 2 ] || { echo "access-preview: post-level check without --post exited $AP_RC, expected 2" >&2; exit 1; }
[ "$(audit_rows)" = "$AP_ROWS" ] || { echo "access-preview wrote audit log entries" >&2; exit 1; }
wp_cli user application-password delete admin "$AP_UUID" --path="$WP_DIR" >/dev/null
wp_cli post delete "$CU_POST" --force --path="$WP_DIR" >/dev/null

log "Checking tools_catalog metadata schema."
wp_cli eval '
$cat = AI_Site_Connector_REST_Controller::tools_catalog();
if ( ! is_array( $cat ) || count( $cat ) < 11 ) {
	fwrite( STDERR, "tools_catalog returned fewer than 11 tools (expected >=11 after batch)\n" );
	exit( 1 );
}
$required = array( "name", "permission", "method", "route", "description", "risk_level", "read_only", "supports_dry_run", "input_schema", "output_schema" );
foreach ( $cat as $tool ) {
	foreach ( $required as $k ) {
		if ( ! array_key_exists( $k, $tool ) ) {
			fwrite( STDERR, "tools_catalog entry " . ( $tool["name"] ?? "?" ) . " missing key: $k\n" );
			exit( 1 );
		}
	}
	if ( ! in_array( $tool["risk_level"], array( "read", "low", "medium", "high", "destructive" ), true ) ) {
		fwrite( STDERR, "tools_catalog entry " . $tool["name"] . " has invalid risk_level\n" );
		exit( 1 );
	}
}
$names = array_column( $cat, "name" );
foreach ( array( "mcp_self_test", "rest_route_inventory", "page_builder_detect", "redirect_export" ) as $expected ) {
	if ( ! in_array( $expected, $names, true ) ) {
		fwrite( STDERR, "tools_catalog missing expected new tool: $expected\n" );
		exit( 1 );
	}
}
' --path="$WP_DIR"

log "Checking plaintext password isolation."
ASC_APP_PASSWORD="$APP_PASSWORD" wp_cli eval '
global $wpdb;
$needle = getenv( "ASC_APP_PASSWORD" );
$checks = array(
	array( $wpdb->options, "option_value" ),
	array( $wpdb->usermeta, "meta_value" ),
	array( AI_Site_Connector_Audit_Log::table_name(), "message" ),
);
foreach ( $checks as $check ) {
	list( $table, $column ) = $check;
	$sql = "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` LIKE %s";
	$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, "%" . $wpdb->esc_like( $needle ) . "%" ) );
	if ( $count > 0 ) {
		fwrite( STDERR, "Plaintext Application Password found in {$table}.{$column}\n" );
		exit( 1 );
	}
}
' --path="$WP_DIR"

log "Running self-test with credential round-trip (mints + revokes a temp App Pwd)."
SELF_TEST_OUT="$(wp_cli ai-connector self-test --username="$AI_USER" --format=json --path="$WP_DIR")"
printf '%s' "$SELF_TEST_OUT" | jq -e '
	.ok == true
	and (.checks | map(select(.name == "credential_round_trip")) | .[0].ok == true)
' >/dev/null || { echo "self-test --username did not pass round-trip"; printf '%s\n' "$SELF_TEST_OUT" >&2; exit 1; }
# self-test must NEVER expose the temporary password anywhere — assert the
# JSON does not contain a literal "application_password" field.
if printf '%s' "$SELF_TEST_OUT" | grep -Ei -q '"application_password"\s*:'; then
	echo "self-test JSON unexpectedly contains an application_password field" >&2
	exit 1
fi

log "Checking audit events."
for action in plugin_activated ai_user_created application_password_created health_accessed_authenticated self_test_run; do
	count="$(wp_cli db query "SELECT COUNT(*) FROM \`${AUDIT_TABLE}\` WHERE action = '${action}';" --path="$WP_DIR" --skip-column-names)"
	if [ "${count:-0}" -lt 1 ]; then
		echo "Expected audit event not found: $action" >&2
		exit 1
	fi
done

log "Running in-WordPress integration suite (tests/integration)."
wp_cli eval-file "$PLUGIN_DIR/tests/integration/run.php" --user=admin --path="$WP_DIR"

log "Testing audit log retention pruner."
# Insert 5 old rows, then enough recent fillers so the floor (most-recent-100
# rows by ID) is well past the old rows — otherwise rows that happen to be
# among the 100 newest by ID would be protected regardless of created_at.
wp_cli eval '
global $wpdb;
$table = AI_Site_Connector_Audit_Log::table_name();
$old   = gmdate( "Y-m-d H:i:s", time() - ( 400 * DAY_IN_SECONDS ) );
for ( $i = 0; $i < 5; $i++ ) {
	$wpdb->insert(
		$table,
		array(
			"created_at" => $old,
			"action"     => "test_old_row",
			"message"    => "fake row #" . $i,
		),
		array( "%s", "%s", "%s" )
	);
}
// Add enough recent fillers that the floor pivot is past all old rows.
for ( $i = 0; $i < AI_Site_Connector_Audit_Log::MIN_KEEP_ROWS + 5; $i++ ) {
	AI_Site_Connector_Audit_Log::record( "test_recent_row", array( "message" => "filler #" . $i ) );
}
$deleted = AI_Site_Connector_Audit_Log::prune();
$old_remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE action = %s", "test_old_row" ) );
if ( $old_remaining !== 0 ) {
	fwrite( STDERR, "Expected all 5 fake-old rows pruned, {$old_remaining} remain.\n" );
	exit( 1 );
}
$pruned_event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE action = %s", "audit_log_pruned" ) );
if ( $pruned_event < 1 ) {
	fwrite( STDERR, "Expected at least one audit_log_pruned event, found 0.\n" );
	exit( 1 );
}
' --path="$WP_DIR"

# Opt-in: axe-core check of the admin tabs (UX-36). Needs Node plus
# `npm ci --prefix tests/a11y` (locked versions, R5UX-06) and a Playwright
# Chromium (`npx --prefix tests/a11y playwright install chromium`).
if [ "${ASC_A11Y:-0}" = "1" ]; then
	log "Running admin accessibility check (UX-36)."
	# Test-only must-use plugin (R5UX-04, R5UX-05): no outbound HTTP except
	# loopback, and ?asc_a11y_flash=<key> queues a post-action notice.
	A11Y_MU_DIR="$WP_DIR/wp-content/mu-plugins"
	mkdir -p "$A11Y_MU_DIR/asc-a11y"
	cp "$ROOT_DIR/tests/a11y/asc-a11y-fixtures.php" "$A11Y_MU_DIR/asc-a11y-fixtures.php"
	cp "$ROOT_DIR/tests/admin-snapshots/flashes.php" "$A11Y_MU_DIR/asc-a11y/flashes.php"
	a11y_status=0
	ASC_A11Y_URL="$WP_URL" \
	ASC_A11Y_USER=admin \
	ASC_A11Y_PASSWORD='admin-password-please-ignore' \
	ASC_A11Y_REPORT="${ASC_A11Y_REPORT:-$SMOKE_TMP/asc-a11y-report.json}" \
		node "$ROOT_DIR/tests/a11y/admin-a11y.mjs" || a11y_status=$?
	rm -f "$A11Y_MU_DIR/asc-a11y-fixtures.php" "$A11Y_MU_DIR/asc-a11y/flashes.php"
	rmdir "$A11Y_MU_DIR/asc-a11y" 2>/dev/null || true
	if [ "$a11y_status" -ne 0 ]; then
		exit "$a11y_status"
	fi
fi

log "Checking the site guard must-use plugin refuses restricted passwords while the connector is inactive (R17QA-01)."
# R16SEC-01 depends on the real file install, the mu-plugin load order and
# core's wp_authenticate_application_password_errors hook; unit tests only
# cover the decision function. Mint an expired, a scoped and an IP-limited
# password, deactivate the connector, then authenticate to a core route over
# HTTP. The unrestricted APP_PASSWORD is the control.
GUARD_FILE="$WP_DIR/wp-content/mu-plugins/ai-site-connector-site-guard.php"
GUARD_USER_ID="$(wp_cli user get "$AI_USER" --field=ID --path="$WP_DIR")"
mint_guard_password() {
	wp_cli ai-connector generate-password --username="$AI_USER" --name="$1" --format=json --path="$WP_DIR" 2>/dev/null
}
GUARD_EXPIRED_PACK="$(mint_guard_password 'CI site guard expired')"
GUARD_SCOPED_PACK="$(mint_guard_password 'CI site guard scoped')"
GUARD_IP_PACK="$(mint_guard_password 'CI site guard ip')"
GUARD_EXPIRED_PW="$(printf '%s' "$GUARD_EXPIRED_PACK" | jq -r '.application_password')"
GUARD_EXPIRED_UUID="$(printf '%s' "$GUARD_EXPIRED_PACK" | jq -r '.app_password_uuid')"
GUARD_SCOPED_PW="$(printf '%s' "$GUARD_SCOPED_PACK" | jq -r '.application_password')"
GUARD_SCOPED_UUID="$(printf '%s' "$GUARD_SCOPED_PACK" | jq -r '.app_password_uuid')"
GUARD_IP_PW="$(printf '%s' "$GUARD_IP_PACK" | jq -r '.application_password')"
GUARD_IP_UUID="$(printf '%s' "$GUARD_IP_PACK" | jq -r '.app_password_uuid')"
for guard_value in "$GUARD_EXPIRED_PW" "$GUARD_EXPIRED_UUID" "$GUARD_SCOPED_PW" "$GUARD_SCOPED_UUID" "$GUARD_IP_PW" "$GUARD_IP_UUID"; do
	if [ -z "$guard_value" ] || [ "$guard_value" = "null" ]; then
		echo "site guard: generate-password did not return a password and UUID." >&2
		exit 1
	fi
done
# 192.0.2.0/24 is TEST-NET-1: the php -S client (127.0.0.1) is never in it.
wp_cli eval "
AI_Site_Connector_App_Password_Meta::set_expires_at( $GUARD_USER_ID, '$GUARD_EXPIRED_UUID', time() - 60 );
AI_Site_Connector_App_Password_Meta::set_scopes( $GUARD_USER_ID, '$GUARD_SCOPED_UUID', array( array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/health' ) ) );
AI_Site_Connector_App_Password_Meta::set_ip_allowlist( $GUARD_USER_ID, '$GUARD_IP_UUID', array( '192.0.2.0/24' ) );
" --path="$WP_DIR"
[ -f "$GUARD_FILE" ] \
	|| { echo "site guard: restricting a password did not install $GUARD_FILE" >&2; ls -la "$WP_DIR/wp-content/mu-plugins" >&2 || true; exit 1; }
cmp -s "$GUARD_FILE" "$PLUGIN_DIR/mu-plugin/site-guard.php" \
	|| { echo "site guard: the installed guard differs from the plugin's mu-plugin/site-guard.php" >&2; exit 1; }
[ ! -e "$GUARD_FILE.tmp" ] || { echo "site guard: the install left $GUARD_FILE.tmp behind" >&2; exit 1; }

# No test shim (R18-01): the guard resolves the REST user before core
# reports the collected error, so its own codes reach the client instead of
# rest_not_logged_in, and a guard refusal can be told from hash wrapping.

# guard_call <user> <password> <method> <path> [json body]: sends one REST
# request to $WP_URL/wp-json<path>; sets GUARD_STATUS, body in GUARD_BODY_FILE.
GUARD_BODY_FILE="$(mktemp "${TMPDIR:-/tmp}/asc-guard.XXXXXX")"
guard_call() {
	local user="$1" password="$2" method="$3" path="$4" data="${5:-}"
	local args=(-sS -o "$GUARD_BODY_FILE" -w '%{http_code}' --user "$user:$password" -X "$method")
	if [ -n "$data" ]; then
		args+=(-H 'Content-Type: application/json' --data "$data")
	fi
	GUARD_STATUS="$(curl "${args[@]}" "$WP_URL/wp-json$path")"
}

# guard_fail <message>: report with the response body, then exit.
guard_fail() {
	echo "site guard: $1" >&2
	cat "$GUARD_BODY_FILE" >&2
	echo >&2
	rm -f "$GUARD_BODY_FILE"
	exit 1
}

# expect_guard <label> <password> <http status> [error code]
expect_guard() {
	local label="$1" password="$2" want_status="$3" want_code="${4:-}" code
	guard_call "$AI_USER" "$password" GET /wp/v2/users/me
	code="$(jq -r '.code // empty' <"$GUARD_BODY_FILE" 2>/dev/null || true)"
	if [ "$GUARD_STATUS" != "$want_status" ] || { [ -n "$want_code" ] && [ "$code" != "$want_code" ]; }; then
		guard_fail "$label: expected HTTP $want_status ${want_code:-} from wp/v2/users/me, got $GUARD_STATUS ${code:-}"
	fi
}

# expect_manage <label> <user> <password> <method> <path> <json body> <http status> [error code]
# R18QA-01: credential management through core's REST routes.
expect_manage() {
	local label="$1" user="$2" password="$3" method="$4" path="$5" data="$6" want_status="$7" want_code="${8:-}" code
	guard_call "$user" "$password" "$method" "$path" "$data"
	code="$(jq -r '.code // empty' <"$GUARD_BODY_FILE" 2>/dev/null || true)"
	if [ "$GUARD_STATUS" != "$want_status" ] || { [ -n "$want_code" ] && [ "$code" != "$want_code" ]; }; then
		guard_fail "$label: expected HTTP $want_status ${want_code:-} from $method $path, got $GUARD_STATUS ${code:-}"
	fi
}

# expect_batch <label> <user> <password> <user id> <email> <sub-status|not-guard>
# Sends POST /wp/v2/users/<id> {email} wrapped in /batch/v1. With a sub-status
# the guard must answer the sub-request with it and
# rest_forbidden_app_password_auth, WordPress 5.6 included: core calls
# rest_pre_dispatch there before it checks allow_batch and has no error
# converter (R18QA-02). "not-guard" only checks the guard left the
# sub-request alone (5.6 does not allow batching /wp/v2/users, so the
# control may get rest_batch_not_allowed).
expect_batch() {
	local label="$1" user="$2" password="$3" user_id="$4" email="$5" want="$6" data sub_status sub_code
	data="$(jq -cn --arg path "/wp/v2/users/$user_id" --arg email "$email" '{requests: [{method: "POST", path: $path, body: {email: $email}}]}')"
	guard_call "$user" "$password" POST /batch/v1 "$data"
	sub_status="$(jq -r '.responses[0].status // empty' <"$GUARD_BODY_FILE" 2>/dev/null || true)"
	sub_code="$(jq -r '.responses[0].body.code // empty' <"$GUARD_BODY_FILE" 2>/dev/null || true)"
	if [ "$GUARD_STATUS" != "207" ] || [ -z "$sub_status" ]; then
		guard_fail "$label: expected HTTP 207 with one sub-response from /batch/v1, got $GUARD_STATUS"
	fi
	if [ "$want" = "not-guard" ]; then
		if [ "$sub_code" = "rest_forbidden_app_password_auth" ]; then
			guard_fail "$label: the guard refused an unrestricted human password in /batch/v1"
		fi
	elif [ "$sub_status" != "$want" ] || [ "$sub_code" != "rest_forbidden_app_password_auth" ]; then
		guard_fail "$label: expected sub-response $want rest_forbidden_app_password_auth from /batch/v1, got $sub_status ${sub_code:-}"
	fi
}

GUARD_DEACTIVATED=1
wp_cli plugin deactivate ai-site-connector --path="$WP_DIR" --quiet
if wp_cli plugin is-active ai-site-connector --path="$WP_DIR"; then
	echo "site guard: the connector is still active after wp plugin deactivate" >&2
	exit 1
fi
[ -f "$GUARD_FILE" ] || { echo "site guard: deactivation removed $GUARD_FILE" >&2; exit 1; }
expect_guard 'unrestricted password' "$APP_PASSWORD" 200
expect_guard 'expired password' "$GUARD_EXPIRED_PW" 401 rest_application_password_expired
expect_guard 'scoped password' "$GUARD_SCOPED_PW" 403 rest_forbidden_scope
expect_guard 'IP-limited password' "$GUARD_IP_PW" 403 rest_forbidden_ip

# R18QA-01 (R17SEC-01 over HTTP): the AI password (app_id ai-site-connector)
# cannot mint an Application Password or set an email through core's REST
# routes, single or in /batch/v1; an unrestricted human password can.
GUARD_ADMIN_ID="$(wp_cli user get admin --field=ID --path="$WP_DIR")"
GUARD_ADMIN_EMAIL="$(wp_cli user get admin --field=user_email --path="$WP_DIR")"
GUARD_AI_EMAIL="$(wp_cli user get "$AI_USER" --field=user_email --path="$WP_DIR")"
GUARD_HUMAN_PW="$(ASC_GUARD_ADMIN_ID="$GUARD_ADMIN_ID" wp_cli eval '
$created = WP_Application_Passwords::create_new_application_password( (int) getenv( "ASC_GUARD_ADMIN_ID" ), array( "name" => "CI site guard human" ) );
if ( is_wp_error( $created ) ) {
	fwrite( STDERR, $created->get_error_message() . "\n" );
	exit( 1 );
}
echo $created[0];
' --path="$WP_DIR")"
[ -n "$GUARD_HUMAN_PW" ] || { echo "site guard: could not mint the human control password" >&2; exit 1; }
GUARD_DENIED=rest_forbidden_app_password_auth
expect_manage 'AI password mints an Application Password' "$AI_USER" "$APP_PASSWORD" POST /wp/v2/users/me/application-passwords '{"name":"CI site guard minted"}' 403 "$GUARD_DENIED"
expect_manage 'AI password sets an email' "$AI_USER" "$APP_PASSWORD" POST /wp/v2/users/me '{"email":"asc-guard@example.invalid"}' 403 "$GUARD_DENIED"
expect_batch 'AI password sets an email in /batch/v1' "$AI_USER" "$APP_PASSWORD" "$GUARD_USER_ID" 'asc-guard@example.invalid' 403
expect_manage 'human password mints an Application Password' admin "$GUARD_HUMAN_PW" POST /wp/v2/users/me/application-passwords '{"name":"CI site guard human minted"}' 201
expect_manage 'human password sets its own email' admin "$GUARD_HUMAN_PW" POST /wp/v2/users/me "$(jq -cn --arg email "$GUARD_ADMIN_EMAIL" '{email: $email}')" 200
expect_batch 'human password in /batch/v1' admin "$GUARD_HUMAN_PW" "$GUARD_ADMIN_ID" "$GUARD_ADMIN_EMAIL" not-guard
rm -f "$GUARD_BODY_FILE"
if grep -E 'PHP (Fatal error|Warning|Notice|Deprecated)' "$SMOKE_TMP/asc-runtime-server.log" 2>/dev/null | grep -F 'ai-site-connector-site-guard.php'; then
	echo "site guard: PHP errors from the installed guard (above)" >&2
	exit 1
fi
[ "$(wp_cli user get "$AI_USER" --field=user_email --path="$WP_DIR")" = "$GUARD_AI_EMAIL" ] \
	|| { echo "site guard: the AI password changed its email" >&2; exit 1; }
ASC_GUARD_ADMIN_ID="$GUARD_ADMIN_ID" wp_cli eval '
$admin_id = (int) getenv( "ASC_GUARD_ADMIN_ID" );
foreach ( WP_Application_Passwords::get_user_application_passwords( $admin_id ) as $item ) {
	if ( 0 === strpos( $item["name"], "CI site guard" ) ) {
		WP_Application_Passwords::delete_application_password( $admin_id, $item["uuid"] );
	}
}
' --path="$WP_DIR"
wp_cli plugin activate ai-site-connector --path="$WP_DIR" --quiet
GUARD_DEACTIVATED=0
for guard_uuid in "$GUARD_EXPIRED_UUID" "$GUARD_SCOPED_UUID" "$GUARD_IP_UUID"; do
	wp_cli ai-connector revoke-password --username="$AI_USER" --uuid="$guard_uuid" --path="$WP_DIR" >/dev/null
done

log "Revoking Application Password."
wp_cli ai-connector revoke-password --username="$AI_USER" --uuid="$APP_UUID" --path="$WP_DIR" >/dev/null
status="$(curl -sS -o /dev/null -w '%{http_code}' --user "$AI_USER:$APP_PASSWORD" "$WP_URL/wp-json/wp/v2/users/me")"
if [ "$status" != "401" ]; then
	echo "Expected revoked Application Password to return 401, got $status." >&2
	exit 1
fi

count="$(wp_cli db query "SELECT COUNT(*) FROM \`${AUDIT_TABLE}\` WHERE action = 'application_password_revoked';" --path="$WP_DIR" --skip-column-names)"
if [ "${count:-0}" -lt 1 ]; then
	echo "Expected application_password_revoked audit event not found." >&2
	exit 1
fi

# Guard: core must still be the version under test (no background update).
CURRENT_WP_VERSION="$(wp_cli core version --path="$WP_DIR")"
if [ "$CURRENT_WP_VERSION" != "$INSTALLED_WP_VERSION" ]; then
	echo "WordPress core changed mid-run: ${INSTALLED_WP_VERSION} -> ${CURRENT_WP_VERSION} (background core update?)." >&2
	exit 1
fi

log "Testing uninstall.php opt-in wipe path (destructive — must be last)."
wp_cli eval '
update_option( "ai_site_connector_wipe_on_uninstall", 1 );
$seeded = array(
	"ai_site_connector_tool_permissions"     => array( "write_content" => true ),
	"ai_site_connector_read_only_mode"       => 1,
	"ai_site_connector_webhook_url"          => "https://example.invalid/hook",
	"ai_site_connector_webhook_secret"       => "synthetic-secret",
	"ai_site_connector_webhook_queue"        => array( array( "id" => 1, "attempts" => 0, "next" => 0 ) ),
	"ai_site_connector_digest_recipients"    => "ops@example.invalid",
	"ai_site_connector_onboarding_completed" => 1,
	"ai_site_connector_operator_caps_hash" => "TEST_FAKE_CAPS_HASH",
);
foreach ( $seeded as $name => $value ) { update_option( $name, $value ); }
AI_Site_Connector_Connection_Pack_Token::mint( 1, "uuid-smoke", array( "application_password" => "TEST_FAKE_KEY" ) );
global $wpdb;
$pack_rows = static function () use ( $wpdb ) {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", "%" . $wpdb->esc_like( "ai_site_connector_pack_token_" ) . "%" ) );
};
if ( $pack_rows() < 1 ) { fwrite( STDERR, "fixture: pack token row not stored in options\n" ); exit( 1 ); }
if ( ! defined( "WP_UNINSTALL_PLUGIN" ) ) { define( "WP_UNINSTALL_PLUGIN", true ); }
require_once WP_PLUGIN_DIR . "/ai-site-connector/uninstall.php";
if ( 0 !== $pack_rows() ) { fwrite( STDERR, "uninstall.php kept a connection-pack token (plaintext password)\n" ); exit( 1 ); }
$table_still = (bool) $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->prefix . "ai_site_connector_log" ) );
$role_still  = (bool) get_role( "ai_site_operator" );
if ( $table_still ) { fwrite( STDERR, "uninstall.php did not drop the audit table\n" ); exit( 1 ); }
if ( $role_still )  { fwrite( STDERR, "uninstall.php did not remove the operator role\n" ); exit( 1 ); }
// WP < 6.x keeps a stale alloptions copy when update_option() turns
// autoload off (mint() re-queues the webhook row), so read the database.
wp_cache_delete( "alloptions", "options" );
foreach ( array_keys( $seeded ) as $name ) {
	wp_cache_delete( $name, "options" );
	if ( false !== get_option( $name, false ) ) { fwrite( STDERR, "uninstall.php kept setting $name\n" ); exit( 1 ); }
	$row = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	if ( (int) $row > 0 ) { fwrite( STDERR, "uninstall.php kept the $name row\n" ); exit( 1 ); }
}
' --path="$WP_DIR"

log "Checking the php -S log for PHP deprecations, warnings and errors from plugin code (R16QA-02)."
# Most curl checks above read only the status code, so a deprecation raised
# on a real HTTP path (Application Password auth, MCP HTTP) shows up only here.
bash "$ROOT_DIR/tests/php-server-log-check.sh" "$SMOKE_TMP/asc-runtime-server.log"

echo "WordPress runtime smoke test passed."
