<?php
/**
 * Access hardening: post visibility, read_content gate, XML-RPC extras,
 * IP allowlist validation, last-request throttle.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'ip allowlist: the Credentials form refuses invalid CIDRs and names them (UX-01)',
	function () {
		$parse = new ReflectionMethod( 'AI_Site_Connector_Admin_App_Passwords', 'parse_ip_allowlist_input' );
		if ( PHP_VERSION_ID < 80100 ) {
			$parse->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		}
		$ok = $parse->invoke( null, "192.0.2.0/24\n2001:db8::/32" );
		asc_assert_same( array( '192.0.2.0/24', '2001:db8::/32' ), $ok, 'valid list' );

		$bad = $parse->invoke( null, "10.0.0.1/\noffice.example.com\n10.0.0.0/99" );
		asc_assert( is_wp_error( $bad ), 'all-invalid allowlist was accepted' );
		foreach ( array( '10.0.0.1/', 'office.example.com', '10.0.0.0/99' ) as $entry ) {
			asc_assert( false !== strpos( $bad->get_error_message(), $entry ), "error does not name {$entry}" );
		}

		$mixed = $parse->invoke( null, '192.0.2.0/24, 198.51.100.0/40' );
		asc_assert( is_wp_error( $mixed ), 'partly invalid allowlist was accepted' );

		asc_assert_same( array(), $parse->invoke( null, "  \n" ), 'blank input means no restriction' );
	}
);

asc_it(
	'last request: the success stamp is written at most once a minute (PERF-02)',
	function () {
		$key  = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prev = get_option( $key, null );
		// Only Application Password requests are stamped (R20UX-01).
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		try {
			$fresh = gmdate( 'c', time() - 5 );
			update_option( $key, $fresh, false );
			$writes  = 0;
			$counter = static function ( $option ) use ( $key, &$writes ) {
				if ( $key === $option ) {
					++$writes;
				}
			};
			asc_it_with_filter(
				'update_option',
				$counter,
				function () {
					asc_assert_same( 200, asc_it_rest( 'GET', '/health' )->get_status(), 'health status' );
					asc_assert_same( 200, asc_it_rest( 'GET', '/health' )->get_status(), 'health status' );
				}
			);
			asc_assert_same( 0, $writes, 'fresh stamp was rewritten' );
			asc_assert_same( $fresh, get_option( $key ), 'fresh stamp changed' );

			$stale = gmdate( 'c', time() - 120 );
			update_option( $key, $stale, false );
			asc_it_rest( 'GET', '/health' );
			asc_assert( get_option( $key ) !== $stale, 'stale stamp was not refreshed' );
		} finally {
			unset( $GLOBALS['wp_rest_application_password_status'] );
			if ( null === $prev ) {
				delete_option( $key );
			} else {
				update_option( $key, $prev, false );
			}
		}
	}
);

asc_it(
	'posts route: contributors see published posts and their own drafts, never other authors\' drafts or private posts (API-01)',
	function () {
		$admin_id    = get_current_user_id();
		$contributor = asc_it_user( 'contributor' );
		$ids         = array();
		try {
			$ids['published']     = asc_it_post( array( 'post_title' => 'ASC IT api01 published', 'post_author' => $admin_id ) );
			$ids['other_draft']   = asc_it_post( array( 'post_title' => 'ASC IT api01 other draft', 'post_status' => 'draft', 'post_author' => $admin_id ) );
			$ids['other_private'] = asc_it_post( array( 'post_title' => 'ASC IT api01 other private', 'post_status' => 'private', 'post_author' => $admin_id ) );
			$ids['other_pending'] = asc_it_post( array( 'post_title' => 'ASC IT api01 other pending', 'post_status' => 'pending', 'post_author' => $admin_id ) );
			$ids['own_draft']     = asc_it_post( array( 'post_title' => 'ASC IT api01 own draft', 'post_status' => 'draft', 'post_author' => $contributor ) );

			$listed = static function () {
				$res = asc_it_rest( 'GET', '/posts' );
				asc_assert_same( 200, $res->get_status(), 'posts status' );
				return array_map( 'intval', wp_list_pluck( (array) $res->get_data(), 'id' ) );
			};

			$as_contributor = asc_it_as_user( $contributor, $listed );
			asc_assert( in_array( $ids['published'], $as_contributor, true ), 'published post missing for contributor' );
			asc_assert( in_array( $ids['own_draft'], $as_contributor, true ), 'own draft missing for contributor' );
			foreach ( array( 'other_draft', 'other_private', 'other_pending' ) as $hidden ) {
				asc_assert( ! in_array( $ids[ $hidden ], $as_contributor, true ), "contributor can list {$hidden}" );
			}

			$as_admin = $listed();
			foreach ( $ids as $label => $id ) {
				asc_assert( in_array( $id, $as_admin, true ), "admin cannot list {$label}" );
			}
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $contributor );
		}
	}
);

asc_it(
	'read_content: turning it off blocks the REST read routes and MCP read tools (SEC-04)',
	function () {
		$post   = asc_it_post( array( 'post_title' => 'ASC IT sec04' ) );
		$routes = array( '/posts', '/pages', '/site-info', '/plugins', '/themes' );
		$tools  = array(
			'wp_list_posts'   => array(),
			'wp_list_pages'   => array(),
			'wp_get_post'     => array( 'id' => $post ),
			'wp_site_info'    => array(),
			'wp_list_plugins' => array(),
			'wp_list_themes'  => array(),
		);
		try {
			asc_it_with_permissions(
				array( 'read_content' => false ),
				function () use ( $routes, $tools ) {
					foreach ( $routes as $route ) {
						$res = asc_it_rest( 'GET', $route );
						asc_assert_same( 403, $res->get_status(), "{$route} without read_content" );
						$data = (array) $res->get_data();
						asc_assert_same( 'rest_forbidden_tool', isset( $data['code'] ) ? $data['code'] : '', "{$route} error code" );
					}
					foreach ( $tools as $tool => $args ) {
						$call = asc_it_mcp_call( $tool, $args );
						asc_assert( $call['is_error'], "{$tool} ran without read_content" );
					}
				}
			);
			asc_it_with_permissions(
				array( 'read_content' => true ),
				function () use ( $routes, $tools ) {
					foreach ( $routes as $route ) {
						asc_assert_same( 200, asc_it_rest( 'GET', $route )->get_status(), "{$route} with read_content" );
					}
					foreach ( $tools as $tool => $args ) {
						$call = asc_it_mcp_call( $tool, $args );
						asc_assert( ! $call['is_error'], "{$tool} failed with read_content: " . wp_json_encode( $call['data'] ) );
					}
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'xml-rpc: expired, scoped and off-allowlist Application Passwords cannot sign in outside REST (SEC-07)',
	function () {
		$editor = asc_it_user( 'editor' );
		$login  = get_userdata( $editor )->user_login;
		list( $plain, $item ) = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-xmlrpc' ) );
		$uuid        = $item['uuid'];
		$prev_remote = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved verbatim and restored in finally.
		// Core only accepts Application Passwords on API requests; XML-RPC
		// sets XMLRPC_REQUEST, which cannot be defined inside this run.
		$api    = static function () {
			return true;
		};
		$signin = static function () use ( $login, $plain ) {
			return wp_authenticate( $login, $plain );
		};
		$code   = static function ( $res ) {
			return is_wp_error( $res ) ? $res->get_error_code() : 'ok';
		};
		try {
			asc_it_with_filter(
				'application_password_is_api_request',
				$api,
				function () use ( $editor, $uuid, $signin, $code ) {
					$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
					asc_assert_same( 'ok', $code( $signin() ), 'unrestricted password' );

					AI_Site_Connector_App_Password_Meta::set_extras( $editor, $uuid, array( 'expires_at' => time() - 60 ) );
					asc_assert_same( 'rest_application_password_expired', $code( $signin() ), 'expired password' );

					AI_Site_Connector_App_Password_Meta::set_extras( $editor, $uuid, array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) ) );
					asc_assert_same( 'rest_forbidden_scope', $code( $signin() ), 'REST-scoped password' );

					AI_Site_Connector_App_Password_Meta::set_extras( $editor, $uuid, array( 'scopes' => array( array( 'method' => '*', 'route' => '/*' ) ) ) );
					asc_assert_same( 'ok', $code( $signin() ), 'password scoped to everything' );

					AI_Site_Connector_App_Password_Meta::set_extras( $editor, $uuid, array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) );
					asc_assert_same( 'rest_forbidden_ip', $code( $signin() ), 'off-allowlist IP' );
					$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
					asc_assert_same( 'ok', $code( $signin() ), 'on-allowlist IP' );
				}
			);
		} finally {
			if ( null === $prev_remote ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $prev_remote;
			}
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			WP_Application_Passwords::delete_application_password( $editor, $uuid );
			AI_Site_Connector_App_Password_Meta::delete_extras( $editor, $uuid );
			asc_it_delete_user( $editor );
		}
	}
);
