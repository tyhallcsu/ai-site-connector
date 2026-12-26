<?php
/**
 * Round 45 Audit tab filter UX fixes.
 *
 * R45UX-01: the Action filter matches the exact action name, so it is a
 * select built from the recorded action names (distinct_actions()), not a
 * free-text box where partial text silently matched nothing.
 *
 * R45UX-02: a Since date later than Until is flagged on both date fields
 * (aria-invalid + aria-describedby) with an inline notice, instead of a
 * bare "No events match the current filter."
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminR45UxTest extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R45UX01';

	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-form-state.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php';
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

	private static function load_real_audit_log(): void {
		if ( class_exists( self::REAL, false ) ) {
			return;
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
		self::assertSame( 1, $count, 'class declaration not found' );
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	private static function audit_src(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
	}

	public function test_distinct_actions_lists_recorded_action_names(): void {
		self::load_real_audit_log();
		$db              = new class() {
			public $prefix  = 'wp_';
			public $queries = array();
			public function get_col( $query ) {
				$this->queries[] = $query;
				return array( 'cache_purged', '', 'connector_disabled' );
			}
		};
		$GLOBALS['wpdb'] = $db;

		$real    = self::REAL;
		$actions = $real::distinct_actions();

		$this->assertCount( 1, $db->queries );
		$this->assertStringContainsString( 'SELECT DISTINCT action FROM wp_ai_site_connector_log', $db->queries[0] );
		$this->assertMatchesRegularExpression( "/WHERE action <> '' ORDER BY action ASC LIMIT 1000$/", $db->queries[0] );
		$this->assertSame( array( 'cache_purged', 'connector_disabled' ), $actions, 'empty names are dropped' );
	}

	public function test_action_filter_is_a_select_built_from_recorded_actions(): void {
		$src = self::audit_src();
		$this->assertStringNotContainsString( '<input type="text" name="filter_action"', $src, 'free-text Action box is gone' );
		$this->assertStringContainsString( '<select name="filter_action">', $src );
		$this->assertStringContainsString( '$actions        = AI_Site_Connector_Audit_Log::distinct_actions();', $src );
		$this->assertStringContainsString( "foreach ( self::audit_tool_choices( \$actions, \$filters['action'] ) as \$action_name )", $src );
		$this->assertStringContainsString( "selected( \$filters['action'], \$action_name )", $src );
	}

	public function test_action_choices_keep_an_applied_action_missing_from_the_log(): void {
		// The kill-switch notice links to filter_action=connector_disabled even before one is logged.
		$choices = \AI_Site_Connector_Admin_Audit::audit_tool_choices( array( 'cache_purged' ), 'connector_disabled' );
		$this->assertSame( array( 'cache_purged', 'connector_disabled' ), $choices );
	}

	public function test_range_reversed_detects_since_after_until(): void {
		$this->assertTrue( \AI_Site_Connector_Admin_Audit::audit_range_reversed( '2026-12-20 00:00:00', '2026-12-10 23:59:59' ) );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_range_reversed( '2026-12-10 00:00:00', '2026-12-20 23:59:59' ) );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_range_reversed( '2026-12-10 07:00:00', '2026-12-11 06:59:59' ), 'one whole local day is not reversed' );
	}

	public function test_range_reversed_ignores_missing_or_unparsed_bounds(): void {
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_range_reversed( '', '2026-12-10 23:59:59' ) );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_range_reversed( '2026-12-20 00:00:00', '' ) );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_range_reversed( 'garbage', '2026-12-10 23:59:59' ) );
	}

	public function test_range_reversed_on_the_converted_day_bounds(): void {
		$tz    = new \DateTimeZone( 'America/Denver' );
		$since = \AI_Site_Connector_Admin_Audit::audit_filter_bound( '2026-12-20', false, $tz );
		$until = \AI_Site_Connector_Admin_Audit::audit_filter_bound( '2026-12-10', true, $tz );
		$this->assertTrue( \AI_Site_Connector_Admin_Audit::audit_range_reversed( $since, $until ) );

		$same_since = \AI_Site_Connector_Admin_Audit::audit_filter_bound( '2026-12-10', false, $tz );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_range_reversed( $same_since, $until ), 'Since and Until on the same day is a valid range' );
	}

	public function test_reversed_range_is_flagged_on_both_date_fields(): void {
		$src = self::audit_src();
		$this->assertStringContainsString( "\$range_reversed = self::audit_range_reversed( \$query['since'], \$query['until'] );", $src );
		$this->assertStringContainsString( 'aria-invalid="true" aria-describedby="asc-audit-range-error"', $src );
		$this->assertSame( 2, substr_count( $src, '<?php echo $range_attrs;' ), 'Since and Until both carry the attributes' );
		$this->assertStringContainsString( 'id="asc-audit-range-error"', $src );
		$this->assertStringContainsString( 'Since is later than Until, so no event can match.', $src );
		$this->assertStringContainsString( 'No events match: Since is later than Until.', $src );
	}
}
