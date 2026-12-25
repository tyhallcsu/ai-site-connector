<?php
/**
 * R27UX-02: the Credentials usage column keeps a small sample rate non-zero
 * ("sampled at 0.1%", not "sampled at 0%").
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminUsageSampleR27uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'number_format_i18n',
			array(
				'return' => static function ( $number, $decimals = 0 ) {
					return number_format( (float) $number, (int) $decimals );
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @return array<string, array{0: float, 1: string}>
	 */
	public static function rates(): array {
		return array(
			'0.1%'        => array( 0.001, '(sampled at 0.1%)' ),
			'0.4%'        => array( 0.004, '(sampled at 0.4%)' ),
			'0.25%'       => array( 0.0025, '(sampled at 0.25%)' ),
			'10%'         => array( 0.1, '(sampled at 10%)' ),
			'12.5%'       => array( 0.125, '(sampled at 12.5%)' ),
			'under 0.01%' => array( 0.00001, '(sampled at under 0.01%)' ),
			'0.005%'      => array( 0.00005, '(sampled at under 0.01%)' ),
			'0.0099%'     => array( 0.000099, '(sampled at under 0.01%)' ),
			'0.01%'       => array( 0.0001, '(sampled at 0.01%)' ),
			'0.015%'      => array( 0.00015, '(sampled at 0.02%)' ),
		);
	}

	/**
	 * @dataProvider rates
	 * @param float  $rate     Sample rate.
	 * @param string $expected Label.
	 */
	public function test_sample_label_stays_non_zero( float $rate, string $expected ): void {
		$this->assertSame( $expected, \AI_Site_Connector_Admin_App_Passwords::usage_sample_label( $rate ) );
	}

	public function test_render_uses_the_helper(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "self::usage_sample_label( (float) \$usage['rate'] )", $src );
		$this->assertStringNotContainsString( "number_format_i18n( \$usage['rate'] * 100, 0 )", $src );
	}
}
