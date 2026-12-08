<?php
/**
 * Unit tests for the Site Health snapshot quota verdict (SEC2-19).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class SiteHealthTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-content-update.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-site-health.php';
	}

	private function usage( int $total, int $stuck ): array {
		return array(
			'total'   => $total,
			'limit'   => 100,
			'percent' => $total,
			'stuck'   => array_fill( 0, $stuck, array( 'snapshot_id' => 'x', 'post_id' => 1, 'state' => 'pending', 'created_gmt' => '' ) ),
		);
	}

	public function test_room_and_no_stuck_records_is_good(): void {
		$state = \AI_Site_Connector_Site_Health::snapshot_state( $this->usage( 79, 0 ) );
		$this->assertTrue( $state['healthy'] );
		$this->assertStringContainsString( '79 of 100', $state['description'] );
	}

	public function test_eighty_percent_warns_and_names_the_recovery_command(): void {
		$state = \AI_Site_Connector_Site_Health::snapshot_state( $this->usage( 80, 0 ) );
		$this->assertFalse( $state['healthy'] );
		$this->assertStringContainsString( 'nearly full', $state['label'] );
		$this->assertStringContainsString( 'wp ai-connector stuck-snapshots', $state['description'] );
	}

	public function test_any_stuck_record_warns(): void {
		$state = \AI_Site_Connector_Site_Health::snapshot_state( $this->usage( 3, 1 ) );
		$this->assertFalse( $state['healthy'] );
		$this->assertStringContainsString( 'stuck', $state['label'] );
	}

	public function test_unreadable_store_is_not_reported_healthy(): void {
		$this->assertFalse( \AI_Site_Connector_Site_Health::snapshot_state( null )['healthy'] );
	}
}
