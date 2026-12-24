<?php
/**
 * OAuth Bearer AI clients on core REST routes (R21SEC-01): the kill switch,
 * read-only mode and the Application Password / account credential guards
 * apply to a request an OAuth server plugin signed in with a Bearer token,
 * not only to Application Passwords.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Dispatch a core REST request as $user_id signed in the way an OAuth
 * server plugin does it (Authorization: Bearer, no Application Password),
 * on a site that advertises an OAuth authorization server.
 *
 * @return WP_REST_Response
 */
function asc_it_core_rest_as_bearer( $user_id, $method, $route, $params = array() ) {
	$issuer = static function () {
		return array( 'https://auth.example.test' );
	};
	$had    = array_key_exists( 'HTTP_AUTHORIZATION', $_SERVER );
	$prev   = $had ? $_SERVER['HTTP_AUTHORIZATION'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim.
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
	try {
		return asc_it_with_filter(
			'ai_site_connector_oauth_authorization_servers',
			$issuer,
			static function () use ( $user_id, $method, $route, $params ) {
				return asc_it_as_user(
					$user_id,
					static function () use ( $method, $route, $params ) {
						$req = new WP_REST_Request( $method, $route );
						$req->set_header( 'Authorization', 'Bearer TEST_FAKE_TOKEN' );
						if ( 'GET' === $method ) {
							$req->set_query_params( $params );
						} else {
							$req->set_body_params( $params );
						}
						return asc_it_response( rest_do_request( $req ) );
					}
				);
			}
		);
	} finally {
		if ( $had ) {
			$_SERVER['HTTP_AUTHORIZATION'] = $prev;
		} else {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		}
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

asc_it(
	'oauth bearer: kill switch, read-only mode and credential guards refuse a Bearer AI client on /wp/v2 (R21SEC-01)',
	function () {
		$editor = asc_it_user( 'editor' );
		$status = static function ( $res ) {
			return $res->get_status();
		};
		$code   = static function ( $res ) {
			$data = $res->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '';
		};
		$write  = array(
			'title'  => 'ASC IT bearer guard',
			'status' => 'draft',
		);
		try {
			asc_it_with_switches(
				true,
				false,
				true,
				function () use ( $editor, $write, $status, $code ) {
					$post = asc_it_core_rest_as_bearer( $editor, 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 503, $status( $post ), 'Bearer POST while disabled: ' . wp_json_encode( $post->get_data() ) );
					asc_assert_same( 'ai_site_connector_disabled', $code( $post ), 'Bearer disabled code' );
				}
			);
			asc_it_with_switches(
				false,
				true,
				true,
				function () use ( $editor, $write, $status, $code ) {
					$post = asc_it_core_rest_as_bearer( $editor, 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 'ai_site_connector_read_only', $code( $post ), 'Bearer POST in read-only mode' );
					$get = asc_it_core_rest_as_bearer( $editor, 'GET', '/wp/v2/posts' );
					asc_assert_same( 200, $status( $get ), 'Bearer GET in read-only mode' );
				}
			);
			asc_it_with_switches(
				false,
				false,
				true,
				function () use ( $editor, $status, $code ) {
					$mint = asc_it_core_rest_as_bearer( $editor, 'POST', '/wp/v2/users/me/application-passwords', array( 'name' => 'asc-it-bearer', 'app_id' => 'TEST_FAKE_APP' ) );
					asc_assert_same( 403, $status( $mint ), 'Bearer minted an Application Password: ' . wp_json_encode( $mint->get_data() ) );
					asc_assert_same( 'rest_forbidden_app_password_auth', $code( $mint ), 'Bearer mint code' );
					$email = asc_it_core_rest_as_bearer( $editor, 'POST', '/wp/v2/users/me', array( 'email' => 'asc-it-bearer@example.test' ) );
					asc_assert_same( 403, $status( $email ), 'Bearer changed the login email' );
				}
			);
			asc_assert_same( array(), WP_Application_Passwords::get_user_application_passwords( $editor ), 'no password was minted' );
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'oauth bearer: the plugin rotate-password route refuses a Bearer AI client (R22QA-01, R22SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		try {
			$created = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-bearer-rotate' ) );
			asc_assert( ! is_wp_error( $created ), 'could not mint fixture password' );
			$uuid   = (string) $created[1]['uuid'];
			$rotate = asc_it_with_switches(
				false,
				false,
				true,
				static function () use ( $admin, $uuid ) {
					return asc_it_core_rest_as_bearer(
						$admin,
						'POST',
						'/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/credentials/rotate-password',
						array(
							'user_id' => $admin,
							'uuid'    => $uuid,
						)
					);
				}
			);
			$data = $rotate->get_data();
			asc_assert_same( 403, $rotate->get_status(), 'Bearer rotated a password: ' . wp_json_encode( $data ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '', 'Bearer rotate code' );
			asc_assert_same( array( $uuid ), wp_list_pluck( (array) WP_Application_Passwords::get_user_application_passwords( $admin ), 'uuid' ), 'the password was neither replaced nor added to' );
		} finally {
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'oauth bearer: a Bearer AI publish writes a content_published row marked auth=oauth2_bearer (R22SEC-02, R22QA-02, R22SEC-03)',
	function () {
		$editor = asc_it_user( 'editor' );
		$id     = 0;
		try {
			$post = asc_it_with_switches(
				false,
				false,
				true,
				static function () use ( $editor ) {
					return asc_it_core_rest_as_bearer(
						$editor,
						'POST',
						'/wp/v2/posts',
						array(
							'title'  => 'ASC IT bearer publish',
							'status' => 'publish',
						)
					);
				}
			);
			asc_assert_same( 201, $post->get_status(), 'Bearer publish: ' . wp_json_encode( $post->get_data() ) );
			$data = $post->get_data();
			$id   = (int) $data['id'];
			$rows = array_values(
				array_filter(
					(array) AI_Site_Connector_Audit_Log::recent( 50, array( 'action' => 'content_published' ) ),
					static function ( $r ) use ( $id ) {
						return 'post' === $r->target_type && $id === (int) $r->target_id;
					}
				)
			);
			asc_assert_same( 1, count( $rows ), 'content_published rows for the Bearer publish' );
			asc_assert_same( '', (string) $rows[0]->app_password_uuid, 'no Application Password on the row' );
			asc_assert_same( 'oauth2_bearer', AI_Site_Connector_Audit_Log::row_auth( $rows[0] ), 'row marked as an OAuth Bearer client' );
		} finally {
			if ( $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $editor );
		}
	}
);
