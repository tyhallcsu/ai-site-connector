<?php
/**
 * Review of PR #473, round 2 (R30SEC-01): XML-RPC wp.getAuthors builds its
 * rows from get_users() directly, not through _prepare_user(), so the
 * xmlrpc_prepare_user filter never runs and an AI credential (any user
 * with edit_posts) still gets every other user's login name there.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'review 473 r2: XML-RPC wp.getAuthors gives an AI credential no other user\'s login name (R30SEC-01)',
	function () {
		if ( ! class_exists( 'IXR_Value' ) ) {
			require_once ABSPATH . WPINC . '/class-IXR.php';
		}
		if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		}
		$admin       = asc_it_user( 'administrator' );
		$admin_login = get_userdata( $admin )->user_login;
		$suffix      = strtolower( wp_generate_password( 6, false, false ) );
		$login       = 'ascitr2login' . $suffix;
		$target      = wp_insert_user(
			array(
				'user_login'    => $login,
				'user_pass'     => wp_generate_password( 24 ),
				'user_email'    => 'asc-it-r2-' . $suffix . '@example.test',
				'user_nicename' => 'asc-it-r2-slug-' . $suffix,
				'display_name'  => 'ASC IT R2 Public Name',
				'role'          => 'author',
			)
		);
		asc_assert( is_int( $target ), 'could not create target user' );
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r2-getauthors',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		$api    = static function () {
			return true;
		};
		$prev   = get_current_user_id();
		try {
			asc_assert( is_array( $minted ), 'could not mint an Application Password' );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			$server = new wp_xmlrpc_server();
			$rows   = $server->wp_getAuthors( array( 1, $admin_login, $minted[0] ) );
			asc_assert( is_array( $rows ), 'wp.getAuthors failed: ' . wp_json_encode( $rows ) );
			asc_assert( AI_Site_Connector_Permissions::is_ai_request(), 'the call ran as an AI credential' );
			$json = wp_json_encode( $rows );
			asc_assert( false !== strpos( $json, 'ASC IT R2 Public Name' ), 'target user listed' );
			asc_assert( false === strpos( $json, $login ), 'wp.getAuthors leaked another user\'s login name to an AI credential: ' . $json );
		} finally {
			remove_filter( 'application_password_is_api_request', $api );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			wp_set_current_user( $prev );
			if ( is_array( $minted ) && isset( $minted[1]['uuid'] ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $minted[1]['uuid'] );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'review 473 r2: XML-RPC wp.getAuthors gives an AI credential no display name that is another user\'s login (R33SEC-01)',
	function () {
		if ( ! class_exists( 'IXR_Value' ) ) {
			require_once ABSPATH . WPINC . '/class-IXR.php';
		}
		if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		}
		$admin       = asc_it_user( 'administrator' );
		$admin_login = get_userdata( $admin )->user_login;
		$suffix      = strtolower( wp_generate_password( 6, false, false ) );
		$login       = 'ascitr33login' . $suffix;
		// No display_name: core sets it to the login name.
		$target = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'asc-it-r33-' . $suffix . '@example.test',
				'role'       => 'author',
			)
		);
		asc_assert( is_int( $target ), 'could not create target user' );
		asc_assert_same( $login, get_userdata( $target )->display_name, 'core default display name is the login' );
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r33-getauthors',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		$api    = static function () {
			return true;
		};
		$prev   = get_current_user_id();
		try {
			asc_assert( is_array( $minted ), 'could not mint an Application Password' );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			$server = new wp_xmlrpc_server();
			$rows   = $server->wp_getAuthors( array( 1, $admin_login, $minted[0] ) );
			asc_assert( is_array( $rows ), 'wp.getAuthors failed: ' . wp_json_encode( $rows ) );
			$ids = array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) );
			asc_assert( in_array( $target, $ids, true ), 'target user listed' );
			asc_assert( false === stripos( wp_json_encode( $rows ), $login ), 'wp.getAuthors leaked a login name as a display name to an AI credential: ' . wp_json_encode( $rows ) );
		} finally {
			remove_filter( 'application_password_is_api_request', $api );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			wp_set_current_user( $prev );
			if ( is_array( $minted ) && isset( $minted[1]['uuid'] ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $minted[1]['uuid'] );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);
