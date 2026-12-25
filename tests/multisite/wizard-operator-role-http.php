<?php
/**
 * Child process of tests/multisite/app-passwords.php (R27QA-01).
 *
 * WP-CLI trusts the shell owner, so the multisite operator-only wizard rules
 * (R26UX-01) are skipped whenever WP_CLI is defined. This script therefore
 * boots WordPress WITHOUT WP-CLI, as a plain PHP request to the subsite, and
 * exercises the real wizard path: a site admin creating a user with
 * AI_Site_Connector_User_Manager::create_user() and then managing it.
 *
 * Usage: php wizard-operator-role-http.php <abspath> <host> <path>
 * (for example: /tmp/asc-multisite localhost /second/). Creates and removes
 * its own site admin. Prints "ok   ..." / "FAIL ..." lines; exits non-zero on
 * the first failure. Run by the CI "Multisite activation" job after
 * tests/multisite/app-passwords.php.
 *
 * @package AI_Site_Connector_Tests
 */

if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) || empty( $argv[2] ) || empty( $argv[3] ) ) {
	fwrite( STDERR, "Run from tests/multisite/app-passwords.php.\n" );
	exit( 2 );
}

$asc_child_abspath = rtrim( (string) $argv[1], '/' ) . '/';
$asc_child_host    = (string) $argv[2];
$asc_child_path    = (string) $argv[3];
$asc_child_admin   = 0;
$asc_child_op      = 0;

$asc_child_check = static function ( $condition, $message ) {
	if ( ! $condition ) {
		echo 'FAIL ' . $message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit( 1 );
	}
	echo 'ok   ' . $message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
};

// Resolve the subsite the way a web request would. The network's main-site
// host is the same for every site of a subdirectory install; a subdomain
// install uses the site's own domain.
$_SERVER['HTTP_HOST']      = $asc_child_host;
$_SERVER['SERVER_NAME']    = $asc_child_host;
$_SERVER['REQUEST_URI']    = $asc_child_path;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
// create_for_user() refuses plain HTTP; this stands in for wp-admin over HTTPS.
$_SERVER['HTTPS'] = 'on';

define( 'WP_USE_THEMES', false );
require_once $asc_child_abspath . 'wp-load.php';

$asc_child_check( ! defined( 'WP_CLI' ) || ! WP_CLI, 'child runs without WP-CLI' );
$asc_child_blog = (int) get_current_blog_id();
$asc_child_check( is_multisite() && $asc_child_blog > 1, 'child resolved a subsite' );

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';

register_shutdown_function(
	static function () use ( &$asc_child_admin, &$asc_child_op ) {
		foreach ( array( $asc_child_op, $asc_child_admin ) as $user_id ) {
			if ( $user_id > 0 ) {
				wpmu_delete_user( $user_id );
			}
		}
		foreach ( array( 'asc_ms_wiz_editor', 'asc_ms_wiz_operator' ) as $login ) {
			$leftover = get_user_by( 'login', $login );
			if ( $leftover ) {
				wpmu_delete_user( $leftover->ID );
			}
		}
	}
);

$asc_child_admin = wpmu_create_user( 'asc_ms_wiz_admin', wp_generate_password( 24 ), 'asc-ms-wiz-admin@example.invalid' );
$asc_child_check( is_int( $asc_child_admin ) && $asc_child_admin > 0, 'fixture: site admin created' );
add_user_to_blog( $asc_child_blog, $asc_child_admin, 'administrator' );

wp_set_current_user( $asc_child_admin );
$asc_child_add_users = get_site_option( 'add_new_users' );
update_site_option( 'add_new_users', 1 );
$asc_child_check( current_user_can( 'create_users' ) && current_user_can( 'promote_users' ), 'site admin may create users and give roles' );
$asc_child_check( ! current_user_can( 'manage_network_users' ), 'site admin is not a network user manager' );
$asc_child_check( AI_Site_Connector_User_Manager::limited_to_operator_role(), 'wizard is limited to the operator role for the site admin' );

$asc_child_roles = AI_Site_Connector_User_Manager::assignable_roles();
$asc_child_check( array( AI_SITE_CONNECTOR_OPERATOR_ROLE ) === array_keys( $asc_child_roles ), 'assignable_roles() offers only the operator role' );

$asc_child_editor = AI_Site_Connector_User_Manager::create_user(
	array(
		'username' => 'asc_ms_wiz_editor',
		'email'    => 'asc-ms-wiz-editor@example.invalid',
		'role'     => 'editor',
	)
);
$asc_child_check( is_wp_error( $asc_child_editor ) && 'forbidden_role_multisite' === $asc_child_editor->get_error_code(), 'create_user(editor) is refused with forbidden_role_multisite' );
$asc_child_check( false === username_exists( 'asc_ms_wiz_editor' ) && false === email_exists( 'asc-ms-wiz-editor@example.invalid' ), 'the refused editor user was not created' );

$asc_child_op = AI_Site_Connector_User_Manager::create_user(
	array(
		'username' => 'asc_ms_wiz_operator',
		'email'    => 'asc-ms-wiz-operator@example.invalid',
		'role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
	)
);
$asc_child_check( is_int( $asc_child_op ) && $asc_child_op > 0, 'create_user(operator) creates the user' );

$asc_child_check( ! current_user_can( 'edit_user', $asc_child_op ), 'site admin lacks edit_user on the wizard-made user' );
$asc_child_check( AI_Site_Connector_Application_Passwords::may_manage_target( $asc_child_op ), 'site admin manages the wizard-made user (carve-out)' );
$asc_child_check( array( $asc_child_blog ) === AI_Site_Connector_Application_Passwords::required_site_lock( $asc_child_op ), 'passwords for the wizard-made user are locked to this site' );

$asc_child_pw = AI_Site_Connector_Application_Passwords::create_for_user( $asc_child_op, 'ASC wizard fixture' );
$asc_child_check( is_array( $asc_child_pw ) && ! empty( $asc_child_pw['uuid'] ) && ! empty( $asc_child_pw['password'] ), 'create_for_user() mints a password for the wizard-made user' );

$asc_child_lock = AI_Site_Connector_Application_Passwords::locked_site_allowlist( $asc_child_op, array() );
$asc_child_check( array( $asc_child_blog ) === $asc_child_lock, 'a blank site allowlist becomes this site' );
if ( is_array( $asc_child_pw ) ) {
	AI_Site_Connector_App_Password_Meta::set_site_allowlist( $asc_child_op, (string) $asc_child_pw['uuid'], $asc_child_lock );
	$asc_child_check( array( $asc_child_blog ) === AI_Site_Connector_App_Password_Meta::get_site_allowlist( $asc_child_op, (string) $asc_child_pw['uuid'] ), 'the minted password is locked to this site' );
}

update_site_option( 'add_new_users', $asc_child_add_users );
wpmu_delete_user( $asc_child_op );
$asc_child_check( false === username_exists( 'asc_ms_wiz_operator' ), 'fixture: wizard-made user deleted' );
exit( 0 );
