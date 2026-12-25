<?php
/**
 * R31UX-01: the Connection tab's "Sign in as" list includes AI users that
 * hold no connector Application Password yet (operator role or the
 * managed-user meta), and not unrelated users.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'connection: Sign in as lists AI users without a connector password (R31UX-01)',
	function () {
		$operator = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$managed  = asc_it_user( 'editor' );
		$customer = asc_it_user( 'subscriber' );
		update_user_meta( $managed, AI_Site_Connector_User_Manager::META_KEY_AI_USER, 1 );
		try {
			$holders = AI_Site_Connector_User_Manager::credential_holder_ids();
			asc_assert( ! in_array( $operator, $holders, true ) && ! in_array( $managed, $holders, true ), 'fixture already holds a connector password' );

			$html = asc_it_render_admin_tab( 'connection' );
			asc_assert( 1 === preg_match( '#<select id="asc-live-user"[^>]*>(.*?)</select>#s', $html, $m ), 'Sign in as select missing' );
			foreach ( array( $operator, $managed ) as $id ) {
				$login = get_userdata( $id )->user_login;
				asc_assert( false !== strpos( $m[1], '<option value="' . $id . '">' . esc_html( sprintf( '%s (id=%d)', $login, $id ) ) . '</option>' ), "password-less AI user {$id} missing from Sign in as" );
			}
			asc_assert( false === strpos( $m[1], 'value="' . $customer . '"' ), 'unrelated user listed without a search' );
		} finally {
			asc_it_delete_user( $operator );
			asc_it_delete_user( $managed );
			asc_it_delete_user( $customer );
		}
	}
);
