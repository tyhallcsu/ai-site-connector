<?php
/**
 * R5API-22: an authenticated /health poll records health_accessed_authenticated
 * at most once per actor (user id + Application Password UUID) per interval.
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
	/** @var array<string, mixed> In-memory transient store. */
	private $transients = array();

	/** @var array<string, int> Expiry passed to set_transient(), by key. */
	private $expiries = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-read.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();

		$store    = &$this->transients;
		$expiries = &$this->expiries;
		WP_Mock::userFunction( 'get_transient', array( 'return' => static function ( $k ) use ( &$store ) {
			return array_key_exists( $k, $store ) ? $store[ $k ] : false;
		} ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => static function ( $k, $v, $ttl = 0 ) use ( &$store, &$expiries ) {
			$store[ $k ]    = $v;
			$expiries[ $k ] = (int) $ttl;
			return true;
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

	public function test_repeated_polls_by_one_actor_record_one_row_per_hour(): void {
		$this->use_app_password( '11111111-1111-4111-8111-111111111111' );
		$user = $this->user( 7 );

		$this->assertTrue( \AI_Site_Connector_REST_Read::audit_authenticated_health( $user ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( \AI_Site_Connector_REST_Read::audit_authenticated_health( $user ) );
		}
		$this->assertSame( 1, $this->health_rows(), 'every authenticated health poll wrote an audit row' );

		$this->assertCount( 1, $this->expiries );
		$key = (string) array_key_first( $this->expiries );
		$this->assertStringStartsWith( 'asc_rl_', $key, 'throttle key must use a prefix uninstall.php sweeps' );
		$this->assertLessThanOrEqual( 172, strlen( $key ) );
		$this->assertSame( HOUR_IN_SECONDS, $this->expiries[ $key ] );

		// Once the window expires the next poll is audited again.
		$this->transients = array();
		$this->assertTrue( \AI_Site_Connector_REST_Read::audit_authenticated_health( $user ) );
		$this->assertSame( 2, $this->health_rows() );
	}

	public function test_each_user_and_credential_is_throttled_separately(): void {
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
		$this->assertCount( 4, $this->transients );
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
		$this->assertSame( array(), $this->transients, 'interval 0 must not store a throttle key' );
	}

	public function test_custom_interval_sets_the_transient_lifetime(): void {
		WP_Mock::onFilter( 'ai_site_connector_health_audit_interval' )
			->with( HOUR_IN_SECONDS, 9, '' )
			->reply( 300 );

		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 9 ) );
		\AI_Site_Connector_REST_Read::audit_authenticated_health( $this->user( 9 ) );

		$this->assertSame( 1, $this->health_rows() );
		$this->assertSame( array( 300 ), array_values( $this->expiries ) );
	}
}
