<?php
/**
 * Review proof (PR #236): restoring a snapshot of the virtual noindex key
 * must put back the original robots storage. read_value() maps both "unset"
 * and "explicit index" to '', so writing that '' back (content-update
 * rollback, update_seo_meta partial-failure rollback) turns an unset robots
 * value into an explicit index directive, overriding a post-type default
 * of noindex.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class SeoNoindexRollbackReviewTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-seo-abstraction.php';
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_yoast_restoring_an_unset_snapshot_does_not_force_index(): void {
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( 9, '_yoast_wpseo_meta-robots-noindex', true ),
				'return' => '',
			)
		);
		WP_Mock::userFunction( 'delete_post_meta', array( 'return' => true ) );
		$written = array();
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => static function ( $id, $key, $value ) use ( &$written ) {
					$written[] = $value;
					return true;
				},
			)
		);

		$key      = '_yoast_wpseo_meta-robots-noindex#noindex';
		$snapshot = \AI_Site_Connector_SEO::read_value( 9, $key );
		\AI_Site_Connector_SEO::write_value( 9, $key, $snapshot );

		$this->assertSame( array(), $written, 'restoring an unset Yoast robots value wrote ' . wp_json_encode( $written ) );
	}

	public function test_rankmath_restoring_an_unset_snapshot_does_not_force_index(): void {
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( 7, 'rank_math_robots', true ),
				'return' => '',
			)
		);
		WP_Mock::userFunction( 'delete_post_meta', array( 'return' => true ) );
		$written = array();
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => static function ( $id, $key, $value ) use ( &$written ) {
					$written[] = $value;
					return true;
				},
			)
		);

		$key      = 'rank_math_robots#noindex';
		$snapshot = \AI_Site_Connector_SEO::read_value( 7, $key );
		\AI_Site_Connector_SEO::write_value( 7, $key, $snapshot );

		$this->assertSame( array(), $written, 'restoring an unset Rank Math robots value wrote ' . wp_json_encode( $written ) );
	}
}
