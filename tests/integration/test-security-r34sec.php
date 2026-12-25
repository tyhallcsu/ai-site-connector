<?php
/**
 * R34SEC-01, against real WordPress: an Administrator's AI credential
 * cannot deactivate, update or delete AI Site Connector through core's
 * /wp/v2/plugins route (directly or in a /batch/v1 sub-request), which
 * would switch off the kill switch and every other connector control.
 * Reading the plugin stays allowed.
 *
 * R34QA-01: wp_list_users hides a non-author's default display name and
 * slug from an AI credential only; an Administrator's cookie session
 * (as WP-CLI --user) sees them.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Run $fn as $user_id signed in with a plugin-minted Application Password
 * (an AI credential), or as a cookie session when $uuid is null.
 *
 * @param int         $user_id User to act as.
 * @param string|null $uuid    Application Password UUID, or null.
 * @param callable    $fn      Callback.
 * @return mixed
 */
function asc_it_r34_as( $user_id, $uuid, $fn ) {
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
		return asc_it_as_user( $user_id, $fn );
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		AI_Site_Connector_Permissions::reset_public_author_memo();
	}
}

asc_it(
	'core plugins route: an Administrator AI credential cannot deactivate or delete the connector (R34SEC-01)',
	function () {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$admin   = asc_it_user( 'administrator' );
		$plugin  = preg_replace( '/\.php$/', '', AI_SITE_CONNECTOR_BASENAME );
		$route   = '/wp/v2/plugins/' . $plugin;
		$active  = is_plugin_active( AI_SITE_CONNECTOR_BASENAME );
		$uuid    = wp_generate_uuid4();
		try {
			$refused = array(
				array( 'PUT', $route, array( 'status' => 'inactive' ) ),
				array( 'POST', strtoupper( $route ), array( 'status' => 'inactive' ) ),
				array( 'DELETE', $route . '/', array() ),
				// A plugin body param outranks the path one (Codex review).
				array(
					'PUT',
					'/wp/v2/plugins/hello',
					array(
						'plugin' => $plugin,
						'status' => 'inactive',
					),
				),
				// Core sanitize_text_field() strips tags from it (Codex review).
				array(
					'PUT',
					'/wp/v2/plugins/hello',
					array(
						'plugin' => str_replace( '/', '/<b>', $plugin ) . '</b>',
						'status' => 'inactive',
					),
				),
			);
			foreach ( $refused as $case ) {
				$res = asc_it_r34_as(
					$admin,
					$uuid,
					static function () use ( $case ) {
						$req = new WP_REST_Request( $case[0], $case[1] );
						$req->set_body_params( $case[2] );
						return asc_it_response( rest_do_request( $req ) );
					}
				);
				asc_assert_same( 403, $res->get_status(), $case[0] . ' ' . $case[1] . ' status' );
				$data = $res->get_data();
				asc_assert_same( 'ai_site_connector_plugin_protected', isset( $data['code'] ) ? $data['code'] : null, $case[0] . ' ' . $case[1] . ' code' );
				// Refused as the connector itself, not only by R35SEC-01's blanket refusal.
				asc_assert_same( 'connector_plugin_change', isset( $data['data']['reason'] ) ? $data['data']['reason'] : null, $case[0] . ' ' . $case[1] . ' reason' );
			}
			// The same change as a batch sub-request is refused by this
			// guard too. Core does not allow the plugins route in a batch,
			// so allow it for this call to reach the guard (Codex review).
			$allow_batch = static function ( $endpoints ) {
				foreach ( $endpoints as $pattern => $handlers ) {
					if ( 0 !== strpos( $pattern, '/wp/v2/plugins/' ) || ! is_array( $handlers ) ) {
						continue;
					}
					foreach ( $handlers as $i => $handler ) {
						if ( is_array( $handler ) && isset( $handler['methods'] ) ) {
							$endpoints[ $pattern ][ $i ]['allow_batch'] = array( 'v1' => true );
						}
					}
				}
				return $endpoints;
			};
			add_filter( 'rest_endpoints', $allow_batch, PHP_INT_MAX );
			try {
				$batch = asc_it_r34_as(
					$admin,
					$uuid,
					static function () use ( $route ) {
						$req = new WP_REST_Request( 'POST', '/batch/v1' );
						$req->set_body_params(
							array(
								'requests' => array(
									array(
										'method' => 'PUT',
										'path'   => $route,
										'body'   => array( 'status' => 'inactive' ),
									),
								),
							)
						);
						return asc_it_response( rest_do_request( $req ) );
					}
				);
			} finally {
				remove_filter( 'rest_endpoints', $allow_batch, PHP_INT_MAX );
			}
			$body = $batch->get_data();
			asc_assert( isset( $body['responses'][0] ) && is_array( $body['responses'][0] ), 'batch envelope: ' . wp_json_encode( $body ) );
			$sub = $body['responses'][0];
			asc_assert_same( 403, isset( $sub['status'] ) ? (int) $sub['status'] : 0, 'batch sub-request status: ' . wp_json_encode( $sub ) );
			asc_assert_same( 'ai_site_connector_plugin_protected', isset( $sub['body']['code'] ) ? $sub['body']['code'] : null, 'batch sub-request code: ' . wp_json_encode( $sub ) );
			asc_assert_same( 'connector_plugin_change', isset( $sub['body']['data']['reason'] ) ? $sub['body']['data']['reason'] : null, 'batch sub-request reason: ' . wp_json_encode( $sub ) );
			asc_assert_same( $active, is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'connector activation unchanged' );
			// A read is not refused by the guard.
			$read = asc_it_r34_as(
				$admin,
				$uuid,
				static function () use ( $route ) {
					return AI_Site_Connector_Permissions::require_no_connector_plugin_change( $route, 'GET' );
				}
			);
			asc_assert_same( null, $read, 'GET allowed' );
			// A cookie session (wp-admin) is not an AI client.
			$cookie = asc_it_r34_as(
				$admin,
				null,
				static function () use ( $route ) {
					return AI_Site_Connector_Permissions::require_no_connector_plugin_change( $route, 'PUT' );
				}
			);
			asc_assert_same( null, $cookie, 'cookie session not refused' );
		} finally {
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'wp_list_users: a non-author default name and slug are hidden from AI credentials only, not cookie sessions or WP-CLI (R34QA-01)',
	function () {
		$admin  = asc_it_user( 'administrator' );
		$suffix = strtolower( wp_generate_password( 6, false, false ) );
		$login  = 'ascitr34' . $suffix;
		$target = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'asc-it-r34-' . $suffix . '@example.test',
				'role'       => 'subscriber',
			)
		);
		asc_assert( is_int( $target ), 'could not create target user' );
		try {
			$find = static function () use ( $login, $target ) {
				$out = AI_Site_Connector_MCP_Read_Tools::call(
					'wp_list_users',
					array(
						'search'   => $login,
						'per_page' => 100,
					)
				);
				foreach ( $out->items as $row ) {
					if ( (int) $row['id'] === (int) $target ) {
						return $row;
					}
				}
				return null;
			};
			$cookie = asc_it_r34_as( $admin, null, $find );
			asc_assert( is_array( $cookie ), 'cookie session finds the user by its slug or name' );
			asc_assert_same( $login, $cookie['name'], 'cookie session sees the default display name' );
			asc_assert_same( $login, $cookie['slug'], 'cookie session sees the slug' );
			$ai = asc_it_r34_as( $admin, wp_generate_uuid4(), $find );
			asc_assert( null === $ai || ( '' === $ai['name'] && '' === $ai['slug'] && '' === $ai['url'] ), 'AI credential sees no default name or slug' );
		} finally {
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);
