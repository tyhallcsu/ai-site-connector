<?php
/**
 * Network sites tools (FEAT-27): a super admin sees every site with its
 * own REST base and MCP URL; a user who belongs to one subsite sees only
 * that site, and other blog ids answer 404 as if they did not exist. An
 * Application Password with a site allowlist reaches only the listed sites
 * (R25SEC-03).
 *
 * Run by the CI "Multisite activation" job with `wp eval-file` on a
 * two-site network with the plugin network-activated. The user fixture is
 * removed at the end.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
if ( ! is_multisite() ) {
	WP_CLI::error( 'Run this against a multisite install.' );
}

$asc_ns_check = static function ( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( 'FAIL ' . $message );
	}
	WP_CLI::log( 'ok   ' . $message );
};

$asc_ns_sites = get_sites( array( 'number' => 2, 'orderby' => 'id' ) );
if ( count( $asc_ns_sites ) < 2 ) {
	WP_CLI::error( 'Needs two sites.' );
}
$asc_ns_main   = (int) $asc_ns_sites[0]->blog_id;
$asc_ns_second = (int) $asc_ns_sites[1]->blog_id;
$asc_ns_super  = (int) get_user_by( 'login', 'admin' )->ID;
$asc_ns_prev   = get_current_user_id();
$asc_ns_ns     = AI_SITE_CONNECTOR_REST_NAMESPACE;

// 1. Super admin: the whole network, over REST.
wp_set_current_user( $asc_ns_super );
$asc_ns_res = rest_do_request( new WP_REST_Request( 'GET', '/' . $asc_ns_ns . '/network/sites' ) );
$asc_ns_check( 200 === $asc_ns_res->get_status(), 'super admin: GET /network/sites is 200' );
$asc_ns_data = $asc_ns_res->get_data();
$asc_ns_check( true === $asc_ns_data['multisite'] && 'network' === $asc_ns_data['scope'], 'super admin: network scope' );
$asc_ns_ids = array_column( $asc_ns_data['items'], 'blog_id' );
$asc_ns_check( in_array( $asc_ns_main, $asc_ns_ids, true ) && in_array( $asc_ns_second, $asc_ns_ids, true ), 'super admin: both sites listed' );
foreach ( $asc_ns_data['items'] as $asc_ns_row ) {
	$asc_ns_check( get_rest_url( $asc_ns_row['blog_id'], $asc_ns_ns . '/mcp' ) === $asc_ns_row['mcp_url'], 'site ' . $asc_ns_row['blog_id'] . ': mcp_url is that site\'s endpoint' );
	$asc_ns_check( true === $asc_ns_row['connector_active'], 'site ' . $asc_ns_row['blog_id'] . ': connector active (network-activated)' );
}
$asc_ns_one = rest_do_request( new WP_REST_Request( 'GET', '/' . $asc_ns_ns . '/network/sites/' . $asc_ns_second ) );
$asc_ns_check( 200 === $asc_ns_one->get_status() && $asc_ns_second === $asc_ns_one->get_data()['blog_id'], 'super admin: target the second site by blog_id' );
$asc_ns_check( 404 === rest_do_request( new WP_REST_Request( 'GET', '/' . $asc_ns_ns . '/network/sites/999999' ) )->get_status(), 'unknown blog_id is 404' );

// 2. A member of the second site only.
$asc_ns_member = wpmu_create_user( 'asc_ns_member', wp_generate_password( 24 ), 'asc-ns-member@example.invalid' );
$asc_ns_check( is_int( $asc_ns_member ) && $asc_ns_member > 0, 'fixture: member created' );
add_user_to_blog( $asc_ns_second, $asc_ns_member, 'editor' );
try {
	wp_set_current_user( $asc_ns_member );
	$asc_ns_mine = AI_Site_Connector_Network::sites( array() );
	$asc_ns_check( 'member' === $asc_ns_mine['scope'], 'member: member scope' );
	$asc_ns_check( array( $asc_ns_second ) === array_column( $asc_ns_mine['items'], 'blog_id' ), 'member: only the site they belong to' );
	$asc_ns_check( array( 'editor' ) === $asc_ns_mine['items'][0]['roles'], 'member: their role there' );
	$asc_ns_hidden = AI_Site_Connector_Network::site( $asc_ns_main );
	$asc_ns_check( is_wp_error( $asc_ns_hidden ) && 'asc_site_not_found' === $asc_ns_hidden->get_error_code(), 'member: another site answers not found' );
	$asc_ns_check( ! is_wp_error( AI_Site_Connector_Network::site( $asc_ns_second ) ), 'member: own site found' );

	// R5SEC-21: once the network flags their site, a member gets no
	// endpoints for it; a super admin still sees it with the flag.
	foreach ( array( 'archived', 'spam', 'deleted' ) as $asc_ns_flag ) {
		update_blog_status( $asc_ns_second, $asc_ns_flag, 1 );
		try {
			$asc_ns_off = AI_Site_Connector_Network::sites( array() );
			$asc_ns_check( array() === $asc_ns_off['items'] && 0 === $asc_ns_off['total'], 'member: ' . $asc_ns_flag . ' site not listed' );
			$asc_ns_gone = AI_Site_Connector_Network::site( $asc_ns_second );
			$asc_ns_check( is_wp_error( $asc_ns_gone ) && 'asc_site_not_found' === $asc_ns_gone->get_error_code(), 'member: ' . $asc_ns_flag . ' site answers not found' );
			wp_set_current_user( $asc_ns_super );
			$asc_ns_seen = AI_Site_Connector_Network::site( $asc_ns_second );
			$asc_ns_check( is_array( $asc_ns_seen ) && true === $asc_ns_seen['status'][ $asc_ns_flag ], 'super admin: ' . $asc_ns_flag . ' site still visible with its flag' );
		} finally {
			update_blog_status( $asc_ns_second, $asc_ns_flag, 0 );
			wp_set_current_user( $asc_ns_member );
		}
	}
} finally {
	wp_set_current_user( $asc_ns_prev );
	require_once ABSPATH . 'wp-admin/includes/ms.php';
	wpmu_delete_user( $asc_ns_member );
}

// 3. R25SEC-03: an Application Password locked to the main site lists only
// that site, says so in site_allowlist, and the second site answers 404,
// even for a super admin.
wp_set_current_user( $asc_ns_super );
$asc_ns_pw = WP_Application_Passwords::create_new_application_password( $asc_ns_super, array( 'name' => 'asc-ns-allowlist' ) );
$asc_ns_check( is_array( $asc_ns_pw ), 'fixture: application password created' );
$asc_ns_uuid = $asc_ns_pw[1]['uuid'];
try {
	AI_Site_Connector_App_Password_Meta::set_site_allowlist( $asc_ns_super, $asc_ns_uuid, array( $asc_ns_main ) );
	AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), $asc_ns_pw[1] );
	$asc_ns_locked = rest_do_request( new WP_REST_Request( 'GET', '/' . $asc_ns_ns . '/network/sites' ) );
	$asc_ns_check( 200 === $asc_ns_locked->get_status(), 'site-locked password: GET /network/sites is 200' );
	$asc_ns_locked = $asc_ns_locked->get_data();
	$asc_ns_check( array( $asc_ns_main ) === array_column( $asc_ns_locked['items'], 'blog_id' ) && 1 === $asc_ns_locked['total'], 'site-locked password: only the allowed site listed' );
	$asc_ns_check( array( $asc_ns_main ) === $asc_ns_locked['site_allowlist'], 'site-locked password: site_allowlist reported' );
	$asc_ns_check( 404 === rest_do_request( new WP_REST_Request( 'GET', '/' . $asc_ns_ns . '/network/sites/' . $asc_ns_second ) )->get_status(), 'site-locked password: other site is 404' );
} finally {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	WP_Application_Passwords::delete_application_password( $asc_ns_super, $asc_ns_uuid );
	wp_set_current_user( $asc_ns_prev );
}

WP_CLI::success( 'Network sites tools list reachable sites and their endpoints.' );

// R5SEC-22 lives in its own file; the CI job runs it from here.
require __DIR__ . '/cross-site-switches.php';
