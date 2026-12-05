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
				array( 'object' => true, 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => false ),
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
	}
}
