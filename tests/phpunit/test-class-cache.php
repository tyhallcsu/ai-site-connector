<?php
/**
 * Cache scope and adapter regression tests.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Isolate optional plugin functions, which PHP cannot undefine after mocking.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CacheTest extends TestCase {
	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-cache.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		WP_Mock::userFunction( 'wp_parse_args', array( 'return' => static function ( $args, $defaults ) { return array_merge( $defaults, $args ); } ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function purge( $opts = array() ) {
		return \AI_Site_Connector_Cache::purge(
			array_merge(
				array( 'object' => true, 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => false, 'siteground' => false, 'super_cache' => false, 'breeze' => false, 'nginx_helper' => false, 'kinsta' => false, 'wp_engine' => false ),
				$opts
			)
		);
	}

	public function test_persistent_cache_clears_only_runtime_when_supported(): void {
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_supports', array( 'args' => array( 'flush_runtime' ), 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_flush_runtime', array( 'times' => 1, 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 0 ) );
		$result = $this->purge();
		$this->assertSame( array( 'object_cache_runtime' ), $result['purged'] );
		$this->assertStringContainsString( 'persistent entries were preserved', $result['warnings'][0] );
	}

	public function test_unsupported_polyfill_never_flushes_persistent_cache(): void {
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_supports', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_flush_runtime', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 0 ) );
		$result = $this->purge();
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'object_cache', $result['skipped'] );
		$this->assertNotEmpty( $result['warnings'] );
	}

	public function test_older_wordpress_without_feature_api_preserves_persistent_cache(): void {
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 0 ) );
		$this->assertSame( array(), $this->purge()['purged'] );
	}

	public function test_explicit_global_opt_in_flushes_persistent_cache(): void {
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 1, 'return' => true ) );
		$this->assertSame( array( 'object_cache' ), $this->purge( array( 'object_global' => true ) )['purged'] );
	}

	public function test_core_nonpersistent_cache_can_be_flushed(): void {
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 1, 'return' => true ) );
		$this->assertSame( array( 'object_cache' ), $this->purge()['purged'] );
	}

	public function test_failed_runtime_flush_is_reported(): void {
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_supports', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_flush_runtime', array( 'times' => 1, 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 0 ) );
		$result = $this->purge();
		$this->assertContains( 'object_cache_runtime', $result['skipped'] );
		$this->assertContains( 'Runtime object cache flush returned false.', $result['warnings'] );
		// R61UX-04: one code per warning, in the same order.
		$this->assertSame( array( 'object_cache_runtime_only', 'object_cache_runtime_failed' ), array_column( $result['warning_details'], 'code' ) );
	}
	public function test_missing_host_apis_are_skipped(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		WP_Mock::userFunction( 'has_action', array( 'return' => false ) );
		$result = $this->purge( array( 'object' => false, 'siteground' => true, 'super_cache' => true, 'breeze' => true, 'nginx_helper' => true, 'kinsta' => true, 'wp_engine' => true ) );
		$this->assertSame( array(), $result['purged'] );
		foreach ( array( 'siteground', 'wp_super_cache', 'breeze', 'nginx_helper', 'kinsta', 'wp_engine' ) as $layer ) {
			$this->assertContains( $layer, $result['skipped'] );
		}
	}

	public function test_siteground_public_api_is_invoked(): void {
		WP_Mock::userFunction( 'sg_cachepress_purge_cache', array( 'times' => 1, 'return' => null ) );
		$this->assertSame( array( 'siteground' ), $this->purge( array( 'object' => false, 'siteground' => true ) )['purged'] );
	}

	public function test_siteground_opt_out_does_not_invoke_api(): void {
		WP_Mock::userFunction( 'sg_cachepress_purge_cache', array( 'times' => 0 ) );
		$this->assertSame( array(), $this->purge( array( 'object' => false ) )['purged'] );
	}

	public function test_super_cache_targets_current_multisite_blog(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'wp_cache_clear_cache', array( 'times' => 1, 'args' => array( 7 ), 'return' => null ) );
		$this->assertSame( array( 'wp_super_cache' ), $this->purge( array( 'object' => false, 'super_cache' => true ) )['purged'] );
	}

	public function test_breeze_clears_page_minification_and_varnish_without_global_object_flush(): void {
		$breeze = \Mockery::mock( 'alias:Breeze_PurgeCache' );
		$breeze->shouldReceive( 'breeze_cache_flush' )->once()->with( true, false, true )->andReturnNull();
		$breeze->shouldNotReceive( '__flush_object_cache' );
		$minification = \Mockery::mock( 'alias:Breeze_MinificationCache' );
		$minification->shouldReceive( 'clear_minification' )->once()->with( 7 );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 7 ) );
		$varnish = \Mockery::mock( 'overload:Breeze_PurgeVarnish' );
		$varnish->shouldReceive( 'purge_cache' )->once()->with( 'https://example.com/?breeze' )->andReturn( array( 'response' => array( 'code' => 200 ) ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 0 ) );
		$result = $this->purge( array( 'object' => false, 'breeze' => true ) );
		$this->assertSame( array( 'breeze' ), $result['purged'] );

	}

	public function test_nginx_helper_dispatches_even_with_priority_zero_listener(): void {
		WP_Mock::userFunction( 'has_action', array( 'args' => array( 'rt_nginx_helper_purge_all' ), 'return' => 0 ) );
		WP_Mock::expectAction( 'rt_nginx_helper_purge_all' );
		$this->assertSame( array( 'nginx_helper' ), $this->purge( array( 'object' => false, 'nginx_helper' => true ) )['purged'] );

	}

	public function test_kinsta_uses_page_api_without_object_flush(): void {
		$purger = \Mockery::mock();
		$purger->shouldReceive( 'purge_complete_site_cache' )->once()->andReturn( array( 'response' => array( 'code' => 200 ) ) );
		$purger->shouldNotReceive( 'purge_complete_caches' );
		$purger->shouldNotReceive( 'purge_complete_object_cache' );
		$GLOBALS['kinsta_cache'] = (object) array( 'kinsta_cache_purge' => $purger );
		$this->assertSame( array( 'kinsta' ), $this->purge( array( 'object' => false, 'kinsta' => true ) )['purged'] );
		unset( $GLOBALS['kinsta_cache'] );
	}

	public function test_wp_engine_uses_page_api_without_memcached_flush(): void {
		$wpe = \Mockery::mock( 'alias:WpeCommon' );
		$wpe->shouldReceive( 'purge_varnish_cache' )->once()->withNoArgs()->andReturnNull();
		$wpe->shouldNotReceive( 'purge_memcached' );
		$this->assertSame( array( 'wp_engine' ), $this->purge( array( 'object' => false, 'wp_engine' => true ) )['purged'] );
	}

	/** @dataProvider adapter_failures */
	public function test_adapter_failures_are_not_reported_as_purged( $failure ): void {
		WP_Mock::userFunction( 'sg_cachepress_purge_cache', array( 'times' => 1, 'return' => static function () use ( $failure ) {
			if ( 'exception' === $failure ) {
				throw new \RuntimeException( 'TEST_FAKE_KEY' );
			}
			if ( 'error' === $failure ) {
				return new \WP_Error( 'purge_failed', 'TEST_FAKE_KEY' );
			}
			return $failure;
		} ) );
		$result = $this->purge( array( 'object' => false, 'siteground' => true ) );
		$this->assertFalse( $result['success'] );
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'siteground', $result['skipped'] );
		$this->assertSame( array( array( 'code' => 'layer_failed', 'args' => array( 'siteground' ) ) ), $result['warning_details'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', implode( ' ', $result['warnings'] ) );
	}

	public static function adapter_failures(): array {
		return array( array( false ), array( 'error' ), array( 'exception' ), array( array( 'response' => array( 'code' => 503 ) ) ) );
	}

	public function test_litespeed_defaults_to_page_only_even_when_object_layer_disabled(): void {
		$cache = \Mockery::mock( 'alias:LiteSpeed\\Purge' );
		$cache->shouldReceive( 'purge_all_lscache' )->once()->withNoArgs()->andReturnNull();
		$cache->shouldNotReceive( 'purge_all' );
		$this->assertSame( array( 'litespeed' ), $this->purge( array( 'object' => false, 'litespeed' => true ) )['purged'] );
	}

	public function test_legacy_litespeed_cannot_bypass_object_cache_opt_in(): void {
		$cache = \Mockery::mock( 'alias:LiteSpeed_Cache_API' );
		$cache->shouldNotReceive( 'purge_all' );
		WP_Mock::userFunction( 'has_action', array( 'return' => 10 ) );
		$result = $this->purge( array( 'object' => false, 'litespeed' => true ) );
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'litespeed', $result['skipped'] );
		$this->assertNotEmpty( $result['warnings'] );
		$this->assertSame( array( array( 'code' => 'litespeed_no_page_api', 'args' => array() ) ), $result['warning_details'] );
	}

	public function test_w3tc_defaults_to_page_only(): void {
		WP_Mock::userFunction( 'w3tc_flush_posts', array( 'times' => 1, 'return' => true ) );
		WP_Mock::userFunction( 'w3tc_flush_all', array( 'times' => 0 ) );
		$this->assertSame( array( 'w3_total_cache' ), $this->purge( array( 'object' => false, 'w3tc' => true ) )['purged'] );
	}

	public function test_broad_plugin_purges_require_explicit_global_opt_in(): void {
		$cache = \Mockery::mock( 'alias:LiteSpeed_Cache_API' );
		$cache->shouldReceive( 'purge_all' )->once()->withNoArgs()->andReturnNull();
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'times' => 1, 'return' => true ) );
		WP_Mock::userFunction( 'w3tc_flush_all', array( 'times' => 1, 'return' => true ) );
		$result = $this->purge( array( 'object_global' => true, 'litespeed' => true, 'w3tc' => true ) );
		$this->assertSame( array( 'object_cache', 'litespeed', 'w3_total_cache' ), $result['purged'] );
	}

	public function test_agent_cooldown_survives_plugin_flush_of_shared_object_cache(): void {
		// SEC2-17: w3tc_flush_all also empties the persistent object cache that
		// holds transients; the cooldown must still be in place afterwards.
		$cache = array();
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => static function ( $k ) use ( &$cache ) {
			return array_key_exists( $k, $cache ) ? $cache[ $k ] : false;
		} ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => static function ( $k, $v ) use ( &$cache ) {
			$cache[ $k ] = $v;
			return true;
		} ) );
		$flush = static function () use ( &$cache ) {
			$cache = array();
			return true;
		};
		WP_Mock::userFunction( 'wp_cache_flush', array( 'return' => $flush ) );
		WP_Mock::userFunction( 'w3tc_flush_all', array( 'times' => 1, 'return' => $flush ) );

		$this->assertTrue( \AI_Site_Connector_Cache::claim_purge_slot() );
		$this->purge( array( 'object_global' => true, 'w3tc' => true ) );
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Cache::claim_purge_slot() );
	}

	public function test_breeze_varnish_failure_is_not_hidden_by_successful_page_purge(): void {
		$breeze = \Mockery::mock( 'alias:Breeze_PurgeCache' );
		$breeze->shouldReceive( 'breeze_cache_flush' )->once()->with( true, false, true )->andReturnNull();
		$varnish = \Mockery::mock( 'overload:Breeze_PurgeVarnish' );
		$varnish->shouldReceive( 'purge_cache' )->once()->with( 'https://example.com/?breeze' )->andReturn( new \WP_Error( 'http_request_failed', 'TEST_FAKE_KEY' ) );
		$result = $this->purge( array( 'object' => false, 'breeze' => true ) );
		$this->assertFalse( $result['success'] );
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'breeze', $result['skipped'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', implode( ' ', $result['warnings'] ) );
	}

	/**
	 * SEC2-22: a WP Rocket exception is reported and later layers still run.
	 */
	public function test_wp_rocket_exception_does_not_abort_later_layers(): void {
		WP_Mock::userFunction( 'rocket_clean_domain', array( 'times' => 1, 'return' => static function () {
			throw new \RuntimeException( 'TEST_FAKE_KEY' );
		} ) );
		WP_Mock::userFunction( 'sg_cachepress_purge_cache', array( 'times' => 1, 'return' => true ) );
		$result = $this->purge( array( 'object' => false, 'rocket' => true, 'siteground' => true ) );
		$this->assertFalse( $result['success'] );
		$this->assertContains( 'wp_rocket', $result['skipped'] );
		$this->assertSame( array( 'siteground' ), $result['purged'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', implode( ' ', $result['warnings'] ) );
	}

	public function test_wp_rocket_cleans_domain_and_minify(): void {
		WP_Mock::userFunction( 'rocket_clean_domain', array( 'times' => 1, 'return' => null ) );
		WP_Mock::userFunction( 'rocket_clean_minify', array( 'times' => 1, 'return' => null ) );
		$this->assertSame( array( 'wp_rocket' ), $this->purge( array( 'object' => false, 'rocket' => true ) )['purged'] );
	}

	/**
	 * SEC2-17: a second agent purge inside the cooldown is refused with 429.
	 */
	public function test_purge_slot_is_refused_during_cooldown(): void {
		$stored = 0;
		WP_Mock::userFunction( 'get_transient', array( 'return' => static function () use ( &$stored ) {
			return $stored;
		} ) );
		WP_Mock::userFunction( 'set_transient', array( 'times' => 1, 'return' => static function ( $key, $value, $ttl ) use ( &$stored ) {
			$stored = $value;
			return \AI_Site_Connector_Cache::COOLDOWN_TRANSIENT === $key && \AI_Site_Connector_Cache::PURGE_COOLDOWN_SECONDS === $ttl;
		} ) );
		$this->assertTrue( \AI_Site_Connector_Cache::claim_purge_slot() );
		$second = \AI_Site_Connector_Cache::claim_purge_slot();
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'ai_site_connector_rate_limited', $second->get_error_code() );
		$data = $second->get_error_data();
		$this->assertSame( 429, $data['status'] );
		$this->assertGreaterThanOrEqual( 1, $data['retry_after'] );
	}

	public function test_purge_cooldown_can_be_disabled(): void {
		WP_Mock::onFilter( 'ai_site_connector_cache_purge_cooldown' )->with( \AI_Site_Connector_Cache::PURGE_COOLDOWN_SECONDS )->reply( 0 );
		WP_Mock::userFunction( 'get_transient', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'set_transient', array( 'times' => 0 ) );
		$this->assertTrue( \AI_Site_Connector_Cache::claim_purge_slot() );
		$this->assertTrue( \AI_Site_Connector_Cache::claim_purge_slot() );
	}

}
