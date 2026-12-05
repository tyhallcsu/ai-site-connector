<?php
/**
 * Kill switch and read-only mode on core REST routes and XML-RPC for AI
 * credentials (SEC2-01).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Dispatch a core REST request as $user_id authenticated with the given
 * Application Password, and return the normalised response.
 *
 * @return WP_REST_Response
 */
function asc_it_core_rest_as_password( $user_id, $uuid, $app_id, $method, $route, $params = array() ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	AI_Site_Connector_App_Password_Resolver::capture_uuid(
		get_userdata( $user_id ),
		array(
			'uuid'   => $uuid,
			'app_id' => $app_id,
		)
	);
	try {
		return asc_it_as_user(
			$user_id,
			static function () use ( $method, $route, $params ) {
				$req = new WP_REST_Request( $method, $route );
				if ( 'GET' === $method ) {
					$req->set_query_params( $params );
				} else {
					$req->set_body_params( $params );
				}
				return asc_it_response( rest_do_request( $req ) );
			}
		);
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

/**
 * Run $fn with the three switch options set, restoring them afterwards.
 */
function asc_it_with_switches( $disabled, $read_only, $cover_core, $fn ) {
	$keys = array(
		AI_Site_Connector_Permissions::DISABLED_OPTION      => $disabled,
		AI_Site_Connector_Permissions::READ_ONLY_OPTION     => $read_only,
		AI_Site_Connector_Permissions::CORE_SWITCHES_OPTION => $cover_core,
	);
	$prev = array();
	foreach ( $keys as $key => $value ) {
		$prev[ $key ] = get_option( $key, null );
		update_option( $key, $value ? 1 : 0, false );
	}
	try {
		return $fn();
	} finally {
		foreach ( $prev as $key => $value ) {
			if ( null === $value ) {
				delete_option( $key );
			} else {
				update_option( $key, $value, false );
			}
		}
	}
}

asc_it(
	'core switches: kill switch and read-only mode refuse AI credentials on /wp/v2 (SEC2-01)',
	function () {
		$editor   = asc_it_user( 'editor' );
		$operator = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$created  = array();
		$status   = static function ( $res ) {
			return $res->get_status();
		};
		$code     = static function ( $res ) {
			$data = $res->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '';
		};
		try {
			$minted = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-minted', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
			$plain  = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-plain' ) );
			$op_pw  = WP_Application_Passwords::create_new_application_password( $operator, array( 'name' => 'asc-it-operator' ) );
			$minted = $minted[1]['uuid'];
			$plain  = $plain[1]['uuid'];
			$op_pw  = $op_pw[1]['uuid'];
			$write  = array(
				'title'  => 'ASC IT core switch',
				'status' => 'draft',
			);

			// Disabled: every core route refuses a plugin-minted password.
			asc_it_with_switches(
				true,
				false,
				true,
				function () use ( $editor, $minted, $plain, $write, $status, $code, &$created ) {
					$get = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'GET', '/wp/v2/posts' );
					asc_assert_same( 503, $status( $get ), 'GET while disabled' );
					asc_assert_same( 'ai_site_connector_disabled', $code( $get ), 'GET disabled code' );
					$post = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 503, $status( $post ), 'POST while disabled' );

					// A password the plugin did not mint, for a non-operator, is not covered.
					$other = asc_it_core_rest_as_password( $editor, $plain, '', 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 201, $status( $other ), 'non-AI credential refused: ' . wp_json_encode( $other->get_data() ) );
					$created[] = (int) $other->get_data()['id'];
				}
			);

			// Read-only: reads pass, writes are refused, for minted and operator passwords.
			asc_it_with_switches(
				false,
				true,
				true,
				function () use ( $editor, $operator, $minted, $op_pw, $write, $status, $code ) {
					$get = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'GET', '/wp/v2/posts' );
					asc_assert_same( 200, $status( $get ), 'GET in read-only mode' );
					$post = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 403, $status( $post ), 'POST in read-only mode' );
					asc_assert_same( 'ai_site_connector_read_only', $code( $post ), 'read-only code' );
					$media = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'DELETE', '/wp/v2/media/1' );
					asc_assert_same( 403, $status( $media ), 'DELETE media in read-only mode' );
					$op = asc_it_core_rest_as_password( $operator, $op_pw, '', 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 'ai_site_connector_read_only', $code( $op ), 'AI Site Operator password not covered' );
				}
			);

			// Setting off: the switches go back to covering only the plugin namespace.
			asc_it_with_switches(
				true,
				true,
				false,
				function () use ( $editor, $minted, $write, $status, &$created ) {
					$post = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'POST', '/wp/v2/posts', $write );
					asc_assert_same( 201, $status( $post ), 'setting off still refused: ' . wp_json_encode( $post->get_data() ) );
					$created[] = (int) $post->get_data()['id'];
				}
			);

			// Cookie / non-App-Password sessions are never affected.
			asc_it_with_switches(
				true,
				true,
				true,
				function () use ( $editor, $write, $status, &$created ) {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
					$res = asc_it_as_user(
						$editor,
						static function () use ( $write ) {
							$req = new WP_REST_Request( 'POST', '/wp/v2/posts' );
							$req->set_body_params( $write );
							return asc_it_response( rest_do_request( $req ) );
						}
					);
					asc_assert_same( 201, $status( $res ), 'cookie session refused' );
					$created[] = (int) $res->get_data()['id'];
				}
			);
		} finally {
			foreach ( $created as $id ) {
				if ( $id > 0 ) {
					wp_delete_post( $id, true );
				}
			}
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			asc_it_delete_user( $editor );
			asc_it_delete_user( $operator );
		}
	}
);

asc_it(
	'core switches: AI credentials cannot sign in over XML-RPC while disabled or read-only (SEC2-01)',
	function () {
		$editor = asc_it_user( 'editor' );
		$login  = get_userdata( $editor )->user_login;
		list( $minted_pw, $minted ) = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-xmlrpc-minted', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		list( $plain_pw, $plain )   = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-xmlrpc-plain' ) );
		$api  = static function () {
			return true;
		};
		$code = static function ( $res ) {
			return is_wp_error( $res ) ? $res->get_error_code() : 'ok';
		};
		try {
			asc_it_with_filter(
				'application_password_is_api_request',
				$api,
				function () use ( $login, $minted_pw, $plain_pw, $code ) {
					asc_it_with_switches(
						false,
						false,
						true,
						function () use ( $login, $minted_pw, $code ) {
							asc_assert_same( 'ok', $code( wp_authenticate( $login, $minted_pw ) ), 'minted password, switches off' );
						}
					);
					asc_it_with_switches(
						true,
						false,
						true,
						function () use ( $login, $minted_pw, $plain_pw, $code ) {
							asc_assert_same( 'ai_site_connector_disabled', $code( wp_authenticate( $login, $minted_pw ) ), 'minted password while disabled' );
							asc_assert_same( 'ok', $code( wp_authenticate( $login, $plain_pw ) ), 'plain password while disabled' );
						}
					);
					asc_it_with_switches(
						false,
						true,
						true,
						function () use ( $login, $minted_pw, $code ) {
							asc_assert_same( 'ai_site_connector_read_only', $code( wp_authenticate( $login, $minted_pw ) ), 'minted password in read-only mode' );
						}
					);
					asc_it_with_switches(
						true,
						true,
						false,
						function () use ( $login, $minted_pw, $code ) {
							asc_assert_same( 'ok', $code( wp_authenticate( $login, $minted_pw ) ), 'setting off' );
						}
					);
				}
			);
		} finally {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			WP_Application_Passwords::delete_application_password( $editor, $minted['uuid'] );
			WP_Application_Passwords::delete_application_password( $editor, $plain['uuid'] );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'core switches: access preview names the switch for AI credentials on core routes (SEC2-01)',
	function () {
		$editor = asc_it_user( 'editor' );
		list( , $item ) = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-preview-minted', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		try {
			asc_it_with_switches(
				false,
				true,
				true,
				function () use ( $editor, $item ) {
					$res = AI_Site_Connector_Access_Preview::explain(
						array(
							'user_id'   => $editor,
							'uuid'      => $item['uuid'],
							'operation' => AI_Site_Connector_Access_Preview::CUSTOM,
							'method'    => 'POST',
							'route'     => '/wp-json/wp/v2/posts',
						)
					);
					asc_assert( is_array( $res ), 'explain failed' );
					asc_assert_same( 'denied', $res['verdict'], 'verdict' );
					asc_assert( false !== strpos( implode( ' ', $res['denials'] ), 'ai_site_connector_read_only' ), 'read-only denial not named: ' . implode( ' | ', $res['denials'] ) );
				}
			);
		} finally {
			WP_Application_Passwords::delete_application_password( $editor, $item['uuid'] );
			asc_it_delete_user( $editor );
		}
	}
);
