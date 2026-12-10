<?php
/**
 * Unit tests for AI_Site_Connector_Rate_Limiter (SEC-19). Counters run on
 * an in-memory transient stub.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class RateLimiterTest extends TestCase {

	/** @var array In-memory transients. */
	private $store = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-rate-limiter.php';
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$this->store = array();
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
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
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
		$this->assertSame( array(), $this->store );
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
}
