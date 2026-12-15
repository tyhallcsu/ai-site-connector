#!/usr/bin/env bash
# D1: the R5SEC-05 site allowlist is only enforced on sites where this plugin
# is loaded. On a multisite where the connector is activated per site (a
# supported mode: Network::connector_active() reports it), a password limited
# to blog 1 still works over REST on blog 2, contrary to "requests to any
# other site are refused".
# Exits 1 while the defect exists (blog 2 answers 200), 0 when blog 2 refuses.
# D1_NETWORK=1 network-activates instead (the state where blog 2 refuses: exit 0).
# Needs: docker (mysql:8 image), wp-cli, php.
set -u
WPBIN="$(command -v wp)"
wp() { php -d memory_limit=1G -d error_reporting=0 -d display_errors=0 "$WPBIN" "$@"; }
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
BASE="${TMPDIR:-/tmp}"
WPDIR="$BASE/asc-rv271-d1-wp"
CTR="asc-rv271-d1-mysql"
PORT=33071
cleanup() { docker rm -f "$CTR" >/dev/null 2>&1; rm -rf "$WPDIR"; }
[ -n "${D1_KEEP:-}" ] || trap cleanup EXIT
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
wp plugin activate ai-site-connector --url=example.test ${D1_NETWORK:+--network} --quiet >/dev/null 2>&1 || exit 2

PASS=$(wp --url=example.test eval '
$r = WP_Application_Passwords::create_new_application_password( 1, array( "name" => "d1" ) );
AI_Site_Connector_App_Password_Meta::set_site_allowlist( 1, $r[1]["uuid"], array( 1 ) );
echo $r[0];' 2>/dev/null) || exit 2
[ -n "$PASS" ] || exit 2

cat > "$WPDIR/probe.php" <<'PHP'
<?php
define( 'REST_REQUEST', true );
$_SERVER['PHP_AUTH_USER'] = 'admin';
$_SERVER['PHP_AUTH_PW']   = getenv( 'D1_PASS' );
wp_set_current_user( 0 );
$uid = wp_validate_application_password( false );
wp_set_current_user( (int) $uid );
$res = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
$data = $res->get_data();
echo 'blog=' . get_current_blog_id() . ' uid=' . (int) $uid . ' status=' . $res->get_status() . ' code=' . ( is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '-' ) . "\n";
PHP
echo "control (blog 1, allowlisted):"
D1_PASS="$PASS" wp --url=example.test eval-file probe.php 2>/dev/null
echo "blog 2 (not allowlisted, connector not active there):"
OUT=$(D1_PASS="$PASS" wp --url=example.test/two eval-file probe.php 2>/dev/null)
echo "$OUT"
case "$OUT" in
  *"uid=1 status=200"*) echo "DEFECT: allowlisted-to-blog-1 password accepted on blog 2"; exit 1 ;;
  *status=403*|*uid=0*) echo "OK: refused on blog 2"; exit 0 ;;
  *) echo "inconclusive"; exit 2 ;;
esac
