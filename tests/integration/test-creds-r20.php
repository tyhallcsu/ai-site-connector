<?php
/**
 * R20UX-02: a second Generate for the same user and day gets a unique
 * default name. R20QA-03: an emptied name is kept, and name/user refusals
 * mark their field. R20-01: Rotate is disabled for a user whose
 * Application Passwords are off. R20QA-01: REST rotate-password answers
 * client errors with 4xx, not 500.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'creds: the suggested name is unique for a user who already has it (R20UX-02)',
	function () {
		// The date is part of the name: stay clear of UTC midnight so it cannot roll between reads (R21QA-02).
		$left = DAY_IN_SECONDS - ( time() % DAY_IN_SECONDS );
		if ( $left < 5 ) {
			sleep( $left + 1 );
		}
		$user = asc_it_user( 'editor' );
		try {
			$base  = AI_Site_Connector_Application_Passwords::suggested_name();
			$first = AI_Site_Connector_Application_Passwords::create_for_user( $user, AI_Site_Connector_Application_Passwords::suggested_name( $user ) );
			asc_assert( is_array( $first ), 'first mint failed' );
			asc_assert_same( $base, $first['name'], 'first password takes the plain suggestion' );
			$second_name = AI_Site_Connector_Application_Passwords::suggested_name( $user );
			asc_assert_same( $base . ' (2)', $second_name, 'second suggestion' );
			$second = AI_Site_Connector_Application_Passwords::create_for_user( $user, $second_name );
			asc_assert( is_array( $second ), 'second mint refused: ' . ( is_wp_error( $second ) ? $second->get_error_code() : '' ) );
			asc_assert_same( $base . ' (3)', AI_Site_Connector_Application_Passwords::suggested_name( $user ), 'third suggestion' );
		} finally {
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'creds: a refused Generate keeps an emptied name and marks the name field (R20QA-03)',
	function () {
		$user = asc_it_user( 'editor' );
		AI_Site_Connector_Admin_Form_State::remember(
			'generate',
			array(
				'user_id'       => $user,
				'app_name'      => '',
				'error'         => 'invalid_name',
				'error_message' => 'Application Password name is required.',
			)
		);
		try {
			$html = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		asc_assert( 1 === preg_match( '#<input type="text" id="ai_app_name" name="ai_app_name" value="" class="regular-text" required aria-describedby="ai_app_name_help" aria-invalid="true" />#', $html ), 'name field not kept empty and marked invalid' );
		asc_assert( 1 === preg_match( '#<p class="description" id="ai_app_name_help"><strong class="asc-field-error">Application Password name is required\.</strong> #', $html ), 'error not first in the name description' );
		asc_assert( 1 === substr_count( $html, 'aria-invalid="true"' ), 'only the name field is marked' );
	}
);

asc_it(
	'creds: a refused target user marks the user field (R20QA-03)',
	function () {
		$user = asc_it_user( 'editor' );
		AI_Site_Connector_Admin_Form_State::remember(
			'generate',
			array(
				'user_id'       => $user,
				'app_name'      => 'asc-it-r20qa03',
				'error'         => 'rest_forbidden_target_user',
				'error_message' => 'You are not allowed to manage Application Passwords for this user.',
			)
		);
		try {
			$html = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		asc_assert( 1 === preg_match( '#<select id="ai_user_id" name="ai_user_id" required aria-describedby="ai_user_id_help" aria-invalid="true">#', $html ), 'user field not marked invalid' );
		asc_assert( 1 === preg_match( '#<p class="description" id="ai_user_id_help"><strong class="asc-field-error">You are not allowed#', $html ), 'error not first in the user description' );
		asc_assert( false !== strpos( $html, 'value="asc-it-r20qa03"' ), 'typed name kept' );
	}
);

asc_it(
	'creds: Rotate is disabled for a user whose Application Passwords are off (R20-01)',
	function () {
		$user = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $user, 'asc-it-r20-01' );
			asc_assert( is_array( $minted ), 'could not mint' );
			$html = asc_it_with_filter(
				'wp_is_application_passwords_available_for_user',
				static function ( $available, $who ) use ( $user ) {
					return ( $who instanceof WP_User && (int) $who->ID === $user ) ? false : $available;
				},
				static function () {
					return asc_it_render_admin_tab( 'credentials' );
				},
				10,
				2
			);
			$note = AI_Site_Connector_Admin_App_Passwords::ROTATE_USER_BLOCKED_NOTE_PREFIX . $user;
			asc_assert( false !== strpos( $html, 'id="' . $note . '"' ), 'per-user note missing' );
			asc_assert( 1 === preg_match( '#aria-label="Rotate asc-it-r20-01 \([^)]*\)" disabled="disabled" aria-describedby="' . preg_quote( $note, '#' ) . '"#', $html ), 'Rotate not disabled with the note' );
			asc_assert( 1 === preg_match( '#aria-label="Revoke asc-it-r20-01 \([^)]*\)">#', $html ), 'Revoke stays available' );
		} finally {
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'rotate-password REST: client errors answer 4xx, not 500 (R20QA-01)',
	function () {
		$actor  = asc_it_user( 'administrator' );
		$target = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		try {
			$uuid   = asc_it_core_password( $target, 'asc-it-r20qa01' );
			$rotate = static function ( array $params ) use ( $actor, $target ) {
				return asc_it_as_user(
					$actor,
					static function () use ( $params, $target ) {
						return asc_it_rest( 'POST', '/credentials/rotate-password', array_merge( array( 'user_id' => $target ), $params ) );
					}
				);
			};
			$off = static function ( $fn ) {
				return asc_it_with_filter( 'wp_is_application_passwords_available', '__return_false', $fn );
			};
			$off_for_user = static function ( $fn ) {
				return asc_it_with_filter( 'wp_is_application_passwords_available_for_user', '__return_false', $fn );
			};

			$cases = array(
				'unknown uuid'      => array( 404, 'password_not_found', static function () use ( $rotate ) {
					return $rotate( array( 'uuid' => '00000000-0000-4000-8000-000000000000' ) );
				} ),
				'empty uuid'        => array( 400, 'invalid_input', static function () use ( $rotate ) {
					return $rotate( array( 'uuid' => '' ) );
				} ),
				'blank name'        => array( 400, 'invalid_name', static function () use ( $rotate, $uuid ) {
					return $rotate( array( 'uuid' => $uuid, 'name' => '   ' ) );
				} ),
				'feature off'       => array( 403, 'app_passwords_unavailable', static function () use ( $rotate, $uuid, $off ) {
					return $off( static function () use ( $rotate, $uuid ) {
						return $rotate( array( 'uuid' => $uuid ) );
					} );
				} ),
				'off for this user' => array( 403, 'app_passwords_unavailable', static function () use ( $rotate, $uuid, $off_for_user ) {
					return $off_for_user( static function () use ( $rotate, $uuid ) {
						return $rotate( array( 'uuid' => $uuid ) );
					} );
				} ),
			);
			foreach ( $cases as $label => $case ) {
				$res = call_user_func( $case[2] );
				asc_assert_same( $case[0], $res->get_status(), $label . ': ' . wp_json_encode( $res->get_data() ) );
				asc_assert_same( $case[1], $res->get_data()['code'], $label . ' code' );
				asc_assert_same( array( $uuid ), asc_it_password_uuids( $target ), $label . ' changed the passwords' );
			}

			// Plain HTTP (https_required) cannot be reproduced here: the CI
			// site defines AI_SITE_CONNECTOR_ALLOW_HTTP. Its status comes
			// from the same map, which the unit tests pin.
			asc_assert_same( 403, AI_Site_Connector_Application_Passwords::ERROR_STATUS['https_required'], 'https_required status' );
		} finally {
			asc_it_delete_user( $target );
			asc_it_delete_user( $actor );
		}
	}
);
