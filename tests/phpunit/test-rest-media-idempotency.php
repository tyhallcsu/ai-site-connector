<?php
/**
 * R5API-10: the inline base64 upload (POST /media/upload, MCP
 * wp_upload_media_inline) takes the same idempotency_key as the sideload,
 * so a retried upload cannot create a duplicate attachment. Storage and
 * the MySQL named lock are faked.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Stub request plus get_param() (the shared stub has no parameters).
 */
class Media_Idem_Request extends \WP_REST_Request {
	public $params = array();
	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
}

/**
 * Minimal $wpdb: every GET_LOCK succeeds.
 */
class Media_Idem_Fake_WPDB {
	public $prefix = 'wp_';
	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args );
	}
	public function get_var( $sql ) {
		return '1';
	}
}

class RestMediaIdempotencyTest extends TestCase {

	/** @var array Fake transient store. */
	private $store = array();

	/** @var mixed Previous $wpdb. */
	private $prev_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$this->store     = array();
		$this->prev_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wpdb'] = new Media_Idem_Fake_WPDB();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			function ( $name ) {
				return isset( $this->store[ $name ] ) ? $this->store[ $name ] : false;
			}
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		WP_Mock::tearDown();
	}

	private function request( array $params, array $headers = array() ) {
		$req         = new Media_Idem_Request( 'POST', '/ai-site-connector/v1/media/upload' );
		$req->params = $params;
		foreach ( $headers as $k => $v ) {
			$req->set_header( $k, $v );
		}
		return $req;
	}

	private function upload( &$calls ) {
		return function () use ( &$calls ) {
			++$calls;
			return array(
				'attachment_id' => 500 + $calls,
				'url'           => 'https://example.test/uploads/TEST_FAKE_PRIVATE_NAME.png',
				'metadata'      => array( 'image_meta' => array( 'caption' => 'TEST_FAKE_EXIF_CAPTION' ) ),
			);
		};
	}

	/**
	 * WordPress reads used by the replay: attachment $id exists and the
	 * current user may or may not edit it.
	 */
	private function attachment_exists( $id, $can_edit ) {
		$post                 = new \stdClass();
		$post->ID             = $id;
		$post->post_type      = 'attachment';
		$post->post_mime_type = 'image/png';
		$post->post_parent    = 0;
		WP_Mock::userFunction( 'get_post' )->with( $id )->andReturn( $post );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_post', $id )->andReturn( $can_edit );
		WP_Mock::userFunction( 'wp_get_attachment_metadata' )->andReturn( array( 'width' => 1 ) );
		WP_Mock::userFunction( 'get_attached_file' )->andReturn( '/uploads/hero.png' );
		WP_Mock::userFunction( 'wp_get_attachment_url' )->andReturn( 'https://example.test/uploads/hero.png' );
		WP_Mock::userFunction( 'wp_basename' )->andReturnUsing( 'basename' );
	}

	/**
	 * R5SEC-17: a retry after the caller lost edit access to the attachment
	 * gets 403, and the stored entry never held the upload result.
	 */
	public function test_replay_after_access_loss_is_refused_and_nothing_raw_is_stored(): void {
		$calls  = 0;
		$params = array( 'data' => 'iVBORw0KGgo=', 'filename' => 'hero.png' );
		$req    = $this->request( array( 'idempotency_key' => 'TEST_FAKE_KEY-3' ) );
		\AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		$blob = serialize( $this->store );
		$this->assertStringNotContainsString( 'TEST_FAKE_PRIVATE_NAME', $blob );
		$this->assertStringNotContainsString( 'TEST_FAKE_EXIF_CAPTION', $blob );

		$this->attachment_exists( 501, false );
		$res = \AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		$this->assertSame( 1, $calls );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_idempotency_replay_forbidden', $res->code );
		$this->assertSame( 403, $res->data['status'] );
	}

	public function test_replay_reports_a_featured_image_that_is_not_set(): void {
		$this->attachment_exists( 501, true );
		WP_Mock::userFunction( 'get_post_thumbnail_id' )->with( 8 )->andReturn( 0 );
		$res = \AI_Site_Connector_REST_Media::replay_attachment( array( 'id' => 501 ), array( 'post_id' => 8, 'set_featured_image' => true ) );
		$this->assertSame( array( 'Attachment 501 is not the featured image of post 8.' ), $res['warnings'] );
		$this->assertSame( array(), \AI_Site_Connector_REST_Media::replay_attachment( array( 'id' => 501 ) )['warnings'] );
	}

	public function test_replay_of_a_deleted_attachment_is_404(): void {
		WP_Mock::userFunction( 'get_post' )->with( 9 )->andReturn( null );
		$res = \AI_Site_Connector_REST_Media::replay_attachment( array( 'id' => 9 ) );
		$this->assertSame( 'asc_idempotency_replay_missing', $res->code );
		$this->assertSame( 404, $res->data['status'] );
	}

	public function test_inline_upload_schemas_accept_an_idempotency_key(): void {
		$entry = null;
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( 'upload_media_inline' === $tool['name'] ) {
				$entry = $tool;
			}
		}
		$this->assertNotNull( $entry, 'upload_media_inline is in the catalog' );
		// The MCP tool forwards only inputSchema properties to the route.
		$this->assertArrayHasKey( 'idempotency_key', $entry['input_schema']['properties'] );
		$this->assertSame( \AI_Site_Connector_Idempotency::MAX_KEY_LENGTH, $entry['input_schema']['properties']['idempotency_key']['maxLength'] );
		$this->assertStringContainsString( 'idempotency_key', $entry['mcp']['description'] );
	}

	public function test_retried_inline_upload_replays_the_first_attachment(): void {
		$calls  = 0;
		$params = array(
			'data'     => 'iVBORw0KGgo=',
			'filename' => 'hero.png',
		);
		$req    = $this->request( $params + array( 'idempotency_key' => 'TEST_FAKE_KEY-1' ) );
		$first  = \AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		$this->assertFalse( \AI_Site_Connector_Idempotency::last_replayed() );
		$this->attachment_exists( 501, true );
		$again  = \AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		$this->assertSame( 1, $calls, 'the upload ran twice' );
		$this->assertSame( 501, $again['attachment_id'] );
		$this->assertSame( 'https://example.test/uploads/hero.png', $again['url'] );
		$this->assertSame( 'hero.png', $again['filename'] );
		$this->assertTrue( \AI_Site_Connector_Idempotency::last_replayed() );

		// The Idempotency-Key header is the same key.
		$header = $this->request( $params, array( 'Idempotency-Key' => 'TEST_FAKE_KEY-1' ) );
		$this->assertSame( $again, \AI_Site_Connector_REST_Media::run_idempotent( $header, 'rest:media_upload_inline', $params, $this->upload( $calls ) ) );
		$this->assertSame( 1, $calls );
	}

	public function test_same_key_with_other_bytes_is_refused_and_bytes_are_not_stored(): void {
		$calls  = 0;
		$params = array(
			'data'     => base64_encode( str_repeat( 'A', 4096 ) ),
			'filename' => 'hero.png',
		);
		$req    = $this->request( array( 'idempotency_key' => 'TEST_FAKE_KEY-2' ) );
		\AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );

		$other = array_merge( $params, array( 'data' => base64_encode( str_repeat( 'B', 4096 ) ) ) );
		$res   = \AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $other, $this->upload( $calls ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_idempotency_key_reused', $res->code );
		$this->assertSame( 1, $calls );
		// The stored entry holds a fingerprint and the result, never the file.
		$this->assertStringNotContainsString( $params['data'], serialize( $this->store ) );
	}

	public function test_without_a_key_every_upload_runs(): void {
		$calls  = 0;
		$params = array( 'data' => 'iVBORw0KGgo=', 'filename' => 'hero.png' );
		$req    = $this->request( $params );
		\AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		\AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		$this->assertSame( 2, $calls );
		$this->assertSame( array(), $this->store );
	}
}
