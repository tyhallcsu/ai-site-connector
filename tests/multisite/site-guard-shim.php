<?php
/**
 * Plugin Name: ASC test: resolve the REST user early (R17QA-01)
 * Description: Test-only must-use plugin. Never ship it.
 *
 * Core reports an Application Password refusal to a REST client only when
 * the current user was resolved before rest_application_password_check_errors
 * (priority 90). On a bare site nothing resolves it that early, so every
 * refusal, a wrong password included, reaches the client as
 * rest_not_logged_in and the reason is lost. Resolving the user at priority
 * 80 lets the site guard's own error code and status through, so
 * tests/runtime-smoke.sh and tests/multisite/site-guard.sh can tell a guard
 * refusal from hash wrapping (incorrect_password). It changes no decision.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'rest_authentication_errors',
	static function ( $result ) {
		if ( null === $result ) {
			is_user_logged_in();
		}
		return $result;
	},
	80
);
