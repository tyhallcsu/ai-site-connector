<?php
// Run via wp eval-file on a two-site network with the plugin network-active.
// A site administrator (manage_options on their own subsite) must still be able
// to manage Application Passwords for the plugin's AI operator user on that
// subsite. Exit 1 if authorize_target() refuses (regression), 0 if allowed.
$sites = get_sites( array( 'number' => 2, 'orderby' => 'id' ) );
$blog  = (int) $sites[1]->blog_id;
$site_admin = wpmu_create_user( 'd1_site_admin', wp_generate_password( 24 ), 'd1-sa@example.invalid' );
$operator   = wpmu_create_user( 'd1_ai_operator', wp_generate_password( 24 ), 'd1-op@example.invalid' );
add_user_to_blog( $blog, $site_admin, 'administrator' );
add_user_to_blog( $blog, $operator, AI_SITE_CONNECTOR_OPERATOR_ROLE );
switch_to_blog( $blog );
wp_set_current_user( $site_admin );
$can_manage = current_user_can( 'manage_options' );
$res = AI_Site_Connector_Application_Passwords::authorize_target( $operator );
restore_current_blog();
require_once ABSPATH . 'wp-admin/includes/ms.php';
wpmu_delete_user( $site_admin );
wpmu_delete_user( $operator );
if ( ! $can_manage ) { fwrite( STDERR, "fixture: site admin lacks manage_options\n" ); exit( 2 ); }
if ( is_wp_error( $res ) ) {
	fwrite( STDERR, "FAIL: site admin refused for the AI operator user on their own site: " . $res->get_error_message() . "\n" );
	exit( 1 );
}
echo "ok: site admin may manage the operator's Application Passwords\n";
exit( 0 );
