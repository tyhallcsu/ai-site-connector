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
		if ( ! class_exists( 'WP_Post' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged
			eval( 'class WP_Post { public $ID = 0; public $post_type = "post"; public $post_status = "publish"; public $post_name = ""; public $post_title = ""; public $post_parent = 0; public $post_password = ""; public $post_author = 0; public $post_modified = "2026-01-01 00:00:00"; public $post_modified_gmt = "2026-01-01 00:00:00"; }' );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-resolver.php';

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
}
