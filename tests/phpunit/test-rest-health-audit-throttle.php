<?php
/**
 * R5API-22: an authenticated /health poll records health_accessed_authenticated
 * at most once per actor (user id + Application Password UUID) per window.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RestHealthAuditThrottleTest extends TestCase {
	/** @var array<string, int> In-memory object cache (rate-limiter counters). */
	private $cache = array();

	/** @var array<string, int> Expiry passed to wp_cache_add(), by key. */
	private $expiries = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-rate-limiter.php';
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-read.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();

		// Persistent object cache: the limiter counts with wp_cache_add + wp_cache_incr.
		$cache    = &$this->cache;
		$expiries = &$this->expiries;
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_add', array( 'return' => static function ( $k, $v, $group = '', $ttl = 0 ) use ( &$cache, &$expiries ) {
			if ( array_key_exists( $k, $cache ) ) {
				return false;
			}
			$cache[ $k ]    = (int) $v;
			$expiries[ $k ] = (int) $ttl;
			return true;
		} ) );
		WP_Mock::userFunction( 'wp_cache_incr', array( 'return' => static function ( $k, $n = 1 ) use ( &$cache ) {
			$cache[ $k ] += (int) $n;
			return $cache[ $k ];
		} ) );
	}

	protected function tearDown(): void {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Minimal stand-in for WP_User: the method reads only ID and user_login. */
	private function user( int $id ): object {
		return (object) array(
			'ID'         => $id,
			'user_login' => 'agent' . $id,
		);
	}

	private function health_rows(): int {
		$n = 0;
		foreach ( \AI_Site_Connector_Audit_Log::$recorded as $row ) {
			if ( 'health_accessed_authenticated' === $row[0] ) {
				++$n;
			}
		}
		return $n;
	}

	private function use_app_password( string $uuid ): void {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => $uuid ) );
	}

	/**
	 * The counter buckets by floor(time() / window); start several seconds
	 * inside a window so the hits and the window assertion share one bucket.
	 */
	private function wait_for_window_room( int $window, int $needed = 5 ): void {
		$left = $window - ( time() % $window );
		if ( $left <= $needed ) {
			sleep( $left + 1 );
		}
	}

	public function test_repeated_polls_by_one_actor_record_one_row_per_hour(): void {
		$this->wait_for_window_room( HOUR_IN_SECONDS );
		$this->use_app_password( '11111111-1111-4111-8111-111111111111' );
		$user = $this->user( 7 );

		$this->assertTrue( \AI_Site_Connector_REST_Read::audit_authenticated_health( $user ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( \AI_Site_Connector_REST_Read::audit_authenticated_health( $user ) );
		}
		$this->assertSame( 1, $this->health_rows(), 'every authenticated health poll wrote an audit row' );

		$this->assertCount( 1, $this->cache );
		$key = (string) array_key_first( $this->cache );
		$this->assertStringStartsWith( 'asc_rl_', $key, 'throttle counter must use a prefix uninstall.php sweeps' );
		$this->assertStringEndsWith( '_' . (int) floor( time() / HOUR_IN_SECONDS ), $key, 'counter window is not one hour' );

		// A new window starts a fresh counter: the next poll is audited again.
		$this->cache = array();
		$this->assertTrue( \AI_Site_Connector_REST_Read::audit_authenticated_health( $user ) );
		$this->assertSame( 2, $this->health_rows() );
	}

	public function test_each_user_and_credential_is_throttled_separately(): void {
		$this->wait_for_window_room( HOUR_IN_SECONDS );
		$this->use_app_password( '11111111-1111-4111-8111-111111111111' );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 7 ) );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 8 ) );

		$this->use_app_password( '22222222-2222-4222-8222-222222222222' );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 7 ) );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 7 ) );

		// Cookie / non-App-Password auth is its own actor.
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 7 ) );

		$this->assertSame( 4, $this->health_rows() );
		$this->assertCount( 4, $this->cache );
	}

	public function test_interval_is_filterable_and_zero_disables_the_throttle(): void {
		WP_Mock::onFilter( 'ai_site_connector_health_audit_interval' )
			->with( HOUR_IN_SECONDS, 7, '' )
			->reply( 0 );
		$user = $this->user( 7 );

		\AI_Site_Connector_REST_Read::audit_authenticated_health( $user );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $user );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $user );

		$this->assertSame( 3, $this->health_rows() );
		$this->assertSame( array(), $this->cache, 'interval 0 must not keep a throttle counter' );
	}

	public function test_custom_interval_sets_the_counter_window(): void {
		WP_Mock::onFilter( 'ai_site_connector_health_audit_interval' )
			->with( HOUR_IN_SECONDS, 9, '' )
			->reply( 300 );
		$this->wait_for_window_room( 300 );

		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 9 ) );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 9 ) );

		$this->assertSame( 1, $this->health_rows() );
		$key = (string) array_key_first( $this->cache );
		$this->assertStringEndsWith( '_' . (int) floor( time() / 300 ), $key );
		$this->assertSame( array( 600 ), array_values( $this->expiries ) );
	}
}
