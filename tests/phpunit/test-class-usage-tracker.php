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
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta']        = array();
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'], $GLOBALS['wpdb'] );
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

	private function load_mcp_catalog(): void {
		foreach ( array( 'permissions', 'content-inventory', 'media-audit', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	private function mcp_request( $name, $method = 'tools/call' ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$request->set_body( json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => array( 'name' => $name, 'arguments' => array( 'secret' => 'TEST_FAKE_KEY' ) ) ) ) );
		return $request;
	}

	public function test_mcp_tools_are_counted_separately_without_changing_route_totals(): void {
		$this->load_mcp_catalog();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$response = new \WP_REST_Response( array(), 200 );
		foreach ( array( 'wp_list_posts', 'wp_list_posts', 'wp_get_post' ) as $name ) {
			$this->assertSame( $response, \AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), $this->mcp_request( $name ) ) );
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

	public function test_only_known_mcp_tool_requests_create_tool_counters(): void {
		$this->load_mcp_catalog();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$other_route = $this->mcp_request( 'wp_get_post' );
		$other_route->route = '/wp/v2/posts';
		$notification = $this->mcp_request( 'wp_get_post' );
		$notification->set_body( '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"wp_get_post"}}' );
		$malformed = $this->mcp_request( 'wp_get_post' );
		$malformed->set_body( '{invalid json' );
		$invalid_version = $this->mcp_request( 'wp_get_post' );
		$invalid_version->set_body( '{"jsonrpc":"1.0","id":1,"method":"tools/call","params":{"name":"wp_get_post"}}' );
		foreach ( array( $other_route, $notification, $malformed, $invalid_version, $this->mcp_request( 'wp_get_post', 'tools/list' ), $this->mcp_request( 'TEST_FAKE_KEY' ), $this->mcp_request( array( 'wp_get_post' ) ) ) as $request ) {
			\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $request );
		}
		$upper = $this->mcp_request( 'wp_get_post' );
		$upper->route = '/AI-Site-Connector/v1/MCP/';
		\AI_Site_Connector_Usage_Tracker::observe_request( new \WP_REST_Response(), array(), $upper );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$this->assertSame( 8, $this->today()['requests'] );
		$this->assertSame( array( 'wp_get_post' => 1 ), $this->today()['by_tool'] );
	}

	public function test_tool_counters_accumulate_onto_legacy_days_and_rollup_keeps_all_tools(): void {
		$day = gmdate( 'Y-m-d' );
		\AI_Site_Connector_App_Password_Meta::set_extras( 7, self::UUID, array( 'usage_counters' => array( $day => array( 'requests' => 3, 'errors' => 0, 'by_route' => array( '/mcp' => 3 ) ) ) ) );
		$tools = array( 'wp_health' => 7, 'wp_list_posts' => 6, 'wp_get_post' => 5, 'wp_list_pages' => 4, 'wp_list_media' => 3, 'wp_export_bundle' => 2 );
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 27, 0, array( '/mcp' => 27 ), $tools );
		\AI_Site_Connector_App_Password_Meta::add_usage( 7, self::UUID, 1, 0, array( '/mcp' => 1 ), array( 'wp_health' => 1 ) );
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
}
