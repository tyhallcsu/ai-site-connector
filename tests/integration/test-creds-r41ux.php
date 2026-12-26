<?php
/**
 * R41UX-02: Generate refused because Application Passwords are off for
 * the chosen user marks the User field, not only the page flash.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'creds: Generate refused for a user whose Application Passwords are off marks the user field (R41UX-02)',
	function () {
		$user = asc_it_user( 'editor' );
		try {
			$refused = asc_it_with_filter(
				'wp_is_application_passwords_available_for_user',
				static function ( $available, $who ) use ( $user ) {
					return ( $who instanceof WP_User && (int) $who->ID === $user ) ? false : $available;
				},
				static function () use ( $user ) {
					return AI_Site_Connector_Application_Passwords::create_for_user( $user, 'asc-it-r41ux02' );
				},
				10,
				2
			);
			asc_assert( is_wp_error( $refused ), 'mint was not refused for the blocked user' );
			asc_assert_same( 'app_passwords_unavailable', $refused->get_error_code(), 'refusal code' );
			asc_assert( wp_is_application_passwords_available(), 'still available site-wide, so Generate stays enabled' );

			// What refuse() keeps for the next render.
			$message = sanitize_text_field( $refused->get_error_message() );
			AI_Site_Connector_Admin_Form_State::remember(
				'generate',
				array(
					'user_id'       => $user,
					'app_name'      => 'asc-it-r41ux02',
					'error'         => sanitize_key( $refused->get_error_code() ),
					'error_message' => $message,
				)
			);
			$html = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		asc_assert( 1 === preg_match( '#<select id="ai_user_id" name="ai_user_id" required aria-describedby="ai_user_id_help" aria-invalid="true">#', $html ), 'user field not marked invalid' );
		asc_assert( false !== strpos( $html, '<p class="description" id="ai_user_id_help"><strong class="asc-field-error">' . esc_html( $message ) . '</strong> ' ), 'error not first in the user description' );
		asc_assert( 1 === substr_count( $html, 'aria-invalid="true"' ), 'only the user field is marked' );
	}
);
