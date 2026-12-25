<?php
/**
 * Review of PR #455: a sample rate of exactly 0 (tracking disabled, which
 * rollup_for() still reports as sampled => true) must not be labelled as a
 * positive "under 0.01%" sample. Before the PR it read "(sampled at 0%)".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminUsageSampleZeroReviewTest extends TestCase {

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

	public function test_zero_rate_is_not_labelled_under_one_hundredth_percent(): void {
		$label = \AI_Site_Connector_Admin_App_Passwords::usage_sample_label( 0.0 );
		$this->assertStringNotContainsString( 'under 0.01%', $label );
	}
}
