<?php
/**
 * Onboarding step 5 completes only on a signed-in plugin request (#562).
 *
 * The checklist hint suggests GET /me/capabilities or the wp_whoami MCP
 * tool; an anonymous public /health response must not complete the step.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'onboarding: anonymous /health leaves step 5 open; signed-in /me/capabilities and wp_whoami complete it (#562)',
	function () {
		$key      = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prev     = get_option( $key, null );
		$operator = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$reset    = static function () {
			unset( $GLOBALS['wp_rest_application_password_status'], $GLOBALS['wp_rest_application_password_uuid'] );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
		};
		try {
			$reset();
			delete_option( $key );

			// Anonymous: the public /health route answers, but nobody signed in.
			$anon = asc_it_as_user(
				0,
				function () {
					return asc_it_rest( 'GET', '/health' );
				}
			);
			asc_assert_same( 200, $anon->get_status(), 'anonymous health status' );
			$data = $anon->get_data();
			asc_assert( empty( $data['authenticated'] ), 'anonymous health reported authenticated' );
			asc_assert( false === AI_Site_Connector_Onboarding::detect_progress()['has_first_request'], 'anonymous /health completed step 5' );

			// Signed in with an Application Password: GET /me/capabilities.
			$me = asc_it_as_user(
				$operator,
				function () {
					$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
					return asc_it_rest( 'GET', '/me/capabilities' );
				}
			);
			$reset();
			asc_assert_same( 200, $me->get_status(), 'me/capabilities status' );
			$me_data = $me->get_data();
			asc_assert_same( get_userdata( $operator )->user_login, $me_data['login'], 'me/capabilities does not name the signed-in login' );
			asc_assert( true === AI_Site_Connector_Onboarding::detect_progress()['has_first_request'], 'signed-in GET /me/capabilities did not complete step 5' );

			// Signed in through MCP: tools/call wp_whoami.
			delete_option( $key );
			$who = asc_it_as_user(
				$operator,
				function () {
					$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
					return asc_it_mcp_call( 'wp_whoami' );
				}
			);
			$reset();
			asc_assert( ! $who['is_error'], 'wp_whoami failed: ' . wp_json_encode( $who['data'] ) );
			asc_assert_same( get_userdata( $operator )->user_login, $who['data']['login'], 'wp_whoami does not name the signed-in login' );
			asc_assert( true === AI_Site_Connector_Onboarding::detect_progress()['has_first_request'], 'signed-in wp_whoami did not complete step 5' );
		} finally {
			$reset();
			asc_it_delete_user( $operator );
			if ( null === $prev ) {
				delete_option( $key );
			} else {
				update_option( $key, $prev, false );
			}
		}
	}
);
