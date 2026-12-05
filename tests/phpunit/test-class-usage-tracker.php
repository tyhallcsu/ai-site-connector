<?php
/**
 * Usage counters (PERF-04): one locked write per password per flush, with
 * the summed counts, instead of a read-modify-write of the whole blob per
 * request that concurrent requests overwrite.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Records the SQL a lock helper sends.
 */
class FakeLockDb {
	/** @var string */
	public $prefix = 'wp_';
	/** @var string[] */
	public $log = array();

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}

	public function get_var( $sql ) {
		$this->log[] = $sql . ' @writes=' . ( isset( $GLOBALS['asc_ut_user_meta_writes'] ) ? $GLOBALS['asc_ut_user_meta_writes'] : 0 );
		return '1';
	}
}

class UsageTrackerTest extends TestCase {

	const UUID = '11111111-2222-3333-4444-555555555555';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-usage-tracker.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		$GLOBALS['asc_ut_user_meta']        = array();
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'], $GLOBALS['wpdb'] );
		$this->set_buffer( array() );
		$cache = new \ReflectionProperty( \AI_Site_Connector_App_Password_Resolver::class, 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$cache->setAccessible( true );
		}
		$cache->setValue( null, array( 'resolved' => false, 'uuid' => null ) );
		WP_Mock::tearDown();
	}

	private function set_buffer( array $buffer ): void {
		$prop = new \ReflectionProperty( \AI_Site_Connector_Usage_Tracker::class, 'buffer' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $buffer );
	}

	private function today( $user_id = 7 ): array {
		$extras = \AI_Site_Connector_App_Password_Meta::get_extras( $user_id, self::UUID );
		return $extras['usage_counters'][ gmdate( 'Y-m-d' ) ];
	}

	public function test_add_usage_applies_a_batch_in_one_write(): void {
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 5, 2, array( '/wp/v2/posts/12' => 3, '/ai-site-connector/v1/mcp' => 2 ) );
		$this->assertSame( 1, $GLOBALS['asc_ut_user_meta_writes'] );
		$day = $this->today();
		$this->assertSame( 5, $day['requests'] );
		$this->assertSame( 2, $day['errors'] );
		$this->assertSame( array( '/wp/v2/posts/{id}' => 3, '/ai-site-connector/v1/mcp' => 2 ), $day['by_route'] );

		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 1, 0, array( '/wp/v2/posts/{id}' => 1 ) );
		$day = $this->today();
		$this->assertSame( 6, $day['requests'] );
		$this->assertSame( 4, $day['by_route']['/wp/v2/posts/{id}'] );
	}

	public function test_increment_usage_keeps_its_contract(): void {
		\AI_Site_Connector_App_Password_Meta::increment_usage( 7, self::UUID, '/wp/v2/pages/9', true );
		\AI_Site_Connector_App_Password_Meta::increment_usage( 7, self::UUID, '/wp/v2/pages/10', false );
		$day = $this->today();
		$this->assertSame( 2, $day['requests'] );
		$this->assertSame( 1, $day['errors'] );
		$this->assertSame( array( '/wp/v2/pages/{id}' => 2 ), $day['by_route'] );
	}

	public function test_flush_writes_once_per_password_with_summed_counts(): void {
		$rows = array();
		foreach ( array( '/wp/v2/posts' => array( 30, 1 ), '/wp/v2/pages' => array( 12, 0 ), '/ai-site-connector/v1/mcp' => array( 8, 3 ) ) as $route => $counts ) {
			$rows[ '7|' . self::UUID . '|' . $route ] = array(
				'user_id'  => 7,
				'uuid'     => self::UUID,
				'route'    => $route,
				'requests' => $counts[0],
				'errors'   => $counts[1],
			);
		}
		$this->set_buffer( $rows );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();

		// Before: one full read-modify-write of the blob per request (50 writes).
		$this->assertSame( 1, $GLOBALS['asc_ut_user_meta_writes'] );
		$day = $this->today();
		$this->assertSame( 50, $day['requests'] );
		$this->assertSame( 4, $day['errors'] );
		$this->assertSame( array( '/wp/v2/posts' => 30, '/wp/v2/pages' => 12, '/ai-site-connector/v1/mcp' => 8 ), $day['by_route'] );

		// Flushing again adds nothing.
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 1, $GLOBALS['asc_ut_user_meta_writes'] );
	}

	public function test_the_write_happens_inside_a_named_lock(): void {
		$db              = new FakeLockDb();
		$GLOBALS['wpdb'] = $db;
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 1, 0, array() );
		$this->assertCount( 2, $db->log );
		$this->assertStringStartsWith( "SELECT GET_LOCK('asc_usage_", $db->log[0] );
		$this->assertStringEndsWith( '@writes=0', $db->log[0] );
		$this->assertStringStartsWith( "SELECT RELEASE_LOCK('asc_usage_", $db->log[1] );
		$this->assertStringEndsWith( '@writes=1', $db->log[1] );
		$this->assertLessThanOrEqual( 64, strlen( explode( "'", $db->log[0] )[1] ), 'MySQL lock names are at most 64 characters' );
	}

	// --- FEAT-20: latency and status per call -----------------------------

	private function observe( $route, $status, $sleep_us ) {
		$request = new \WP_REST_Request( 'GET', $route );
		\AI_Site_Connector_Usage_Tracker::start_timer( null, array(), $request );
		usleep( $sleep_us );
		$response = new \WP_REST_Response( array(), $status );
		$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), $request ) );
	}

	public function test_calls_record_latency_and_status_class(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );

		$this->observe( '/ai-site-connector/v1/media/duplicates', 200, 30000 );
		$this->observe( '/ai-site-connector/v1/media/duplicates', 503, 10000 );
		$this->observe( '/wp/v2/posts/5', 404, 0 );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();

		$day = $this->today();
		$this->assertSame( 3, $day['requests'] );
		$this->assertSame( 3, $day['latency']['n'] );
		$this->assertGreaterThanOrEqual( 40, $day['latency']['ms'] );
		$this->assertGreaterThanOrEqual( 30, $day['latency']['max'] );
		$dup = $day['latency_by_route']['/ai-site-connector/v1/media/duplicates'];
		$this->assertSame( 2, $dup['n'] );
		$this->assertGreaterThanOrEqual( 30, $dup['max'] );
		$this->assertSame( 1, $day['latency_by_route']['/wp/v2/posts/{id}']['n'] );
		$this->assertSame( array( '2xx' => 1, '5xx' => 1, '4xx' => 1 ), $day['status'] );

		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID, 7 );
		$this->assertGreaterThanOrEqual( 13, $rollup['avg_ms'] );
		$this->assertGreaterThanOrEqual( 30, $rollup['max_ms'] );
		$this->assertSame( '/ai-site-connector/v1/media/duplicates', array_key_first( $rollup['slow_routes'] ), 'slowest route first' );
		$this->assertSame( 2, $rollup['slow_routes']['/ai-site-connector/v1/media/duplicates']['calls'] );
		$this->assertSame( array( '2xx' => 1, '4xx' => 1, '5xx' => 1 ), $rollup['status'] );
	}

	public function test_untimed_calls_count_without_latency(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response( array(), 200 ), array(), new \WP_REST_Request( 'GET', '/wp/v2/pages' ) );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$day = $this->today();
		$this->assertSame( 1, $day['requests'] );
		$this->assertArrayNotHasKey( 'latency', $day );
		$this->assertSame( array( '2xx' => 1 ), $day['status'] );
		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID, 7 );
		$this->assertNull( $rollup['avg_ms'] );
		$this->assertSame( array(), $rollup['slow_routes'] );
	}

	public function test_old_counters_without_timing_still_roll_up(): void {
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 4, 1, array( '/wp/v2/posts' => 4 ) );
		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID, 7 );
		$this->assertSame( 4, $rollup['requests'] );
		$this->assertNull( $rollup['avg_ms'] );
		$this->assertSame( array(), $rollup['status'] );
	}
}
