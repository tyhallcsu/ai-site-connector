<?php
/**
 * Review proof (PR #202, D1): image_position() matches the attachment's file
 * stem as a bare prefix, so "2026/01/image" (image.png) also matches
 * "2026/01/image-1.png" — the name WordPress gives the next upload with the
 * same name (e.g. pasted images, all called image.png). When that sibling
 * image comes first in the post, alt_context returns the text around the
 * wrong image even though the right one carries wp-image-<id>.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewImagePositionStemTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-media-audit.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_image_position_does_not_match_a_sibling_file_with_the_same_stem_prefix(): void {
		$content = '<p>About the second screenshot.</p>'
			. '<!-- wp:image {"id":11} --><figure class="wp-block-image"><img src="https://example.com/wp-content/uploads/2026/01/image-1.png" class="wp-image-11"/></figure><!-- /wp:image -->'
			. '<p>About the first screenshot.</p>'
			. '<!-- wp:image {"id":10} --><figure class="wp-block-image"><img src="https://example.com/wp-content/uploads/2026/01/image.png" class="wp-image-10"/></figure><!-- /wp:image -->'
			. '<p>Outro.</p>';
		$pos = \AI_Site_Connector_Media_Audit::image_position( $content, 10, '2026/01/image.png' );
		$this->assertNotNull( $pos );
		$this->assertSame(
			strpos( $content, '<!-- wp:image {"id":10}' ),
			$pos[0],
			'image_position located attachment 10 at the image-1.png block: text before = ' . substr( $content, 0, $pos[0] )
		);
	}
}
