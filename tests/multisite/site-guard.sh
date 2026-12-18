#!/usr/bin/env bash
# R17QA-01: on a two-site network, the site guard must-use plugin must
# refuse a restricted Application Password on a subsite that does not run
# the connector, through the real mu-plugin load order and core's
# wp_authenticate_application_password_errors hook over HTTP.
#
# Run by the CI "Multisite activation" job after the other multisite
# scripts, with the connector network-activated. It network-deactivates the
# connector, activates it on the main site only, checks the second site
# over HTTP (php -S), then restores the network activation.
#
# Usage: bash tests/multisite/site-guard.sh <wp-dir> [port]
set -Eeuo pipefail

WP_DIR="${1:?usage: site-guard.sh <wp-dir> [port]}"
PORT="${2:-8766}"
WP_BIN="${WP_BIN:-wp}"
PLUGIN_DIR="$WP_DIR/wp-content/plugins/ai-site-connector"
STATE="$(mktemp "${TMPDIR:-/tmp}/asc-ms-guard.XXXXXX")"
BODY="$(mktemp "${TMPDIR:-/tmp}/asc-ms-guard-body.XXXXXX")"
SERVER_LOG="${ASC_MS_GUARD_SERVER_LOG:-/tmp/asc-ms-guard-server.log}"
SERVER_PID=""

wpc() {
	"$WP_BIN" --path="$WP_DIR" "$@"
}

cleanup() {
	if [ -n "$SERVER_PID" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
		pkill -P "$SERVER_PID" 2>/dev/null || true
		kill "$SERVER_PID" 2>/dev/null || true
		wait "$SERVER_PID" 2>/dev/null || true
	fi
	rm -f "$STATE" "$BODY" "${SHIM:-}" "${ROUTER:-}"
}
trap cleanup EXIT

# Application Passwords need HTTPS or a local environment.
wpc config set WP_ENVIRONMENT_TYPE local --type=constant --quiet

wpc eval-file "$PLUGIN_DIR/tests/multisite/site-guard.php" setup "$STATE" --user=admin

LOGIN="$(jq -r '.login' "$STATE")"
SUB_PATH="$(jq -r '.sub_path' "$STATE")"
pw() {
	jq -r --arg k "$1" '.passwords[$k].password' "$STATE"
}

wpc plugin deactivate ai-site-connector --network --quiet
wpc plugin activate ai-site-connector --quiet
wpc plugin list --fields=name,status --format=csv | grep -qx 'ai-site-connector,active' \
	|| { echo "site guard: expected the connector active on the main site only" >&2; exit 1; }

# Test-only shim: lets core's collected refusal reach the response (see the
# file header); removed below.
SHIM="$WP_DIR/wp-content/mu-plugins/asc-test-site-guard-shim.php"
cp "$PLUGIN_DIR/tests/multisite/site-guard-shim.php" "$SHIM"

ROUTER="$WP_DIR/asc-ms-guard-router.php"
cat >"$ROUTER" <<'PHP'
<?php
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $path && file_exists( __DIR__ . $path ) && ! is_dir( __DIR__ . $path ) ) {
	return false;
}
require __DIR__ . '/index.php';
PHP
PHP_CLI_SERVER_WORKERS=2 php -d log_errors=1 -d error_log= -S "127.0.0.1:${PORT}" -t "$WP_DIR" "$ROUTER" >"$SERVER_LOG" 2>&1 &
SERVER_PID="$!"

# The network lives at http://localhost/; connect to php -S but keep the
# Host header so multisite resolves the subsite by path.
request() {
	curl -sS -o "$BODY" -w '%{http_code}' --connect-to "localhost:80:127.0.0.1:${PORT}" "$@"
}

ready=0
for _ in $(seq 1 60); do
	if [ "$(request "http://localhost${SUB_PATH}?rest_route=/" 2>/dev/null || true)" = "200" ]; then
		ready=1
		break
	fi
	sleep 0.5
done
[ "$ready" -eq 1 ] || { echo "site guard: php -S did not serve the subsite" >&2; cat "$SERVER_LOG" >&2; exit 1; }

status="$(request "http://localhost${SUB_PATH}?rest_route=/ai-site-connector/v1/health")"
[ "$status" = "404" ] || { echo "site guard: the subsite runs the connector (health returned $status)" >&2; exit 1; }
echo "ok   subsite does not run the connector"

# expect <label> <password key> <http status> [error code]
expect() {
	local label="$1" key="$2" want_status="$3" want_code="${4:-}" status code
	status="$(request --user "$LOGIN:$(pw "$key")" "http://localhost${SUB_PATH}?rest_route=/wp/v2/users/me")"
	code="$(jq -r '.code // empty' <"$BODY" 2>/dev/null || true)"
	if [ "$status" != "$want_status" ] || { [ -n "$want_code" ] && [ "$code" != "$want_code" ]; }; then
		echo "FAIL site guard: $label: expected HTTP $want_status ${want_code:-} on the subsite, got $status ${code:-}" >&2
		cat "$BODY" >&2
		echo "--- php -S log ---" >&2
		cat "$SERVER_LOG" >&2
		exit 1
	fi
	echo "ok   $label: HTTP $status ${code:-}"
}

expect 'unrestricted password' unrestricted 200
expect 'expired password' expired 401 rest_application_password_expired
expect 'scoped password' scoped 403 rest_forbidden_scope
expect 'IP-limited password' ip 403 rest_forbidden_ip
expect 'password limited to the main site' site 403 rest_forbidden_site

if grep -E 'PHP (Deprecated|Warning|Notice|Fatal error|Parse error):' "$SERVER_LOG" | grep -F '/wp-content/mu-plugins/ai-site-connector-site-guard.php'; then
	echo "FAIL site guard: PHP errors from the installed guard (above)" >&2
	exit 1
fi

kill "$SERVER_PID" 2>/dev/null || true
pkill -P "$SERVER_PID" 2>/dev/null || true
wait "$SERVER_PID" 2>/dev/null || true
SERVER_PID=""
rm -f "$ROUTER" "$SHIM"

wpc plugin deactivate ai-site-connector --quiet
wpc plugin activate ai-site-connector --network --quiet
wpc eval-file "$PLUGIN_DIR/tests/multisite/site-guard.php" cleanup "$STATE" --user=admin
wpc config delete WP_ENVIRONMENT_TYPE --quiet

echo "Site guard refuses restricted passwords on a subsite without the connector."
