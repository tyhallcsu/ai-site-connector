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

	/** R34UX-02: one stuck record reads in the singular, not "1 are stuck". */
	public function test_single_stuck_record_uses_singular_wording(): void {
		$description = \AI_Site_Connector_Site_Health::snapshot_state( $this->usage( 1, 1 ) )['description'];
		$this->assertStringContainsString( '1 of 100 rollback snapshot slots is in use.', $description );
		$this->assertStringContainsString( '1 is a stuck recovery record from an interrupted update or failed rollback.', $description );
		$this->assertStringNotContainsString( '1 are', $description );
	}

	/** R34UX-02: several stuck records read in the plural. */
	public function test_several_stuck_records_use_plural_wording(): void {
		$description = \AI_Site_Connector_Site_Health::snapshot_state( $this->usage( 5, 3 ) )['description'];
		$this->assertStringContainsString( '5 of 100 rollback snapshot slots are in use.', $description );
		$this->assertStringContainsString( '3 are stuck recovery records from interrupted updates or failed rollbacks.', $description );
	}

	/** R34UX-02: the stuck clause is left out when nothing is stuck. */
	public function test_no_stuck_records_omits_the_stuck_clause(): void {
		$description = \AI_Site_Connector_Site_Health::snapshot_state( $this->usage( 79, 0 ) )['description'];
		$this->assertSame( '79 of 100 rollback snapshot slots are in use.', $description );
	}

	/** R34UX-02: both clauses go through _n() so translators get every plural form. */
	public function test_summary_clauses_are_pluralised_in_source(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-site-health.php' );
		$this->assertStringNotContainsString( '%3$d are stuck', $source );
		$this->assertSame( 2, substr_count( $source, "_n( '%" ) );
	}

	public function test_unreadable_store_is_not_reported_healthy(): void {
		$this->assertFalse( \AI_Site_Connector_Site_Health::snapshot_state( null )['healthy'] );
	}
}
