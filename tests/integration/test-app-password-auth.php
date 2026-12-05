<?php
/**
 * Object-level authorization for Application Password management (SEC-01)
 * and hardening of the REST rotate-password route (SEC-08).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Mint a password for $user_id straight through WP core; returns its UUID.
 */
function asc_it_core_password( $user_id, $name = 'ASC IT fixture' ) {
	$created = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => $name ) );
	asc_assert( ! is_wp_error( $created ), 'could not mint fixture password' );
	return (string) $created[1]['uuid'];
}

function asc_it_password_uuids( $user_id ) {
	return wp_list_pluck( (array) WP_Application_Passwords::get_user_application_passwords( $user_id ), 'uuid' );
}

asc_it(
	'app password target: rotate refuses a user the caller cannot edit, allows one it can (SEC-01)',
	function () {
		$actor  = asc_it_user( 'administrator' );
		$target = asc_it_user( 'administrator' );
		try {
			$uuid = asc_it_core_password( $target );
			// Simulate the multisite case (site admin vs. super admin) on a
			// single site: deny edit_user on the target only.
			$deny = static function ( $caps, $cap, $user_id, $args ) use ( $target ) {
				if ( 'edit_user' === $cap && isset( $args[0] ) && (int) $args[0] === $target ) {
					return array( 'do_not_allow' );
				}
				return $caps;
			};
			$refused = asc_it_as_user(
				$actor,
				static function () use ( $deny, $target, $uuid ) {
					return asc_it_with_filter(
						'map_meta_cap',
						$deny,
						static function () use ( $target, $uuid ) {
							asc_assert( current_user_can( 'manage_options' ), 'actor should still have manage_options' );
							asc_assert( is_wp_error( AI_Site_Connector_Application_Passwords::authorize_target( $target ) ), 'authorize_target allowed a non-editable user' );
							return asc_it_rest( 'POST', '/credentials/rotate-password', array( 'user_id' => $target, 'uuid' => $uuid ) );
						},
						10,
						4
					);
				}
			);
			asc_assert_same( 403, $refused->get_status(), 'rotate on a non-editable user' );
			asc_assert_same( 'rest_forbidden_target_user', $refused->get_data()['code'], 'error code' );
			asc_assert_same( array( $uuid ), asc_it_password_uuids( $target ), 'a refused rotate changed the passwords' );

			$ok = asc_it_as_user(
				$actor,
				static function () use ( $target, $uuid ) {
					return asc_it_rest( 'POST', '/credentials/rotate-password', array( 'user_id' => $target, 'uuid' => $uuid ) );
				}
			);
			asc_assert_same( 200, $ok->get_status(), 'rotate on an editable user: ' . wp_json_encode( $ok->get_data() ) );
			asc_assert( ! in_array( $uuid, asc_it_password_uuids( $target ), true ), 'old password survived the rotate' );
		} finally {
			asc_it_delete_user( $target );
			asc_it_delete_user( $actor );
		}
	}
);

asc_it(
	'rotate-password REST: refused for App Password auth and in read-only mode (SEC-08)',
	function () {
		$actor   = asc_it_user( 'administrator' );
		$target  = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$ro_key  = AI_Site_Connector_Permissions::READ_ONLY_OPTION;
		$ro_prev = get_option( $ro_key, null );
		try {
			$own    = asc_it_core_password( $actor, 'ASC IT agent credential' );
			$uuid   = asc_it_core_password( $target );
			$rotate = static function () use ( $actor, $target, $uuid ) {
				return asc_it_as_user(
					$actor,
					static function () use ( $target, $uuid ) {
						return asc_it_rest( 'POST', '/credentials/rotate-password', array( 'user_id' => $target, 'uuid' => $uuid ) );
					}
				);
			};

			// Authenticated with the actor's own Application Password.
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Resolver::capture_uuid( get_userdata( $actor ), array( 'uuid' => $own ) );
			try {
				$res = $rotate();
			} finally {
				AI_Site_Connector_App_Password_Resolver::reset_cache();
			}
			asc_assert_same( 403, $res->get_status(), 'rotate with App Password auth' );
			asc_assert_same( 'rest_forbidden_app_password_auth', $res->get_data()['code'], 'App Password auth error code' );
			asc_assert_same( array( $uuid ), asc_it_password_uuids( $target ), 'App Password auth rotated anyway' );

			// Read-only mode.
			update_option( $ro_key, 1 );
			$res = $rotate();
			asc_assert_same( 403, $res->get_status(), 'rotate in read-only mode' );
			asc_assert_same( 'rest_forbidden_read_only', $res->get_data()['code'], 'read-only error code' );
			asc_assert_same( array( $uuid ), asc_it_password_uuids( $target ), 'read-only mode rotated anyway' );
		} finally {
			if ( null === $ro_prev ) {
				delete_option( $ro_key );
			} else {
				update_option( $ro_key, $ro_prev );
			}
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			asc_it_delete_user( $target );
			asc_it_delete_user( $actor );
		}
	}
);
