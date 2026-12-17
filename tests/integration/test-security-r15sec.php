<?php
/**
 * R15SEC-01: AI or restricted Application Passwords cannot set a login
 * password, email or roles through core's /wp/v2/users routes.
 *
 * Uses asc_it_core_rest_as_password() from test-core-switches.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'user account credentials: AI and restricted credentials cannot change password, email or roles through /wp/v2/users (R15SEC-01)',
	function () {
		$admin  = asc_it_user( 'administrator' );
		$editor = asc_it_user( 'editor' );
		$code   = static function ( $res ) {
			$data = $res->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '';
		};
		$row    = static function ( $user_id ) {
			clean_user_cache( $user_id );
			$user = get_userdata( $user_id );
			return array( $user->user_pass, $user->user_email, $user->roles );
		};
		try {
			$minted = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-r15-minted', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
			$timed  = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-r15-timed', 'app_id' => 'asc-it-other-app' ) );
			$plain  = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-r15-plain', 'app_id' => 'asc-it-other-app' ) );
			$minted = $minted[1]['uuid'];
			$timed  = $timed[1]['uuid'];
			$plain  = $plain[1]['uuid'];
			AI_Site_Connector_App_Password_Meta::set_expires_at( $admin, $timed, time() + HOUR_IN_SECONDS );
			$admin_before  = $row( $admin );
			$editor_before = $row( $editor );
			$ai            = AI_Site_Connector_Permissions::PLUGIN_APP_ID;

			// Plugin-minted credential: own password, own email, another user's email and roles.
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/wp/v2/users/me', array( 'password' => wp_generate_password( 24 ) ) );
			asc_assert_same( 403, $res->get_status(), 'minted credential /users/me password status' );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential /users/me password code' );
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'PUT', '/wp/v2/users/' . $admin, array( 'email' => 'asc-it-r15-takeover@example.test' ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential numeric id email code' );
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/WP/V2/Users/' . $editor, array( 'email' => 'asc-it-r15-other@example.test' ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential mixed-case route code' );
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/wp/v2/users/' . $editor, array( 'roles' => array( 'administrator' ) ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential roles code' );
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/wp/v2/users/' . $editor, array( 'email' => null, 'roles' => null ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential null email and roles code' );
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/wp/v2/users', array( 'username' => 'asc_it_r15_new', 'email' => 'asc-it-r15-new@example.test', 'password' => wp_generate_password( 24 ) ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'minted credential create user code' );
			asc_assert( false === get_user_by( 'login', 'asc_it_r15_new' ), 'a refused request created a user' );

			// Another app_id with an expiry is still restricted, so refused.
			$res = asc_it_core_rest_as_password( $admin, $timed, 'asc-it-other-app', 'POST', '/wp/v2/users/me', array( 'password' => wp_generate_password( 24 ) ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'time-boxed credential password code' );

			asc_assert_same( $admin_before, $row( $admin ), 'a refused request changed the admin account' );
			asc_assert_same( $editor_before, $row( $editor ), 'a refused request changed the editor account' );

			// Profile edits without credential fields still work for the AI credential.
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/wp/v2/users/me', array( 'description' => 'asc-it-r15 bio' ) );
			asc_assert_same( 200, $res->get_status(), 'profile edit status' );

			// An unrestricted ordinary password is not this guard's business.
			$res = asc_it_core_rest_as_password( $admin, $plain, 'asc-it-other-app', 'POST', '/wp/v2/users/' . $editor, array( 'email' => 'asc-it-r15-plain-' . wp_generate_password( 6, false ) . '@example.test' ) );
			asc_assert( 'rest_forbidden_app_password_auth' !== $code( $res ), 'ordinary password refused' );

			// The filter can switch the rule off.
			asc_it_with_filter(
				'ai_site_connector_block_app_password_management',
				'__return_false',
				function () use ( $admin, $editor, $minted, $ai, $code ) {
					$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'POST', '/wp/v2/users/' . $editor, array( 'password' => wp_generate_password( 24 ) ) );
					asc_assert( 'rest_forbidden_app_password_auth' !== $code( $res ), 'filter did not allow the change' );
				}
			);
		} finally {
			AI_Site_Connector_App_Password_Meta::delete_extras( $admin, isset( $timed ) && is_string( $timed ) ? $timed : '' );
			WP_Application_Passwords::delete_all_application_passwords( $admin );
			$stray = get_user_by( 'login', 'asc_it_r15_new' );
			if ( $stray ) {
				asc_it_delete_user( $stray->ID );
			}
			asc_it_delete_user( $editor );
			asc_it_delete_user( $admin );
		}
	}
);
