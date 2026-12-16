<?php
/**
 * Review proof (PR #269, D1): a weighted /batch/v1 hit that jumps the
 * request counter past limit + 1 must still audit the first refusal of
 * the window. refuse() only audits when $count === $limit + 1, so a
 * batch that overshoots is never audited.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewRateLimiterAuditTest extends TestCase {

	/** @var array */
	private $store = array();

	/** @var mixed Previous $wpdb. */
	private $prev_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		\AI_Site_Connector_Audit_Log::$recorded = array(); // Stub from stubs.php.
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-rate-limiter.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once __DIR__ . '/fixtures/class-rate-limit-fake-wpdb.php';
		$this->prev_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wpdb'] = new Rate_Limit_Fake_WPDB();
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$store = &$this->store;
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => function ( $k ) use ( &$store ) {
			return isset( $store[ $k ] ) ? $store[ $k ] : false;
		} ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => function ( $k, $v ) use ( &$store ) {
			$store[ $k ] = $v;
			return true;
		} ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::onFilter( 'ai_site_connector_rate_limit_enabled' )->with( true )->reply( true );
		$defaults = \AI_Site_Connector_Rate_Limiter::limits();
		WP_Mock::onFilter( 'ai_site_connector_rate_limits' )->with( $defaults )->reply(
			array( 'requests_per_minute' => 4, 'expensive_per_minute' => 0, 'expensive_routes' => array() )
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	private function batch( $n ) {
		\AI_Site_Connector_Rate_Limiter::reset_request_state();
		$req = new ReviewBatchRequest( 'POST', '/batch/v1' );
		$req->params['requests'] = array_fill( 0, $n, array( 'path' => '/wp/v2/posts' ) );
		return \AI_Site_Connector_Rate_Limiter::enforce( null, null, $req );
	}

	public function test_overshooting_batch_refusal_is_audited(): void {
		$this->assertNull( $this->batch( 3 ) );          // count 3 of 4.
		$this->assertInstanceOf( \WP_Error::class, $this->batch( 3 ) ); // count 6: refused.
		$this->assertInstanceOf( \WP_Error::class, $this->batch( 1 ) ); // count 7: refused.
		$rate_limited = array_filter( \AI_Site_Connector_Audit_Log::$recorded, function ( $r ) {
			return 'rate_limited' === $r[0];
		} );
		$this->assertCount( 1, $rate_limited, 'First refusal of the window must be audited even when a batch overshoots limit + 1' );
	}
}

class ReviewBatchRequest extends \WP_REST_Request {
	/** @var array */
	public $params = array();

	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
}
