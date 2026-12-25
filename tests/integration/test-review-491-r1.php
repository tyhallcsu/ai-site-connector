<?php
/**
 * Review of PR #491, round 1 (R33SEC-01): core's XML-RPC metaWeblog.getPost
 * and wp.getPage return the post author's display name
 * (wp_author_display_name, wp_author) straight from the user object, with
 * no filter the plugin hooks, so an AI credential still gets another
 * user's login name there when the display name is core's default.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'review 491 r1: XML-RPC metaWeblog.getPost and wp.getPage give an AI credential no display name that is a non-author\'s login (R33SEC-01)',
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
		$login       = 'ascitr491login' . $suffix;
		// No display_name: core sets it to the login name. No published posts.
		$target = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'asc-it-r491-' . $suffix . '@example.test',
				'role'       => 'editor',
			)
		);
		asc_assert( is_int( $target ), 'could not create target user' );
		asc_assert_same( $login, get_userdata( $target )->display_name, 'core default display name is the login' );
		asc_assert( ! AI_Site_Connector_Permissions::is_public_author( $target ), 'target is not a public author' );
		$post   = wp_insert_post(
			array(
				'post_title'  => 'ASC IT R491 draft',
				'post_status' => 'draft',
				'post_author' => $target,
			)
		);
		$page   = wp_insert_post(
			array(
				'post_title'  => 'ASC IT R491 page',
				'post_status' => 'draft',
				'post_type'   => 'page',
				'post_author' => $target,
			)
		);
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r491-mwgetpost',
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
			$mw     = $server->mw_getPost( array( $post, $admin_login, $minted[0] ) );
			asc_assert( is_array( $mw ), 'metaWeblog.getPost failed: ' . wp_json_encode( $mw ) );
			asc_assert( false === stripos( wp_json_encode( $mw ), $login ), 'metaWeblog.getPost leaked a non-author login as wp_author_display_name to an AI credential: ' . wp_json_encode( array( 'wp_author_display_name' => $mw['wp_author_display_name'] ) ) );
			$server = new wp_xmlrpc_server();
			$pg     = $server->wp_getPage( array( 1, $page, $admin_login, $minted[0] ) );
			asc_assert( is_array( $pg ), 'wp.getPage failed: ' . wp_json_encode( $pg ) );
			asc_assert( false === stripos( wp_json_encode( $pg ), $login ), 'wp.getPage leaked a non-author login as wp_author to an AI credential' );
		} finally {
			remove_filter( 'application_password_is_api_request', $api );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			wp_set_current_user( $prev );
			if ( is_array( $minted ) && isset( $minted[1]['uuid'] ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $minted[1]['uuid'] );
			}
			if ( is_int( $post ) ) {
				wp_delete_post( $post, true );
			}
			if ( is_int( $page ) ) {
				wp_delete_post( $page, true );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);
