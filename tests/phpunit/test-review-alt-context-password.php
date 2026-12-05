<?php
/**
 * Review proof (PR #202, D1): alt_context must not expose the text of a
 * password-protected parent post. WordPress grants read_post on a published
 * password-protected post to every logged-in user (map_meta_cap ignores the
 * password), so the read_post check alone lets an Author with upload_files
 * read up to 600 characters of another user's protected post.
 *
 * @package AI_Site_Connector_Tests
 */

namespace {
	if ( ! class_exists( 'WP_Post' ) ) {
		// Minimal stand-in for core's final WP_Post.
		class WP_Post {
			public $ID           = 0;
			public $post_parent  = 0;
			public $post_title   = '';
			public $post_excerpt = '';
			public $post_content = '';
			public $post_type    = 'post';
			public $post_password = '';
			public function __construct( $props = array() ) {
				foreach ( (array) $props as $k => $v ) {
					$this->$k = $v;
				}
			}
		}
	}
}

namespace AISiteConnector\Tests {

	use PHPUnit\Framework\TestCase;
	use WP_Mock;

	class ReviewAltContextPasswordTest extends TestCase {

		protected function setUp(): void {
			WP_Mock::setUp();
			require_once dirname( __DIR__, 2 ) . '/includes/class-media-audit.php';
		}

		protected function tearDown(): void {
			WP_Mock::tearDown();
		}

		public function test_alt_context_does_not_leak_password_protected_parent_text(): void {
			$secret = 'SECRET-MERGER-TERMS the board approved the acquisition price';
			$parent = new \WP_Post(
				array(
					'ID'            => 50,
					'post_type'     => 'post',
					'post_title'    => 'Protected',
					'post_password' => 'hunter2',
					'post_content'  => '<p>' . $secret . '</p><img class="wp-image-7" src="x.jpg"/><p>More SECRET-MERGER-TERMS after.</p>',
				)
			);
			$att    = new \WP_Post(
				array(
					'ID'          => 7,
					'post_parent' => 50,
					'post_type'   => 'attachment',
					'post_title'  => 'x',
				)
			);

			WP_Mock::userFunction( 'wp_get_attachment_url', array( 'return' => 'https://example.com/x.jpg' ) );
			WP_Mock::userFunction( 'wp_get_attachment_image_src', array( 'return' => false ) );
			WP_Mock::userFunction( 'get_post', array( 'return' => $parent ) );
			// Core: read_post on a *published* password-protected post is true for any reader.
			WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
			WP_Mock::userFunction( 'get_the_title', array( 'return' => 'Protected' ) );
			WP_Mock::userFunction( 'get_permalink', array( 'return' => 'https://example.com/protected/' ) );
			WP_Mock::userFunction( 'get_post_meta', array( 'return' => '2026/01/x.jpg' ) );
			WP_Mock::userFunction( 'post_password_required', array( 'return' => true ) );
			WP_Mock::userFunction( 'strip_shortcodes', array( 'return' => static function ( $s ) {
				return $s;
			} ) );
			WP_Mock::userFunction( 'wp_strip_all_tags', array( 'return' => static function ( $s ) {
				return strip_tags( $s );
			} ) );

			$ctx  = \AI_Site_Connector_Media_Audit::alt_context( $att );
			$json = json_encode( $ctx );
			$this->assertStringNotContainsString( 'SECRET-MERGER-TERMS', $json, 'password-protected parent text leaked via alt_context: ' . $json );
		}
	}
}
