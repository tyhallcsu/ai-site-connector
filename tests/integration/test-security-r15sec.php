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

asc_it(
	'user deletion: AI and restricted credentials cannot delete another user through /wp/v2/users, directly or in a batch (R49SEC-01)',
	function () {
		$admin  = asc_it_user( 'administrator' );
		$human  = asc_it_user( 'administrator' );
		$victim = asc_it_user( 'editor' );
		$code   = static function ( $res ) {
			$data = $res->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '';
		};
		$exists = static function ( $user_id ) {
			clean_user_cache( $user_id );
			return false !== get_userdata( $user_id );
		};
		try {
			$minted = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-r49-minted', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
			$timed  = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-r49-timed', 'app_id' => 'asc-it-other-app' ) );
			$plain  = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'asc-it-r49-plain', 'app_id' => 'asc-it-other-app' ) );
			$minted = $minted[1]['uuid'];
			$timed  = $timed[1]['uuid'];
			$plain  = $plain[1]['uuid'];
			AI_Site_Connector_App_Password_Meta::set_expires_at( $admin, $timed, time() + HOUR_IN_SECONDS );
			$ai       = AI_Site_Connector_Permissions::PLUGIN_APP_ID;
			$reassign = array(
				'force'    => true,
				'reassign' => $admin,
			);

			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'DELETE', '/wp/v2/users/' . $human, $reassign );
			asc_assert_same( 403, $res->get_status(), 'AI credential deletes a human admin: status' );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'AI credential deletes a human admin: code' );
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'DELETE', '/WP/V2/Users/' . $human, $reassign );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'mixed-case route code' );
			// Core deletes $request['id']: a body id outranks the own ID in the route.
			$res = asc_it_core_rest_as_password( $admin, $minted, $ai, 'DELETE', '/wp/v2/users/' . $admin, array( 'id' => $human ) + $reassign );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'own route with another id param code' );
			$res = asc_it_core_rest_as_password( $admin, $timed, 'asc-it-other-app', 'DELETE', '/wp/v2/users/' . $human, $reassign );
			asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), 'time-boxed credential code' );

			// The same delete as a /batch/v1 sub-request (core allows the users route in a batch).
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Resolver::capture_uuid(
				get_userdata( $admin ),
				array(
					'uuid'   => $minted,
					'app_id' => $ai,
				)
			);
			try {
				$batch = asc_it_as_user(
					$admin,
					static function () use ( $human, $admin ) {
						$req = new WP_REST_Request( 'POST', '/batch/v1' );
						$req->set_body_params(
							array(
								'requests' => array(
									array(
										'method' => 'DELETE',
										'path'   => '/wp/v2/users/' . $human . '?force=true&reassign=' . $admin,
									),
								),
							)
						);
						return asc_it_response( rest_do_request( $req ) );
					}
				);
			} finally {
				AI_Site_Connector_App_Password_Resolver::reset_cache();
			}
			$body = $batch->get_data();
			asc_assert( isset( $body['responses'][0] ) && is_array( $body['responses'][0] ), 'batch envelope: ' . wp_json_encode( $body ) );
			$sub = $body['responses'][0];
			asc_assert_same( 403, isset( $sub['status'] ) ? (int) $sub['status'] : 0, 'batch sub-request status: ' . wp_json_encode( $sub ) );
			asc_assert_same( 'rest_forbidden_app_password_auth', isset( $sub['body']['code'] ) ? $sub['body']['code'] : null, 'batch sub-request code: ' . wp_json_encode( $sub ) );

			asc_assert( $exists( $human ), 'a refused request deleted the human admin' );

			// The AI credential's own account is not this guard's business.
			$own = asc_it_as_user(
				$admin,
				static function () use ( $admin, $minted, $ai ) {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
					AI_Site_Connector_App_Password_Resolver::capture_uuid( get_userdata( $admin ), array( 'uuid' => $minted, 'app_id' => $ai ) );
					try {
						return AI_Site_Connector_Permissions::require_no_app_password_management( '/wp/v2/users/' . $admin, 'DELETE', array( 'force' => true ) );
					} finally {
						AI_Site_Connector_App_Password_Resolver::reset_cache();
					}
				}
			);
			asc_assert_same( true, $own, 'own account delete not refused' );

			// An unrestricted ordinary password still deletes users (core
			// answers 501 for REST user deletion on multisite).
			if ( ! is_multisite() ) {
				$res = asc_it_core_rest_as_password( $admin, $plain, 'asc-it-other-app', 'DELETE', '/wp/v2/users/' . $victim, $reassign );
				asc_assert_same( 200, $res->get_status(), 'ordinary password delete status: ' . wp_json_encode( $res->get_data() ) );
				asc_assert( ! $exists( $victim ), 'ordinary password did not delete the user' );
			}
		} finally {
			AI_Site_Connector_App_Password_Meta::delete_extras( $admin, isset( $timed ) && is_string( $timed ) ? $timed : '' );
			WP_Application_Passwords::delete_all_application_passwords( $admin );
			if ( get_userdata( $victim ) ) {
				asc_it_delete_user( $victim );
			}
			asc_it_delete_user( $human );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'WooCommerce customers: AI and restricted credentials cannot change or delete accounts there, nor read or match emails (R57SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$human = asc_it_user( 'administrator' );
		$email = get_userdata( $human )->user_email;
		$code  = static function ( $res ) {
			$data = $res->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '';
		};
		$ai    = AI_Site_Connector_Permissions::PLUGIN_APP_ID;
		$uuid  = 'asc-it-r57-' . wp_generate_password( 8, false );
		try {
			// WooCommerce is not installed here: the refusal comes before
			// routing, and an allowed request ends in rest_no_route.
			$cases = array(
				array( 'PUT', '/wc/v3/customers/' . $human, array( 'password' => 'TEST_FAKE_PASSWORD' ) ),
				array( 'DELETE', '/wc/v2/customers/' . $human, array( 'force' => true, 'reassign' => $admin ) ),
				array( 'POST', '/wc/v3/customers/batch', array( 'update' => array( array( 'id' => $human, 'email' => 'someone@example.test' ) ) ) ),
				array( 'POST', '/wc/v1/customers/batch', array( 'delete' => array( $human ) ) ),
			);
			foreach ( $cases as $case ) {
				$label = $case[0] . ' ' . $case[1];
				$res   = asc_it_core_rest_as_password( $admin, $uuid, $ai, $case[0], $case[1], $case[2] );
				asc_assert_same( 403, $res->get_status(), $label . ': status' );
				asc_assert_same( 'rest_forbidden_app_password_auth', $code( $res ), $label . ': code' );
				$res = asc_it_core_rest_as_password( $admin, $uuid, 'asc-it-other-app', $case[0], $case[1], $case[2] );
				asc_assert( 'rest_forbidden_app_password_auth' !== $code( $res ), $label . ': an ordinary password is refused' );
			}

			// The filters WooCommerce runs on its customer query and response.
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Resolver::capture_uuid( get_userdata( $admin ), array( 'uuid' => $uuid, 'app_id' => $ai ) );
			asc_it_as_user(
				$admin,
				static function () use ( $human, $email ) {
					$args  = apply_filters( 'woocommerce_rest_customer_query', array( 'search' => $email, 'search_columns' => array( 'user_email' ) ), new WP_REST_Request( 'GET', '/wc/v3/customers' ) );
					$query = new WP_User_Query( $args );
					asc_assert_same( 0, $query->get_total(), 'the email filter confirmed an address' );
					$res = apply_filters( 'woocommerce_rest_prepare_customer', new WP_REST_Response( array( 'id' => $human, 'email' => $email, 'role' => 'administrator' ) ), get_userdata( $human ), new WP_REST_Request( 'GET', '/wc/v3/customers' ) );
					asc_assert_same( array( 'id' => $human, 'role' => 'administrator' ), $res->get_data(), 'customer response' );
				}
			);
		} finally {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Meta::delete_extras( $admin, $uuid );
			asc_it_delete_user( $human );
			asc_it_delete_user( $admin );
		}
	}
);
