<?php
/**
 * Other users' personal data on core's /wp/v2/users and XML-RPC
 * wp.getUsers for AI credentials, against real WordPress (R30SEC-01): an
 * Administrator's AI credential (list_users) never gets another user's
 * email, login name, real name, nickname, registration date or Gravatar
 * hash, and a search for an email (an "@" makes WP_User_Query match
 * user_email) or a login name matches nothing and counts nothing. Cookie
 * sessions and plain Application Passwords still see what core allows.
 * wp.getUsers never sorts by login name or email for an AI credential
 * either (R31QA-01). Core's block renderer never draws another user's
 * avatar or author block for an AI credential without list_users, and
 * never a Gravatar email hash for one with it (R32SEC-01). No name, slug,
 * author link or revision author name carries a non-author's login name
 * (core's default display name and slug) to an AI client (R33SEC-01,
 * R33SEC-02).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Dispatch a GET on core's users route as $user_id, either as a
 * plugin-minted Application Password (an AI credential) or as a cookie
 * session.
 *
 * @param int         $user_id User to act as.
 * @param string|null $uuid    Application Password UUID, or null for a cookie session.
 * @param string      $route   REST route.
 * @param array       $params  Query parameters.
 * @return WP_REST_Response
 */
function asc_it_users_get( $user_id, $uuid, $route, array $params ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	if ( null !== $uuid ) {
		AI_Site_Connector_App_Password_Resolver::capture_uuid(
			get_userdata( $user_id ),
			array(
				'uuid'   => $uuid,
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
	}
	try {
		return asc_it_as_user(
			$user_id,
			static function () use ( $route, $params ) {
				$req = new WP_REST_Request( 'GET', $route );
				$req->set_query_params( $params );
				return asc_it_response( rest_do_request( $req ) );
			}
		);
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

/**
 * Create the user whose data must stay hidden: login, slug and display
 * name all differ, so a login search can only match through user_login.
 *
 * @return array{0:int,1:string,2:string} ID, login, email.
 */
function asc_it_pii_target_user() {
	$suffix = strtolower( wp_generate_password( 6, false, false ) );
	$login  = 'ascitlogin' . $suffix;
	$email  = 'user-pii-asc-it-' . $suffix . '@example.test';
	$id     = wp_insert_user(
		array(
			'user_login'    => $login,
			'user_pass'     => wp_generate_password( 24 ),
			'user_email'    => $email,
			'user_nicename' => 'asc-it-public-slug-' . $suffix,
			'display_name'  => 'ASC IT Public Name',
			'first_name'    => 'Privatefirst',
			'last_name'     => 'Privatelast',
			'role'          => 'author',
		)
	);
	asc_assert( is_int( $id ), 'could not create target user' );
	return array( $id, $login, $email );
}

asc_it(
	'core users PII: AI credentials never get another user\'s email, login or names, or a search count that confirms one (R30SEC-01)',
	function () {
		$avatars = static function () {
			return '1';
		};
		$admin                        = asc_it_user( 'administrator' );
		list( $target, $login, $email ) = asc_it_pii_target_user();
		add_filter( 'pre_option_show_avatars', $avatars );
		try {
			$minted = WP_Application_Passwords::create_new_application_password(
				$admin,
				array(
					'name'   => 'asc-it-users-pii',
					'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
				)
			);
			asc_assert( is_array( $minted ) && isset( $minted[1]['uuid'] ), 'could not mint an Application Password' );
			$uuid = $minted[1]['uuid'];
			$ids  = static function ( $res ) {
				$data = $res->get_data();
				return is_array( $data ) ? array_map( 'intval', wp_list_pluck( $data, 'id' ) ) : array();
			};
			$total = static function ( $res ) {
				$headers = $res->get_headers();
				return isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : -1;
			};
			$single = '/wp/v2/users/' . $target;

			// Baseline: the administrator's cookie session sees what core allows.
			$cookie = asc_it_users_get( $admin, null, $single, array( 'context' => 'edit' ) );
			asc_assert_same( 200, $cookie->get_status(), 'cookie edit context: ' . wp_json_encode( $cookie->get_data() ) );
			asc_assert_same( $email, $cookie->get_data()['email'], 'cookie session sees the email' );
			asc_assert_same( $login, $cookie->get_data()['username'], 'cookie session sees the login' );

			// 1. context=edit as an AI credential, single user and collection: no PII.
			$hidden = array( 'username', 'email', 'first_name', 'last_name', 'nickname', 'registered_date', 'avatar_urls' );
			$one    = asc_it_users_get( $admin, $uuid, $single, array( 'context' => 'edit' ) );
			asc_assert_same( 200, $one->get_status(), 'AI single edit context: ' . wp_json_encode( $one->get_data() ) );
			$list = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'context'  => 'edit',
					'include'  => array( $target ),
					'per_page' => 100,
				)
			);
			asc_assert_same( 200, $list->get_status(), 'AI list edit context: ' . wp_json_encode( $list->get_data() ) );
			asc_assert_same( array( $target ), $ids( $list ), 'AI sees the user in the list' );
			$view = asc_it_users_get( $admin, $uuid, $single, array() );
			asc_assert_same( 200, $view->get_status(), 'AI view context: ' . wp_json_encode( $view->get_data() ) );
			foreach ( array( $one->get_data(), $list->get_data()[0], $view->get_data() ) as $item ) {
				foreach ( $hidden as $field ) {
					asc_assert( ! array_key_exists( $field, $item ), $field . ' must be stripped' );
				}
				asc_assert_same( 'ASC IT Public Name', $item['name'], 'display name is kept' );
				$json = wp_json_encode( $item );
				asc_assert( false === strpos( $json, $email ) && false === strpos( $json, $login ), 'email or login leaked in the body' );
				asc_assert( false === strpos( $json, 'Privatefirst' ) && false === strpos( $json, 'Privatelast' ), 'real name leaked in the body' );
				foreach ( array( md5( $email ), hash( 'sha256', $email ) ) as $hash ) {
					asc_assert( false === strpos( $json, $hash ), 'email hash leaked in the body' );
				}
			}
			asc_assert( isset( $one->get_data()['roles'] ), 'roles are kept for a list_users credential' );

			// 1b. The AI credential still sees its own record (users/me).
			$me = asc_it_users_get( $admin, $uuid, '/wp/v2/users/me', array( 'context' => 'edit' ) );
			asc_assert_same( 200, $me->get_status(), 'AI users/me: ' . wp_json_encode( $me->get_data() ) );
			asc_assert_same( get_userdata( $admin )->user_email, $me->get_data()['email'], 'own email is kept' );

			// 2. Search for the email ("@": core matches user_email) or the
			// login: the cookie session finds the user, the AI credential not.
			foreach ( array( $email, $login ) as $needle ) {
				$args = array(
					'search'   => $needle,
					'per_page' => 100,
				);
				$adm  = asc_it_users_get( $admin, null, '/wp/v2/users', $args );
				asc_assert_same( array( $target ), $ids( $adm ), 'cookie search finds ' . $needle );
				$res = asc_it_users_get( $admin, $uuid, '/wp/v2/users', $args + array( '_fields' => 'id' ) );
				asc_assert_same( 200, $res->get_status(), 'AI search status: ' . wp_json_encode( $res->get_data() ) );
				asc_assert_same( array(), $ids( $res ), 'AI search for ' . $needle . ' returns no rows' );
				asc_assert_same( 0, $total( $res ), 'AI X-WP-Total for ' . $needle . ' is 0' );
			}

			// A search on the visible display name still works for the AI credential.
			$name = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'search'   => 'ASC IT Public Name',
					'per_page' => 100,
				)
			);
			asc_assert_same( array( $target ), $ids( $name ), 'AI search on the display name still matches' );
		} finally {
			remove_filter( 'pre_option_show_avatars', $avatars );
			if ( isset( $uuid ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $uuid );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'core users PII: XML-RPC wp.getUsers drops other users\' email and login for AI credentials only (R30SEC-01)',
	function () {
		if ( ! class_exists( 'IXR_Value' ) ) {
			require_once ABSPATH . WPINC . '/class-IXR.php';
		}
		if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		}
		$admin                        = asc_it_user( 'administrator' );
		$admin_login                  = get_userdata( $admin )->user_login;
		list( $target, $login, $email ) = asc_it_pii_target_user();
		$minted                       = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-xmlrpc-users-minted',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		$plain                        = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-xmlrpc-users-plain' ) );
		$call                         = static function ( $password ) use ( $admin_login ) {
			$prev = get_current_user_id();
			$api  = static function () {
				return true;
			};
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			try {
				$server = new wp_xmlrpc_server();
				return $server->wp_getUsers( array( 1, $admin_login, $password, array( 'number' => 500 ) ) );
			} finally {
				remove_filter( 'application_password_is_api_request', $api );
				AI_Site_Connector_App_Password_Resolver::reset_cache();
				wp_set_current_user( $prev );
			}
		};
		$find                         = static function ( $rows ) use ( $target ) {
			asc_assert( is_array( $rows ), 'wp.getUsers failed: ' . wp_json_encode( $rows ) );
			foreach ( $rows as $row ) {
				if ( (int) $row['user_id'] === $target ) {
					return $row;
				}
			}
			asc_assert( false, 'user missing from wp.getUsers' );
			return array();
		};
		try {
			asc_assert( is_array( $minted ) && is_array( $plain ), 'could not mint Application Passwords' );

			$row = $find( $call( $plain[0] ) );
			asc_assert_same( $email, $row['email'], 'plain password sees the email' );
			asc_assert_same( $login, $row['username'], 'plain password sees the login' );

			$row = $find( $call( $minted[0] ) );
			asc_assert_same( 'ASC IT Public Name', $row['display_name'], 'AI keeps the display name' );
			foreach ( array( 'username', 'email', 'first_name', 'last_name', 'nickname', 'registered' ) as $field ) {
				asc_assert( ! array_key_exists( $field, $row ), 'wp.getUsers: ' . $field . ' must be stripped' );
			}
			$json = wp_json_encode( $row );
			asc_assert( false === strpos( $json, $email ) && false === strpos( $json, $login ), 'wp.getUsers: PII leaked' );
		} finally {
			foreach ( array( $minted, $plain ) as $pw ) {
				if ( is_array( $pw ) && isset( $pw[1]['uuid'] ) ) {
					WP_Application_Passwords::delete_application_password( $admin, $pw[1]['uuid'] );
				}
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'core users PII: XML-RPC wp.getUsers never sorts by login name or email for AI credentials (R31QA-01)',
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
		// Login and email both sort one way, the display name the other
		// way, so every AI assertion below fails if either order leaks.
		$make  = static function ( $login, $email, $name ) {
			$id = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_pass'    => wp_generate_password( 24 ),
					'user_email'   => $email,
					'display_name' => $name,
					'role'         => 'subscriber',
				)
			);
			asc_assert( is_int( $id ), 'could not create user ' . $login );
			return $id;
		};
		$first = $make( 'aaaascitorder' . $suffix, 'aaa-asc-it-order-' . $suffix . '@example.test', 'ZZZ ASC IT Order ' . $suffix );
		$last  = $make( 'zzzascitorder' . $suffix, 'zzz-asc-it-order-' . $suffix . '@example.test', 'AAA ASC IT Order ' . $suffix );
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-xmlrpc-users-order-minted',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		$plain  = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-xmlrpc-users-order-plain' ) );
		// IDs of the two users, in the order wp.getUsers returned them.
		$order = static function ( $password, array $filter ) use ( $admin_login, $first, $last ) {
			$prev = get_current_user_id();
			$api  = static function () {
				return true;
			};
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			try {
				$server = new wp_xmlrpc_server();
				$rows   = $server->wp_getUsers( array( 1, $admin_login, $password, $filter + array( 'number' => 1000 ) ) );
			} finally {
				remove_filter( 'application_password_is_api_request', $api );
				AI_Site_Connector_App_Password_Resolver::reset_cache();
				wp_set_current_user( $prev );
			}
			asc_assert( is_array( $rows ), 'wp.getUsers failed: ' . wp_json_encode( $rows ) );
			$ids = array();
			foreach ( $rows as $row ) {
				if ( in_array( (int) $row['user_id'], array( $first, $last ), true ) ) {
					$ids[] = (int) $row['user_id'];
				}
			}
			return $ids;
		};
		try {
			asc_assert( is_array( $minted ) && is_array( $plain ), 'could not mint Application Passwords' );

			// Baseline: a plain Application Password gets core's order.
			asc_assert_same( array( $first, $last ), $order( $plain[0], array() ), 'plain password: default order is by login' );
			asc_assert_same( array( $first, $last ), $order( $plain[0], array( 'orderby' => 'email' ) ), 'plain password: orderby=email' );
			asc_assert_same( array( $first, $last ), $order( $plain[0], array( 'orderby' => 'login' ) ), 'plain password: orderby=login' );

			// AI credential: always the display-name order, direction kept.
			asc_assert_same( array( $last, $first ), $order( $minted[0], array() ), 'AI: no orderby sorts by display name, not login' );
			asc_assert_same( array( $last, $first ), $order( $minted[0], array( 'orderby' => 'email' ) ), 'AI: orderby=email sorts by display name' );
			asc_assert_same( array( $last, $first ), $order( $minted[0], array( 'orderby' => 'login' ) ), 'AI: orderby=login sorts by display name' );
			asc_assert_same(
				array( $first, $last ),
				$order(
					$minted[0],
					array(
						'orderby' => 'user_email',
						'order'   => 'DESC',
					)
				),
				'AI: orderby=user_email order=DESC sorts by display name, descending'
			);
		} finally {
			foreach ( array( $minted, $plain ) as $pw ) {
				if ( is_array( $pw ) && isset( $pw[1]['uuid'] ) ) {
					WP_Application_Passwords::delete_application_password( $admin, $pw[1]['uuid'] );
				}
			}
			asc_it_delete_user( $first );
			asc_it_delete_user( $last );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'core block renderer: AI credentials get no other user\'s avatar, login or Gravatar hash (R32SEC-01)',
	function () {
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'core/avatar' ) ) {
			// core/avatar arrived in WordPress 6.0: nothing to render before it.
			return;
		}
		$avatars                        = static function () {
			return '1';
		};
		$admin                          = asc_it_user( 'administrator' );
		$operator                       = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		list( $target, $login, $email ) = asc_it_pii_target_user();
		// Display name left at the login name, as core does by default.
		wp_update_user(
			array(
				'ID'           => $target,
				'display_name' => $login,
			)
		);
		$post = wp_insert_post(
			array(
				'post_title'  => 'ASC IT R32SEC post',
				'post_status' => 'draft',
				'post_author' => $target,
			)
		);
		add_filter( 'pre_option_show_avatars', $avatars );
		$hashes = array( md5( $email ), hash( 'sha256', $email ) );
		$leaks  = static function ( $res ) use ( $hashes, $login ) {
			$json = wp_json_encode( $res->get_data() );
			foreach ( $hashes as $hash ) {
				if ( false !== strpos( $json, $hash ) ) {
					return 'hash';
				}
			}
			return false !== strpos( $json, $login ) ? 'login' : '';
		};
		try {
			asc_assert( is_int( $post ) && $post > 0, 'could not create post' );
			$minted = array();
			foreach ( array( $admin, $operator ) as $uid ) {
				$pw = WP_Application_Passwords::create_new_application_password(
					$uid,
					array(
						'name'   => 'asc-it-block-renderer',
						'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
					)
				);
				asc_assert( is_array( $pw ) && isset( $pw[1]['uuid'] ), 'could not mint an Application Password' );
				$minted[ $uid ] = $pw[1]['uuid'];
			}
			$avatar = array(
				'context'    => 'edit',
				'attributes' => array( 'userId' => $target ),
			);
			$author = array(
				'context'    => 'edit',
				'post_id'    => $post,
				'attributes' => array( 'showAvatar' => true ),
			);

			// Baseline: the administrator's cookie session gets core's markup, hash included.
			$cookie = asc_it_users_get( $admin, null, '/wp/v2/block-renderer/core/avatar', $avatar );
			asc_assert_same( 200, $cookie->get_status(), 'cookie avatar: ' . wp_json_encode( $cookie->get_data() ) );
			asc_assert_same( 'hash', $leaks( $cookie ), 'cookie session sees core\'s Gravatar URL' );

			// 1. The AI Site Operator (edit_posts, no list_users) is refused another user's avatar and author.
			$res = asc_it_users_get( $operator, $minted[ $operator ], '/wp/v2/block-renderer/core/avatar', $avatar );
			asc_assert_same( 403, $res->get_status(), 'operator avatar: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( 'ai_site_connector_user_pii_block', $res->get_data()['code'], 'operator avatar refusal code' );
			asc_assert_same( '', $leaks( $res ), 'operator avatar refusal leaks nothing' );
			$res = asc_it_users_get( $operator, $minted[ $operator ], '/wp/v2/block-renderer/core/post-author', $author );
			asc_assert_same( 403, $res->get_status(), 'operator post-author: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( '', $leaks( $res ), 'operator post-author refusal leaks nothing' );

			// 1a. A name parameter outranks the route's block name (Codex review).
			$res = asc_it_users_get( $operator, $minted[ $operator ], '/wp/v2/block-renderer/core/paragraph', $avatar + array( 'name' => 'core/avatar' ) );
			asc_assert_same( 403, $res->get_status(), 'operator name override: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( '', $leaks( $res ), 'operator name override leaks nothing' );

			// 1c. The same blocks nested in core/post-content of the operator's
			// own draft render empty (R32SEC-01 review), and so does that
			// draft's content.rendered on the posts route.
			$draft = wp_insert_post(
				array(
					'post_title'   => 'ASC IT R32SEC nested',
					'post_status'  => 'draft',
					'post_author'  => $operator,
					'post_content' => '<!-- wp:avatar {"userId":' . $target . '} /--><!-- wp:group --><div class="wp-block-group"><!-- wp:avatar {"userId":' . $target . '} /--></div><!-- /wp:group -->',
				)
			);
			asc_assert( is_int( $draft ) && $draft > 0, 'could not create nested draft' );
			try {
				$res = asc_it_users_get(
					$operator,
					$minted[ $operator ],
					'/wp/v2/block-renderer/core/post-content',
					array(
						'context' => 'edit',
						'post_id' => $draft,
					)
				);
				asc_assert_same( 200, $res->get_status(), 'operator post-content: ' . wp_json_encode( $res->get_data() ) );
				asc_assert_same( '', $leaks( $res ), 'operator post-content leaks nothing: ' . wp_json_encode( $res->get_data() ) );
				$res = asc_it_users_get( $operator, $minted[ $operator ], '/wp/v2/posts/' . $draft, array( 'context' => 'edit' ) );
				asc_assert_same( 200, $res->get_status(), 'operator own draft: ' . wp_json_encode( $res->get_data() ) );
				asc_assert_same( '', $leaks( $res ), 'operator own draft content.rendered leaks nothing' );
				$res = asc_it_users_get( $admin, null, '/wp/v2/block-renderer/core/post-content', array( 'context' => 'edit', 'post_id' => $draft ) );
				asc_assert_same( 'hash', $leaks( $res ), 'cookie session renders the nested avatar as core does' );
			} finally {
				wp_delete_post( $draft, true );
			}

			// 1b. Its own avatar still renders, hash-free for nobody else's.
			$own = asc_it_users_get( $operator, $minted[ $operator ], '/wp/v2/block-renderer/core/avatar', array( 'context' => 'edit', 'attributes' => array( 'userId' => $operator ) ) );
			asc_assert_same( 200, $own->get_status(), 'operator own avatar: ' . wp_json_encode( $own->get_data() ) );

			// 2. An Administrator's AI credential (list_users) renders the block, but with no hash.
			$res = asc_it_users_get( $admin, $minted[ $admin ], '/wp/v2/block-renderer/core/avatar', $avatar );
			asc_assert_same( 200, $res->get_status(), 'admin AI avatar: ' . wp_json_encode( $res->get_data() ) );
			asc_assert( false !== strpos( wp_json_encode( $res->get_data() ), 'gravatar.com\\/avatar\\/?s=' ), 'admin AI avatar is the hash-free default: ' . wp_json_encode( $res->get_data() ) );
			asc_assert( 'hash' !== $leaks( $res ), 'admin AI avatar carries no email hash' );

			// 3. get_avatar_url() itself, during an AI request.
			AI_Site_Connector_App_Password_Resolver::capture_uuid(
				get_userdata( $operator ),
				array(
					'uuid'   => $minted[ $operator ],
					'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
				)
			);
			$urls = asc_it_as_user(
				$operator,
				static function () use ( $target, $email, $operator ) {
					return array( get_avatar_url( $target ), get_avatar_url( $email ), get_avatar_url( $operator ) );
				}
			);
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			foreach ( array( $urls[0], $urls[1] ) as $url ) {
				foreach ( $hashes as $hash ) {
					asc_assert( false === strpos( $url, $hash ), 'get_avatar_url leaks the hash: ' . $url );
				}
			}
			$own_email = strtolower( trim( get_userdata( $operator )->user_email ) ); // Gravatar hashes the lower-cased address.
			asc_assert( false !== strpos( $urls[2], md5( $own_email ) ) || false !== strpos( $urls[2], hash( 'sha256', $own_email ) ), 'own avatar keeps its Gravatar: ' . $urls[2] );
			$plain = asc_it_as_user(
				$operator,
				static function () use ( $target ) {
					return get_avatar_url( $target );
				}
			);
			asc_assert( false !== strpos( $plain, md5( $email ) ) || false !== strpos( $plain, hash( 'sha256', $email ) ), 'cookie session keeps core\'s Gravatar: ' . $plain );
		} finally {
			remove_filter( 'pre_option_show_avatars', $avatars );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			if ( isset( $minted ) ) {
				foreach ( $minted as $uid => $uuid ) {
					WP_Application_Passwords::delete_application_password( $uid, $uuid );
				}
			}
			if ( is_int( $post ) && $post > 0 ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $operator );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'core users PII: a list_users AI credential gets no name, slug or author link that carries a non-author\'s login (R33SEC-02)',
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
		$login       = 'ascitr33slug' . $suffix;
		// Core's defaults: display name and nickname are the login, the
		// nicename is sanitize_title() of it. No published posts.
		$target = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'asc-it-r33-slug-' . $suffix . '@example.test',
				'role'       => 'editor',
			)
		);
		asc_assert( is_int( $target ), 'could not create target user' );
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r33-users',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		try {
			asc_assert( is_array( $minted ) && isset( $minted[1]['uuid'] ), 'could not mint an Application Password' );
			$uuid = $minted[1]['uuid'];

			// Baseline: the cookie session sees the name and slug.
			$cookie = asc_it_users_get( $admin, null, '/wp/v2/users/' . $target, array() );
			asc_assert_same( $login, $cookie->get_data()['slug'], 'cookie session sees the slug' );

			$one  = asc_it_users_get( $admin, $uuid, '/wp/v2/users/' . $target, array( 'context' => 'edit' ) );
			$list = asc_it_users_get(
				$admin,
				$uuid,
				'/wp/v2/users',
				array(
					'include'  => array( $target ),
					'per_page' => 100,
				)
			);
			asc_assert_same( 200, $one->get_status(), 'AI single: ' . wp_json_encode( $one->get_data() ) );
			asc_assert_same( 200, $list->get_status(), 'AI list: ' . wp_json_encode( $list->get_data() ) );
			asc_assert_same( 1, count( $list->get_data() ), 'AI still sees the user' );
			foreach ( array( $one->get_data(), $list->get_data()[0] ) as $item ) {
				asc_assert_same( $target, (int) $item['id'], 'user id is kept' );
				asc_assert( false === stripos( wp_json_encode( $item ), $login ), 'REST users leaked a login as name, slug or link: ' . wp_json_encode( $item ) );
			}

			// An exact slug lookup cannot confirm the hidden slug either
			// (Codex review); the cookie session still finds the user.
			$slug_args = array(
				'slug'    => array( $login ),
				'include' => array( $target ),
			);
			$cookie    = asc_it_users_get( $admin, null, '/wp/v2/users', $slug_args );
			asc_assert_same( array( $target ), array_map( 'intval', wp_list_pluck( $cookie->get_data(), 'id' ) ), 'cookie slug lookup finds the user' );
			$guess = asc_it_users_get( $admin, $uuid, '/wp/v2/users', $slug_args );
			asc_assert_same( 200, $guess->get_status(), 'AI slug lookup: ' . wp_json_encode( $guess->get_data() ) );
			asc_assert_same( array(), $guess->get_data(), 'a slug lookup confirmed a non-author\'s slug for an AI credential' );

			// XML-RPC wp.getUsers.
			$prev = get_current_user_id();
			$api  = static function () {
				return true;
			};
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			try {
				$server = new wp_xmlrpc_server();
				$rows   = $server->wp_getUsers( array( 1, $admin_login, $minted[0], array( 'number' => 500 ) ) );
			} finally {
				remove_filter( 'application_password_is_api_request', $api );
				AI_Site_Connector_App_Password_Resolver::reset_cache();
				wp_set_current_user( $prev );
			}
			asc_assert( is_array( $rows ), 'wp.getUsers failed: ' . wp_json_encode( $rows ) );
			$found = false;
			foreach ( $rows as $row ) {
				if ( (int) $row['user_id'] === $target ) {
					$found = true;
					asc_assert( false === stripos( wp_json_encode( $row ), $login ), 'wp.getUsers leaked a login as display name or nicename: ' . wp_json_encode( $row ) );
				}
			}
			asc_assert( $found, 'user missing from wp.getUsers' );

			// MCP wp_list_users (list_users: every user).
			$seen = false;
			for ( $page = 1; $page <= 50 && ! $seen; $page++ ) {
				// As the AI credential: the hiding is for AI clients only (R34QA-01).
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
						static function () use ( $page ) {
							return asc_it_mcp_call(
								'wp_list_users',
								array(
									'role'     => 'editor',
									'per_page' => 100,
									'page'     => $page,
								)
							);
						}
					);
				} finally {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
				}
				asc_assert( ! $res['is_error'], 'wp_list_users: ' . wp_json_encode( $res['data'] ) );
				$items = is_array( $res['data'] ) ? $res['data'] : array();
				if ( array() === $items ) {
					break;
				}
				foreach ( $items as $row ) {
					if ( (int) $row['id'] === $target ) {
						$seen = true;
						asc_assert( false === stripos( wp_json_encode( $row ), $login ), 'wp_list_users leaked a login as name, slug or url: ' . wp_json_encode( $row ) );
					}
				}
			}
			asc_assert( $seen, 'user missing from wp_list_users' );
		} finally {
			if ( isset( $uuid ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $uuid );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'mcp wp_list_revisions: an AI Site Operator never gets the login of an admin who revised its draft (R33SEC-01)',
	function () {
		$admin    = asc_it_user( 'administrator' );
		$operator = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$login    = get_userdata( $admin )->user_login;
		asc_assert_same( $login, get_userdata( $admin )->display_name, 'core default display name is the login' );
		$post = wp_insert_post(
			array(
				'post_title'   => 'ASC IT R33SEC revisions',
				'post_content' => 'one',
				'post_status'  => 'draft',
				'post_author'  => $operator,
			)
		);
		try {
			asc_assert( is_int( $post ) && $post > 0, 'could not create post' );
			asc_it_as_user(
				$admin,
				static function () use ( $post ) {
					wp_update_post(
						array(
							'ID'           => $post,
							'post_content' => 'two',
						)
					);
				}
			);
			// As an AI credential: the hiding is for AI clients only (R34QA-01).
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Resolver::capture_uuid(
				get_userdata( $operator ),
				array(
					'uuid'   => wp_generate_uuid4(),
					'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
				)
			);
			try {
				$res = asc_it_as_user(
					$operator,
					static function () use ( $post ) {
						return asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => $post ) );
					}
				);
			} finally {
				AI_Site_Connector_App_Password_Resolver::reset_cache();
			}
			asc_assert( ! $res['is_error'], 'wp_list_revisions: ' . wp_json_encode( $res['data'] ) );
			if ( ! wp_revisions_enabled( get_post( $post ) ) ) {
				return;
			}
			$by_admin = array_values(
				array_filter(
					(array) $res['data']['revisions'],
					static function ( $row ) use ( $admin ) {
						return (int) $row['author'] === $admin;
					}
				)
			);
			asc_assert( array() !== $by_admin, 'the admin\'s revision is listed: ' . wp_json_encode( $res['data'] ) );
			asc_assert( false === stripos( wp_json_encode( $res['data'] ), $login ), 'wp_list_revisions leaked an admin login as author_name: ' . wp_json_encode( $res['data'] ) );
		} finally {
			if ( is_int( $post ) ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $operator );
			asc_it_delete_user( $admin );
		}
	}
);
