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
	rm -f "$STATE" "$BODY" "${ROUTER:-}"
}
trap cleanup EXIT

# Application Passwords need HTTPS or a local environment.
wpc config set WP_ENVIRONMENT_TYPE local --type=constant --quiet

wpc eval-file "$PLUGIN_DIR/tests/multisite/site-guard.php" setup "$STATE" --user=admin

LOGIN="$(jq -r '.login' "$STATE")"
USER_ID="$(jq -r '.user_id' "$STATE")"
EMAIL="$(jq -r '.email' "$STATE")"
SUB_PATH="$(jq -r '.sub_path' "$STATE")"
pw() {
	jq -r --arg k "$1" '.passwords[$k].password' "$STATE"
}

wpc plugin deactivate ai-site-connector --network --quiet
wpc plugin activate ai-site-connector --quiet
wpc plugin list --fields=name,status --format=csv | grep -qx 'ai-site-connector,active' \
	|| { echo "site guard: expected the connector active on the main site only" >&2; exit 1; }

# No test shim (R18-01): the guard resolves the REST user itself, so its
# own refusal codes reach the client instead of rest_not_logged_in.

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
expect 'AI password with no extras' ai 200

# expect_manage <label> <password key> <method> <route> <json body> <http status> [error code]
# R18QA-01: credential management through core's REST routes on the subsite.
expect_manage() {
	local label="$1" key="$2" method="$3" route="$4" data="$5" want_status="$6" want_code="${7:-}" status code
	status="$(request --user "$LOGIN:$(pw "$key")" -X "$method" -H 'Content-Type: application/json' --data "$data" "http://localhost${SUB_PATH}?rest_route=${route}")"
	code="$(jq -r '.code // empty' <"$BODY" 2>/dev/null || true)"
	if [ "$status" != "$want_status" ] || { [ -n "$want_code" ] && [ "$code" != "$want_code" ]; }; then
		echo "FAIL site guard: $label: expected HTTP $want_status ${want_code:-} from $method $route on the subsite, got $status ${code:-}" >&2
		cat "$BODY" >&2
		echo "--- php -S log ---" >&2
		cat "$SERVER_LOG" >&2
		exit 1
	fi
	echo "ok   $label: HTTP $status ${code:-}"
}

# expect_batch <label> <password key> <sub-status|not-guard>: POST
# /wp/v2/users/<id> {email} wrapped in /batch/v1.
expect_batch() {
	local label="$1" key="$2" want="$3" data status sub_status sub_code
	data="$(jq -cn --arg path "/wp/v2/users/$USER_ID" --arg email "$EMAIL" '{requests: [{method: "POST", path: $path, body: {email: $email}}]}')"
	status="$(request --user "$LOGIN:$(pw "$key")" -X POST -H 'Content-Type: application/json' --data "$data" "http://localhost${SUB_PATH}?rest_route=/batch/v1")"
	sub_status="$(jq -r '.responses[0].status // empty' <"$BODY" 2>/dev/null || true)"
	sub_code="$(jq -r '.responses[0].body.code // empty' <"$BODY" 2>/dev/null || true)"
	if [ "$status" != "207" ] || [ -z "$sub_status" ] \
		|| { [ "$want" = "not-guard" ] && [ "$sub_code" = "rest_forbidden_app_password_auth" ]; } \
		|| { [ "$want" != "not-guard" ] && { [ "$sub_status" != "$want" ] || [ "$sub_code" != "rest_forbidden_app_password_auth" ]; }; }; then
		echo "FAIL site guard: $label: expected HTTP 207 with sub-response ${want} from /batch/v1 on the subsite, got $status ${sub_status:-} ${sub_code:-}" >&2
		cat "$BODY" >&2
		echo "--- php -S log ---" >&2
		cat "$SERVER_LOG" >&2
		exit 1
	fi
	echo "ok   $label: HTTP $status, sub-response $sub_status ${sub_code:-}"
}

DENIED=rest_forbidden_app_password_auth
EMAIL_BODY="$(jq -cn --arg email "$EMAIL" '{email: $email}')"
expect_manage 'AI password mints an Application Password' ai POST /wp/v2/users/me/application-passwords '{"name":"ASC site guard minted"}' 403 "$DENIED"
expect_manage 'AI password sets an email' ai POST /wp/v2/users/me "$EMAIL_BODY" 403 "$DENIED"
expect_batch 'AI password sets an email in /batch/v1' ai 403
expect_manage 'human password mints an Application Password' unrestricted POST /wp/v2/users/me/application-passwords '{"name":"ASC site guard human minted"}' 201
expect_manage 'human password sets its own email' unrestricted POST /wp/v2/users/me "$EMAIL_BODY" 200
expect_batch 'human password in /batch/v1' unrestricted not-guard

if grep -E 'PHP (Deprecated|Warning|Notice|Fatal error|Parse error):' "$SERVER_LOG" | grep -F '/wp-content/mu-plugins/ai-site-connector-site-guard.php'; then
	echo "FAIL site guard: PHP errors from the installed guard (above)" >&2
	exit 1
fi

kill "$SERVER_PID" 2>/dev/null || true
pkill -P "$SERVER_PID" 2>/dev/null || true
wait "$SERVER_PID" 2>/dev/null || true
SERVER_PID=""
rm -f "$ROUTER"

wpc plugin deactivate ai-site-connector --quiet
wpc plugin activate ai-site-connector --network --quiet
wpc eval-file "$PLUGIN_DIR/tests/multisite/site-guard.php" cleanup "$STATE" --user=admin
wpc config delete WP_ENVIRONMENT_TYPE --quiet

echo "Site guard refuses restricted passwords on a subsite without the connector."
