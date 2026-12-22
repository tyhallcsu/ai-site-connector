<?php
/**
 * R19UX-01: an expired Application Password is not rotated (the new one
 * would inherit the past expiry); a password with a future expiry still
 * rotates and keeps it.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'creds: rotate refuses an expired password and keeps it untouched (R19UX-01)',
	function () {
		$user = asc_it_user( 'editor' );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $user, 'asc-it-r19ux01-expired' );
			asc_assert( is_array( $minted ), 'could not mint' );
			AI_Site_Connector_App_Password_Meta::set_expires_at( $user, $minted['uuid'], time() - HOUR_IN_SECONDS );

			$res = AI_Site_Connector_Application_Passwords::rotate( $user, $minted['uuid'] );
			asc_assert( is_wp_error( $res ), 'rotate of an expired password must fail' );
			asc_assert_same( 'password_expired', $res->get_error_code(), 'error code' );

			$uuids = array();
			foreach ( WP_Application_Passwords::get_user_application_passwords( $user ) as $item ) {
				$uuids[] = $item['uuid'];
			}
			asc_assert_same( array( $minted['uuid'] ), $uuids, 'no password minted, the expired one kept' );
		} finally {
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'creds: rotate keeps a future expiry (R19UX-01)',
	function () {
		$user = asc_it_user( 'editor' );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $user, 'asc-it-r19ux01-future' );
			asc_assert( is_array( $minted ), 'could not mint' );
			$expires = time() + DAY_IN_SECONDS;
			AI_Site_Connector_App_Password_Meta::set_expires_at( $user, $minted['uuid'], $expires );

			$rotated = AI_Site_Connector_Application_Passwords::rotate( $user, $minted['uuid'] );
			asc_assert( is_array( $rotated ), 'rotate failed' );
			asc_assert_same( $expires, AI_Site_Connector_App_Password_Meta::get_expires_at( $user, $rotated['uuid'] ), 'expiry carried over' );
		} finally {
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'creds: a refused Generate marks the rejected field, not only a flash (R19UX-02)',
	function () {
		$user = asc_it_user( 'editor' );
		AI_Site_Connector_Admin_Form_State::remember(
			'generate',
			array(
				'user_id'       => $user,
				'app_name'      => 'asc-it-r19ux02',
				'ip_allowlist'  => 'not-a-cidr',
				'error'         => 'invalid_ip_allowlist',
				'error_message' => 'IP allowlist has invalid entries: not-a-cidr.',
			)
		);
		try {
			$html  = asc_it_render_admin_tab( 'credentials' );
			$again = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		asc_assert( 1 === preg_match( '#<textarea id="ai_ip_allowlist"[^>]*aria-describedby="ai_ip_allowlist_help" aria-invalid="true"#', $html ), 'IP allowlist not marked invalid' );
		asc_assert( 1 === preg_match( '#<p class="description" id="ai_ip_allowlist_help"><strong class="asc-field-error">IP allowlist has invalid entries: not-a-cidr\.</strong> #', $html ), 'error not first in the IP description' );
		asc_assert( 1 === substr_count( $html, 'aria-invalid="true"' ), 'only the rejected field is marked' );
		asc_assert( false === strpos( $again, 'aria-invalid="true"' ), 'the mark shows once, like the kept input' );
	}
);
