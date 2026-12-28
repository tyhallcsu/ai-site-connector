<?php
/**
 * R56SEC-01, against real WordPress: an AI credential with list_users
 * cannot rebuild another user's login name by searching or sorting on a
 * display name it sees blanked. A user who kept core's default display
 * name (the login) and is not a public author is never matched by a
 * substring of it on core's /wp/v2/users or MCP wp_list_users, and sorts
 * as an empty name on those and on XML-RPC wp.getUsers. Public authors
 * and display names of their own stay searchable.
 *
 * Uses asc_it_users_get() from test-user-pii-ai.php (run.php loads every
 * test file before it runs any case).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'core users and wp_list_users: a list_users AI credential cannot match or sort by a hidden login-name display name (R56SEC-01)',
	function () {
		if ( ! class_exists( 'IXR_Value' ) ) {
			require_once ABSPATH . WPINC . '/class-IXR.php';
		}
		if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		}
		$admin       = asc_it_user( 'administrator' );
		$admin_login = get_userdata( $admin )->user_login;
		$suffix      = strtolower( wp_generate_password( 8, false, false ) );
		$make        = static function ( $login, $name = '' ) use ( $suffix ) {
			$args = array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => $login . '@example.test',
				'role'       => 'editor',
			);
			if ( '' !== $name ) {
				$args['display_name'] = $name;
			}
			$id = wp_insert_user( $args );
			asc_assert( is_int( $id ), 'could not create ' . $login );
			return $id;
		};
		// Core's default display name is the login: hidden, no posts.
		$hidden = $make( 'ascitr56hid' . $suffix );
		// Default display name too, but a public author: shown to anyone.
		$public = $make( 'ascitr56pub' . $suffix );
		// A display name of its own, no posts: shown with list_users.
		$named = $make( 'ascitr56nam' . $suffix, 'ASC IT R56 Named ' . $suffix );
		// The login with an accent: a name of its own, though an
		// accent-insensitive collation calls it equal to the login.
		$accent = $make( 'ascitr56jose' . $suffix, "ascitr56jos\u{e9}" . $suffix );
		$post  = asc_it_post(
			array(
				'post_title'  => 'ASC IT R56SEC author',
				'post_author' => $public,
			)
		);
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r56-users',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		try {
			asc_assert( is_array( $minted ) && isset( $minted[1]['uuid'] ), 'could not mint an Application Password' );
			$uuid  = $minted[1]['uuid'];
			$ids   = static function ( $res ) {
				$data = $res->get_data();
				return is_array( $data ) ? array_map( 'intval', wp_list_pluck( $data, 'id' ) ) : array();
			};
			$total = static function ( $res ) {
				$headers = $res->get_headers();
				return isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : -1;
			};

			// 1. A substring of the hidden login, as it is the display name.
			$needle = 'r56hid' . $suffix;
			$cookie = asc_it_users_get( $admin, null, '/wp/v2/users', array( 'search' => $needle ) );
			asc_assert_same( array( $hidden ), $ids( $cookie ), 'cookie search finds the user' );
			$res = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'search'  => $needle,
					'_fields' => 'id',
				)
			);
			asc_assert_same( 200, $res->get_status(), 'AI search: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( array(), $ids( $res ), 'AI search matched a hidden display name (the login)' );
			asc_assert_same( 0, $total( $res ), 'AI X-WP-Total counted a hidden display name' );

			// 2. The suffix: every login and the named user's name carry it.
			$res = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'search'   => $suffix,
					'orderby'  => 'id',
					'per_page' => 100,
				)
			);
			asc_assert_same( 200, $res->get_status(), 'AI suffix search: ' . wp_json_encode( $res->get_data() ) );
			$found = $ids( $res );
			sort( $found );
			$want = array( $public, $named, $accent );
			sort( $want );
			asc_assert_same( $want, $found, 'AI search matches public authors and visible names only' );

			// 2b. A term that starts with a user's ID is no ID: MySQL casts
			// "<id>zq..." to <id>, which once matched that user whenever the
			// random suffix began with a digit (asc-flake56).
			$res = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'search'   => $public . 'zq' . $suffix,
					'per_page' => 100,
				)
			);
			asc_assert_same( 200, $res->get_status(), 'AI id-prefixed search: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( array(), $ids( $res ), 'AI search matched a user by an ID-prefixed term' );

			// 3. Sorting by name places the hidden name as an empty one:
			// first, before "ASC IT R56 Named ..." and "ascitr56pub...".
			$res = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'include'  => array( $named, $public, $hidden ),
					'orderby'  => 'name',
					'order'    => 'asc',
					'per_page' => 100,
				)
			);
			asc_assert_same( 200, $res->get_status(), 'AI name sort: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( array( $hidden, $named, $public ), $ids( $res ), 'AI name sort placed a hidden name by its login' );

			// 4. MCP wp_list_users, the same search.
			$mcp = static function ( array $args ) use ( $admin, $uuid ) {
				AI_Site_Connector_App_Password_Resolver::reset_cache();
				AI_Site_Connector_App_Password_Resolver::capture_uuid(
					get_userdata( $admin ),
					array(
						'uuid'   => $uuid,
						'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
					)
				);
				try {
					$res = asc_it_as_user(
						$admin,
						static function () use ( $args ) {
							return asc_it_mcp_call( 'wp_list_users', $args );
						}
					);
				} finally {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
				}
				asc_assert( ! $res['is_error'], 'wp_list_users: ' . wp_json_encode( $res['data'] ) );
				return array_map( 'intval', wp_list_pluck( is_array( $res['data'] ) ? $res['data'] : array(), 'id' ) );
			};
			asc_assert_same( array(), $mcp( array( 'search' => $needle ) ), 'wp_list_users matched a hidden display name (the login)' );
			$found = $mcp(
				array(
					'search'   => $suffix,
					'per_page' => 100,
				)
			);
			asc_assert_same( array( $hidden ), array_values( array_diff( array( $hidden ), $found ) ), 'wp_list_users search matched the hidden user' );
			asc_assert( in_array( $public, $found, true ) && in_array( $named, $found, true ), 'wp_list_users search still finds visible names: ' . wp_json_encode( $found ) );

			// 5. XML-RPC wp.getUsers sorted by display name.
			$prev = get_current_user_id();
			$api  = static function () {
				return true;
			};
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			try {
				$server = new wp_xmlrpc_server();
				$rows   = $server->wp_getUsers(
					array(
						1,
						$admin_login,
						$minted[0],
						array(
							'number'  => 500,
							'orderby' => 'display_name',
							'order'   => 'ASC',
							'role'    => 'editor',
						),
					)
				);
			} finally {
				remove_filter( 'application_password_is_api_request', $api );
				AI_Site_Connector_App_Password_Resolver::reset_cache();
				wp_set_current_user( $prev );
			}
			asc_assert( is_array( $rows ), 'wp.getUsers failed: ' . wp_json_encode( $rows ) );
			$order = array_values( array_intersect( array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) ), array( $hidden, $named, $public ) ) );
			asc_assert_same( array( $hidden, $named, $public ), $order, 'wp.getUsers placed a hidden name by its login' );

			// 6. A visible accented name stays searchable (Codex review).
			$res = asc_it_users_get( $admin, $uuid, '/wp/v2/users', array( 'search' => "jos\u{e9}" . $suffix ) );
			asc_assert_same( array( $accent ), $ids( $res ), 'AI search missed a visible accented name' );

			// 7. Once the hidden user publishes, its name is public: the
			// same search must not come from a stale user-query cache.
			$late  = asc_it_post(
				array(
					'post_title'  => 'ASC IT R56SEC late author',
					'post_author' => $hidden,
				)
			);
			$again = asc_it_users_get( $admin, $uuid, '/wp/v2/users', array( 'search' => $needle ) );
			wp_delete_post( $late, true );
			asc_assert_same( array( $hidden ), $ids( $again ), 'AI search kept a stale result after the user published' );
		} finally {
			if ( isset( $uuid ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $uuid );
			}
			wp_delete_post( $post, true );
			foreach ( array( $hidden, $public, $named, $accent, $admin ) as $id ) {
				asc_it_delete_user( $id );
			}
		}
	}
);
