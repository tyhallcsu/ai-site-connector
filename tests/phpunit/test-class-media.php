<?php
/**
 * Unit tests for AI_Site_Connector_Media::sideload() authorization.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MediaTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-media.php';
		WP_Mock::userFunction(
			'wp_parse_args',
			array(
				'return' => function ( $args, $defaults ) {
					return array_merge( $defaults, $args );
				},
			)
		);
		WP_Mock::userFunction(
			'esc_url_raw',
			array(
				'return' => function ( $u ) {
					return $u;
				},
			)
		);
		WP_Mock::userFunction( 'rest_authorization_required_code', array( 'return' => 403 ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_sideload_refuses_post_the_caller_cannot_edit_before_fetching(): void {
		// SEC-06: upload_files alone must not let an Author change the
		// featured / OG image of someone else's post.
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'args'   => array( 'edit_post', 42 ),
				'times'  => 1,
				'return' => false,
			)
		);
		WP_Mock::userFunction( 'wp_remote_request', array( 'times' => 0 ) );

		$res = \AI_Site_Connector_Media::sideload(
			array(
				'url'                => 'http://93.184.216.34/a.png',
				'post_id'            => 42,
				'set_featured_image' => true,
				'seo_social_image'   => true,
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_cannot_edit', $res->get_error_code() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
	}

	public function test_sideload_rejects_negative_post_id(): void {
		WP_Mock::userFunction( 'wp_remote_request', array( 'times' => 0 ) );
		$res = \AI_Site_Connector_Media::sideload(
			array(
				'url'     => 'http://93.184.216.34/a.png',
				'post_id' => -5,
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
	}

	public function test_sideload_without_post_id_does_not_check_edit_post(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'times' => 0 ) );
		// Internal URL short-circuits at the guard, before any WP media code.
		$res = \AI_Site_Connector_Media::sideload( array( 'url' => 'http://169.254.169.254/latest/' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_internal', $res->get_error_code() );
	}

	public function test_max_download_bytes_is_filterable(): void {
		WP_Mock::userFunction( 'wp_max_upload_size', array( 'return' => 2097152 ) );
		$this->assertSame( 2097152, \AI_Site_Connector_Media::max_download_bytes() );
		WP_Mock::onFilter( 'ai_site_connector_sideload_max_bytes' )->with( 2097152 )->reply( 1024 );
		$this->assertSame( 1024, \AI_Site_Connector_Media::max_download_bytes() );
	}
}
