<?php
/**
 * R45SEC-01, against real WordPress: an Administrator's AI credential
 * cannot open user registration (or set an image size) through core's
 * XML-RPC wp.setOptions, may still set the site title there, and an
 * ordinary Application Password on the same Administrator is unchanged.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Call wp.setOptions through the callback core's server registered for it
 * (after xmlrpc_methods), signed in with a fresh Application Password on
 * a new Administrator, as xmlrpc.php does.
 *
 * @param string $app_id  The password's app_id ('' for an ordinary one).
 * @param array  $options The options struct.
 * @return mixed The method's result.
 */
function asc_it_r45_set_options( $app_id, array $options ) {
	if ( ! class_exists( 'IXR_Value' ) ) {
		require_once ABSPATH . WPINC . '/class-IXR.php';
	}
	if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
	}
	$admin  = asc_it_user( 'administrator' );
	$args   = array( 'name' => 'asc-it-r45-xmlrpc' );
	$args  += '' === $app_id ? array() : array( 'app_id' => $app_id );
	$minted = WP_Application_Passwords::create_new_application_password( $admin, $args );
	$prev   = get_current_user_id();
	$api    = static function () {
		return true;
	};
	$saved  = isset( $GLOBALS['wp_xmlrpc_server'] ) ? $GLOBALS['wp_xmlrpc_server'] : null;
	try {
		asc_assert( is_array( $minted ), 'could not mint an Application Password' );
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		add_filter( 'application_password_is_api_request', $api );
		$server                      = new wp_xmlrpc_server();
		$GLOBALS['wp_xmlrpc_server'] = $server;
		$callback                    = $server->methods['wp.setOptions'];
		asc_assert( is_callable( $callback ), 'wp.setOptions is not routed through a callable: ' . wp_json_encode( $callback ) );
		return call_user_func( $callback, array( 1, get_userdata( $admin )->user_login, $minted[0], $options ) );
	} finally {
		remove_filter( 'application_password_is_api_request', $api );
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['wp_xmlrpc_server'] = $saved;
		wp_set_current_user( $prev );
		asc_it_delete_user( $admin );
	}
}

asc_it(
	'xmlrpc wp.setOptions: an Administrator AI credential cannot open user registration (R45SEC-01)',
	function () {
		$before = get_option( 'users_can_register' );
		$title  = get_option( 'blogname' );
		$thumb  = get_option( 'thumbnail_size_w' );
		update_option( 'users_can_register', 0 );
		try {
			$res = asc_it_r45_set_options(
				AI_Site_Connector_Permissions::PLUGIN_APP_ID,
				array(
					'blog_title'         => 'ASC IT R45 should not land',
					'users_can_register' => 1,
				)
			);
			asc_assert( $res instanceof IXR_Error && 403 === (int) $res->code, 'expected IXR 403, got ' . wp_json_encode( $res ) );
			asc_assert( '0' === (string) get_option( 'users_can_register' ), 'users_can_register changed' );
			asc_assert( $title === get_option( 'blogname' ), 'blogname changed alongside a refused name' );

			$res = asc_it_r45_set_options( AI_Site_Connector_Permissions::PLUGIN_APP_ID, array( 'thumbnail_size_w' => 4321 ) );
			asc_assert( $res instanceof IXR_Error && 403 === (int) $res->code, 'expected IXR 403 for an image size, got ' . wp_json_encode( $res ) );
			asc_assert( (string) $thumb === (string) get_option( 'thumbnail_size_w' ), 'thumbnail_size_w changed' );
		} finally {
			update_option( 'users_can_register', $before );
			update_option( 'blogname', $title );
			update_option( 'thumbnail_size_w', $thumb );
		}
	}
);

asc_it(
	'xmlrpc wp.setOptions: an AI credential may set the site title, an ordinary password anything (R45SEC-01)',
	function () {
		$before = get_option( 'users_can_register' );
		$title  = get_option( 'blogname' );
		update_option( 'users_can_register', 0 );
		try {
			$res = asc_it_r45_set_options( AI_Site_Connector_Permissions::PLUGIN_APP_ID, array( 'blog_title' => 'ASC IT R45 title' ) );
			asc_assert( is_array( $res ) && isset( $res['blog_title'] ), 'expected the options struct, got ' . wp_json_encode( $res ) );
			asc_assert( 'ASC IT R45 title' === get_option( 'blogname' ), 'AI could not set the site title' );

			$res = asc_it_r45_set_options( '', array( 'users_can_register' => 1 ) );
			asc_assert( is_array( $res ) && isset( $res['users_can_register'] ), 'expected the options struct, got ' . wp_json_encode( $res ) );
			asc_assert( '1' === (string) get_option( 'users_can_register' ), 'an ordinary Administrator password could not set users_can_register' );
		} finally {
			update_option( 'users_can_register', $before );
			update_option( 'blogname', $title );
		}
	}
);
