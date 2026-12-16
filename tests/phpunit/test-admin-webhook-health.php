<?php
/**
 * R5UX-09: the Audit tab webhook card shows delivery health.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminWebhookHealthTest extends TestCase {

	const NOW = 1800000000;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		WP_Mock::userFunction(
			'human_time_diff',
			array(
				'return' => static function ( $from, $to ) {
					return ( $to - $from ) . ' secs';
				},
			)
		);
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $name, $fallback = false ) {
					return $fallback;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_date',
			array(
				'return' => static function ( $format, $ts ) {
					return 'D' . $ts;
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function rows( array $health ) {
		$out = array();
		foreach ( \AI_Site_Connector_Admin_Audit::webhook_health_rows( $health + array( 'last_failure_message' => '' ), self::NOW ) as $row ) {
			$out[ $row['label'] ] = $row['value'];
		}
		return $out;
	}

	public function test_never_delivered(): void {
		$rows = $this->rows( array( 'queue_depth' => 0, 'last_success' => 0, 'last_failure' => 0 ) );
		$this->assertSame( 'No deliveries yet', $rows['Status'] );
		$this->assertSame( '0', $rows['Queued events'] );
		$this->assertSame( 'Never', $rows['Last success'] );
		$this->assertSame( 'Never', $rows['Last failure'] );
		$this->assertArrayNotHasKey( 'Last failure message', $rows );
	}

	public function test_queued_but_not_delivered(): void {
		$rows = $this->rows( array( 'queue_depth' => 4, 'last_success' => 0, 'last_failure' => 0 ) );
		$this->assertStringStartsWith( 'Waiting', $rows['Status'] );
		$this->assertSame( '4', $rows['Queued events'] );
	}

	public function test_healthy_shows_last_success_time(): void {
		$rows = $this->rows( array( 'queue_depth' => 0, 'last_success' => self::NOW - 30, 'last_failure' => self::NOW - 600 ) );
		$this->assertStringStartsWith( 'Healthy', $rows['Status'] );
		$this->assertSame( '30 secs ago (D' . ( self::NOW - 30 ) . ')', $rows['Last success'] );
		$this->assertSame( '600 secs ago (D' . ( self::NOW - 600 ) . ')', $rows['Last failure'] );
	}

	public function test_failing_shows_time_and_message(): void {
		$rows = $this->rows(
			array(
				'queue_depth'          => 12,
				'last_success'         => self::NOW - 3600,
				'last_failure'         => self::NOW - 5,
				'last_failure_message' => 'Delivery to siem.example failed (http_503).',
			)
		);
		$this->assertStringStartsWith( 'Failing', $rows['Status'] );
		$this->assertSame( '12', $rows['Queued events'] );
		$this->assertSame( '5 secs ago (D' . ( self::NOW - 5 ) . ')', $rows['Last failure'] );
		$this->assertSame( 'Delivery to siem.example failed (http_503).', $rows['Last failure message'] );
	}

	public function test_last_outcome_wins_over_equal_timestamps(): void {
		$rows = $this->rows(
			array(
				'queue_depth'  => 0,
				'last_success' => self::NOW - 5,
				'last_failure' => self::NOW - 5,
				'last_outcome' => 'success',
			)
		);
		$this->assertStringStartsWith( 'Healthy', $rows['Status'] );
	}

	public function test_card_renders_health_table_escaped(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'AI_Site_Connector_Audit_Webhook::delivery_health()', $src );
		$this->assertStringContainsString( 'self::webhook_health_rows( $health, time() )', $src );
		$this->assertStringContainsString( "echo esc_html( \$health_row['value'] )", $src );
	}
}
