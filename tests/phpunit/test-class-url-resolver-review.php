<?php
/**
 * Review proof for PR #200 (FEAT-09): wp_resolve_url / GET /resolve-url
 * promises "posts the caller may not read are reported as not found", but
 * an attachment of another author's DRAFT resolves for a caller who cannot
 * read that draft, leaking its title, link and the draft's post ID
 * (`parent`). Core REST and this plugin's own media manifest
 * (AI_Site_Connector_Export::can_read_attachment) gate such attachments on
 * read_post of the parent.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class UrlResolverReviewTest extends TestCase {

	/** @var array<int, object> */
	private $posts = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';

		$draft              = new \WP_Post();
		$draft->ID          = 50;
		$draft->post_type   = 'post';
		$draft->post_status = 'draft';
		$draft->post_name   = 'secret-launch';
		$draft->post_title  = 'Secret launch';
		$draft->post_author = 99;

		$published              = new \WP_Post();
		$published->ID          = 60;
		$published->post_type   = 'post';
		$published->post_status = 'publish';
		$published->post_name   = 'public-post';
		$published->post_title  = 'Public post';

		$att_draft              = new \WP_Post();
		$att_draft->ID          = 123;
		$att_draft->post_type   = 'attachment';
		$att_draft->post_status = 'inherit';
		$att_draft->post_name   = 'secret-launch-hero';
		$att_draft->post_title  = 'Secret launch hero image';
		$att_draft->post_parent = 50;
		$att_draft->post_author = 99;

		$att_public              = new \WP_Post();
		$att_public->ID          = 124;
		$att_public->post_type   = 'attachment';
		$att_public->post_status = 'inherit';
		$att_public->post_name   = 'public-hero';
		$att_public->post_title  = 'Public hero';
		$att_public->post_parent = 60;

		$this->posts = array(
			50  => $draft,
			60  => $published,
			123 => $att_draft,
			124 => $att_public,
		);

		$posts = $this->posts;
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $p ) use ( $posts ) {
				if ( is_object( $p ) ) {
					return $p;
				}
				return isset( $posts[ (int) $p ] ) ? $posts[ (int) $p ] : null;
			}
		);
		$type = static function ( $name ) {
			return (object) array(
				'name'           => $name,
				'public'         => true,
				'show_ui'        => true,
				'show_in_rest'   => true,
				'rest_base'      => 'attachment' === $name ? 'media' : 'posts',
				'rest_namespace' => 'wp/v2',
			);
		};
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post'       => $type( 'post' ),
				'attachment' => $type( 'attachment' ),
			)
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing( $type );
		// A contributor-like caller: may not read or edit anyone else's draft.
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap, $id = 0 ) use ( $posts ) {
				if ( 'read_post' === $cap && isset( $posts[ (int) $id ] ) ) {
					$p = $posts[ (int) $id ];
					if ( 'publish' === $p->post_status ) {
						return true;
					}
					if ( 'inherit' === $p->post_status && $p->post_parent && 'publish' === $posts[ $p->post_parent ]->post_status ) {
						return true;
					}
				}
				return false;
			}
		);
		WP_Mock::userFunction( 'get_permalink' )->andReturnUsing(
			static function ( $p ) {
				return 'https://example.com/?p=' . ( is_object( $p ) ? $p->ID : (int) $p );
			}
		);
		WP_Mock::userFunction( 'mysql2date' )->andReturnUsing(
			static function ( $format, $date ) {
				return (string) $date;
			}
		);
		WP_Mock::userFunction( 'get_gmt_from_date' )->andReturnUsing(
			static function ( $d ) {
				return (string) $d;
			}
		);
		WP_Mock::userFunction( 'get_edit_post_link' )->andReturn( '' );
		WP_Mock::userFunction( 'get_preview_post_link' )->andReturn( '' );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_attachment_of_unreadable_draft_is_not_found(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( '123' );
		$this->assertIsArray( $res );
		$this->assertFalse(
			$res['found'],
			'Attachment of another author\'s draft resolved for a caller who cannot read the draft: ' . json_encode( $res )
		);
		$this->assertArrayNotHasKey( 'parent', $res, 'draft post ID leaked through parent' );
	}

	public function test_attachment_of_published_post_still_resolves(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( '124' );
		$this->assertTrue( $res['found'] );
		$this->assertSame( 124, $res['id'] );
	}

	/**
	 * A site at https://example.com/blog where core and the slug lookup both
	 * match a path whether or not it starts with /blog, as url_to_postid()
	 * and get_posts() do.
	 *
	 * @param string $site_url WordPress directory URL.
	 */
	private function in_subdirectory( string $site_url ): void {
		WP_Mock::userFunction( 'home_url' )->andReturnUsing(
			static function ( $path = '' ) {
				return 'https://example.com/blog' . $path;
			}
		);
		WP_Mock::userFunction( 'site_url' )->andReturn( $site_url );
		WP_Mock::userFunction( 'url_to_postid' )->andReturnUsing(
			static function ( $url ) {
				if ( 1 === preg_match( '/[?&]p=(\d+)/', $url, $m ) ) {
					return (int) $m[1];
				}
				return 1 === preg_match( '#/public-post/?$#', $url ) ? 60 : 0;
			}
		);
		WP_Mock::userFunction( 'attachment_url_to_postid' )->andReturnUsing(
			static function ( $url ) {
				return false !== strpos( $url, '/wp-content/uploads/hero.jpg' ) ? 124 : 0;
			}
		);
		WP_Mock::userFunction( 'get_page_by_path' )->andReturn( null );
		WP_Mock::userFunction( 'is_post_type_hierarchical' )->andReturn( false );
		WP_Mock::userFunction( 'get_option' )->andReturn( 0 );
		WP_Mock::userFunction( 'sanitize_title' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_posts' )->andReturn( array( 60 ) );
	}

	/**
	 * R63API-02: a URL of the root or a sibling site is not this site's.
	 *
	 * @dataProvider provide_urls_outside_home
	 */
	public function test_url_outside_the_home_path_is_external_r63api02( string $url ): void {
		$this->in_subdirectory( 'https://example.com/blog' );
		$this->assertSame(
			array(
				'found'  => false,
				'input'  => $url,
				'reason' => 'external_url',
			),
			\AI_Site_Connector_URL_Resolver::resolve( $url )
		);
	}

	public static function provide_urls_outside_home(): array {
		return array(
			'root site page'      => array( 'https://example.com/public-post/' ),
			'sibling site page'   => array( 'https://example.com/shop/public-post/' ),
			'shared prefix'       => array( 'https://example.com/blogger/public-post/' ),
			'dot segments'        => array( 'https://example.com/blog/../public-post/' ),
			'encoded dots'        => array( 'https://example.com/blog/%2e%2e/public-post/' ),
			'www host'            => array( 'https://www.example.com/public-post/' ),
			'root site ?p='       => array( 'https://example.com/?p=60' ),
			'root site no path'   => array( 'https://example.com' ),
			'sibling site ?p='    => array( 'https://example.com/shop/?p=60' ),
		);
	}

	/**
	 * R63API-02: what still is this site's, with WordPress files in /wp.
	 *
	 * @dataProvider provide_own_urls
	 */
	public function test_own_urls_still_resolve_in_a_subdirectory_r63api02( string $url, int $id, string $matched_by ): void {
		$this->in_subdirectory( 'https://example.com/wp' );
		$res = \AI_Site_Connector_URL_Resolver::resolve( $url );
		$this->assertTrue( $res['found'], (string) json_encode( $res ) );
		$this->assertSame( $id, $res['id'] );
		$this->assertSame( $matched_by, $res['matched_by'] );
	}

	public static function provide_own_urls(): array {
		return array(
			'permalink'              => array( 'https://example.com/blog/public-post/', 60, 'permalink' ),
			'encoded home path'      => array( 'https://example.com/%62log/public-post/', 60, 'permalink' ),
			'home ?p='               => array( 'https://example.com/blog/?p=60', 60, 'permalink' ),
			'site-relative path'     => array( '/public-post/', 60, 'permalink' ),
			'file below site_url()'  => array( 'https://example.com/wp/wp-content/uploads/hero.jpg', 124, 'attachment_url' ),
			'site_url() ?p='         => array( 'https://example.com/wp/?p=60', 60, 'query' ),
			'site_url() index.php'   => array( 'https://example.com/wp/index.php?page_id=60', 60, 'query' ),
		);
	}

	public function test_pages_below_site_url_outside_home_are_external_r63api02(): void {
		$this->in_subdirectory( 'https://example.com/wp' );
		foreach ( array( 'https://example.com/wp/public-post/', 'https://example.com/wp/', 'https://example.com/wp/shop/?p=60' ) as $url ) {
			$this->assertSame( 'external_url', \AI_Site_Connector_URL_Resolver::resolve( $url )['reason'] ?? 'found', $url );
		}
	}
}
