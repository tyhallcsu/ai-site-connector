<?php
/**
 * R5UX-16 / R5UX-17: the Connection tab "Last successful request" and the
 * Credentials "Expires" column use the site timezone and date/time formats
 * (UX-22), keeping the raw UTC value in a <time datetime> attribute.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminLocalDatesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $default = false ) {
					if ( 'date_format' === $name ) {
						return 'F j, Y';
					}
					return 'time_format' === $name ? 'g:i a' : $default;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_date',
			array(
				'return' => function ( $format, $ts ) {
					return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( new \DateTimeZone( 'America/Denver' ) )->format( $format );
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_last_request_is_shown_in_site_timezone_and_format(): void {
		$this->assertSame(
			'<time datetime="2026-12-05T00:30:00+00:00">December 4, 2026 5:30 pm</time>',
			\AI_Site_Connector_Admin_Connection::last_request_html( '2026-12-05T00:30:00+00:00' )
		);
	}

	public function test_last_request_with_offset_keeps_utc_in_datetime_attribute(): void {
		$this->assertSame(
			'<time datetime="2026-12-05T00:30:00+00:00">December 4, 2026 5:30 pm</time>',
			\AI_Site_Connector_Admin_Connection::last_request_html( '2026-12-05T02:30:00+02:00' )
		);
	}

	public function test_empty_last_request_is_empty(): void {
		$this->assertSame( '', \AI_Site_Connector_Admin_Connection::last_request_html( '' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Connection::last_request_html( '   ' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Connection::last_request_html( false ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Connection::last_request_html( array( 'x' ) ) );
	}

	public function test_invalid_last_request_is_shown_raw_without_time_element(): void {
		$this->assertSame( 'not a date', \AI_Site_Connector_Admin_Connection::last_request_html( 'not a date' ) );
		$this->assertSame( '2026-13-45T99:00:00+00:00', \AI_Site_Connector_Admin_Connection::last_request_html( '2026-13-45T99:00:00+00:00' ) );
	}

	public function test_expires_uses_site_format_not_hardcoded(): void {
		$this->assertSame(
			'<time datetime="2026-12-05T00:30:00+00:00">December 4, 2026 5:30 pm</time>',
			\AI_Site_Connector_Admin_App_Passwords::expires_html( 1796430600 )
		);
	}

	public function test_render_paths_use_the_helpers(): void {
		$root = dirname( __DIR__, 2 ) . '/includes/admin/';
		$conn = (string) file_get_contents( $root . 'class-admin-connection.php' );
		$this->assertStringContainsString( 'self::last_request_html( get_option( AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION', $conn );
		$apps = (string) file_get_contents( $root . 'class-admin-app-passwords.php' );
		$this->assertStringNotContainsString( "wp_date( 'Y-m-d H:i T'", $apps );
		$this->assertStringContainsString( "self::expires_html( \$limits['expires_at'] )", $apps );
	}
}
