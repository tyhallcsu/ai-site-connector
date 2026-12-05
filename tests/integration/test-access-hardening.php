<?php
/**
 * Access hardening: post visibility, read_content gate, XML-RPC extras,
 * IP allowlist validation, last-request throttle.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'ip allowlist: the Credentials form refuses invalid CIDRs and names them (UX-01)',
	function () {
		$parse = new ReflectionMethod( 'AI_Site_Connector_Admin_Page', 'parse_ip_allowlist_input' );
		if ( PHP_VERSION_ID < 80100 ) {
			$parse->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		}
		$ok = $parse->invoke( null, "192.0.2.0/24\n2001:db8::/32" );
		asc_assert_same( array( '192.0.2.0/24', '2001:db8::/32' ), $ok, 'valid list' );

		$bad = $parse->invoke( null, "10.0.0.1/\noffice.example.com\n10.0.0.0/99" );
		asc_assert( is_wp_error( $bad ), 'all-invalid allowlist was accepted' );
		foreach ( array( '10.0.0.1/', 'office.example.com', '10.0.0.0/99' ) as $entry ) {
			asc_assert( false !== strpos( $bad->get_error_message(), $entry ), "error does not name {$entry}" );
		}

		$mixed = $parse->invoke( null, '192.0.2.0/24, 198.51.100.0/40' );
		asc_assert( is_wp_error( $mixed ), 'partly invalid allowlist was accepted' );

		asc_assert_same( array(), $parse->invoke( null, "  \n" ), 'blank input means no restriction' );
	}
);
