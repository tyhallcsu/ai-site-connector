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
		require_once dirname( __DIR__, 2 ) . '/includes/class-content-batch.php';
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

	public function test_decode_base64_accepts_standard_data_uri_and_url_safe_unpadded(): void {
		$png = "\x89PNG\r\n\x1a\n" . str_repeat( "\xfb\xff\x00", 7 );
		$b64 = base64_encode( $png );
		$this->assertSame( $png, \AI_Site_Connector_Media::decode_base64( $b64, 1024 ) );
		$this->assertSame( $png, \AI_Site_Connector_Media::decode_base64( 'data:image/png;base64,' . chunk_split( $b64, 8, "\n" ), 1024 ) );
		$this->assertSame( $png, \AI_Site_Connector_Media::decode_base64( rtrim( strtr( $b64, '+/', '-_' ), '=' ), 1024 ) );
	}

	public function test_decode_base64_rejects_invalid_empty_and_oversized_data(): void {
		$bad = \AI_Site_Connector_Media::decode_base64( '%%% not base64 %%%', 1024 );
		$this->assertInstanceOf( \WP_Error::class, $bad );
		$this->assertSame( 400, $bad->get_error_data()['status'] );

		$empty = \AI_Site_Connector_Media::decode_base64( "data:image/png;base64,\n", 1024 );
		$this->assertInstanceOf( \WP_Error::class, $empty );
		$this->assertSame( 400, $empty->get_error_data()['status'] );

		// Refused from the encoded length, before decoding.
		$big = \AI_Site_Connector_Media::decode_base64( str_repeat( 'QUFB', 100 ), 30 );
		$this->assertInstanceOf( \WP_Error::class, $big );
		$this->assertSame( 'asc_upload_too_large', $big->get_error_code() );
		$this->assertSame( 413, $big->get_error_data()['status'] );

		// Decoded size just over the limit.
		$over = \AI_Site_Connector_Media::decode_base64( base64_encode( str_repeat( 'a', 31 ) ), 30 );
		$this->assertInstanceOf( \WP_Error::class, $over );
		$this->assertSame( 'asc_upload_too_large', $over->get_error_code() );
	}

	public function test_inline_upload_validates_filename_and_parent_before_decoding(): void {
		WP_Mock::userFunction( 'sanitize_file_name', array( 'return' => static function ( $n ) {
			return $n;
		} ) );
		WP_Mock::userFunction( 'wp_basename', array( 'return' => static function ( $n ) {
			return basename( $n );
		} ) );
		WP_Mock::userFunction( 'wp_tempnam', array( 'times' => 0 ) );
		$res = \AI_Site_Connector_Media::upload_inline( array( 'data' => 'QUFB', 'filename' => 'noextension' ) );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );

		WP_Mock::userFunction( 'current_user_can', array( 'args' => array( 'edit_post', 42 ), 'return' => false ) );
		$res = \AI_Site_Connector_Media::upload_inline( array( 'data' => 'QUFB', 'filename' => 'a.png', 'post_id' => 42 ) );
		$this->assertSame( 'rest_cannot_edit', $res->get_error_code() );
	}

	public function test_update_metadata_rejects_empty_and_oversized_batches(): void {
		WP_Mock::userFunction( 'rest_sanitize_boolean', array( 'return' => static function ( $v ) {
			return (bool) $v;
		} ) );
		$res = \AI_Site_Connector_Media::update_metadata( array( 'items' => array() ) );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
		$items = array_fill( 0, \AI_Site_Connector_Media::METADATA_MAX_ITEMS + 1, array( 'attachment_id' => 1, 'alt_text' => 'x' ) );
		$res   = \AI_Site_Connector_Media::update_metadata( array( 'items' => $items ) );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
	}
	/**
	 * Call the private plan_metadata_item() for one item.
	 *
	 * @param mixed $item Raw item.
	 * @return array
	 */
	private static function plan_metadata_item( $item ): array {
		$method = new \ReflectionMethod( \AI_Site_Connector_Media::class, 'plan_metadata_item' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, $item, array() );
	}

	public function test_metadata_items_refuse_a_non_whole_attachment_id_or_non_string_field_r44api01(): void {
		// R44API-01: is_numeric() let '1e3' target attachment 1000 and
		// '12.9' attachment 12, and any scalar field was cast, so
		// alt_text false became '' and cleared the alt text.
		WP_Mock::userFunction( 'get_post', array( 'times' => 0 ) );
		foreach ( array( '1e3', '12.9', ' 12', '12abc', '-4', '+7', 12.9, 1e3 + 0.5, true, array( 12 ), null ) as $id ) {
			$row = self::plan_metadata_item( array( 'attachment_id' => $id, 'alt_text' => 'x' ) );
			$this->assertSame( 'error', $row['status'], var_export( $id, true ) );
			$this->assertSame( 0, $row['attachment_id'], var_export( $id, true ) );
			$this->assertSame( 'attachment_id must be a positive integer.', $row['error']['message'], var_export( $id, true ) );
		}

		foreach ( array( false, true, 0, 12, 1.5, null ) as $value ) {
			foreach ( array( 'alt_text', 'title', 'caption', 'description' ) as $field ) {
				$label = $field . '=' . var_export( $value, true );
				$row   = self::plan_metadata_item( array( 'attachment_id' => 5, $field => $value ) );
				$this->assertSame( 'error', $row['status'], $label );
				$this->assertSame( 'rest_invalid_param', $row['error']['code'], $label );
				$this->assertSame( $field . ' must be a string.', $row['error']['message'], $label );
			}
		}
	}

	public function test_metadata_items_accept_an_int_digit_string_or_whole_float_id_r44api01(): void {
		// Valid ids and string fields pass the type checks and reach the
		// attachment lookup (here: not found).
		WP_Mock::userFunction( 'get_post', array( 'return' => null ) );
		foreach ( array( 1000, '1000', 1000.0 ) as $id ) {
			$row = self::plan_metadata_item( array( 'attachment_id' => $id, 'alt_text' => '' ) );
			$this->assertSame( 1000, $row['attachment_id'], var_export( $id, true ) );
			$this->assertSame( 'rest_not_found', $row['error']['code'], var_export( $id, true ) );
		}
	}
}
