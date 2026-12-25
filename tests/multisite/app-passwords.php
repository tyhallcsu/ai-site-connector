<?php
/**
 * Multisite Application Password authorization (SEC-01): a site admin has
 * manage_options on their site but not edit_user on the super admin, so
 * they must not be able to rotate (and read) the super admin's password.
 *
 * Run by the CI "Multisite activation" job with `wp eval-file` on a
 * two-site network. Fixtures are removed at the end.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
if ( ! is_multisite() ) {
	WP_CLI::error( 'Run this against a multisite install.' );
}

$asc_ms_check = static function ( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( 'FAIL ' . $message );
	}
	WP_CLI::log( 'ok   ' . $message );
};

$asc_ms_sites = get_sites( array( 'number' => 2, 'orderby' => 'id' ) );
if ( count( $asc_ms_sites ) < 2 ) {
	WP_CLI::error( 'Needs two sites.' );
}
$asc_ms_blog  = (int) $asc_ms_sites[1]->blog_id;
$asc_ms_super = (int) get_user_by( 'login', 'admin' )->ID;
$asc_ms_check( is_super_admin( $asc_ms_super ), 'fixture: admin is a super admin' );

$asc_ms_site_admin = wpmu_create_user( 'asc_ms_site_admin', wp_generate_password( 24 ), 'asc-ms-site-admin@example.invalid' );
$asc_ms_check( is_int( $asc_ms_site_admin ) && $asc_ms_site_admin > 0, 'fixture: site admin created' );
add_user_to_blog( $asc_ms_blog, $asc_ms_site_admin, 'administrator' );

$asc_ms_created = WP_Application_Passwords::create_new_application_password( $asc_ms_super, array( 'name' => 'ASC multisite fixture' ) );
$asc_ms_check( ! is_wp_error( $asc_ms_created ), 'fixture: super admin password minted' );
$asc_ms_uuid = (string) $asc_ms_created[1]['uuid'];

$asc_ms_prev = get_current_user_id();
switch_to_blog( $asc_ms_blog );
wp_set_current_user( $asc_ms_site_admin );
$asc_ms_check( current_user_can( 'manage_options' ), 'site admin has manage_options on their site' );
$asc_ms_check( ! current_user_can( 'edit_user', $asc_ms_super ), 'site admin cannot edit the super admin' );
$asc_ms_check( is_wp_error( AI_Site_Connector_Application_Passwords::authorize_target( $asc_ms_super ) ), 'authorize_target() refuses the super admin' );

$asc_ms_req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/credentials/rotate-password' );
$asc_ms_req->set_body_params( array( 'user_id' => $asc_ms_super, 'uuid' => $asc_ms_uuid ) );
$asc_ms_res = rest_do_request( $asc_ms_req );
$asc_ms_res = is_wp_error( $asc_ms_res ) ? $asc_ms_res : $asc_ms_res->as_error();
$asc_ms_check( is_wp_error( $asc_ms_res ) && 'rest_forbidden_target_user' === $asc_ms_res->get_error_code(), 'REST rotate of the super admin password is refused' );

// R18SEC-02: while the network does not let site admins add users, a site
// admin lacks create_users, so the Setup Wizard offers no Create AI user form.
$asc_ms_add_users = get_site_option( 'add_new_users' );
update_site_option( 'add_new_users', 0 );
$asc_ms_check( ! current_user_can( 'create_users' ), 'site admin lacks create_users while the network forbids adding users' );
ob_start();
AI_Site_Connector_Admin_Wizard::render_wizard();
$asc_ms_wizard = (string) ob_get_clean();
$asc_ms_check( false === strpos( $asc_ms_wizard, 'ai_site_connector_create_user' ), 'wizard hides the Create AI user form from the site admin' );
update_site_option( 'add_new_users', 1 );
$asc_ms_check( current_user_can( 'create_users' ), 'site admin has create_users once the network allows adding users' );
update_site_option( 'add_new_users', $asc_ms_add_users );
restore_current_blog();
wp_set_current_user( $asc_ms_prev );

$asc_ms_left = wp_list_pluck( (array) WP_Application_Passwords::get_user_application_passwords( $asc_ms_super ), 'uuid' );
$asc_ms_check( in_array( $asc_ms_uuid, $asc_ms_left, true ) && 1 === count( $asc_ms_left ), 'super admin passwords unchanged' );

// R27QA-01: the wizard's operator-only rule (R26UX-01) is skipped under WP-CLI,
// so it is covered by tests/multisite/wizard-operator-role-http.php, run as a
// plain PHP request by the same CI job.

// R5SEC-05: a site allowlist limits a network-wide password to those blogs.
$asc_ms_main = (int) $asc_ms_sites[0]->blog_id;
$asc_ms_check( true === AI_Site_Connector_Permissions::check_app_password_extras( $asc_ms_super, $asc_ms_uuid, '/wp/v2/posts', 'GET' ), 'no site allowlist: allowed on this site' );
AI_Site_Connector_App_Password_Meta::set_site_allowlist( $asc_ms_super, $asc_ms_uuid, array( $asc_ms_main ) );
switch_to_blog( $asc_ms_main );
$asc_ms_check( true === AI_Site_Connector_Permissions::check_app_password_extras( $asc_ms_super, $asc_ms_uuid, '/wp/v2/posts', 'GET' ), 'site allowlist: allowed on the listed site' );
restore_current_blog();
switch_to_blog( $asc_ms_blog );
$asc_ms_off = AI_Site_Connector_Permissions::check_app_password_extras( $asc_ms_super, $asc_ms_uuid, '/wp/v2/posts', 'GET' );
restore_current_blog();
$asc_ms_check( is_wp_error( $asc_ms_off ) && 'rest_forbidden_site' === $asc_ms_off->get_error_code(), 'site allowlist: refused on another site of the network' );

// R23SEC-01: a site admin manages the operator user of their site through
// the carve-out (no edit_user). The password they rotate is locked to their
// site, so it stays refused elsewhere once the operator joins another site.
$asc_ms_operator = wpmu_create_user( 'asc_ms_operator', wp_generate_password( 24 ), 'asc-ms-operator@example.invalid' );
$asc_ms_check( is_int( $asc_ms_operator ) && $asc_ms_operator > 0, 'fixture: operator user created' );
add_user_to_blog( $asc_ms_blog, $asc_ms_operator, AI_SITE_CONNECTOR_OPERATOR_ROLE );
$asc_ms_op_created = WP_Application_Passwords::create_new_application_password( $asc_ms_operator, array( 'name' => 'ASC multisite operator fixture', 'app_id' => 'ai-site-connector' ) );
$asc_ms_check( ! is_wp_error( $asc_ms_op_created ), 'fixture: operator password minted with no site allowlist' );
$asc_ms_op_uuid = (string) $asc_ms_op_created[1]['uuid'];

// create_for_user() refuses plain HTTP; this CLI run stands in for wp-admin over HTTPS.
$asc_ms_https     = isset( $_SERVER['HTTPS'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTPS'] ) ) : null;
$_SERVER['HTTPS'] = 'on';
switch_to_blog( $asc_ms_blog );
wp_set_current_user( $asc_ms_site_admin );
$asc_ms_check( ! current_user_can( 'edit_user', $asc_ms_operator ), 'site admin lacks edit_user on the operator user' );
$asc_ms_check( AI_Site_Connector_Application_Passwords::may_manage_target( $asc_ms_operator ), 'site admin manages the operator user through the carve-out' );
$asc_ms_check( array( $asc_ms_blog ) === AI_Site_Connector_Application_Passwords::required_site_lock( $asc_ms_operator ), 'carve-out passwords are locked to the site admin\'s site' );
$asc_ms_check( array( $asc_ms_blog ) === AI_Site_Connector_Application_Passwords::locked_site_allowlist( $asc_ms_operator, array() ), 'Generate: a blank site allowlist becomes this site' );
$asc_ms_check( is_wp_error( AI_Site_Connector_Application_Passwords::locked_site_allowlist( $asc_ms_operator, array( $asc_ms_main ) ) ), 'Generate: another site in the allowlist is refused' );
// R28UX-01: the Rotate confirm and flash say the new password is locked to this site.
$asc_ms_check( $asc_ms_blog === AI_Site_Connector_Admin_App_Passwords::rotation_site_lock( $asc_ms_operator, $asc_ms_op_uuid ), 'Rotate warns that an every-site password becomes this site only' );
$asc_ms_rotated = AI_Site_Connector_Application_Passwords::rotate( $asc_ms_operator, $asc_ms_op_uuid );
$asc_ms_check( is_array( $asc_ms_rotated ) && ! empty( $asc_ms_rotated['uuid'] ), 'site admin rotates the operator password' );
$asc_ms_op_new = is_array( $asc_ms_rotated ) ? (string) $asc_ms_rotated['uuid'] : '';
$asc_ms_check( array( $asc_ms_blog ) === AI_Site_Connector_App_Password_Meta::get_site_allowlist( $asc_ms_operator, $asc_ms_op_new ), 'rotated password is locked to this site' );
$asc_ms_check( 0 === AI_Site_Connector_Admin_App_Passwords::rotation_site_lock( $asc_ms_operator, $asc_ms_op_new ), 'Rotate does not warn for a password already locked to this site' );
restore_current_blog();
wp_set_current_user( $asc_ms_prev );
if ( null === $asc_ms_https ) {
	unset( $_SERVER['HTTPS'] );
} else {
	$_SERVER['HTTPS'] = $asc_ms_https;
}

add_user_to_blog( $asc_ms_main, $asc_ms_operator, AI_SITE_CONNECTOR_OPERATOR_ROLE );
switch_to_blog( $asc_ms_main );
$asc_ms_op_off = AI_Site_Connector_Permissions::check_app_password_extras( $asc_ms_operator, $asc_ms_op_new, '/wp/v2/posts', 'GET' );
restore_current_blog();
$asc_ms_check( is_wp_error( $asc_ms_op_off ) && 'rest_forbidden_site' === $asc_ms_op_off->get_error_code(), 'rotated password is refused on a site the operator joined later' );

WP_Application_Passwords::delete_application_password( $asc_ms_super, $asc_ms_uuid );
require_once ABSPATH . 'wp-admin/includes/ms.php';
wpmu_delete_user( $asc_ms_site_admin );
wpmu_delete_user( $asc_ms_operator );

WP_CLI::success( 'Site admins cannot manage a super admin\'s Application Passwords.' );
