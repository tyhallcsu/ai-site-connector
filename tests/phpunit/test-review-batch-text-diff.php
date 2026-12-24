<?php
/**
 * Review proof (PR #232): a batch dry run with text_diff=true hashes the
 * diff including content.text_diff into the plan_token, but the real run
 * re-validates with text_diff=false, so the hash never matches and every
 * apply of a content-changing batch reviewed with text_diff is refused
 * with asc_plan_changed.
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
class ReviewBatchTextDiffTest extends TestCase {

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

	public function test_text_diff_dry_run_token_is_accepted_by_the_real_run(): void {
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
		WP_Mock::userFunction( 'get_post_field' )->andReturn( '2030-01-01 00:00:00' );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $v ) {
				return json_encode( $v );
			}
		);

		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		$post                    = new \WP_Post();
		$post->ID                = 4;
		$post->post_modified_gmt = '2030-01-01 00:00:00';
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::target',
			static function () use ( $post ) {
				return $post;
			}
		);
		// Real plan() needs WordPress; stand in with a content change plan.
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::plan',
			static function () {
				return array(
					'content' => array(
						'before_raw' => "<p>Old</p>",
						'after_raw'  => "<p>New</p>",
					),
				);
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::summary',
			static function ( $v ) {
				return array( 'length' => strlen( (string) $v ), 'sha256' => hash( 'sha256', (string) $v ) );
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::unified_diff',
			static function () {
				return array( 'format' => 'unified', 'text' => "-<p>Old</p>\n+<p>New</p>", 'truncated' => false, 'omitted' => null );
			}
		);
		// Stop at the write gate: we only need to get past the token check.
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) {
				// Dry runs need read_content (R22SEC-04); stop at write_content.
				return 'read_content' === $tool ? true : new \WP_Error( 'reached_write_gate', 'token accepted', array( 'status' => 403 ) );
			}
		);

		$items = array( array( 'post_id' => 4, 'changes' => array( 'content' => '<p>New</p>' ) ) );
		$dry   = \AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'text_diff' => true ) );
		$this->assertSame( 'dry_run', $dry['reason'] );
		$this->assertNotSame( '', $dry['plan_token'] );
		$this->assertArrayHasKey( 'text_diff', $dry['items'][0]['diff']['content'] );

		$real = \AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
		$this->assertInstanceOf( \WP_Error::class, $real );
		$this->assertSame( 'reached_write_gate', $real->get_error_code(), 'plan_token from a text_diff dry run was rejected: ' . $real->get_error_code() );
	}
}
