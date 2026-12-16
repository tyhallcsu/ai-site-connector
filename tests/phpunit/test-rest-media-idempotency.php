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
			return array( 'attachment_id' => 500 + $calls );
		};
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
		$again  = \AI_Site_Connector_REST_Media::run_idempotent( $req, 'rest:media_upload_inline', $params, $this->upload( $calls ) );
		$this->assertSame( 1, $calls, 'the upload ran twice' );
		$this->assertSame( $first, $again );
		$this->assertTrue( \AI_Site_Connector_Idempotency::last_replayed() );

		// The Idempotency-Key header is the same key.
		$header = $this->request( $params, array( 'Idempotency-Key' => 'TEST_FAKE_KEY-1' ) );
		$this->assertSame( $first, \AI_Site_Connector_REST_Media::run_idempotent( $header, 'rest:media_upload_inline', $params, $this->upload( $calls ) ) );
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
