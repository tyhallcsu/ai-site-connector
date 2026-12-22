<?php
/**
 * R18SEC-01: export_page_content and acf_fields refuse post types outside
 * the content inventory allowlist with the same 404 as an unknown id.
 * R18API-01: recent-changes rejects an unparseable since with a 400
 * instead of dropping the filter and echoing it back.
 *
 * Runs in separate processes: mocking get_field_objects() defines it,
 * which would make ACF look active to every later test.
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
class ExportR18Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'params', 'content-inventory', 'export', 'integrations' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/**
	 * Mock a post of $type with id 12 and a site where post and page are
	 * the inventory types (user_request has show_ui false in core).
	 */
	private static function mock_post( $type ) {
		WP_Mock::userFunction( 'get_post' )->andReturn(
			(object) array(
				'ID'         => 12,
				'post_type'  => $type,
				'post_title' => 'requester@example.com',
			)
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => 'post',
				'page' => 'page',
			)
		);
	}

	private static function assert_not_found( $res ) {
		self::assertInstanceOf( \WP_Error::class, $res );
		self::assertSame( 'rest_post_invalid_id', $res->get_error_code() );
		$data = $res->get_error_data();
		self::assertSame( 404, $data['status'] );
	}

	public function test_page_content_refuses_privacy_request_like_an_unknown_id(): void {
		self::mock_post( 'user_request' );
		// An editor can edit_post a user_request through map_meta_cap.
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		self::assert_not_found( \AI_Site_Connector_Export::page_content( 12 ) );
	}

	public function test_page_content_still_checks_edit_post_for_allowed_types(): void {
		self::mock_post( 'page' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
		$res = \AI_Site_Connector_Export::page_content( 12 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden', $res->get_error_code() );
	}

	public function test_acf_fields_refuses_privacy_request_like_an_unknown_id(): void {
		WP_Mock::userFunction( 'get_field_objects' )->andReturn( array() );
		self::mock_post( 'user_request' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		self::assert_not_found( \AI_Site_Connector_Integrations::acf_fields( 12 ) );
	}

	public function test_acf_fields_reads_allowed_types(): void {
		WP_Mock::userFunction( 'get_field_objects' )->andReturn( array() );
		self::mock_post( 'post' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		$res = \AI_Site_Connector_Integrations::acf_fields( 12 );
		$this->assertIsArray( $res );
		$this->assertSame( 12, $res['post_id'] );
	}

	public function test_recent_changes_rejects_unparseable_since(): void {
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => 'post',
				'page' => 'page',
			)
		);
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'sanitize_key' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_posts' )->never();
		$res = \AI_Site_Connector_Export::recent_changes( array( 'since' => 'not-a-date-xyz' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
		$data = $res->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertSame( 'since', $data['param'] );
	}
}
