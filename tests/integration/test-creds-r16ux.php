<?php
/**
 * R16UX-04: rotating a password twice leaves one "(rotated DATE)" suffix,
 * dated in the site timezone.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'creds: repeated rotation keeps one rotated suffix dated in the site timezone (R16UX-04)',
	function () {
		$user   = asc_it_user( 'editor' );
		$old_tz = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Pacific/Kiritimati' ); // UTC+14: the local day can differ from the UTC day.
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $user, 'asc-it-r16ux04' );
			asc_assert( is_array( $minted ), 'could not mint' );
			$first = AI_Site_Connector_Application_Passwords::rotate( $user, $minted['uuid'] );
			asc_assert( is_array( $first ), 'first rotate failed' );
			$second = AI_Site_Connector_Application_Passwords::rotate( $user, $first['uuid'] );
			asc_assert( is_array( $second ), 'second rotate failed' );

			$names = array();
			foreach ( WP_Application_Passwords::get_user_application_passwords( $user ) as $item ) {
				$names[] = $item['name'];
			}
			asc_assert_same( 1, count( $names ), 'one password left' );
			asc_assert( 1 === preg_match( '/^asc-it-r16ux04 \(rotated \d{4}-\d{2}-\d{2}\)$/', $names[0] ), 'rotated name has a single dated suffix: ' . $names[0] );
		} finally {
			update_option( 'timezone_string', $old_tz );
			asc_it_delete_user( $user );
		}
	}
);
