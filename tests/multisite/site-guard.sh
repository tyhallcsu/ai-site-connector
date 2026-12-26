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
	rm -f "$STATE" "$BODY" "${ROUTER:-}" "${FAKE_OAUTH:-}"
}
trap cleanup EXIT

# Application Passwords need HTTPS or a local environment.
wpc config set WP_ENVIRONMENT_TYPE local --type=constant --quiet

wpc eval-file "$PLUGIN_DIR/tests/multisite/site-guard.php" setup "$STATE" --user=admin

FAKE_OAUTH="$(jq -r '.fake_oauth' "$STATE")"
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
// A subdirectory network's /<site>/xmlrpc.php is the root xmlrpc.php (the
// rewrite rule core's multisite .htaccess has); WordPress picks the site
// from the request path (R39SEC-01).
if ( preg_match( '#^/[^/]+/xmlrpc\.php$#', $path ) ) {
	require __DIR__ . '/xmlrpc.php';
	return;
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

# R39SEC-01: an AI credential on a super admin (the only role with
# unfiltered_html on a network) keeps no unfiltered_html on the subsite, so
# kses strips the script from a post it saves through REST or XML-RPC. The
# same super admin's human password still saves it, so the check is not
# vacuous.
SUPER_LOGIN="$(jq -r '.super.login' "$STATE")"
super_pw() {
	jq -r --arg k "$1" '.super.passwords[$k].password' "$STATE"
}
# super_auth <key>: curl credentials for the super admin in SUPER_AUTH: an
# Application Password (ai, human) or, for bearer_ai and bearer_human, a
# Bearer token the fake OAuth server signs in (R42SEC-01).
super_auth() {
	case "$1" in
		bearer_*) SUPER_AUTH=(-H "Authorization: Bearer $(jq -r --arg k "${1#bearer_}" '.super.bearer[$k]' "$STATE")") ;;
		*) SUPER_AUTH=(--user "$SUPER_LOGIN:$(super_pw "$1")") ;;
	esac
}
SCRIPT_CONTENT='<p>ASC site guard kses</p><script>document.title="asc";</script>'

# expect_script_rest <label> <password key> <kept|stripped>
expect_script_rest() {
	local label="$1" key="$2" want="$3" data status raw got
	data="$(jq -cn --arg content "$SCRIPT_CONTENT" '{title: "ASC site guard kses", content: $content, status: "draft"}')"
	super_auth "$key"
	status="$(request "${SUPER_AUTH[@]}" -X POST -H 'Content-Type: application/json' --data "$data" "http://localhost${SUB_PATH}?rest_route=/wp/v2/posts")"
	raw="$(jq -r '.content.raw // empty' <"$BODY" 2>/dev/null || true)"
	got=stripped
	case "$raw" in *'<script'*) got=kept ;; esac
	if [ "$status" != "201" ] || [ -z "$raw" ] || [ "$got" != "$want" ]; then
		echo "FAIL site guard: $label: expected HTTP 201 with the script $want from POST /wp/v2/posts on the subsite, got $status, script $got" >&2
		cat "$BODY" >&2
		echo "--- php -S log ---" >&2
		cat "$SERVER_LOG" >&2
		exit 1
	fi
	echo "ok   $label: HTTP $status, script $got"
}

# expect_script_xmlrpc <label> <password key> <kept|stripped>: wp.newPost on
# the subsite, read back with WP-CLI.
expect_script_xmlrpc() {
	local label="$1" key="$2" want="$3" escaped payload status post_id content got
	escaped="$(printf '%s' "$SCRIPT_CONTENT" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g')"
	payload="<?xml version=\"1.0\"?><methodCall><methodName>wp.newPost</methodName><params><param><value><int>0</int></value></param><param><value><string>$SUPER_LOGIN</string></value></param><param><value><string>$(super_pw "$key")</string></value></param><param><value><struct><member><name>post_title</name><value><string>ASC site guard kses</string></value></member><member><name>post_content</name><value><string>$escaped</string></value></member><member><name>post_status</name><value><string>draft</string></value></member></struct></value></param></params></methodCall>"
	status="$(request -X POST -H 'Content-Type: text/xml' --data-binary "$payload" "http://localhost${SUB_PATH}xmlrpc.php")"
	post_id="$(sed -n 's:.*<string>\([0-9][0-9]*\)</string>.*:\1:p' "$BODY" | head -n 1)"
	if [ "$status" != "200" ] || [ -z "$post_id" ]; then
		echo "FAIL site guard: $label: wp.newPost on the subsite returned HTTP $status without a post ID" >&2
		cat "$BODY" >&2
		exit 1
	fi
	content="$(wpc --url="http://localhost${SUB_PATH}" post get "$post_id" --field=post_content)"
	got=stripped
	case "$content" in *'<script'*) got=kept ;; esac
	if [ "$got" != "$want" ]; then
		echo "FAIL site guard: $label: expected the script $want in post $post_id on the subsite, got $got" >&2
		printf '%s\n' "$content" >&2
		exit 1
	fi
	echo "ok   $label: post $post_id, script $got"
}

# R39SEC-01 review: an AI title-only update keeps the human's script, which
# kses would otherwise strip when core re-saves the stored content.
expect_title_only_update_keeps_script() {
	local label="$1" data status raw post_id
	data="$(jq -cn --arg content "$SCRIPT_CONTENT" '{title: "ASC site guard kses", content: $content, status: "draft"}')"
	status="$(request --user "$SUPER_LOGIN:$(super_pw human)" -X POST -H 'Content-Type: application/json' --data "$data" "http://localhost${SUB_PATH}?rest_route=/wp/v2/posts")"
	post_id="$(jq -r '.id // empty' <"$BODY" 2>/dev/null || true)"
	[ "$status" = "201" ] && [ -n "$post_id" ] || { echo "FAIL site guard: $label: human post not created (HTTP $status)" >&2; cat "$BODY" >&2; exit 1; }
	status="$(request --user "$SUPER_LOGIN:$(super_pw ai)" -X POST -H 'Content-Type: application/json' --data '{"title":"ASC site guard renamed"}' "http://localhost${SUB_PATH}?rest_route=/wp/v2/posts/${post_id}")"
	raw="$(jq -r '.content.raw // empty' <"$BODY" 2>/dev/null || true)"
	case "$status:$raw" in
		200:*'<script'*) echo "ok   $label: HTTP $status, script kept" ;;
		*)
			echo "FAIL site guard: $label: expected HTTP 200 with the human's script kept, got $status" >&2
			cat "$BODY" >&2
			echo "--- php -S log ---" >&2
			cat "$SERVER_LOG" >&2
			exit 1
			;;
	esac
}

expect_script_rest 'AI password on a super admin saves a script through REST' ai stripped
expect_script_rest 'human password on the same super admin' human kept
expect_script_xmlrpc 'AI password on a super admin saves a script through XML-RPC' ai stripped
expect_script_xmlrpc 'human password on the same super admin through XML-RPC' human kept
expect_title_only_update_keeps_script 'AI title-only update of a human post with a script'

# R42SEC-01: an OAuth Bearer AI client on the same super admin is held to
# the same rules on the subsite: kses strips its script, and it may not
# install plugins or manage credentials. The opted-out Bearer token keeps
# core's behaviour, so the checks are not vacuous.
# expect_bearer <label> <key> <method> <route> <json body> <http status> [error code]
expect_bearer() {
	local label="$1" key="$2" method="$3" route="$4" data="$5" want_status="$6" want_code="${7:-}" status code
	super_auth "$key"
	status="$(request "${SUPER_AUTH[@]}" -X "$method" -H 'Content-Type: application/json' --data "$data" "http://localhost${SUB_PATH}?rest_route=${route}")"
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

expect_bearer 'Bearer client is signed in on the subsite' bearer_ai GET /wp/v2/users/me '{}' 200
expect_script_rest 'Bearer AI client on a super admin saves a script through REST' bearer_ai stripped
expect_script_rest 'opted-out Bearer client on the same super admin' bearer_human kept
expect_bearer 'Bearer AI client installs a plugin' bearer_ai POST /wp/v2/plugins '{"slug":"hello-dolly","status":"active"}' 403 ai_site_connector_plugin_protected
expect_bearer 'Bearer AI client mints an Application Password' bearer_ai POST "/wp/v2/users/me/application-passwords" '{"name":"ASC site guard bearer minted"}' 403 rest_forbidden_app_password_auth
expect_bearer 'opted-out Bearer client mints an Application Password' bearer_human POST "/wp/v2/users/me/application-passwords" '{"name":"ASC site guard bearer human minted"}' 201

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
