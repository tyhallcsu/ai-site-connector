<?php
/**
 * Review proof (PR #232, D2): publishing a scheduled post with a batch.
 *
 * AI_Site_Connector_Content_Update::plan() publishes a 'future' post "now"
 * when status=publish comes without date_gmt, so the diff carries
 * date_gmt.after = gmdate( 'Y-m-d H:i:s' ) at call time. The batch hashes
 * each item's diff into the plan_token, and the real run re-validates
 * (re-plans) later, so the hash differs as soon as one second has passed
 * and every apply is refused with asc_plan_changed.
 *
 * The real plan() runs here; only the post lookup guard, the kses
 * "untouched column" probe and the write gate are stubbed.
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
class ReviewBatchPublishNowTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'redirects', 'content-update', 'content-batch' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	public function test_batch_publishing_a_scheduled_post_can_be_applied_after_review(): void {
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'rest_sanitize_boolean' )->andReturnUsing(
			static function ( $v ) {
				return (bool) $v;
			}
		);
		WP_Mock::userFunction( 'get_post_field' )->andReturn( '2026-12-01 00:00:00' );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'cap' => (object) array( 'publish_posts' => 'publish_posts' ) ) );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $v ) {
				return json_encode( $v );
			}
		);

		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		// WP_Post stub plus the publish date column (declared, not dynamic).
		require_once __DIR__ . '/fixtures/class-review-scheduled-post-stub.php';
		$post                    = new ReviewScheduledPost();
		$post->ID                = 4;
		$post->post_status       = 'future';
		$post->post_date_gmt     = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$post->post_modified_gmt = '2026-12-01 00:00:00';
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::target',
			static function () use ( $post ) {
				return $post;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::untouched_change',
			static function () {
				return '';
			}
		);
		// Stop at the write gate: only getting past the token check matters.
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) {
				// Dry runs need read_content (R22SEC-04); stop at write_content.
				return 'read_content' === $tool ? true : new \WP_Error( 'reached_write_gate', 'token accepted', array( 'status' => 403 ) );
			}
		);

		// "Publish these scheduled posts now".
		$items = array( array( 'post_id' => 4, 'changes' => array( 'status' => 'publish' ) ) );
		$dry   = \AI_Site_Connector_Content_Batch::run( array( 'items' => $items ) );
		$this->assertSame( 'dry_run', $dry['reason'], wp_json_encode( $dry ) );
		$this->assertNotSame( '', $dry['plan_token'] );
		$this->assertArrayHasKey( 'date_gmt', $dry['items'][0]['diff'] );

		// The agent (or a human) reviews the dry run before applying.
		sleep( 1 );

		$real = \AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
		$this->assertInstanceOf( \WP_Error::class, $real );
		$this->assertSame( 'reached_write_gate', $real->get_error_code(), 'plan_token of an unchanged post was rejected: ' . $real->get_error_code() );
	}
}

