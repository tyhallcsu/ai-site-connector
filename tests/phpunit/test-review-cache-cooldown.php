<?php
/**
 * Review proof (PR #230): on a site with a persistent object cache, WordPress
 * stores transients in the object cache, so an agent purge with
 * object_global=true runs wp_cache_flush() and erases the SEC2-17 cooldown
 * transient. The next agent purge is then accepted immediately.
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
class ReviewCacheCooldownTest extends TestCase {
	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-cache.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		WP_Mock::userFunction( 'wp_parse_args', array( 'return' => static function ( $args, $defaults ) { return array_merge( $defaults, $args ); } ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_global_object_flush_does_not_reset_the_purge_cooldown(): void {
		// Core semantics with an external object cache: get/set_transient
		// read and write the object cache, and wp_cache_flush() empties it.
		$cache = array();
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => static function ( $k ) use ( &$cache ) {
			return array_key_exists( $k, $cache ) ? $cache[ $k ] : false;
		} ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => static function ( $k, $v ) use ( &$cache ) {
			$cache[ $k ] = $v;
			return true;
		} ) );
		WP_Mock::userFunction( 'wp_cache_flush', array( 'return' => static function () use ( &$cache ) {
			$cache = array();
			return true;
		} ) );

		$off = array( 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => false, 'siteground' => false, 'super_cache' => false, 'breeze' => false, 'nginx_helper' => false, 'kinsta' => false, 'wp_engine' => false );

		// Same sequence as route_cache_purge(): claim the slot, then purge.
		$this->assertTrue( \AI_Site_Connector_Cache::claim_purge_slot() );
		\AI_Site_Connector_Cache::purge( array_merge( $off, array( 'object' => true, 'object_global' => true ) ) );

		$second = \AI_Site_Connector_Cache::claim_purge_slot();
		$this->assertInstanceOf( \WP_Error::class, $second, 'second agent purge inside the cooldown was allowed: the purge flushed the cooldown transient' );
	}
}
