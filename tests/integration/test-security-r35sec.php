<?php
/**
 * R35SEC-01, against real WordPress: an Administrator's AI credential
 * cannot install a plugin (POST /wp/v2/plugins) or activate, deactivate
 * or delete another plugin through core's /wp/v2/plugins routes, since an
 * installed plugin can run code that switches the connector off. The
 * refusal is audited; reads, cookie sessions and the opt-in filter are
 * not refused, and the connector itself stays protected under the filter.
 *
 * R48SEC-01: a restricted Application Password (here an expiring one)
 * whose app_id is not this plugin's is refused the same way, as the site
 * guard mu-plugin refuses it; the same password without the restriction
 * is not.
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
 * @param string      $app_id  The password's app_id (default: this plugin's).
 * @return mixed
 */
function asc_it_r35_as( $user_id, $uuid, $fn, $app_id = AI_Site_Connector_Permissions::PLUGIN_APP_ID ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	if ( null !== $uuid ) {
		AI_Site_Connector_App_Password_Resolver::capture_uuid(
			get_userdata( $user_id ),
			array(
				'uuid'   => $uuid,
				'app_id' => $app_id,
			)
		);
	}
	try {
		return asc_it_as_user( $user_id, $fn );
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

asc_it(
	'core plugins route: an Administrator AI credential cannot install, activate or delete plugins (R35SEC-01)',
	function () {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$admin   = asc_it_user( 'administrator' );
		$uuid    = wp_generate_uuid4();
		$plugins = array_keys( get_plugins() );
		$table   = AI_Site_Connector_Audit_Log::table_name();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its own table.
			$before  = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
			$refused = array(
				// Refused before core would reach wordpress.org.
				array(
					'POST',
					'/wp/v2/plugins',
					array(
						'slug'   => 'code-snippets',
						'status' => 'active',
					),
				),
				array( 'POST', '/WP/V2/Plugins/', array( 'slug' => 'code-snippets' ) ),
				array( 'PUT', '/wp/v2/plugins/hello', array( 'status' => 'active' ) ),
				array( 'PUT', '/wp/v2/plugins/akismet/akismet', array( 'status' => 'active' ) ),
				array( 'DELETE', '/wp/v2/plugins/hello', array() ),
			);
			foreach ( $refused as $case ) {
				$res = asc_it_r35_as(
					$admin,
					$uuid,
					static function () use ( $case ) {
						$req = new WP_REST_Request( $case[0], $case[1] );
						$req->set_body_params( $case[2] );
						return asc_it_response( rest_do_request( $req ) );
					}
				);
				$label = $case[0] . ' ' . $case[1];
				asc_assert_same( 403, $res->get_status(), $label . ' status' );
				$data = $res->get_data();
				asc_assert_same( 'ai_site_connector_plugin_protected', isset( $data['code'] ) ? $data['code'] : null, $label . ' code' );
				asc_assert_same( 'plugin_management', isset( $data['data']['reason'] ) ? $data['data']['reason'] : null, $label . ' reason' );
			}
			asc_assert_same( $plugins, array_keys( get_plugins() ), 'no plugin installed or deleted' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its own table.
			$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id > %d AND action = %s AND summary LIKE %s", $before, 'ai_credential_blocked', '%plugin\_management%' ) );
			// Denial rows are deduped and capped per actor, so at least one.
			asc_assert( $rows >= 1, 'refusal audited' );

			// Reads are not refused.
			$read = asc_it_r35_as(
				$admin,
				$uuid,
				static function () {
					return AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins', 'GET' );
				}
			);
			asc_assert_same( null, $read, 'GET allowed' );
			// A cookie session (wp-admin) is not an AI client.
			$cookie = asc_it_r35_as(
				$admin,
				null,
				static function () {
					return AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) );
				}
			);
			asc_assert_same( null, $cookie, 'cookie session not refused' );

			// The opt-in filter lets other plugins through, never the connector.
			add_filter( 'ai_site_connector_allow_ai_plugin_management', '__return_true' );
			try {
				$allowed = asc_it_r35_as(
					$admin,
					$uuid,
					static function () {
						return array(
							AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) ),
							AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins/' . preg_replace( '/\.php$/', '', AI_SITE_CONNECTOR_BASENAME ), 'PUT', array( 'status' => 'inactive' ) ),
						);
					}
				);
			} finally {
				remove_filter( 'ai_site_connector_allow_ai_plugin_management', '__return_true' );
			}
			asc_assert_same( null, $allowed[0], 'filter allows installing' );
			asc_assert( is_wp_error( $allowed[1] ), 'connector still protected under the filter' );
			$reason = is_wp_error( $allowed[1] ) ? $allowed[1]->get_error_data() : array();
			asc_assert_same( 'connector_plugin_change', isset( $reason['reason'] ) ? $reason['reason'] : null, 'connector reason' );
		} finally {
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'core plugins route: a restricted non-AI Application Password cannot install plugins or deactivate the connector (R48SEC-01)',
	function () {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$admin   = asc_it_user( 'administrator' );
		$plugins = array_keys( get_plugins() );
		try {
			$timed = WP_Application_Passwords::create_new_application_password(
				$admin,
				array(
					'name'   => 'asc-it-r48-timed',
					'app_id' => 'asc-it-other-app',
				)
			);
			$plain = WP_Application_Passwords::create_new_application_password(
				$admin,
				array(
					'name'   => 'asc-it-r48-plain',
					'app_id' => 'asc-it-other-app',
				)
			);
			asc_assert( ! is_wp_error( $timed ) && ! is_wp_error( $plain ), 'passwords created' );
			$timed = $timed[1]['uuid'];
			$plain = $plain[1]['uuid'];
			AI_Site_Connector_App_Password_Meta::set_expires_at( $admin, $timed, time() + HOUR_IN_SECONDS );

			$connector = '/wp/v2/plugins/' . preg_replace( '/\.php$/', '', AI_SITE_CONNECTOR_BASENAME );
			$refused   = array(
				array(
					'POST',
					'/wp/v2/plugins',
					array(
						'slug'   => 'code-snippets',
						'status' => 'active',
					),
					'plugin_management',
				),
				array( 'PUT', '/wp/v2/plugins/hello', array( 'status' => 'active' ), 'plugin_management' ),
				array( 'PUT', $connector, array( 'status' => 'inactive' ), 'connector_plugin_change' ),
			);
			foreach ( $refused as $case ) {
				$res   = asc_it_r35_as(
					$admin,
					$timed,
					static function () use ( $case ) {
						$req = new WP_REST_Request( $case[0], $case[1] );
						$req->set_body_params( $case[2] );
						return asc_it_response( rest_do_request( $req ) );
					},
					'asc-it-other-app'
				);
				$label = $case[0] . ' ' . $case[1];
				asc_assert_same( 403, $res->get_status(), $label . ' status' );
				$data = $res->get_data();
				asc_assert_same( 'ai_site_connector_plugin_protected', isset( $data['code'] ) ? $data['code'] : null, $label . ' code' );
				asc_assert_same( $case[3], isset( $data['data']['reason'] ) ? $data['data']['reason'] : null, $label . ' reason' );
			}
			asc_assert_same( $plugins, array_keys( get_plugins() ), 'no plugin installed or deleted' );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) || is_plugin_active_for_network( AI_SITE_CONNECTOR_BASENAME ), 'connector still active' );

			// The same app_id without a restriction is not refused by this guard.
			$open = asc_it_r35_as(
				$admin,
				$plain,
				static function () {
					return AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) );
				},
				'asc-it-other-app'
			);
			asc_assert_same( null, $open, 'unrestricted password not refused' );
		} finally {
			asc_it_delete_user( $admin );
		}
	}
);
