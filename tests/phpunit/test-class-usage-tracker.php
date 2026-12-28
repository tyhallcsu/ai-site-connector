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
	/** @var string */
	public $usermeta = 'wp_usermeta';
	/** @var string[] */
	public $log = array();
	/** @var string|null What GET_LOCK answers: '1' held, '0' busy, null unsupported. */
	public $lock = '1';
	/** @var callable|null Runs while GET_LOCK waits, as the lock's previous holder would. */
	public $while_waiting = null;

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}

	public function get_var( $sql ) {
		$this->log[] = $sql . ' @writes=' . ( isset( $GLOBALS['asc_ut_user_meta_writes'] ) ? $GLOBALS['asc_ut_user_meta_writes'] : 0 );
		if ( 0 === strpos( $sql, 'SELECT GET_LOCK' ) ) {
			if ( null !== $this->while_waiting ) {
				( $this->while_waiting )();
			}
			return $this->lock;
		}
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
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta']        = array();
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'], $GLOBALS['asc_ut_user_meta_race'], $GLOBALS['wpdb'] );
		$this->set_buffer( array() );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	private function set_buffer( array $buffer ): void {
		$prop = new \ReflectionProperty( \AI_Site_Connector_Usage_Tracker::class, 'buffer' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $buffer );
	}

	/** Sleep past UTC midnight when it is under 3s away, so day keys cannot roll mid-test. */
	private function avoid_utc_midnight(): void {
		$left = DAY_IN_SECONDS - ( time() % DAY_IN_SECONDS );
		if ( $left < 3 ) {
			sleep( $left + 1 );
		}
	}

	private function today( $user_id = 7 ): array {
		$extras = \AI_Site_Connector_App_Password_Meta::get_extras( $user_id, self::UUID );
		// Take the one bucket that exists: the flush day, not the clock now (UTC midnight).
		$this->assertCount( 1, $extras['usage_counters'] );
		return reset( $extras['usage_counters'] );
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

	public function test_default_sample_rate_tracks_every_request_without_randomness(): void {
		WP_Mock::userFunction( 'wp_rand', array( 'times' => 0 ) );
		$this->assertSame( 1.0, \AI_Site_Connector_Usage_Tracker::sample_rate() );
		$this->assertTrue( \AI_Site_Connector_Usage_Tracker::is_sampled() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider clamped_sample_rates
	 */
	public function test_sample_rate_clamps_and_short_circuits_randomness( $configured, $expected, $sampled ): void {
		define( 'AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE', $configured );
		WP_Mock::userFunction( 'wp_rand', array( 'times' => 0 ) );
		$this->assertSame( $expected, \AI_Site_Connector_Usage_Tracker::sample_rate() );
		$this->assertSame( $sampled, \AI_Site_Connector_Usage_Tracker::is_sampled() );
	}

	public function clamped_sample_rates(): array {
		return array(
			'negative' => array( -0.5, 0.0, false ),
			'disabled' => array( 0, 0.0, false ),
			'full'     => array( 1, 1.0, true ),
			'above'    => array( 2.0, 1.0, true ),
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fractional_sampling_accepts_only_draws_below_the_rate(): void {
		define( 'AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE', 0.25 );
		WP_Mock::userFunction( 'wp_rand', array( 'args' => array( 0, mt_getrandmax() ), 'times' => 4, 'return_in_order' => array( 0, (int) floor( mt_getrandmax() / 4 ), (int) ceil( mt_getrandmax() / 4 ), mt_getrandmax() ) ) );
		$this->assertTrue( \AI_Site_Connector_Usage_Tracker::is_sampled() );
		$this->assertTrue( \AI_Site_Connector_Usage_Tracker::is_sampled() );
		$this->assertFalse( \AI_Site_Connector_Usage_Tracker::is_sampled() );
		$this->assertFalse( \AI_Site_Connector_Usage_Tracker::is_sampled() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unsampled_request_is_returned_without_buffering(): void {
		define( 'AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE', 0.25 );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'wp_rand', array( 'return' => mt_getrandmax() ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$response = new \WP_REST_Response( array(), 200 );
		$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'] );
	}

	public function test_observer_ignores_non_rest_and_unauthenticated_requests(): void {
		$response = new \WP_REST_Response( array(), 200 );
		$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), null ) );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), $request ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 0 ) );
		$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), $request ) );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'] );
	}

	public function test_observer_canonicalizes_routes_and_classifies_error_responses(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$responses = array(
			new \WP_REST_Response( array(), 200 ),
			new \WP_HTTP_Response( array(), 403 ),
			new \WP_Error( 'missing', 'Missing.', array( 'status' => 404 ) ),
			new \WP_Error( 'failure', 'Failure.' ),
			new \WP_Error( 'accepted', 'Accepted.', array( 'status' => 202 ) ),
			array( 'ordinary' => 'result' ),
		);
		foreach ( $responses as $i => $response ) {
			$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), new \WP_REST_Request( 'GET', '/wp/v2/posts/' . ( $i + 1 ) ) ) );
		}
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'], 'requests should stay buffered until flush' );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$day = $this->today();
		$this->assertSame( 6, $day['requests'] );
		$this->assertSame( 3, $day['errors'] );
		$this->assertSame( array( '/wp/v2/posts/{id}' => 6 ), $day['by_route'] );
	}

	public function test_buffer_threshold_flushes_and_observations_after_flush_are_preserved(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$response = new \WP_REST_Response();
		for ( $i = 0; $i < \AI_Site_Connector_Usage_Tracker::FLUSH_EVERY - 1; $i++ ) {
			\AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), new \WP_REST_Request( 'GET', '/route-' . $i ) );
		}
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'] );
		\AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), new \WP_REST_Request( 'GET', '/final-route' ) );
		$this->assertSame( 1, $GLOBALS['asc_ut_user_meta_writes'] );
		$this->assertSame( \AI_Site_Connector_Usage_Tracker::FLUSH_EVERY, $this->today()['requests'] );
		\AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), new \WP_REST_Request( 'GET', '/after-flush' ) );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 2, $GLOBALS['asc_ut_user_meta_writes'] );
		$this->assertSame( \AI_Site_Connector_Usage_Tracker::FLUSH_EVERY + 1, $this->today()['requests'] );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 2, $GLOBALS['asc_ut_user_meta_writes'] );
	}

	public function test_flush_keeps_credentials_and_users_separate(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return_in_order' => array( 7, 7, 8 ) ) );
		foreach ( array( self::UUID, 'second-credential', self::UUID ) as $uuid ) {
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => $uuid ) );
			\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		}
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 3, $GLOBALS['asc_ut_user_meta_writes'] );
		foreach ( array( array( 7, self::UUID ), array( 7, 'second-credential' ), array( 8, self::UUID ) ) as $credential ) {
			$this->assertSame( 1, \AI_Site_Connector_Usage_Tracker::rollup_for( $credential[0], $credential[1] )['requests'] );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_rollup_applies_cutoff_sampling_and_top_route_limit(): void {
		define( 'AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE', 0.25 );
		$this->avoid_utc_midnight();
		$today = gmdate( 'Y-m-d' );
		$cutoff = gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS );
		$expired = gmdate( 'Y-m-d', time() - 8 * DAY_IN_SECONDS );
		$routes = array( '/sixth' => 1, '/fifth' => 2, '/fourth' => 3, '/third' => 4, '/second' => 5, '/first' => 6 );
		\AI_Site_Connector_App_Password_Meta::set_extras(
			7,
			self::UUID,
			array( 'usage_counters' => array(
				$expired => array( 'requests' => 100, 'errors' => 100, 'by_route' => array( '/old' => 100 ), 'by_tool' => array( 'wp_old' => 100 ) ),
				$cutoff => array( 'requests' => 2, 'errors' => 1, 'by_route' => array( '/first' => 2 ), 'by_tool' => array( 'wp_list_posts' => 2 ) ),
				$today => array( 'requests' => 21, 'errors' => 2, 'by_route' => $routes, 'by_tool' => array( 'wp_list_posts' => 3, 'wp_get_post' => 1 ) ),
			) )
		);
		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID );
		$this->assertSame( 92, $rollup['requests'] );
		$this->assertSame( 12, $rollup['errors'] );
		$this->assertSame( array( '/first' => 32, '/second' => 20, '/third' => 16, '/fourth' => 12, '/fifth' => 8 ), $rollup['by_route'] );
		$this->assertSame( array( 'wp_list_posts' => 20, 'wp_get_post' => 4 ), $rollup['by_tool'] );
		$this->assertSame( array( $cutoff => array( 'requests' => 8, 'errors' => 4 ), $today => array( 'requests' => 84, 'errors' => 8 ) ), $rollup['days'] );
		$this->assertTrue( $rollup['sampled'] );
		$this->assertSame( 0.25, $rollup['rate'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_zero_sample_rate_rollup_does_not_divide_by_zero(): void {
		define( 'AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE', 0 );
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 3, 1, array( '/wp/v2/posts' => 3 ) );
		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID );
		$this->assertSame( 3, $rollup['requests'] );
		$this->assertSame( 1, $rollup['errors'] );
		$this->assertSame( 0.0, $rollup['rate'] );
	}

	public function test_empty_rollup_and_legacy_rows_without_optional_counters(): void {
		$empty = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID );
		$this->assertSame( array( 'requests' => 0, 'errors' => 0, 'by_route' => array(), 'by_tool' => array(), 'days' => array(), 'sampled' => false, 'rate' => 1.0, 'avg_ms' => null, 'max_ms' => null, 'slow_routes' => array(), 'status' => array() ), $empty );
		\AI_Site_Connector_App_Password_Meta::set_extras( 7, self::UUID, array( 'usage_counters' => array( gmdate( 'Y-m-d' ) => array( 'requests' => 2 ) ) ) );
		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID );
		$this->assertSame( 2, $rollup['requests'] );
		$this->assertSame( 0, $rollup['errors'] );
		$this->assertSame( array(), $rollup['by_route'] );
		$this->assertSame( array(), $rollup['by_tool'] );
	}

	private function load_mcp_catalog(): void {
		foreach ( array( 'permissions', 'content-inventory', 'media-audit', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	/**
	 * An MCP request as handle() leaves it: the server recorded the tools
	 * it dispatched (R20API-01). Pass no names for a request that called
	 * no tool.
	 *
	 * @param string[] $names Tools the server dispatched.
	 */
	private function mcp_request( array $names = array() ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$request->set_body( json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => 'TEST_FAKE_KEY', 'arguments' => array( 'secret' => 'TEST_FAKE_KEY' ) ) ) ) );
		$prop = new \ReflectionProperty( \AI_Site_Connector_MCP_Server::class, 'tool_calls' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue(
			null,
			array(
				'request' => $request,
				'names'   => $names,
			)
		);
		return $request;
	}

	public function test_mcp_tools_are_counted_separately_without_changing_route_totals(): void {
		$this->load_mcp_catalog();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$response = new \WP_REST_Response( array(), 200 );
		foreach ( array( 'wp_list_posts', 'wp_list_posts', 'wp_get_post' ) as $name ) {
			$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), $this->mcp_request( array( $name ) ) ) );
		}
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$day = $this->today();
		$this->assertSame( 1, $GLOBALS['asc_ut_user_meta_writes'] );
		$this->assertSame( 3, $day['requests'] );
		$this->assertSame( array( '/ai-site-connector/v1/mcp' => 3 ), $day['by_route'] );
		$this->assertSame( array( 'wp_list_posts' => 2, 'wp_get_post' => 1 ), $day['by_tool'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', json_encode( $day ) );
		$this->assertSame( $day['by_tool'], \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID )['by_tool'] );
	}

	public function test_only_tools_the_server_dispatched_for_this_request_are_counted(): void {
		$this->load_mcp_catalog();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		// The body names a tool, but the server dispatched none (a
		// notification, an unknown tool, a malformed message): no counter.
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $this->mcp_request() );
		// Another request object does not take this one's record.
		$dispatched = $this->mcp_request( array( 'wp_get_post' ) );
		$other      = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $other );
		$get = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $get );
		// The record is taken once.
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $dispatched );
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $dispatched );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 5, $this->today()['requests'] );
		$this->assertSame( array( 'wp_get_post' => 1 ), $this->today()['by_tool'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', json_encode( $this->today() ) );
	}

	public function test_a_batch_credits_every_tool_call_and_counts_one_request(): void {
		$this->load_mcp_catalog();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$builds = \AI_Site_Connector_MCP_Server::definitions_builds();
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response( array(), 200 ), array(), $this->mcp_request( array( 'wp_list_posts', 'wp_get_post', 'wp_list_posts' ) ) );
		$this->assertSame( $builds, \AI_Site_Connector_MCP_Server::definitions_builds(), 'the tracker does not rebuild the tool catalog (R20API-02)' );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$day = $this->today();
		$this->assertSame( 1, $day['requests'] );
		$this->assertSame( array( '/ai-site-connector/v1/mcp' => 1 ), $day['by_route'] );
		$this->assertSame( array( 'wp_list_posts' => 2, 'wp_get_post' => 1 ), $day['by_tool'] );
	}

	public function test_tool_counters_accumulate_onto_legacy_days_and_rollup_keeps_all_tools(): void {
		$this->avoid_utc_midnight();
		$day = gmdate( 'Y-m-d' );
		\AI_Site_Connector_App_Password_Meta::set_extras( 7, self::UUID, array( 'usage_counters' => array( $day => array( 'requests' => 3, 'errors' => 0, 'by_route' => array( '/mcp' => 3 ) ) ) ) );
		$tools = array( 'wp_health' => 7, 'wp_list_posts' => 6, 'wp_get_post' => 5, 'wp_list_pages' => 4, 'wp_list_media' => 3, 'wp_export_bundle' => 2 );
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 27, 0, array( '/mcp' => 27 ), array(), $tools );
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 1, 0, array( '/mcp' => 1 ), array(), array( 'wp_health' => 1 ) );
		$tools['wp_health']++;
		$rollup = \AI_Site_Connector_Usage_Tracker::rollup_for( 7, self::UUID );
		$this->assertSame( 31, $rollup['requests'] );
		$this->assertSame( $tools, $rollup['by_tool'] );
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

	// --- R57SEC-02: limits and usage counters share one row ----------------

	private function stored( ?array $all = null ): array {
		$key = \AI_Site_Connector_App_Password_Meta::META_KEY;
		if ( null !== $all ) {
			$GLOBALS['asc_ut_user_meta'][7][ $key ] = $all;
		}
		return $GLOBALS['asc_ut_user_meta'][7][ $key ] ?? array();
	}

	/** Every writer of the limits, by name. */
	public function provide_limit_writers(): array {
		$m = \AI_Site_Connector_App_Password_Meta::class;
		return array(
			'set_extras'         => array( static function () use ( $m ) { return $m::set_extras( 7, self::UUID, array( 'expires_at' => 200 ) ); } ),
			'set_scopes'         => array( static function () use ( $m ) { return $m::set_scopes( 7, self::UUID, array( array( 'method' => 'GET', 'route' => '/wp/v2/pages' ) ) ); } ),
			'set_ip_allowlist'   => array( static function () use ( $m ) { return $m::set_ip_allowlist( 7, self::UUID, array( '192.0.2.0/24' ) ); } ),
			'set_site_allowlist' => array( static function () use ( $m ) { return $m::set_site_allowlist( 7, self::UUID, array( 3 ) ); } ),
			'set_expires_at'     => array( static function () use ( $m ) { return $m::set_expires_at( 7, self::UUID, 200 ); } ),
			'mark_reminder_sent' => array( static function () use ( $m ) { return $m::mark_reminder_sent( 7, self::UUID ); } ),
			'copy_extras'        => array( static function () use ( $m ) { $m::copy_extras( 7, self::UUID, 'uuid-copy' ); } ),
			'delete_extras'      => array( static function () use ( $m ) { $m::delete_extras( 7, self::UUID ); } ),
		);
	}

	/**
	 * Each writer takes the lock once and builds on what the lock's previous
	 * holder stored, not on a read from before it.
	 *
	 * @dataProvider provide_limit_writers
	 */
	public function test_limit_writers_read_under_the_lock( callable $write ): void {
		// uuid-copy is limited already, so copying does not install the site guard here.
		$before = array(
			self::UUID  => array( 'expires_at' => 100 ),
			'uuid-copy' => array( 'expires_at' => 100 ),
		);
		$minted = array( 'expires_at' => 300 );
		$this->stored( $before );
		$db                = new FakeLockDb();
		$GLOBALS['wpdb']   = $db;
		$db->while_waiting = function () use ( $before, $minted ) {
			$this->stored( $before + array( 'uuid-minted' => $minted ) );
		};
		$write();
		$this->assertSame( $minted, $this->stored()['uuid-minted'], 'the entry another process added survives' );
		$this->assertCount( 2, $db->log, 'one GET_LOCK, one RELEASE_LOCK: nested writers do not lock again' );
		$this->assertStringStartsWith( "SELECT GET_LOCK('asc_usage_", $db->log[0] );
		$this->assertStringEndsWith( '@writes=0', $db->log[0] );
		$this->assertStringStartsWith( "SELECT RELEASE_LOCK('asc_usage_", $db->log[1] );
		$this->assertStringEndsWith( '@writes=1', $db->log[1] );
	}

	/**
	 * @dataProvider provide_limit_writers
	 */
	public function test_limit_writers_change_nothing_when_the_lock_is_busy( callable $write ): void {
		$before          = array( self::UUID => array( 'expires_at' => 100 ) );
		$db              = new FakeLockDb();
		$db->lock        = '0';
		$GLOBALS['wpdb'] = $db;
		$this->stored( $before );
		$this->assertNotTrue( $write() );
		$this->assertSame( $before, $this->stored() );
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'] );
		// The next writer asks for the lock again.
		$db->lock = '1';
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::set_expires_at( 7, self::UUID, 200 ) );
	}

	public function test_limits_are_still_saved_on_a_database_without_named_locks(): void {
		$db              = new FakeLockDb();
		$db->lock        = null;
		$GLOBALS['wpdb'] = $db;
		$this->stored( array( self::UUID => array( 'expires_at' => 100 ) ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::set_expires_at( 7, self::UUID, 200 ) );
		$this->assertSame( 200, \AI_Site_Connector_App_Password_Meta::get_expires_at( 7, self::UUID ) );
	}

	/** User meta is network-wide, so every site of a network must take the same lock. */
	public function test_all_sites_of_a_network_share_the_lock(): void {
		$names = array();
		foreach ( array( 'wp_', 'wp_2_' ) as $prefix ) {
			$db              = new FakeLockDb();
			$db->prefix      = $prefix;
			$GLOBALS['wpdb'] = $db;
			\AI_Site_Connector_App_Password_Meta::set_extras( 7, self::UUID, array() );
			$names[] = explode( "'", $db->log[0] )[1];
		}
		$this->assertSame( $names[0], $names[1] );
	}

	/** A flush that lost the race drops its counts, never the new limits. */
	public function test_a_flush_never_overwrites_limits_written_since_its_read(): void {
		$after = array(
			self::UUID    => array( 'expires_at' => 50 ),
			'uuid-minted' => array( 'expires_at' => 300 ),
		);
		foreach ( array( '1', '0', null ) as $lock ) {
			$db              = new FakeLockDb();
			$db->lock        = $lock;
			$GLOBALS['wpdb'] = $db;
			$this->stored( array( self::UUID => array( 'expires_at' => 100 ) ) );
			$GLOBALS['asc_ut_user_meta_race'] = function () use ( $after ) {
				$this->stored( $after );
			};
			\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 1, 0, array() );
			$this->assertSame( $after, $this->stored(), 'lock answer ' . var_export( $lock, true ) );
		}
		// Without a race the counts land next to the limits.
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 1, 0, array() );
		$this->assertSame( 50, $this->stored()[ self::UUID ]['expires_at'] );
		$this->assertSame( 1, $this->today()['requests'] );
	}

	public function test_prune_reads_under_the_lock_and_skips_a_busy_user(): void {
		$old = array( 'usage_counters' => array( '2001-01-01' => array( 'requests' => 1 ) ) );
		$db  = new class() extends FakeLockDb {
			public function get_col( $sql ) {
				unset( $sql );
				return array( '7' );
			}
		};
		$GLOBALS['wpdb'] = $db;
		$db->lock        = '0';
		$this->stored( array( self::UUID => $old ) );
		$this->assertSame( 0, \AI_Site_Connector_App_Password_Meta::prune_old_usage_counters( 90 ) );
		$this->assertSame( array( self::UUID => $old ), $this->stored() );
		$db->lock          = '1';
		$db->while_waiting = function () use ( $old ) {
			$this->stored( array( self::UUID => array( 'expires_at' => 300 ) + $old ) );
		};
		$this->assertSame( 1, \AI_Site_Connector_App_Password_Meta::prune_old_usage_counters( 90 ) );
		$this->assertSame( 300, $this->stored()[ self::UUID ]['expires_at'] );
		$this->assertSame( array(), $this->stored()[ self::UUID ]['usage_counters'] );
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

	public function test_mcp_latency_sums_across_tool_rows(): void {
		$this->load_mcp_catalog();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		foreach ( array( 'wp_list_posts' => 20000, 'wp_get_post' => 1000 ) as $name => $sleep_us ) {
			$request = $this->mcp_request( array( $name ) );
			\AI_Site_Connector_Usage_Tracker::start_timer( null, array(), $request );
			usleep( $sleep_us );
			\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response( array(), 200 ), array(), $request );
		}
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$mcp = $this->today()['latency_by_route']['/ai-site-connector/v1/mcp'];
		$this->assertSame( 2, $mcp['n'], 'both tool calls timed under one route' );
		$this->assertGreaterThanOrEqual( 20, $mcp['max'], 'slower tool call kept as max' );
		$this->assertGreaterThanOrEqual( 21, $mcp['ms'] );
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
