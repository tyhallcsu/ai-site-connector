<?php
/**
 * Review proof for PR #200 (FEAT-09, round 2): wp_resolve_url turns a URL
 * on this site that shows NO single post (a tag/category archive such as
 * https://example.com/tag/roofing/) into an unrelated post that merely
 * shares the URL's last path segment as its slug, reported as
 * found:true. An agent asked to edit "the page at <archive URL>" is then
 * pointed at the wrong post. The path's other segments are ignored.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ResolverArchiveUrlReviewTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';

		// A published "Roofing" service page at /roofing/ (ID 7).
		$page = new \WP_Post(
			array(
				'ID'          => 7,
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'roofing',
				'post_title'  => 'Roofing',
			)
		);
		$type = static function ( $name ) {
			return (object) array(
				'name'           => $name,
				'public'         => true,
				'show_ui'        => true,
				'show_in_rest'   => true,
				'rest_base'      => 'page' === $name ? 'pages' : 'posts',
				'rest_namespace' => 'wp/v2',
			);
		};
		WP_Mock::userFunction( 'site_url' )->andReturn( 'https://example.com' );
		// Core: an archive URL is not singular, so url_to_postid() is 0.
		WP_Mock::userFunction( 'url_to_postid' )->andReturn( 0 );
		WP_Mock::userFunction( 'attachment_url_to_postid' )->andReturn( 0 );
		WP_Mock::userFunction( 'get_option' )->andReturn( 0 );
		// No page lives at the path tag/roofing.
		WP_Mock::userFunction( 'get_page_by_path' )->andReturn( null );
		WP_Mock::userFunction( 'sanitize_title' )->andReturnUsing(
			static function ( $v ) {
				return strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) $v ), '-' ) );
			}
		);
		WP_Mock::userFunction( 'get_posts' )->andReturnUsing(
			static function ( $q ) {
				return ( isset( $q['name'] ) && 'roofing' === $q['name'] ) ? array( 7 ) : array();
			}
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $p ) use ( $page ) {
				if ( is_object( $p ) ) {
					return $p;
				}
				return 7 === (int) $p ? $page : null;
			}
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => $type( 'post' ),
				'page' => $type( 'page' ),
			)
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing( $type );
		WP_Mock::userFunction( 'is_post_type_hierarchical' )->andReturnUsing(
			static function ( $n ) {
				return 'page' === $n;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/roofing/' );
		WP_Mock::userFunction( 'mysql2date' )->andReturnUsing(
			static function ( $f, $d ) {
				return (string) $d;
			}
		);
		WP_Mock::userFunction( 'get_gmt_from_date' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_edit_post_link' )->andReturn( 'https://example.com/wp-admin/post.php?post=7&action=edit' );
		WP_Mock::userFunction( 'get_preview_post_link' )->andReturn( '' );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_tag_archive_url_does_not_resolve_to_an_unrelated_page(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( 'https://example.com/tag/roofing/' );
		$this->assertIsArray( $res );
		$this->assertFalse(
			$res['found'],
			'A tag archive URL resolved to the unrelated page that shares its last path segment: ' . json_encode( $res )
		);
	}

	public function test_unrelated_parent_path_does_not_resolve_by_last_segment(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( '/products/gutters/roofing/' );
		$this->assertFalse(
			$res['found'],
			'A path whose parents do not exist resolved to /roofing/ by its last segment: ' . json_encode( $res )
		);
	}

	public function test_bare_slug_still_resolves(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( 'roofing' );
		$this->assertTrue( $res['found'] );
		$this->assertSame( 7, $res['id'] );
	}
}
