<?php
/**
 * Multisite site guard fixtures (R17QA-01). tests/multisite/site-guard.sh
 * drives the real-HTTP check: this file mints the passwords and checks the
 * installed must-use plugin ("setup"), then removes them ("cleanup").
 *
 * Usage (from site-guard.sh, connector network-active for setup):
 *   wp eval-file site-guard.php setup <state-file> --user=admin
 *   wp eval-file site-guard.php cleanup <state-file> --user=admin
 *
 * The state file receives the fixture user, the subsite path and the
 * freshly minted test passwords as JSON; site-guard.sh deletes it.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
if ( ! is_multisite() ) {
	WP_CLI::error( 'Run this against a multisite install.' );
}

$asc_sg_check = static function ( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( 'FAIL ' . $message );
	}
	WP_CLI::log( 'ok   ' . $message );
};

$asc_sg_phase = isset( $args[0] ) ? (string) $args[0] : '';
$asc_sg_state = isset( $args[1] ) ? (string) $args[1] : '';
if ( '' === $asc_sg_state || ! in_array( $asc_sg_phase, array( 'setup', 'cleanup' ), true ) ) {
	WP_CLI::error( 'Usage: wp eval-file site-guard.php setup|cleanup <state-file>' );
}

$asc_sg_login = 'asc_ms_site_guard';
// R39SEC-01: a super admin (the only role with unfiltered_html on a network).
$asc_sg_super_login = 'asc_ms_site_guard_super';

if ( 'cleanup' === $asc_sg_phase ) {
	$asc_sg_user = get_user_by( 'login', $asc_sg_login );
	if ( $asc_sg_user ) {
		WP_Application_Passwords::delete_all_application_passwords( $asc_sg_user->ID );
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		wpmu_delete_user( $asc_sg_user->ID );
	}
	$asc_sg_super = get_user_by( 'login', $asc_sg_super_login );
	if ( $asc_sg_super ) {
		WP_Application_Passwords::delete_all_application_passwords( $asc_sg_super->ID );
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		revoke_super_admin( $asc_sg_super->ID );
		wpmu_delete_user( $asc_sg_super->ID );
	}
	// R42SEC-01: the test-only OAuth server must-use plugin.
	$asc_sg_fake_oauth = rtrim( WPMU_PLUGIN_DIR, '/\\' ) . '/asc-test-fake-oauth.php';
	if ( file_exists( $asc_sg_fake_oauth ) ) {
		unlink( $asc_sg_fake_oauth );
	}
	$asc_sg_check( ! file_exists( $asc_sg_fake_oauth ), 'fake OAuth server removed' );
	$asc_sg_check( false === get_user_by( 'login', $asc_sg_login ), 'fixture user removed' );
	$asc_sg_check( false === get_user_by( 'login', $asc_sg_super_login ), 'super admin fixture removed' );
	WP_CLI::success( 'Site guard fixtures removed.' );
	return;
}

$asc_sg_check( is_plugin_active_for_network( AI_SITE_CONNECTOR_BASENAME ), 'network-activated at setup' );
$asc_sg_check( defined( 'WPMU_PLUGIN_DIR' ), 'WPMU_PLUGIN_DIR is defined' );

$asc_sg_sites = get_sites( array( 'number' => 2, 'orderby' => 'id' ) );
if ( count( $asc_sg_sites ) < 2 ) {
	WP_CLI::error( 'Needs two sites.' );
}
$asc_sg_main = (int) $asc_sg_sites[0]->blog_id;
$asc_sg_sub  = (int) $asc_sg_sites[1]->blog_id;

$asc_sg_user = wpmu_create_user( $asc_sg_login, wp_generate_password( 24 ), 'asc-ms-site-guard@example.invalid' );
$asc_sg_check( is_int( $asc_sg_user ) && $asc_sg_user > 0, 'fixture: user created' );
add_user_to_blog( $asc_sg_main, $asc_sg_user, 'subscriber' );
add_user_to_blog( $asc_sg_sub, $asc_sg_user, 'subscriber' );

$asc_sg_passwords = array();
foreach ( array( 'unrestricted', 'expired', 'scoped', 'ip', 'site', 'ai' ) as $asc_sg_kind ) {
	$asc_sg_args = array( 'name' => 'ASC site guard ' . $asc_sg_kind );
	if ( 'ai' === $asc_sg_kind ) {
		// An AI credential with no extras (R18QA-01): it signs in on the
		// subsite but may not manage credentials there.
		$asc_sg_args['app_id'] = 'ai-site-connector';
	}
	$asc_sg_created = WP_Application_Passwords::create_new_application_password( $asc_sg_user, $asc_sg_args );
	$asc_sg_check( ! is_wp_error( $asc_sg_created ), 'fixture: ' . $asc_sg_kind . ' password minted' );
	$asc_sg_passwords[ $asc_sg_kind ] = array(
		'password' => (string) $asc_sg_created[0],
		'uuid'     => (string) $asc_sg_created[1]['uuid'],
	);
}

$asc_sg_super = wpmu_create_user( $asc_sg_super_login, wp_generate_password( 24 ), 'asc-ms-site-guard-super@example.invalid' );
$asc_sg_check( is_int( $asc_sg_super ) && $asc_sg_super > 0, 'fixture: super admin created' );
add_user_to_blog( $asc_sg_main, $asc_sg_super, 'administrator' );
add_user_to_blog( $asc_sg_sub, $asc_sg_super, 'administrator' );
grant_super_admin( $asc_sg_super );
$asc_sg_check( is_super_admin( $asc_sg_super ), 'fixture: super admin granted' );
$asc_sg_super_passwords = array();
foreach ( array( 'ai', 'human' ) as $asc_sg_kind ) {
	$asc_sg_args = array( 'name' => 'ASC site guard super ' . $asc_sg_kind );
	if ( 'ai' === $asc_sg_kind ) {
		$asc_sg_args['app_id'] = 'ai-site-connector';
	}
	$asc_sg_created = WP_Application_Passwords::create_new_application_password( $asc_sg_super, $asc_sg_args );
	$asc_sg_check( ! is_wp_error( $asc_sg_created ), 'fixture: super admin ' . $asc_sg_kind . ' password minted' );
	$asc_sg_super_passwords[ $asc_sg_kind ] = array(
		'password' => (string) $asc_sg_created[0],
		'uuid'     => (string) $asc_sg_created[1]['uuid'],
	);
}

AI_Site_Connector_App_Password_Meta::set_expires_at( $asc_sg_user, $asc_sg_passwords['expired']['uuid'], time() - 60 );
AI_Site_Connector_App_Password_Meta::set_scopes(
	$asc_sg_user,
	$asc_sg_passwords['scoped']['uuid'],
	array(
		array(
			'method' => 'GET',
			'route'  => '/ai-site-connector/v1/health',
		),
	)
);
// 192.0.2.0/24 is TEST-NET-1: the php -S client (127.0.0.1) is never in it.
AI_Site_Connector_App_Password_Meta::set_ip_allowlist( $asc_sg_user, $asc_sg_passwords['ip']['uuid'], array( '192.0.2.0/24' ) );
AI_Site_Connector_App_Password_Meta::set_site_allowlist( $asc_sg_user, $asc_sg_passwords['site']['uuid'], array( $asc_sg_main ) );

$asc_sg_file   = rtrim( WPMU_PLUGIN_DIR, '/\\' ) . '/' . AI_Site_Connector_App_Password_Meta::SITE_GUARD_FILE;
$asc_sg_source = WP_PLUGIN_DIR . '/ai-site-connector/mu-plugin/site-guard.php';
$asc_sg_check( is_readable( $asc_sg_file ), 'guard installed at ' . $asc_sg_file );
$asc_sg_check( is_readable( $asc_sg_source ) && md5_file( $asc_sg_file ) === md5_file( $asc_sg_source ), 'installed guard matches mu-plugin/site-guard.php' );
$asc_sg_check( ! file_exists( $asc_sg_file . '.tmp' ), 'no half-written guard left behind' );

// R42SEC-01: a test-only OAuth server must-use plugin signs the super admin
// in for either of two random Bearer tokens (as an OAuth server plugin does,
// through determine_current_user) and names an authorization server, so
// the guard treats those requests as OAuth Bearer AI clients. The "human"
// token is opted out through ai_site_connector_is_bearer_ai_request, so the
// checks are not vacuous.
$asc_sg_bearer     = array(
	'ai'    => 'TEST_FAKE_BEARER_' . wp_generate_password( 32, false, false ),
	'human' => 'TEST_FAKE_BEARER_' . wp_generate_password( 32, false, false ),
);
$asc_sg_fake_oauth = rtrim( WPMU_PLUGIN_DIR, '/\\' ) . '/asc-test-fake-oauth.php';
$asc_sg_fake_code  = '<?php' . "\n"
	. '// Test-only fake OAuth server (R42SEC-01), written and removed by tests/multisite/site-guard.php.' . "\n"
	. '$asc_test_fake_oauth_token = static function () {' . "\n"
	. '	$header = isset( $_SERVER[\'HTTP_AUTHORIZATION\'] ) ? (string) $_SERVER[\'HTTP_AUTHORIZATION\'] : \'\';' . "\n"
	. '	if ( \'\' === $header && function_exists( \'getallheaders\' ) ) {' . "\n"
	. '		foreach ( (array) getallheaders() as $name => $value ) {' . "\n"
	. '			if ( 0 === strcasecmp( (string) $name, \'authorization\' ) ) {' . "\n"
	. '				$header = (string) $value;' . "\n"
	. '			}' . "\n"
	. '		}' . "\n"
	. '	}' . "\n"
	. '	return 1 === preg_match( \'/^Bearer\\s+(\\S+)$/\', $header, $m ) ? $m[1] : \'\';' . "\n"
	. '};' . "\n"
	. '$asc_test_fake_oauth_tokens = ' . var_export( $asc_sg_bearer, true ) . ';' . "\n"
	. 'add_filter( \'determine_current_user\', static function ( $user_id ) use ( $asc_test_fake_oauth_token, $asc_test_fake_oauth_tokens ) {' . "\n"
	. '	$token = $asc_test_fake_oauth_token();' . "\n"
	. '	return \'\' !== $token && in_array( $token, $asc_test_fake_oauth_tokens, true ) ? ' . (int) $asc_sg_super . ' : $user_id;' . "\n"
	. '}, 30 );' . "\n"
	. 'add_filter( \'ai_site_connector_oauth_authorization_servers\', static function () {' . "\n"
	. '	return array( \'https://auth.example.invalid\' );' . "\n"
	. '} );' . "\n"
	. 'add_filter( \'ai_site_connector_is_bearer_ai_request\', static function ( $is_ai ) use ( $asc_test_fake_oauth_token, $asc_test_fake_oauth_tokens ) {' . "\n"
	. '	return $asc_test_fake_oauth_tokens[\'human\'] === $asc_test_fake_oauth_token() ? false : $is_ai;' . "\n"
	. '} );' . "\n";
$asc_sg_check( false !== file_put_contents( $asc_sg_fake_oauth, $asc_sg_fake_code ), 'fixture: fake OAuth server installed' );

$asc_sg_json = wp_json_encode(
	array(
		'login'     => $asc_sg_login,
		'user_id'   => $asc_sg_user,
		'email'     => 'asc-ms-site-guard@example.invalid',
		'sub_path'  => (string) $asc_sg_sites[1]->path,
		'passwords' => $asc_sg_passwords,
		'super'     => array(
			'login'     => $asc_sg_super_login,
			'passwords' => $asc_sg_super_passwords,
			'bearer'    => $asc_sg_bearer,
		),
		'fake_oauth' => $asc_sg_fake_oauth,
	)
);
$asc_sg_check( false !== file_put_contents( $asc_sg_state, (string) $asc_sg_json ), 'state written' );
chmod( $asc_sg_state, 0600 );

WP_CLI::success( 'Site guard fixtures minted and the guard is installed.' );
