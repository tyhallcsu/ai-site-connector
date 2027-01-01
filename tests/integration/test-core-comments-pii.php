<?php
/**
 * Commenter PII on core's /wp/v2/comments for AI credentials, against real
 * WordPress (R28QA-02, covers R27SEC-01): context=edit never carries the
 * email, IP or user agent; a search for an email or IP matches nothing and
 * counts nothing (also after an unrestricted cookie request cached the same
 * query); the author_email filter is refused. No context carries the
 * Gravatar author_avatar_urls, a hash of the email (R29SEC-01). XML-RPC
 * wp.getComment / wp.getComments, signed in through core's real
 * Application Password path, drop author_email and author_ip for an AI
 * credential only (R29QA-01, covers R28QA-01 and R28SEC-01). WooCommerce
 * is not installed here, so its review filters are applied directly, with
 * the arguments its wc/v3 controller passes (R61SEC-01).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Dispatch GET /wp/v2/comments as $user_id, either as a plugin-minted
 * Application Password (an AI credential) or as a plain cookie session.
 *
 * @param int         $user_id User to act as.
 * @param string|null $uuid    Application Password UUID, or null for a cookie session.
 * @param array       $params  Query parameters.
 * @return WP_REST_Response
 */
function asc_it_comments_get( $user_id, $uuid, array $params ) {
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
			static function () use ( $params ) {
				$req = new WP_REST_Request( 'GET', '/wp/v2/comments' );
				$req->set_query_params( $params );
				return asc_it_response( rest_do_request( $req ) );
			}
		);
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

/**
 * Gravatar hashes core may put in an avatar URL for $email: md5 before
 * WordPress 6.8, sha256 from 6.8.
 *
 * @param string $email Commenter email.
 * @return string[]
 */
function asc_it_email_hashes( $email ) {
	$email = strtolower( trim( $email ) );
	return array( md5( $email ), hash( 'sha256', $email ) );
}

asc_it(
	'core comments PII: AI credentials never get commenter email, IP, user agent or avatar hash, or a count that confirms one (R28QA-02, R27SEC-01, R29SEC-01)',
	function () {
		$avatars = static function () {
			return '1';
		};
		$editor  = asc_it_user( 'editor' );
		$post    = asc_it_post();
		$email   = 'pii-asc-it-' . wp_generate_password( 6, false, false ) . '@example.test';
		$ip      = '192.0.2.77';
		$comment = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_author'       => 'ASC IT PII Visitor',
				'comment_author_email' => $email,
				'comment_author_IP'    => $ip,
				'comment_agent'        => 'ASC-IT-Agent/1.0',
				'comment_content'      => 'A perfectly ordinary remark.',
				'comment_approved'     => 1,
			)
		);
		asc_assert( is_int( $comment ) && $comment > 0, 'could not create comment fixture' );
		add_filter( 'pre_option_show_avatars', $avatars );
		try {
			$minted = WP_Application_Passwords::create_new_application_password(
				$editor,
				array(
					'name'   => 'asc-it-comments-pii',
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

			// Baseline: a cookie session (editor) still sees what core allows.
			$cookie = asc_it_comments_get( $editor, null, array( 'post' => $post, 'context' => 'edit' ) );
			asc_assert_same( 200, $cookie->get_status(), 'cookie edit context: ' . wp_json_encode( $cookie->get_data() ) );
			$row = $cookie->get_data()[0];
			asc_assert_same( $email, $row['author_email'], 'cookie session sees the email' );
			asc_assert_same( $ip, $row['author_ip'], 'cookie session sees the IP' );
			asc_assert( ! empty( $row['author_avatar_urls'] ), 'cookie session sees the avatar URLs (show_avatars on)' );

			// 1. context=edit as an AI credential: the comment is there, the PII is not.
			$ai = asc_it_comments_get( $editor, $uuid, array( 'post' => $post, 'context' => 'edit' ) );
			asc_assert_same( 200, $ai->get_status(), 'AI edit context: ' . wp_json_encode( $ai->get_data() ) );
			asc_assert_same( array( $comment ), $ids( $ai ), 'AI sees the comment' );
			$item = $ai->get_data()[0];
			foreach ( array( 'author_email', 'author_ip', 'author_user_agent', 'author_avatar_urls' ) as $field ) {
				asc_assert( ! array_key_exists( $field, $item ), $field . ' must be stripped' );
			}
			asc_assert_same( 'ASC IT PII Visitor', $item['author_name'], 'author name is kept' );
			$json = wp_json_encode( $ai->get_data() );
			asc_assert( false === strpos( $json, $email ) && false === strpos( $json, $ip ), 'PII leaked in the body' );

			// 1b. view context (the default) as an AI credential: no avatar URLs, so no email hash (R29SEC-01).
			$view = asc_it_comments_get( $editor, $uuid, array( 'post' => $post ) );
			asc_assert_same( 200, $view->get_status(), 'AI view context: ' . wp_json_encode( $view->get_data() ) );
			asc_assert_same( array( $comment ), $ids( $view ), 'AI sees the comment in view context' );
			asc_assert( ! array_key_exists( 'author_avatar_urls', $view->get_data()[0] ), 'author_avatar_urls must be stripped in view context' );
			foreach ( array( $json, wp_json_encode( $view->get_data() ) ) as $body ) {
				foreach ( asc_it_email_hashes( $email ) as $hash ) {
					asc_assert( false === strpos( $body, $hash ), 'email hash leaked in the body' );
				}
			}

			// 2. Search for the email / IP: the cookie session finds it (and
			// caches the query); the AI credential must not, even afterwards.
			foreach ( array( $email, $ip ) as $needle ) {
				$args = array( 'search' => $needle, 'post' => $post );
				$adm  = asc_it_comments_get( $editor, null, $args );
				asc_assert_same( array( $comment ), $ids( $adm ), 'cookie search finds ' . $needle );
				asc_assert_same( 1, $total( $adm ), 'cookie X-WP-Total for ' . $needle );

				$res = asc_it_comments_get( $editor, $uuid, $args );
				asc_assert_same( 200, $res->get_status(), 'AI search status: ' . wp_json_encode( $res->get_data() ) );
				asc_assert_same( array(), $ids( $res ), 'AI search for ' . $needle . ' returns no rows after a cached cookie search' );
				asc_assert_same( 0, $total( $res ), 'AI X-WP-Total for ' . $needle . ' is 0 after a cached cookie search' );

				// And the other way round: the restricted result must not poison the cookie cache.
				$again = asc_it_comments_get( $editor, null, $args );
				asc_assert_same( array( $comment ), $ids( $again ), 'cookie search still finds ' . $needle . ' after the AI search' );
			}

			// A search that matches the visible comment text still works for the AI credential.
			$text = asc_it_comments_get( $editor, $uuid, array( 'search' => 'ordinary remark', 'post' => $post ) );
			asc_assert_same( array( $comment ), $ids( $text ), 'AI search on content still matches' );
			asc_assert_same( 1, $total( $text ), 'AI X-WP-Total on content' );

			// 3. The exact author_email filter is refused outright.
			$filter = asc_it_comments_get( $editor, $uuid, array( 'author_email' => $email ) );
			asc_assert_same( 403, $filter->get_status(), 'author_email filter status: ' . wp_json_encode( $filter->get_data() ) );
			asc_assert_same( 'ai_site_connector_comment_pii_filter', $filter->get_data()['code'], 'author_email filter code' );
			asc_assert( false === strpos( wp_json_encode( $filter->get_data() ), $email ), 'refusal must not echo the email' );
		} finally {
			remove_filter( 'pre_option_show_avatars', $avatars );
			wp_delete_comment( $comment, true );
			wp_delete_post( $post, true );
			if ( isset( $uuid ) ) {
				WP_Application_Passwords::delete_application_password( $editor, $uuid );
			}
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'core comments PII: WooCommerce product review filters hide the reviewer email from AI credentials only (R61SEC-01)',
	function () {
		$editor = asc_it_user( 'editor' );
		$post   = asc_it_post();
		$email  = 'pii-asc-it-rv-' . wp_generate_password( 6, false, false ) . '@example.test';
		$review = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_author'       => 'ASC IT Reviewer',
				'comment_author_email' => $email,
				'comment_content'      => 'A sturdy product.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		$search = static function ( $needle ) use ( $post ) {
			$args         = apply_filters(
				'woocommerce_rest_product_review_query',
				array(
					'author_email'  => '',
					'search'        => $needle,
					'post__in'      => array( $post ),
					'number'        => 10,
					'no_found_rows' => false,
				),
				new WP_REST_Request( 'GET', '/wc/v3/products/reviews' )
			);
			$args['type'] = 'review';
			$query        = new WP_Comment_Query();
			$rows         = $query->query( $args );
			return array( array_map( 'intval', wp_list_pluck( $rows, 'comment_ID' ) ), (int) $query->found_comments );
		};
		$prepare = static function () use ( $review, $email ) {
			$data = array(
				'id'                   => $review,
				'reviewer'             => 'ASC IT Reviewer',
				'reviewer_email'       => $email,
				'reviewer_avatar_urls' => array( '24' => 'https://secure.gravatar.com/avatar/' . md5( $email ) ),
			);
			return apply_filters( 'woocommerce_rest_prepare_product_review', new WP_REST_Response( $data ), get_comment( $review ), new WP_REST_Request( 'GET', '/wc/v3/products/reviews' ) )->get_data();
		};
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		try {
			asc_assert( is_int( $review ) && $review > 0, 'could not create review fixture' );
			asc_it_as_user(
				$editor,
				static function () use ( $editor, $review, $email, $search, $prepare ) {
					asc_assert_same( array( array( $review ), 1 ), $search( $email ), 'cookie search finds the email' );
					asc_assert_same( $email, $prepare()['reviewer_email'], 'cookie session sees the email' );

					AI_Site_Connector_App_Password_Resolver::capture_uuid(
						get_userdata( $editor ),
						array(
							'uuid'   => 'asc-it-fake-review-uuid',
							'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
						)
					);
					asc_assert_same( array( array(), 0 ), $search( $email ), 'AI search for the email matches nothing, also after a cached cookie search' );
					asc_assert_same( array( array( $review ), 1 ), $search( 'sturdy' ), 'AI search on the review text still matches' );
					asc_assert_same(
						array(
							'id'       => $review,
							'reviewer' => 'ASC IT Reviewer',
						),
						$prepare(),
						'AI credential gets no email or avatar hash'
					);
				}
			);
		} finally {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			wp_delete_comment( $review, true );
			wp_delete_post( $post, true );
			asc_it_delete_user( $editor );
		}
	}
);

/**
 * Call an XML-RPC comment method on a fresh core server, signing in with
 * $password through core's real login (wp_authenticate, so the plugin
 * learns which Application Password signed in from
 * application_password_did_authenticate), as xmlrpc.php would.
 *
 * @param string $method   'wp_getComment' or 'wp_getComments'.
 * @param string $login    User login.
 * @param string $password Application Password.
 * @param mixed  $arg      Comment ID, or the wp.getComments filter struct.
 * @return mixed Core's result: an array, or an IXR_Error.
 */
function asc_it_xmlrpc_comments( $method, $login, $password, $arg ) {
	if ( ! class_exists( 'IXR_Value' ) ) {
		require_once ABSPATH . WPINC . '/class-IXR.php';
	}
	if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
	}
	$prev = get_current_user_id();
	$api  = static function () {
		return true;
	};
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	add_filter( 'application_password_is_api_request', $api );
	try {
		$server = new wp_xmlrpc_server();
		return $server->$method( array( 1, $login, $password, $arg ) );
	} finally {
		remove_filter( 'application_password_is_api_request', $api );
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		wp_set_current_user( $prev );
	}
}

asc_it(
	'core comments PII: XML-RPC wp.getComment / wp.getComments drop commenter email and IP for AI credentials only (R29QA-01, R28QA-01, R28SEC-01)',
	function () {
		$editor  = asc_it_user( 'editor' );
		$login   = get_userdata( $editor )->user_login;
		$post    = asc_it_post();
		$email   = 'pii-asc-it-xr-' . wp_generate_password( 6, false, false ) . '@example.test';
		$ip      = '192.0.2.78';
		$comment = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_author'       => 'ASC IT XML-RPC Visitor',
				'comment_author_email' => $email,
				'comment_author_IP'    => $ip,
				'comment_content'      => 'An XML-RPC visible remark.',
				'comment_approved'     => 1,
			)
		);
		asc_assert( is_int( $comment ) && $comment > 0, 'could not create comment fixture' );
		$minted = WP_Application_Passwords::create_new_application_password(
			$editor,
			array(
				'name'   => 'asc-it-xmlrpc-comments-minted',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		$plain  = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-xmlrpc-comments-plain' ) );
		try {
			asc_assert( is_array( $minted ) && is_array( $plain ), 'could not mint Application Passwords' );
			$find = static function ( $rows ) use ( $comment ) {
				asc_assert( is_array( $rows ), 'wp.getComments failed: ' . wp_json_encode( $rows ) );
				foreach ( $rows as $row ) {
					if ( (int) $row['comment_id'] === $comment ) {
						return $row;
					}
				}
				asc_assert( false, 'comment missing from wp.getComments' );
				return array();
			};
			$filter = array( 'post_id' => $post );

			// A plain Application Password still gets what core returns.
			$one = asc_it_xmlrpc_comments( 'wp_getComment', $login, $plain[0], $comment );
			asc_assert( is_array( $one ), 'plain wp.getComment failed: ' . wp_json_encode( $one ) );
			asc_assert_same( $email, $one['author_email'], 'plain password sees the email (wp.getComment)' );
			asc_assert_same( $ip, $one['author_ip'], 'plain password sees the IP (wp.getComment)' );
			$row = $find( asc_it_xmlrpc_comments( 'wp_getComments', $login, $plain[0], $filter ) );
			asc_assert_same( $email, $row['author_email'], 'plain password sees the email (wp.getComments)' );
			asc_assert_same( $ip, $row['author_ip'], 'plain password sees the IP (wp.getComments)' );

			// The AI credential gets the comment without the commenter's email or IP.
			$one = asc_it_xmlrpc_comments( 'wp_getComment', $login, $minted[0], $comment );
			asc_assert( is_array( $one ), 'AI wp.getComment failed: ' . wp_json_encode( $one ) );
			$row = $find( asc_it_xmlrpc_comments( 'wp_getComments', $login, $minted[0], $filter ) );
			foreach ( array( 'wp.getComment' => $one, 'wp.getComments' => $row ) as $label => $item ) {
				asc_assert_same( 'ASC IT XML-RPC Visitor', $item['author'], $label . ' keeps the author name' );
				foreach ( array( 'author_email', 'author_ip', 'author_user_agent' ) as $field ) {
					asc_assert( ! array_key_exists( $field, $item ), $label . ': ' . $field . ' must be stripped' );
				}
				$json = wp_json_encode( $item );
				asc_assert( false === strpos( $json, $email ) && false === strpos( $json, $ip ), $label . ': PII leaked' );
			}
		} finally {
			wp_delete_comment( $comment, true );
			wp_delete_post( $post, true );
			foreach ( array( $minted, $plain ) as $pw ) {
				if ( is_array( $pw ) && isset( $pw[1]['uuid'] ) ) {
					WP_Application_Passwords::delete_application_password( $editor, $pw[1]['uuid'] );
				}
			}
			asc_it_delete_user( $editor );
		}
	}
);
