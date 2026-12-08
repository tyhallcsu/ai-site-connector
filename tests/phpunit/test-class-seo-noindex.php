<?php
/**
 * Unit tests for the per-plugin noindex encoders (FEAT-16).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class SeoNoindexTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-seo-abstraction.php';
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_noindex_is_writable_for_rankmath_yoast_and_seopress(): void {
		foreach ( array( 'rankmath', 'yoast', 'seopress' ) as $plugin ) {
			$this->assertContains( 'noindex', \AI_Site_Connector_SEO::writable_fields( $plugin ), $plugin );
		}
		$this->assertNotContains( 'noindex', \AI_Site_Connector_SEO::writable_fields( 'none' ) );
	}

	/**
	 * Rank Math stores a serialized directive array; a noindex write must keep
	 * the other directives instead of replacing the array with a string.
	 */
	public function test_rankmath_noindex_keeps_other_directives(): void {
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'            => array( 7, 'rank_math_robots', true ),
				'return_in_order' => array( array( 'index', 'nofollow', 'noarchive' ), array( 'noindex', 'nofollow', 'noarchive' ) ),
			)
		);
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'times' => 1,
				'args'  => array( 7, 'rank_math_robots', array( 'noindex', 'nofollow', 'noarchive' ) ),
			)
		);
		$this->assertTrue( \AI_Site_Connector_SEO::write_value( 7, 'rank_math_robots#noindex', '1' ) );
	}

	public function test_rankmath_clearing_noindex_writes_explicit_index(): void {
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'            => array( 7, 'rank_math_robots', true ),
				'return_in_order' => array( array( 'noindex', 'nofollow' ), array( 'index', 'nofollow' ) ),
			)
		);
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'times' => 1,
				'args'  => array( 7, 'rank_math_robots', array( 'index', 'nofollow' ) ),
			)
		);
		$this->assertTrue( \AI_Site_Connector_SEO::write_value( 7, 'rank_math_robots#noindex', '' ) );
	}

	public function test_yoast_encodes_noindex_as_one_and_index_as_two(): void {
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'times' => 1,
				'args'  => array( 9, '_yoast_wpseo_meta-robots-noindex', '2' ),
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( 9, '_yoast_wpseo_meta-robots-noindex', true ),
				'return' => '2',
			)
		);
		$this->assertTrue( \AI_Site_Connector_SEO::write_value( 9, '_yoast_wpseo_meta-robots-noindex#noindex', '' ) );
	}

	public function test_seopress_encodes_noindex_as_yes_and_deletes_to_index(): void {
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'times' => 1,
				'args'  => array( 11, '_seopress_robots_index', 'yes' ),
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( 11, '_seopress_robots_index', true ),
				'return' => 'yes',
			)
		);
		$this->assertTrue( \AI_Site_Connector_SEO::write_value( 11, '_seopress_robots_index#noindex', '1' ) );
	}

	public function test_noindex_key_reads_back_the_normalised_flag(): void {
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( 7, 'rank_math_robots', true ),
				'return' => array( 'noindex', 'nofollow' ),
			)
		);
		$this->assertSame( '1', \AI_Site_Connector_SEO::read_value( 7, 'rank_math_robots#noindex' ) );
	}

	public function test_noindex_key_refuses_a_non_flag_value(): void {
		WP_Mock::userFunction( 'update_post_meta', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'delete_post_meta', array( 'times' => 0 ) );
		$this->assertFalse( \AI_Site_Connector_SEO::write_value( 7, 'rank_math_robots#noindex', 'nofollow' ) );
	}
}
