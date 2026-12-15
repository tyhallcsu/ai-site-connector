<?php
/**
 * Request correlation ID (R5UX-10): one ID per REST/MCP request, sent as
 * X-Request-Id and added to plugin error data.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class RequestIdTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\AI_Site_Connector_Request_Id::reset();
		unset( $_SERVER['HTTP_X_REQUEST_ID'] );
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Request_Id::reset();
		unset( $_SERVER['HTTP_X_REQUEST_ID'] );
		parent::tearDown();
	}

	public function test_incoming_id_shape(): void {
		foreach ( array( 'abcd1234', 'trace-0001.span:2_x', str_repeat( 'a', 64 ) ) as $ok ) {
			$this->assertTrue( \AI_Site_Connector_Request_Id::is_valid( $ok ), $ok );
		}
		foreach ( array( '', 'short', str_repeat( 'a', 65 ), '-leading-dash', "abc\r\nSet-Cookie: x=1", 'has space x', '=cmd|calc!A1', null, 12345678 ) as $bad ) {
			$this->assertFalse( \AI_Site_Connector_Request_Id::is_valid( $bad ), (string) wp_json_encode( $bad ) );
		}
	}

	public function test_start_reuses_a_valid_incoming_id_and_is_idempotent(): void {
		$this->assertSame( '', \AI_Site_Connector_Request_Id::get() );
		$this->assertSame( 'agent-trace-0001', \AI_Site_Connector_Request_Id::start( 'agent-trace-0001' ) );
		$this->assertSame( 'agent-trace-0001', \AI_Site_Connector_Request_Id::start( 'other-trace-0002' ) );
		$this->assertSame( 'agent-trace-0001', \AI_Site_Connector_Request_Id::get() );
	}

	public function test_start_generates_an_id_for_a_malformed_incoming_value(): void {
		$id = \AI_Site_Connector_Request_Id::start( "evil\r\nX-Injected: 1" );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $id );
		\AI_Site_Connector_Request_Id::reset();
		$this->assertNotSame( $id, \AI_Site_Connector_Request_Id::start() );
	}

	public function test_start_reads_the_server_header_when_no_request_is_given(): void {
		\WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		$_SERVER['HTTP_X_REQUEST_ID'] = ' proxy-trace-123 ';
		$this->assertSame( 'proxy-trace-123', \AI_Site_Connector_Request_Id::start() );
	}

	public function test_audit_rows_outside_rest_carry_no_id_unless_started(): void {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$this->markTestSkipped( 'REST_REQUEST is defined in this process.' );
		}
		$this->assertSame( '', \AI_Site_Connector_Request_Id::for_audit() );
		\AI_Site_Connector_Request_Id::start( 'cli-trace-0001' );
		$this->assertSame( 'cli-trace-0001', \AI_Site_Connector_Request_Id::for_audit() );
	}

	public function test_post_dispatch_sends_header_and_adds_request_id_to_plugin_errors(): void {
		$request = new \WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/site-info' );
		$request->set_header( 'X-Request-Id', 'agent-trace-0042' );
		$error    = array(
			'code'    => 'asc_invalid_param',
			'message' => 'Synthetic',
			'data'    => array( 'status' => 400 ),
		);
		$response = new \WP_REST_Response( $error, 400 );

		$out = \AI_Site_Connector_Request_Id::on_post_dispatch( $response, null, $request );

		$headers = $out->get_headers();
		$this->assertSame( 'agent-trace-0042', $headers['X-Request-Id'] );
		$data = $out->get_data();
		$this->assertSame( 'agent-trace-0042', $data['data']['request_id'] );
		$this->assertSame( 400, $data['data']['status'] );
	}

	public function test_post_dispatch_leaves_success_and_core_bodies_alone(): void {
		$ok  = new \WP_REST_Response( array( 'ok' => true ), 200 );
		$out = \AI_Site_Connector_Request_Id::on_post_dispatch( $ok, null, new \WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/site-info' ) );
		$this->assertSame( array( 'ok' => true ), $out->get_data() );
		$this->assertArrayHasKey( 'X-Request-Id', $out->get_headers() );

		$core_error = array(
			'code' => 'rest_forbidden',
			'data' => array( 'status' => 403 ),
		);
		$core       = new \WP_REST_Response( $core_error, 403 );
		$out        = \AI_Site_Connector_Request_Id::on_post_dispatch( $core, null, new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( $core_error, $out->get_data() );
		$this->assertSame( \AI_Site_Connector_Request_Id::get(), $out->get_headers()['X-Request-Id'] );

		$opaque = new \WP_REST_Response( array( 'code' => 'x', 'data' => 'opaque' ), 500 );
		$out    = \AI_Site_Connector_Request_Id::on_post_dispatch( $opaque, null, new \WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/x' ) );
		$this->assertSame( array( 'code' => 'x', 'data' => 'opaque' ), $out->get_data() );
	}

	public function test_pre_dispatch_starts_from_the_request_header(): void {
		$request = new \WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		$request->set_header( 'X-Request-Id', 'mcp-trace-0007' );
		$this->assertNull( \AI_Site_Connector_Request_Id::on_pre_dispatch( null, null, $request ) );
		$this->assertSame( 'mcp-trace-0007', \AI_Site_Connector_Request_Id::get() );
	}

	public function test_header_is_exposed_to_cors_clients(): void {
		$this->assertSame( array( 'X-WP-Total', 'X-Request-Id' ), \AI_Site_Connector_Request_Id::expose_header( array( 'X-WP-Total', 'X-Request-Id' ) ) );
		$this->assertSame( array( 'X-WP-Total', 'X-Request-Id' ), \AI_Site_Connector_Request_Id::expose_header( array( 'X-WP-Total' ) ) );
	}
}
