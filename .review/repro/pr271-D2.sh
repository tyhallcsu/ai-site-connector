#!/usr/bin/env bash
# D2 (regression from the D1 fix): the wrapped-hash approach refuses a
# site-limited password on every site where the connector is not active,
# INCLUDING sites on its allowlist. A password allowlisted to blogs 1 and 2
# (connector activated per site on blog 1 only) gets 401 on blog 2, although
# the admin UI says the list limits it "to those sites" and before the D1 fix
# blog 2 answered 200.
# Exits 1 while the defect exists (blog 2 refuses), 0 when blog 2 answers 200.
# Needs: docker (mysql:8 image), wp-cli, php.
set -u
WPBIN="$(command -v wp)"
wp() { php -d memory_limit=1G -d error_reporting=0 -d display_errors=0 "$WPBIN" "$@"; }
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
BASE="${TMPDIR:-/tmp}"
WPDIR="$BASE/asc-rv271-d2-wp"
CTR="asc-rv271-d2-mysql"
PORT=33072
cleanup() { docker rm -f "$CTR" >/dev/null 2>&1; rm -rf "$WPDIR"; }
[ -n "${D2_KEEP:-}" ] || trap cleanup EXIT
cleanup
docker run -d --name "$CTR" -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wp -p "$PORT:3306" mysql:8 >/dev/null || exit 2
for i in $(seq 1 60); do
  docker exec "$CTR" mysqladmin -uroot -proot ping >/dev/null 2>&1 && docker exec "$CTR" mysql -uroot -proot -e 'select 1' wp >/dev/null 2>&1 && break
  sleep 2
done
mkdir -p "$WPDIR"
cd "$WPDIR" || exit 2
wp core download --version=7.2 --quiet >/dev/null 2>&1 || exit 2
wp config create --dbname=wp --dbuser=root --dbpass=root --dbhost=127.0.0.1:$PORT --skip-check --quiet \
  --extra-php <<'PHP' || exit 2
define( 'WP_ENVIRONMENT_TYPE', 'local' );
PHP
wp core multisite-install --url=example.test --title=Net --admin_user=admin --admin_password=adminpass --admin_email=admin@example.invalid --skip-email --quiet >/dev/null || exit 2
ln -s "$REPO" wp-content/plugins/ai-site-connector
wp site create --slug=two --quiet >/dev/null || exit 2
# Per-site activation: connector active on blog 1 only.
wp plugin activate ai-site-connector --url=example.test ${D2_NETWORK:+--network} --quiet >/dev/null 2>&1 || exit 2

PASS=$(wp --url=example.test eval '
$r = WP_Application_Passwords::create_new_application_password( 1, array( "name" => "d2" ) );
AI_Site_Connector_App_Password_Meta::set_site_allowlist( 1, $r[1]["uuid"], array( 1, 2 ) );
echo $r[0];' 2>/dev/null) || exit 2
[ -n "$PASS" ] || exit 2

cat > "$WPDIR/probe.php" <<'PHP'
<?php
define( 'REST_REQUEST', true );
$_SERVER['PHP_AUTH_USER'] = 'admin';
$_SERVER['PHP_AUTH_PW']   = getenv( 'D2_PASS' );
wp_set_current_user( 0 );
$uid = wp_validate_application_password( false );
wp_set_current_user( (int) $uid );
$res = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
$data = $res->get_data();
echo 'blog=' . get_current_blog_id() . ' uid=' . (int) $uid . ' status=' . $res->get_status() . ' code=' . ( is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '-' ) . "\n";
PHP
echo "control (blog 1, allowlisted):"
D2_PASS="$PASS" wp --url=example.test eval-file probe.php 2>/dev/null
echo "blog 2 (allowlisted, connector not active there):"
OUT=$(D2_PASS="$PASS" wp --url=example.test/two eval-file probe.php 2>/dev/null)
echo "$OUT"
case "$OUT" in
  *"uid=1 status=200"*) echo "OK: allowlisted blog 2 accepted"; exit 0 ;;
  *status=401*|*uid=0*|*status=403*) echo "DEFECT: password allowlisted to blogs 1,2 refused on blog 2"; exit 1 ;;
  *) echo "inconclusive"; exit 2 ;;
esac
