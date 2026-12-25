<?php
/**
 * Commenter PII on core's /wp/v2/comments for AI credentials, against real
 * WordPress (R28QA-02, covers R27SEC-01): context=edit never carries the
 * email, IP or user agent; a search for an email or IP matches nothing and
 * counts nothing (also after an unrestricted cookie request cached the same
 * query); the author_email filter is refused.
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

asc_it(
	'core comments PII: AI credentials never get commenter email, IP or user agent, or a count that confirms one (R28QA-02, R27SEC-01)',
	function () {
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

			// 1. context=edit as an AI credential: the comment is there, the PII is not.
			$ai = asc_it_comments_get( $editor, $uuid, array( 'post' => $post, 'context' => 'edit' ) );
			asc_assert_same( 200, $ai->get_status(), 'AI edit context: ' . wp_json_encode( $ai->get_data() ) );
			asc_assert_same( array( $comment ), $ids( $ai ), 'AI sees the comment' );
			$item = $ai->get_data()[0];
			foreach ( array( 'author_email', 'author_ip', 'author_user_agent' ) as $field ) {
				asc_assert( ! array_key_exists( $field, $item ), $field . ' must be stripped' );
			}
			asc_assert_same( 'ASC IT PII Visitor', $item['author_name'], 'author name is kept' );
			$json = wp_json_encode( $ai->get_data() );
			asc_assert( false === strpos( $json, $email ) && false === strpos( $json, $ip ), 'PII leaked in the body' );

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
			wp_delete_comment( $comment, true );
			wp_delete_post( $post, true );
			if ( isset( $uuid ) ) {
				WP_Application_Passwords::delete_application_password( $editor, $uuid );
			}
			asc_it_delete_user( $editor );
		}
	}
);
