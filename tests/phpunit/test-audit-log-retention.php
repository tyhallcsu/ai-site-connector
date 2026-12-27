<?php
/**
 * R50QA-01: a retention filter that returns 0 or less (or null / false)
 * falls back to the documented 90-day default, not the 1-day floor.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditLogRetentionTest extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R50QA01';

	protected function setUp(): void {
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** Load includes/class-audit-log.php under another class name. */
	private static function real_audit_log(): string {
		if ( ! class_exists( self::REAL, false ) ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
			$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
			self::assertSame( 1, $count, 'class declaration not found' );
			$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
			file_put_contents( $file, $src );
			require $file;
			unlink( $file );
		}
		return self::REAL;
	}

	/** @return array<string, array{mixed}> */
	public static function non_positive_returns(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -5 ),
			'null'     => array( null ),
			'false'    => array( false ),
			'string'   => array( 'never' ),
			'array'    => array( array( 30 ) ),
		);
	}

	/**
	 * @dataProvider non_positive_returns
	 * @param mixed $reply Filter return value.
	 */
	public function test_filter_return_of_zero_or_less_means_the_default( $reply ): void {
		$real = self::real_audit_log();
		WP_Mock::userFunction( 'get_option' )->andReturn( 30 );
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 30 )->reply( $reply );
		$this->assertSame( 90, $real::retention_days(), 'a non-positive filter return falls back to the 90-day default, not 1 day' );
	}

	public function test_positive_filter_returns_are_kept_and_clamped(): void {
		$real = self::real_audit_log();
		WP_Mock::userFunction( 'get_option' )->andReturn( 30 );
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 30 )->reply( 7 );
		$this->assertSame( 7, $real::retention_days() );
		$this->assertSame( 1, $real::clamp_retention( 1 ) );
		$this->assertSame( 3650, $real::clamp_retention( 99999 ) );
		$this->assertSame( 45, $real::clamp_retention( '45' ) );
	}

	public function test_unfiltered_value_passes_through(): void {
		$real = self::real_audit_log();
		WP_Mock::userFunction( 'get_option' )->andReturn( 30 );
		$this->assertSame( 30, $real::retention_days() );
	}

	public function test_stored_zero_still_means_the_default(): void {
		$real = self::real_audit_log();
		WP_Mock::userFunction( 'get_option' )->andReturn( 0 );
		$this->assertSame( 90, $real::retention_days() );
	}

	public function test_stub_mirrors_the_real_clamp(): void {
		$real = self::real_audit_log();
		foreach ( array( 0, -5, null, false, 1, 45, 3650, 9000, '12', 'x' ) as $value ) {
			$this->assertSame( $real::clamp_retention( $value ), \AI_Site_Connector_Audit_Log::clamp_retention( $value ), 'tests/phpunit/stubs.php clamp_retention() drifted for ' . var_export( $value, true ) );
		}
	}
}
