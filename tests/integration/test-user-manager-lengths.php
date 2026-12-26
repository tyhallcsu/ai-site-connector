<?php
/**
 * R39QA-02: create_user() measures the email and display name core will
 * store. pre_user_email and pre_user_display_name turn '&' into '&amp;',
 * so a value at the column limit that contains '&' is refused with an
 * error tied to the field instead of wp_insert_user()'s db_insert_error.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'user manager: an email or display name core lengthens past its column is refused (R39QA-02)',
	function () {
		$suffix = strtolower( wp_generate_password( 6, false ) );
		$email  = 'r&d' . str_repeat( 'a', 54 ) . $suffix . '@' . str_repeat( 'b', 23 ) . '.example.test';
		asc_assert_same( 100, strlen( $email ), 'email fixture length' );
		asc_assert( strlen( wp_unslash( apply_filters( 'pre_user_email', $email ) ) ) > 100, 'core no longer lengthens an email with "&"' );

		$result = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'asc_it_len_e_' . $suffix,
				'email'    => $email,
				'role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
			)
		);
		if ( is_int( $result ) ) {
			asc_it_delete_user( $result );
		}
		asc_assert( is_wp_error( $result ), 'a 100-character email with "&" was accepted' );
		asc_assert_same( 'user_email_too_long', $result->get_error_code(), 'email error code' );

		$display = str_repeat( 'R&D ', 62 ) . 'AI';
		asc_assert_same( 250, mb_strlen( $display ), 'display fixture length' );
		$result = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'asc_it_len_d_' . $suffix,
				'email'    => 'asc-it-len-' . $suffix . '@example.test',
				'role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
				'display'  => $display,
			)
		);
		if ( is_int( $result ) ) {
			asc_it_delete_user( $result );
		}
		asc_assert( is_wp_error( $result ), 'a 250-character display name with "&" was accepted' );
		asc_assert_same( 'display_name_too_long', $result->get_error_code(), 'display name error code' );
		asc_assert( false === username_exists( 'asc_it_len_d_' . $suffix ), 'a user was created anyway' );

		// Under the limit after escaping: still created.
		$display = str_repeat( 'R&D ', 20 ) . 'AI';
		$result  = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'asc_it_len_ok_' . $suffix,
				'email'    => 'asc-it-len-ok-' . $suffix . '@example.test',
				'role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
				'display'  => $display,
			)
		);
		try {
			asc_assert( is_int( $result ), 'a display name that fits after escaping was refused: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
		} finally {
			if ( is_int( $result ) ) {
				asc_it_delete_user( $result );
			}
		}
	}
);
