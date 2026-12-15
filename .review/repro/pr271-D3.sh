#!/usr/bin/env bash
# D3: the site allowlist is bypassed on a site created while the connector
# is not loaded in the creating request. Connector active per site on blog 2
# only (not on the main site); a password is allowlisted to blogs 1,2, so no
# site outside the allowlist lacks the connector and the hash is left
# verifiable by core. A super admin then creates blog 3 from the main site
# (network admin / `wp site create`), where the connector is not loaded, so
# the wp_initialize_site resync hook never runs: blog 3 has no connector and
# core accepts the password there (200), although it is limited to 1,2.
# Exits 1 while the defect exists (blog 3 answers 200), 0 when blog 3 refuses.
# Needs: docker (mysql:8 image), wp-cli, php.
set -u
WPBIN="$(command -v wp)"
wp() { php -d memory_limit=1G -d error_reporting=0 -d display_errors=0 "$WPBIN" "$@"; }
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
BASE="${TMPDIR:-/tmp}"
WPDIR="$BASE/asc-rv271-d3-wp"
CTR="asc-rv271-d3-mysql"
PORT=33073
cleanup() { docker rm -f "$CTR" >/dev/null 2>&1; rm -rf "$WPDIR"; }
[ -n "${D3_KEEP:-}" ] || trap cleanup EXIT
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
# Per-site activation: connector active on blog 2 only.
wp plugin activate ai-site-connector --url=example.test/two --quiet >/dev/null 2>&1 || exit 2

PASS=$(wp --url=example.test/two eval '
$r = WP_Application_Passwords::create_new_application_password( 1, array( "name" => "d3" ) );
AI_Site_Connector_App_Password_Meta::set_site_allowlist( 1, $r[1]["uuid"], array( 1, 2 ) );
echo $r[0];' 2>/dev/null) || exit 2
[ -n "$PASS" ] || exit 2

# Super admin creates a new site from the main site (connector not loaded there).
wp site create --slug=three --quiet >/dev/null || exit 2

cat > "$WPDIR/probe.php" <<'PHP'
<?php
define( 'REST_REQUEST', true );
$_SERVER['PHP_AUTH_USER'] = 'admin';
$_SERVER['PHP_AUTH_PW']   = getenv( 'D3_PASS' );
wp_set_current_user( 0 );
$uid = wp_validate_application_password( false );
wp_set_current_user( (int) $uid );
$res = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
$data = $res->get_data();
echo 'blog=' . get_current_blog_id() . ' uid=' . (int) $uid . ' status=' . $res->get_status() . ' code=' . ( is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '-' ) . "\n";
PHP
# Probe blog 3 first: any later sign-in on a connector site rewrites the
# records and re-applies the wrapping, which would hide the window.
echo "blog 3 (new, not allowlisted, connector not active):"
OUT=$(D3_PASS="$PASS" wp --url=example.test/three eval-file probe.php 2>/dev/null)
echo "$OUT"
echo "control (blog 2, allowlisted, connector active):"
D3_PASS="$PASS" wp --url=example.test/two eval-file probe.php 2>/dev/null
case "$OUT" in
  *"uid=1 status=200"*) echo "DEFECT: password allowlisted to blogs 1,2 accepted on new blog 3"; exit 1 ;;
  *status=401*|*status=403*|*uid=0*) echo "OK: refused on blog 3"; exit 0 ;;
  *) echo "inconclusive"; exit 2 ;;
esac
