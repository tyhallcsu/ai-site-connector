<?php
/**
 * Cross-site credential boundary (R5SEC-22): Application Passwords live in
 * network-wide user meta, so a password minted on site A also signs in on
 * site B. Site B's own kill switch, read-only mode and tool permissions must
 * still decide what that credential may do there, and must not leak back to
 * site A.
 *
 * Run by the CI "Multisite activation" job (required from network-sites.php)
 * with `wp eval-file` on a two-site network with the plugin
 * network-activated. Switches are restored and fixtures removed at the end.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
if ( ! is_multisite() ) {
	WP_CLI::error( 'Run this against a multisite install.' );
}

$asc_xs_check = static function ( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( 'FAIL ' . $message );
	}
	WP_CLI::log( 'ok   ' . $message );
};

$asc_xs_sites = get_sites( array( 'number' => 2, 'orderby' => 'id' ) );
if ( count( $asc_xs_sites ) < 2 ) {
	WP_CLI::error( 'Needs two sites.' );
}
$asc_xs_a    = (int) $asc_xs_sites[0]->blog_id;
$asc_xs_b    = (int) $asc_xs_sites[1]->blog_id;
$asc_xs_ns   = AI_SITE_CONNECTOR_REST_NAMESPACE;
$asc_xs_prev = get_current_user_id();
$asc_xs_opts = array(
	AI_Site_Connector_Permissions::DISABLED_OPTION,
	AI_Site_Connector_Permissions::READ_ONLY_OPTION,
	AI_Site_Connector_Permissions::OPTION_KEY,
);

// Snapshot both sites' switches so the run leaves them as it found them.
$asc_xs_saved = array();
foreach ( array( $asc_xs_a, $asc_xs_b ) as $asc_xs_blog ) {
	foreach ( $asc_xs_opts as $asc_xs_key ) {
		$asc_xs_saved[ $asc_xs_blog ][ $asc_xs_key ] = get_blog_option( $asc_xs_blog, $asc_xs_key, null );
	}
	switch_to_blog( $asc_xs_blog );
	delete_option( AI_Site_Connector_Permissions::DISABLED_OPTION );
	delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION );
	delete_option( AI_Site_Connector_Permissions::OPTION_KEY );
	restore_current_blog();
}

// A non-super administrator of both sites, so only this plugin's switches
// (not WordPress capabilities) differ between A and B.
$asc_xs_user = wpmu_create_user( 'asc_xs_admin', wp_generate_password( 24 ), 'asc-xs-admin@example.invalid' );
$asc_xs_check( is_int( $asc_xs_user ) && $asc_xs_user > 0, 'fixture: user created' );
add_user_to_blog( $asc_xs_a, $asc_xs_user, 'administrator' );
add_user_to_blog( $asc_xs_b, $asc_xs_user, 'administrator' );
$asc_xs_login = get_userdata( $asc_xs_user )->user_login;

// Minted on site A, by this plugin (an AI credential).
switch_to_blog( $asc_xs_a );
list( $asc_xs_pw, $asc_xs_item ) = WP_Application_Passwords::create_new_application_password(
	$asc_xs_user,
	array(
		'name'   => 'asc-xs-minted-on-a',
		'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
	)
);
restore_current_blog();
$asc_xs_check( is_string( $asc_xs_pw ) && '' !== $asc_xs_pw, 'fixture: password minted on site A' );

$asc_xs_api = static function () {
	return true;
};
// The CI network is plain http://localhost, where core turns Application
// Passwords off unless the environment is local; this test is about the
// plugin's switches, not that core gate.
add_filter( 'application_password_is_api_request', $asc_xs_api );
add_filter( 'wp_is_application_passwords_available', '__return_true' );

/**
 * Sign in with the site A password on whichever blog is current, then make
 * that user current. Returns 'ok' or the sign-in error code.
 */
$asc_xs_auth = static function () use ( $asc_xs_login, $asc_xs_pw ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	wp_set_current_user( 0 );
	$user = wp_authenticate( $asc_xs_login, $asc_xs_pw );
	if ( is_wp_error( $user ) ) {
		return $user->get_error_code();
	}
	wp_set_current_user( $user->ID );
	return 'ok';
};

/** Dispatch a plugin route; returns array( status, error code, reason ). */
$asc_xs_call = static function ( $method, $route ) use ( $asc_xs_ns ) {
	$res  = rest_do_request( new WP_REST_Request( $method, '/' . $asc_xs_ns . $route ) );
	$data = $res->get_data();
	return array(
		$res->get_status(),
		is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '',
		is_array( $data ) && isset( $data['data']['reason'] ) ? (string) $data['data']['reason'] : '',
	);
};

/** Run $fn on $blog with the site A credential signed in there. */
$asc_xs_on = static function ( $blog, $fn ) use ( $asc_xs_auth ) {
	switch_to_blog( $blog );
	try {
		return $fn( $asc_xs_auth() );
	} finally {
		restore_current_blog();
	}
};

try {
	// 0. Baseline: the site A password works on both sites.
	foreach ( array( $asc_xs_a => 'A', $asc_xs_b => 'B' ) as $asc_xs_blog => $asc_xs_label ) {
		$asc_xs_on(
			$asc_xs_blog,
			static function ( $auth ) use ( $asc_xs_check, $asc_xs_call, $asc_xs_item, $asc_xs_label ) {
				$asc_xs_check( 'ok' === $auth, 'baseline: site A password signs in on site ' . $asc_xs_label );
				$asc_xs_check( $asc_xs_item['uuid'] === AI_Site_Connector_App_Password_Resolver::current_uuid(), 'baseline: site ' . $asc_xs_label . ' sees the site A credential' );
				$asc_xs_check( 200 === $asc_xs_call( 'GET', '/site-info' )[0], 'baseline: GET /site-info is 200 on site ' . $asc_xs_label );
			}
		);
	}

	// 1. Site B's kill switch refuses the site A credential on site B only.
	switch_to_blog( $asc_xs_b );
	AI_Site_Connector_Permissions::set_disabled( true, 'multisite-test' );
	restore_current_blog();
	$asc_xs_on(
		$asc_xs_b,
		static function ( $auth ) use ( $asc_xs_check, $asc_xs_call ) {
			$asc_xs_check( AI_Site_Connector_Permissions::is_disabled(), 'kill switch: site B is disabled' );
			$asc_xs_check( 'ai_site_connector_disabled' === $auth, 'kill switch: site A password cannot sign in on site B' );
			list( $status, $code ) = $asc_xs_call( 'GET', '/site-info' );
			$asc_xs_check( 503 === $status && 'ai_site_connector_disabled' === $code, 'kill switch: site B plugin routes answer 503' );
			$asc_xs_check( 'connector_disabled' === AI_Site_Connector_Permissions::gate_reason( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ), 'kill switch: site B tool gate says connector_disabled' );
		}
	);
	$asc_xs_on(
		$asc_xs_a,
		static function ( $auth ) use ( $asc_xs_check, $asc_xs_call ) {
			$asc_xs_check( ! AI_Site_Connector_Permissions::is_disabled(), 'kill switch: site A is not disabled by site B' );
			$asc_xs_check( 'ok' === $auth, 'kill switch: site A password still signs in on site A' );
			$asc_xs_check( 200 === $asc_xs_call( 'GET', '/site-info' )[0], 'kill switch: GET /site-info still 200 on site A' );
		}
	);
	switch_to_blog( $asc_xs_b );
	AI_Site_Connector_Permissions::set_disabled( false, 'multisite-test' );
	restore_current_blog();

	// 2. Site B's read-only mode refuses writes from the site A credential.
	update_blog_option( $asc_xs_b, AI_Site_Connector_Permissions::READ_ONLY_OPTION, 1 );
	$asc_xs_on(
		$asc_xs_b,
		static function ( $auth ) use ( $asc_xs_check ) {
			$asc_xs_check( 'ai_site_connector_read_only' === $auth, 'read-only: site A password cannot sign in outside REST on site B' );
		}
	);
	// A REST sign-in is not refused up front (the method is known per
	// request), so act as core does after a REST sign-in: current user set
	// and the password captured from application_password_did_authenticate.
	switch_to_blog( $asc_xs_b );
	wp_set_current_user( $asc_xs_user );
	AI_Site_Connector_App_Password_Resolver::capture_uuid( get_userdata( $asc_xs_user ), $asc_xs_item );
	$asc_xs_check( 200 === $asc_xs_call( 'GET', '/site-info' )[0], 'read-only: reads still 200 on site B' );
	list( $asc_xs_status, $asc_xs_code, $asc_xs_reason ) = $asc_xs_call( 'POST', '/cache/purge' );
	$asc_xs_check( 403 === $asc_xs_status && 'rest_forbidden_tool' === $asc_xs_code && 'read_only_mode' === $asc_xs_reason, 'read-only: write tool refused on site B (read_only_mode)' );
	$asc_xs_post = new WP_REST_Request( 'POST', '/wp/v2/posts' );
	$asc_xs_post->set_body_params( array( 'title' => 'asc-xs read-only probe', 'status' => 'draft' ) );
	$asc_xs_res  = rest_do_request( $asc_xs_post );
	$asc_xs_made = 201 === $asc_xs_res->get_status() ? (int) $asc_xs_res->get_data()['id'] : 0;
	if ( $asc_xs_made > 0 ) {
		wp_delete_post( $asc_xs_made, true );
	}
	$asc_xs_check( 403 === $asc_xs_res->get_status() && 'ai_site_connector_read_only' === $asc_xs_res->as_error()->get_error_code(), 'read-only: core write route refused on site B for the site A credential' );
	restore_current_blog();
	$asc_xs_on(
		$asc_xs_a,
		static function ( $auth ) use ( $asc_xs_check, $asc_xs_call ) {
			$asc_xs_check( 'ok' === $auth && ! AI_Site_Connector_Permissions::is_read_only(), 'read-only: site A is not read-only' );
			$asc_xs_check( 'read_only_mode' !== $asc_xs_call( 'POST', '/cache/purge' )[2], 'read-only: site A does not answer read_only_mode' );
		}
	);
	delete_blog_option( $asc_xs_b, AI_Site_Connector_Permissions::READ_ONLY_OPTION );

	// 3. Site B's per-tool permissions apply to the site A credential.
	update_blog_option( $asc_xs_b, AI_Site_Connector_Permissions::OPTION_KEY, array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT => false ) );
	update_blog_option( $asc_xs_a, AI_Site_Connector_Permissions::OPTION_KEY, array( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE => true ) );
	$asc_xs_on(
		$asc_xs_b,
		static function ( $auth ) use ( $asc_xs_check, $asc_xs_call ) {
			$asc_xs_check( 'ok' === $auth, 'tool permissions: site A password signs in on site B' );
			list( $status, $code, $reason ) = $asc_xs_call( 'GET', '/site-info' );
			$asc_xs_check( 403 === $status && 'rest_forbidden_tool' === $code && 'whitelist_off' === $reason, 'tool permissions: read_content off on site B refuses /site-info' );
			$asc_xs_check( 'whitelist_off' === AI_Site_Connector_Permissions::gate_reason( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE ), 'tool permissions: site A enabling purge_cache does not enable it on site B' );
		}
	);
	$asc_xs_on(
		$asc_xs_a,
		static function ( $auth ) use ( $asc_xs_check, $asc_xs_call ) {
			$asc_xs_check( 'ok' === $auth && 200 === $asc_xs_call( 'GET', '/site-info' )[0], 'tool permissions: site B turning read_content off leaves site A at 200' );
			$asc_xs_check( 'allowed' === AI_Site_Connector_Permissions::gate_reason( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE ), 'tool permissions: purge_cache allowed on site A where it is on' );
		}
	);
} finally {
	remove_filter( 'application_password_is_api_request', $asc_xs_api );
	remove_filter( 'wp_is_application_passwords_available', '__return_true' );
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	foreach ( $asc_xs_saved as $asc_xs_blog => $asc_xs_values ) {
		foreach ( $asc_xs_values as $asc_xs_key => $asc_xs_value ) {
			if ( null === $asc_xs_value ) {
				delete_blog_option( $asc_xs_blog, $asc_xs_key );
			} else {
				update_blog_option( $asc_xs_blog, $asc_xs_key, $asc_xs_value );
			}
		}
	}
	wp_set_current_user( $asc_xs_prev );
	WP_Application_Passwords::delete_application_password( $asc_xs_user, $asc_xs_item['uuid'] );
	require_once ABSPATH . 'wp-admin/includes/ms.php';
	wpmu_delete_user( $asc_xs_user );
}

WP_CLI::success( 'A credential minted on one site obeys the other site\'s kill switch, read-only mode and tool permissions.' );
