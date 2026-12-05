<?php
/**
 * Unit tests for pure helpers on AI_Site_Connector_Admin_Page.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminPageTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * UX-02: a datetime-local value is a wall-clock time in the site
	 * timezone. 17:00 in Denver (UTC-6 in June) is 23:00 UTC, not 17:00 UTC.
	 */
	public function test_expiry_is_read_in_the_site_timezone(): void {
		$tz  = new \DateTimeZone( 'America/Denver' );
		$now = gmmktime( 0, 0, 0, 1, 1, 2030 );
		$ts  = \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00', $tz, $now );
		$this->assertSame( gmmktime( 23, 0, 0, 6, 1, 2030 ), $ts );
	}

	public function test_expiry_accepts_seconds_and_fixed_offset_zones(): void {
		$tz  = new \DateTimeZone( '+05:30' );
		$now = gmmktime( 0, 0, 0, 1, 1, 2030 );
		$ts  = \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00:30', $tz, $now );
		$this->assertSame( gmmktime( 11, 30, 30, 6, 1, 2030 ), $ts );
	}

	public function test_expiry_defaults_to_wp_timezone(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Los_Angeles' ) );
		$ts = \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00', null, gmmktime( 0, 0, 0, 1, 1, 2030 ) );
		$this->assertSame( gmmktime( 0, 0, 0, 6, 2, 2030 ), $ts );
	}

	public function test_expiry_blank_is_null(): void {
		$this->assertNull( \AI_Site_Connector_Admin_Page::parse_expires_input( '  ', new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_expiry_in_the_past_is_refused_in_site_time(): void {
		$tz  = new \DateTimeZone( 'America/Denver' );
		$now = gmmktime( 20, 0, 0, 6, 1, 2030 ); // 14:00 in Denver.
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T13:59', $tz, $now ) );
		$this->assertIsInt( \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T14:01', $tz, $now ) );
	}

	public function test_expiry_garbage_is_refused(): void {
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Admin_Page::parse_expires_input( 'not a date', new \DateTimeZone( 'UTC' ) ) );
	}
}
