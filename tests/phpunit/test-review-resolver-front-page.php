<?php
/**
 * Review proof for PR #200 (FEAT-09, round 3): when the homepage shows the
 * latest posts (show_on_front = posts), WordPress keeps the old
 * page_on_front value from when a static front page was set. The resolver
 * ignores show_on_front and reports the home URL as that stale page
 * (found:true, matched_by front_page), although the homepage shows no
 * single post. Core's url_to_postid() only maps the home URL to
 * page_on_front when show_on_front is "page".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ResolverFrontPageReviewTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';

		// An old "Home" page, once the static front page (ID 11).
		$page = new \WP_Post(
			array(
				'ID'          => 11,
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'old-home',
				'post_title'  => 'Old home',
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
		// Core: the home URL is not a single post while it lists posts.
		WP_Mock::userFunction( 'url_to_postid' )->andReturn( 0 );
		WP_Mock::userFunction( 'attachment_url_to_postid' )->andReturn( 0 );
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $name ) {
				$opts = array(
					'show_on_front' => 'posts',
					'page_on_front' => '11', // Stale: left over from the static front page.
				);
				return isset( $opts[ $name ] ) ? $opts[ $name ] : false;
			}
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $p ) use ( $page ) {
				if ( is_object( $p ) ) {
					return $p;
				}
				return 11 === (int) $p ? $page : null;
			}
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => $type( 'post' ),
				'page' => $type( 'page' ),
			)
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing( $type );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/old-home/' );
		WP_Mock::userFunction( 'mysql2date' )->andReturnUsing(
			static function ( $f, $d ) {
				return (string) $d;
			}
		);
		WP_Mock::userFunction( 'get_gmt_from_date' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_edit_post_link' )->andReturn( '' );
		WP_Mock::userFunction( 'get_preview_post_link' )->andReturn( '' );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_home_url_with_latest_posts_front_is_not_the_stale_front_page(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( 'https://example.com/' );
		$this->assertIsArray( $res );
		$this->assertFalse(
			$res['found'],
			'Home URL (showing latest posts) resolved to the stale page_on_front page: ' . json_encode( $res )
		);
	}

	public function test_root_path_with_latest_posts_front_is_not_the_stale_front_page(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( '/' );
		$this->assertFalse( $res['found'], 'Path / resolved to the stale page_on_front page: ' . json_encode( $res ) );
	}
}
