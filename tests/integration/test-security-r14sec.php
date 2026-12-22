<?php
/**
 * R14SEC-01: AI or restricted Application Passwords cannot create, change
 * or delete Application Passwords through core's REST routes.
 * R14SEC-02: usage counters key on the matched route pattern.
 * R14SEC-03: /health shows version and stack details only to editors and up.
 *
 * Uses asc_it_core_rest_as_password() from test-core-switches.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'app password management: AI and restricted credentials cannot mint or revoke passwords through /wp/v2 (R14SEC-01)',
	function () {
		$editor = asc_it_user( 'editor' );
		$code   = static function ( $res ) {
			$data = $res->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '';
		};
		$count  = static function () use ( $editor ) {
			return count( WP_Application_Passwords::get_user_application_passwords( $editor ) );
		};
		try {
			$minted  = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-r14-minted', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
			$timed   = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-r14-timed', 'app_id' => 'asc-it-other-app' ) );
			$plain   = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-r14-plain', 'app_id' => 'asc-it-other-app' ) );
			$minted  = $minted[1]['uuid'];
			$timed   = $timed[1]['uuid'];
			$plain   = $plain[1]['uuid'];
			AI_Site_Connector_App_Password_Meta::set_expires_at( $editor, $timed, time() + HOUR_IN_SECONDS );
			$before  = $count();
			$collect = '/wp/v2/users/me/application-passwords';
			$single  = '/wp/v2/users/' . $editor . '/application-passwords/' . $plain;

			// Plugin-minted credential: create and delete are refused.
			$res = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'POST', $collect, array( 'name' => 'asc-it-r14-escape', 'app_id' => 'asc-it-other-app' ) );
			asc_assert_same( 403, $res->get_status(), 'minted credential POST status' );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential POST code' );
			$res = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'DELETE', $single );
			asc_assert_same( 403, $res->get_status(), 'minted credential DELETE status' );
			$res = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'DELETE', $collect );
			asc_assert_same( 403, $res->get_status(), 'minted credential DELETE all status' );

			// Another app_id with an expiry is still restricted, so refused.
			$res = asc_it_core_rest_as_password( $editor, $timed, 'asc-it-other-app', 'POST', $collect, array( 'name' => 'asc-it-r14-escape' ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'time-boxed credential POST code' );
			asc_assert_same( $before, $count(), 'a refused request created or deleted a password' );

			// Reads still work for the AI credential.
			$res = asc_it_core_rest_as_password( $editor, $minted, AI_Site_Connector_Permissions::PLUGIN_APP_ID, 'GET', $collect );
			asc_assert( 'rest_forbidden_app_password_auth' !== $code( $res ), 'GET was refused' );

			// An unrestricted ordinary password is not this guard's business.
			$res = asc_it_core_rest_as_password( $editor, $plain, 'asc-it-other-app', 'POST', $collect, array( 'name' => 'asc-it-r14-ordinary' ) );
			asc_assert( 'rest_forbidden_app_password_auth' !== $code( $res ), 'ordinary password refused' );

			// The filter can widen the rule to every Application Password.
			asc_it_with_filter(
				'ai_site_connector_block_app_password_management',
				'__return_true',
				function () use ( $editor, $plain, $collect, $code ) {
					$res = asc_it_core_rest_as_password( $editor, $plain, 'asc-it-other-app', 'POST', $collect, array( 'name' => 'asc-it-r14-filtered' ) );
					asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'filter did not widen the rule' );
				}
			);
		} finally {
			AI_Site_Connector_App_Password_Meta::delete_extras( $editor, isset( $timed ) && is_string( $timed ) ? $timed : '' );
			WP_Application_Passwords::delete_all_application_passwords( $editor );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'usage counters: requests count under the matched route pattern, not the raw path (R14SEC-02)',
	function () {
		$editor = asc_it_user( 'editor' );
		$uuid   = 'asc-it-r14-usage-' . wp_generate_password( 8, false );
		try {
			AI_Site_Connector_Usage_Tracker::flush_buffer();
			for ( $i = 0; $i < 5; $i++ ) {
				asc_it_core_rest_as_password( $editor, $uuid, '', 'GET', '/wp/v2/types/asc-it-missing-' . wp_generate_password( 6, false ) );
			}
			// Buffered rows carry their user and UUID, so flush them now.
			AI_Site_Connector_Usage_Tracker::flush_buffer();
			wp_cache_delete( $editor, 'user_meta' );
			$extras = AI_Site_Connector_App_Password_Meta::get_extras( $editor, $uuid );
			asc_assert_same( 1, count( $extras['usage_counters'] ), 'one day bucket' );
			$day    = reset( $extras['usage_counters'] );
			asc_assert_same( array( '/wp/v2/types/{type}' => 5 ), $day['by_route'], 'by_route keys' );
		} finally {
			AI_Site_Connector_App_Password_Meta::delete_extras( $editor, $uuid );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'health: version and stack details only for users who can edit posts (R14SEC-03)',
	function () {
		$subscriber = asc_it_user( 'subscriber' );
		$editor     = asc_it_user( 'editor' );
		$fields     = array( 'wp_version', 'php_version', 'is_multisite', 'active_theme', 'active_plugin_count' );
		try {
			$data = asc_it_as_user(
				$subscriber,
				static function () {
					return asc_it_rest( 'GET', '/health' )->get_data();
				}
			);
			asc_assert( ! empty( $data['authenticated'] ), 'subscriber not authenticated' );
			foreach ( $fields as $field ) {
				asc_assert( ! array_key_exists( $field, $data ), 'subscriber saw ' . $field );
			}
			$data = asc_it_as_user(
				$editor,
				static function () {
					return asc_it_rest( 'GET', '/health' )->get_data();
				}
			);
			foreach ( $fields as $field ) {
				asc_assert( array_key_exists( $field, $data ), 'editor missing ' . $field );
			}
		} finally {
			asc_it_delete_user( $subscriber );
			asc_it_delete_user( $editor );
		}
	}
);
