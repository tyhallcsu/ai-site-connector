<?php
/**
 * Unit tests for AI_Site_Connector_Rate_Limiter (SEC-19). Counters run on
 * an in-memory $wpdb fake (option rows, R5SEC-18).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class RateLimiterTest extends TestCase {

	/** @var array In-memory transients (must stay unused: counters live in option rows). */
	private $store = array();

	/** @var Rate_Limit_Fake_WPDB */
	private $db;

	/** @var mixed Previous $wpdb. */
	private $prev_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-rate-limiter.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once __DIR__ . '/fixtures/class-rate-limit-fake-wpdb.php';
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$this->prev_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$this->db        = new Rate_Limit_Fake_WPDB();
		$GLOBALS['wpdb'] = $this->db;
		$this->store     = array();
		$store       = &$this->store;
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => false ) );
		WP_Mock::userFunction(
			'get_transient',
			array(
				'return' => function ( $k ) use ( &$store ) {
					return isset( $store[ $k ] ) ? $store[ $k ] : false;
				},
			)
		);
		WP_Mock::userFunction(
			'set_transient',
			array(
				'return' => function ( $k, $v ) use ( &$store ) {
					$store[ $k ] = $v;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::onFilter( 'ai_site_connector_rate_limit_enabled' )->with( true )->reply( true );
		WP_Mock::onFilter( 'ai_site_connector_rate_limit_enabled' )->with( false )->reply( true );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	private function limits( $requests, $expensive ): void {
		$ns       = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$defaults = \AI_Site_Connector_Rate_Limiter::limits(); // Unfiltered: equal to the defaults.
		WP_Mock::onFilter( 'ai_site_connector_rate_limits' )
			->with( $defaults )
			->reply(
				array(
					'requests_per_minute'  => $requests,
					'expensive_per_minute' => $expensive,
					'expensive_routes'     => array( $ns . '/media/duplicates' ),
				)
			);
	}

	private function call( $route ) {
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		return \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'GET', $route ) );
	}

	public function test_hit_counts_within_a_window(): void {
		$this->assertSame( 1, \AI_Site_Connector_Rate_Limiter::hit( 'k' ) );
		$this->assertSame( 2, \AI_Site_Connector_Rate_Limiter::hit( 'k' ) );
		$this->assertSame( 1, \AI_Site_Connector_Rate_Limiter::hit( 'other' ) );
		$this->assertSame( array(), $this->store, 'no transient read-modify-write' );
		$this->assertSame( '2', $this->db->rows[ \AI_Site_Connector_Rate_Limiter::counter_option( 'k' ) ] );
	}

	/**
	 * R5SEC-18: two requests that hit the same counter at once both count.
	 * The second request runs between the first one's INSERT IGNORE and its
	 * increment; with a read-then-write counter both would read the same
	 * value and one increment would be lost.
	 */
	public function test_concurrent_hits_are_not_lost(): void {
		$this->assertSame( 1, \AI_Site_Connector_Rate_Limiter::hit( 'k' ) );
		$inner           = null;
		$this->db->before_update = function () use ( &$inner ) {
			$inner = \AI_Site_Connector_Rate_Limiter::hit( 'k' );
		};
		$outer = \AI_Site_Connector_Rate_Limiter::hit( 'k' );
		$this->assertSame( 2, $inner );
		$this->assertSame( 3, $outer, 'the interleaved request is counted too' );
		$this->assertSame( '3', $this->db->rows[ \AI_Site_Connector_Rate_Limiter::counter_option( 'k' ) ] );
		$this->assertSame( array(), $this->store, 'counters never fall back to transients' );
	}

	/** R5SEC-18: concurrent weighted hits (batch) add their full amounts. */
	/**
	 * R5SEC-18 (Codex review): the count returned is this request's own,
	 * not one read back after a concurrent request also incremented it.
	 * Otherwise both requests at the limit boundary see the higher value,
	 * both are refused, and identical audit denials are both deduplicated.
	 */
	public function test_count_is_exact_when_a_request_lands_right_after(): void {
		$this->assertSame( 1, \AI_Site_Connector_Rate_Limiter::hit( 'k' ) );
		$inner                  = null;
		$this->db->after_update = function () use ( &$inner ) {
			$inner = \AI_Site_Connector_Rate_Limiter::hit( 'k' );
		};
		$this->assertSame( 2, \AI_Site_Connector_Rate_Limiter::hit( 'k' ), 'the later increment leaked into this count' );
		$this->assertSame( 3, $inner );
	}

	public function test_concurrent_weighted_hits_add_up(): void {
		\AI_Site_Connector_Rate_Limiter::hit( 'k', 60, 3 );
		$this->db->before_update = function () {
			\AI_Site_Connector_Rate_Limiter::hit( 'k', 60, 5 );
		};
		$this->assertSame( 10, \AI_Site_Connector_Rate_Limiter::hit( 'k', 60, 2 ) );
	}

	/**
	 * R5SEC-18: a new window starts at the hit's amount, and counters from
	 * windows that ended long ago are swept when a new row is created.
	 */
	public function test_window_reset_and_expired_rows_are_swept(): void {
		$now     = time();
		$old     = \AI_Site_Connector_Rate_Limiter::counter_option( 'k', 60, $now - 3600 );
		$recent  = \AI_Site_Connector_Rate_Limiter::counter_option( 'k', 60, $now - 60 );
		$foreign = 'asc_rl_not_a_counter';
		// Many live counters (longer windows) do not keep the expired one alive.
		for ( $i = 0; $i < 250; $i++ ) {
			$this->db->rows[ \AI_Site_Connector_Rate_Limiter::counter_option( 'live' . $i, 3600, $now ) ] = '1';
		}
		$this->db->rows[ $old ]     = '99';
		$this->db->rows[ $recent ]  = '50';
		$this->db->rows[ $foreign ] = '1';
		$this->assertNotSame( $old, \AI_Site_Connector_Rate_Limiter::counter_option( 'k' ) );
		$this->assertSame( 1, \AI_Site_Connector_Rate_Limiter::hit( 'k' ), 'a new window starts from zero' );
		$this->assertArrayNotHasKey( $old, $this->db->rows, 'expired counter swept' );
		$this->assertArrayHasKey( $recent, $this->db->rows, 'a window that just ended is kept for the grace period' );
		$this->assertArrayHasKey( $foreign, $this->db->rows, 'rows that are not counters are left alone' );
		$this->assertCount( 253, $this->db->rows, '250 live counters, the recent one, the foreign row and the new one' );
		$this->assertSame( 2, \AI_Site_Connector_Rate_Limiter::hit( 'k' ) );
	}

	/** Window lengths do not share a row, and names fit option_name. */
	public function test_counter_option_name(): void {
		$name = \AI_Site_Connector_Rate_Limiter::counter_option( 'k', 60, 1000 );
		$this->assertMatchesRegularExpression( '/^asc_rl_1020_[0-9a-f]{32}$/', $name );
		$this->assertNotSame( $name, \AI_Site_Connector_Rate_Limiter::counter_option( 'k', 30, 1000 ) );
		$this->assertLessThanOrEqual( 191, strlen( $name ) );
	}

	/** A row deleted between INSERT IGNORE and UPDATE is claimed again. */
	public function test_row_removed_mid_hit_is_recreated(): void {
		\AI_Site_Connector_Rate_Limiter::hit( 'k' );
		$name                    = \AI_Site_Connector_Rate_Limiter::counter_option( 'k' );
		$this->db->before_update = function () use ( $name ) {
			unset( $this->db->rows[ $name ] );
		};
		$this->assertSame( 1, \AI_Site_Connector_Rate_Limiter::hit( 'k' ) );
		$this->assertSame( '1', $this->db->rows[ $name ] );
	}

	public function test_request_budget_returns_429_over_limit(): void {
		$this->limits( 2, 0 );
		$ns = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$this->assertNull( $this->call( $ns . '/site-info' ) );
		$this->assertNull( $this->call( $ns . '/site-info' ) );
		$res = $this->call( $ns . '/site-info' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_rate_limited', $res->get_error_code() );
		$this->assertSame( 429, $res->get_error_data()['status'] );
		$this->assertGreaterThanOrEqual( 1, $res->get_error_data()['retry_after'] );
	}

	public function test_core_routes_and_health_are_not_counted(): void {
		$this->limits( 1, 0 );
		$ns = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertNull( $this->call( '/wp/v2/posts' ) );
			$this->assertNull( $this->call( $ns . '/health' ) );
		}
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_nested_dispatch_counts_once_but_expensive_routes_each_time(): void {
		$this->limits( 1, 1 );
		$ns = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		// Outer MCP request plus an inner expensive dispatch in one PHP request.
		$this->assertNull( \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'POST', $ns . '/mcp' ) ) );
		$this->assertNull( \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'GET', $ns . '/media/duplicates' ) ) );
		$second = \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'GET', $ns . '/media/duplicates' ) );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'expensive', $second->get_error_data()['bucket'] );
	}

	/**
	 * R60SEC-01: core serves a route with a trailing line break as the
	 * route itself, so it must use the same expensive bucket.
	 */
	public function test_trailing_line_break_uses_the_expensive_bucket_r60sec01(): void {
		$this->limits( 0, 1 );
		$route = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/media/duplicates';
		$this->assertNull( $this->call( $route ) );
		foreach ( array( "\n", "\n/", "/\n" ) as $suffix ) {
			$res = $this->call( $route . $suffix );
			$this->assertInstanceOf( \WP_Error::class, $res, 'suffix ' . json_encode( $suffix ) );
			$this->assertSame( 'expensive', $res->get_error_data()['bucket'] );
		}
	}

	/** R60SEC-01: /health stays exempt in that form too. */
	public function test_health_with_trailing_line_break_is_not_counted_r60sec01(): void {
		$this->limits( 1, 0 );
		$this->assertNull( $this->call( '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . "/health\n" ) );
		$this->assertSame( array(), $this->db->rows );
	}

	public static function route_suffixes(): array {
		return array(
			'plain route'         => array( '' ),
			'trailing line break' => array( "\n" ), // R60SEC-01.
		);
	}

	public function test_existing_short_circuit_is_left_alone(): void {
		$this->limits( 0, 0 );
		$err = new \WP_Error( 'x', 'y' );
		$this->assertSame( $err, \AI_Site_Connector_Rate_Limiter::enforce( $err, null, new \WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/site-info' ) ) );
	}

	public function test_retry_after_header_is_added_to_our_429(): void {
		$res = new \WP_REST_Response(
			array(
				'code' => 'ai_site_connector_rate_limited',
				'data' => array( 'retry_after' => 17 ),
			),
			429
		);
		$out = \AI_Site_Connector_Rate_Limiter::add_retry_after( $res );
		$this->assertSame( '17', $out->get_headers()['Retry-After'] );
		$other = new \WP_REST_Response( array( 'code' => 'other' ), 429 );
		$this->assertArrayNotHasKey( 'Retry-After', \AI_Site_Connector_Rate_Limiter::add_retry_after( $other )->get_headers() );
	}

	/** Load the tools catalog the default expensive routes come from. */
	private function load_catalog(): void {
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
	}

	/**
	 * R5SEC-04: the heavy routes added since SEC-19 (batch update, search
	 * and replace, media audit, content inventory, sideload) count against
	 * the expensive bucket, and the list comes from the catalog flag.
	 */
	public function test_default_expensive_routes_come_from_the_catalog_flag(): void {
		$this->load_catalog();
		$ns     = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$routes = \AI_Site_Connector_Rate_Limiter::limits()['expensive_routes'];
		foreach ( array( '/media/duplicates', '/content/broken-links', '/export/bundle', '/export/site-manifest', '/diagnostics/self-test', '/content/batch-update', '/content/search-replace', '/media/audit', '/export/content-inventory', '/media/sideload' ) as $route ) {
			$this->assertContains( $ns . $route, $routes, $route . ' is an expensive route' );
		}
		$flagged = array();
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( ! empty( $tool['expensive'] ) ) {
				$flagged[] = $ns . $tool['route'];
			}
		}
		sort( $flagged );
		$sorted = $routes;
		sort( $sorted );
		$this->assertSame( $flagged, $sorted, 'defaults are exactly the catalog entries flagged expensive' );
		$this->assertNotContains( $ns . '/site-info', $routes, 'cheap reads stay out of the expensive bucket' );
	}

	public function test_batch_update_counts_against_the_expensive_bucket_by_default(): void {
		$this->load_catalog();
		$ns       = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$defaults = \AI_Site_Connector_Rate_Limiter::limits();
		WP_Mock::onFilter( 'ai_site_connector_rate_limits' )
			->with( $defaults )
			->reply( array_merge( $defaults, array( 'expensive_per_minute' => 1 ) ) );
		$this->assertNull( $this->call( $ns . '/content/batch-update' ) );
		$second = $this->call( $ns . '/content/batch-update' );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'expensive', $second->get_error_data()['bucket'] );
	}

	/** Authenticate this PHP request with an Application Password. */
	private function app_password( $app_id ): void {
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid(
			null,
			array(
				'uuid'   => 'TEST_FAKE_UUID',
				'app_id' => $app_id,
			)
		);
	}

	/**
	 * R5SEC-03: an AI credential's requests to core REST routes count
	 * against the same request bucket as plugin routes.
	 */
	public function test_ai_credential_is_limited_on_core_routes(): void {
		$this->limits( 2, 0 );
		$this->app_password( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$ns = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$this->assertNull( $this->call( '/wp/v2/posts' ) );
		$this->assertNull( $this->call( $ns . '/site-info' ) );
		$res = $this->call( '/wp/v2/users/me' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 429, $res->get_error_data()['status'] );
		$this->assertSame( 'requests', $res->get_error_data()['bucket'] );
	}

	/**
	 * R5SEC-03: a core /batch/v1 call costs one request per sub-request.
	 *
	 * @dataProvider route_suffixes
	 */
	public function test_ai_credential_batch_counts_each_sub_request( $suffix ): void {
		$this->limits( 4, 0 );
		$this->app_password( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$batch = function ( $n ) use ( $suffix ) {
			\AI_Site_Connector_Rate_Limiter::reset_request_state();
			$req = new RateLimiterBatchRequest( 'POST', '/batch/v1' . $suffix );
			$req->params['requests'] = array_fill( 0, $n, array( 'path' => '/wp/v2/posts' ) );
			return \AI_Site_Connector_Rate_Limiter::enforce( null, null, $req );
		};
		$this->assertNull( $batch( 3 ) );
		$res = $batch( 2 );
		$this->assertInstanceOf( \WP_Error::class, $res, '3 + 2 sub-requests exceed 4 per minute' );
		$this->assertSame( 429, $res->get_error_data()['status'] );
	}

	/**
	 * R5API-09: an MCP JSON-RPC batch costs one request per message.
	 *
	 * @dataProvider route_suffixes
	 */
	public function test_mcp_batch_counts_each_message( $suffix ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';
		$this->limits( 4, 0 );
		$ns   = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$send = function ( $n ) use ( $ns, $suffix ) {
			\AI_Site_Connector_Rate_Limiter::reset_request_state();
			$req = new \WP_REST_Request( 'POST', $ns . '/mcp' . $suffix );
			$req->set_body( (string) json_encode( array_fill( 0, $n, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ) ) ) );
			return \AI_Site_Connector_Rate_Limiter::enforce( null, null, $req );
		};
		$this->assertNull( $send( 3 ) );
		$res = $send( 2 );
		$this->assertInstanceOf( \WP_Error::class, $res, '3 + 2 batched messages exceed 4 per minute' );
		$this->assertSame( 429, $res->get_error_data()['status'] );
	}

	/** Sub-requests a counted batch or MCP call dispatches are not counted again. */
	public function test_ai_credential_inner_core_dispatch_counts_once(): void {
		$this->limits( 1, 0 );
		$this->app_password( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		$ns = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$this->assertNull( \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'POST', $ns . '/mcp' ) ) );
		$this->assertNull( \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'POST', '/wp/v2/posts' ) ) );
		$this->assertNull( \AI_Site_Connector_Rate_Limiter::enforce( null, null, new \WP_REST_Request( 'POST', '/wp/v2/pages' ) ) );
	}

	/**
	 * R21SEC-01: an AI client signed in with an OAuth Bearer token (no
	 * Application Password) is limited on core routes too.
	 */
	public function test_oauth_bearer_client_is_limited_on_core_routes(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'https://auth.example.test' ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		$this->limits( 2, 0 );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		try {
			$this->assertNull( $this->call( '/wp/v2/posts' ) );
			$this->assertNull( $this->call( '/wp/v2/pages' ) );
			$res = $this->call( '/wp/v2/users/me' );
			$this->assertInstanceOf( \WP_Error::class, $res );
			$this->assertSame( 429, $res->get_error_data()['status'] );
		} finally {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		}
	}

	/** Ordinary Application Passwords on core routes stay unlimited. */
	public function test_non_ai_app_password_is_not_counted_on_core_routes(): void {
		$this->limits( 1, 0 );
		$this->app_password( 'TEST_FAKE_OTHER_APP' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertNull( $this->call( '/wp/v2/posts' ) );
		}
		$this->assertSame( array(), $this->db->rows );
	}
}

/** WP_REST_Request stub with get_param() for /batch/v1 bodies. */
class RateLimiterBatchRequest extends \WP_REST_Request {
	/** @var array */
	public $params = array();

	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
}
