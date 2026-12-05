<?php
/**
 * MCP protocol conformance (API-37): notifications, version negotiation,
 * JSON-RPC error codes, argument validation and tool metadata. Runs the
 * transport without WordPress; tool behaviour that needs WordPress is
 * covered in tests/integration/test-mcp-protocol.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPServerTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param array|string $message JSON-RPC message (encoded unless a string).
	 * @param array        $headers Request headers.
	 * @return \WP_REST_Response
	 */
	private function send( $message, array $headers = array() ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( is_string( $message ) ? $message : json_encode( $message ) );
		foreach ( $headers as $k => $v ) {
			$req->set_header( $k, $v );
		}
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	private function request( $method, $params = array(), array $headers = array() ) {
		return $this->send(
			array(
				'jsonrpc' => '2.0',
				'id'      => 7,
				'method'  => $method,
				'params'  => (object) $params,
			),
			$headers
		);
	}

	public function test_initialized_notification_gets_202_and_no_body(): void {
		$res = $this->send( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
		$this->assertSame( 202, $res->get_status() );
		$this->assertNull( $res->get_data() );
	}

	public function test_any_notification_even_unknown_or_tool_call_is_not_answered(): void {
		foreach ( array( 'notifications/cancelled', 'notifications/whatever', 'tools/call' ) as $method ) {
			$res = $this->send( array( 'jsonrpc' => '2.0', 'method' => $method, 'params' => array( 'name' => 'wp_health' ) ) );
			$this->assertSame( 202, $res->get_status(), $method );
			$this->assertNull( $res->get_data(), $method );
		}
	}

	public function test_client_response_is_accepted_without_body(): void {
		$res = $this->send( array( 'jsonrpc' => '2.0', 'id' => 'srv-1', 'result' => array() ) );
		$this->assertSame( 202, $res->get_status() );
		$this->assertNull( $res->get_data() );
	}

	public function test_explicit_null_id_is_a_request_not_a_notification(): void {
		$res = $this->send( array( 'jsonrpc' => '2.0', 'id' => null, 'method' => 'ping' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayHasKey( 'result', $res->get_data() );
	}

	public function test_serve_accepted_suppresses_the_null_body_only_for_mcp_202(): void {
		$mcp   = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$other = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$this->assertTrue( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( null, 202 ), $mcp ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( null, 202 ), $other ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( array( 'x' => 1 ), 200 ), $mcp ) );
	}

	public function test_parse_error_and_invalid_request_codes(): void {
		$parse = $this->send( '{not json' )->get_data();
		$this->assertSame( -32700, $parse['error']['code'] );
		$this->assertNull( $parse['id'] );

		$invalid = $this->send( array( 'jsonrpc' => '1.0', 'id' => 3, 'method' => 'ping' ) )->get_data();
		$this->assertSame( -32600, $invalid['error']['code'] );
		$this->assertSame( 3, $invalid['id'] );

		$no_method = $this->send( array( 'jsonrpc' => '2.0', 'id' => 4 ) )->get_data();
		$this->assertSame( -32600, $no_method['error']['code'] );
	}

	public function test_unknown_method_is_32601(): void {
		$res = $this->request( 'resources/list' )->get_data();
		$this->assertSame( -32601, $res['error']['code'] );
		$this->assertSame( 7, $res['id'] );
	}

	/**
	 * @dataProvider supported_versions
	 */
	public function test_initialize_echoes_supported_versions( $version ): void {
		$res = $this->request( 'initialize', array( 'protocolVersion' => $version, 'capabilities' => (object) array(), 'clientInfo' => array( 'name' => 'test', 'version' => '1' ) ) )->get_data();
		$this->assertSame( $version, $res['result']['protocolVersion'] );
		$this->assertSame( 'ai-site-connector', $res['result']['serverInfo']['name'] );
	}

	public function supported_versions(): array {
		return array( array( '2025-11-25' ), array( '2025-06-18' ), array( '2025-03-26' ), array( '2024-11-05' ) );
	}

	public function test_initialize_with_unknown_or_missing_version_offers_the_newest(): void {
		$newest = \AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS[0];
		$res    = $this->request( 'initialize', array( 'protocolVersion' => '1999-01-01' ) )->get_data();
		$this->assertSame( $newest, $res['result']['protocolVersion'] );
		$res = $this->request( 'initialize' )->get_data();
		$this->assertSame( $newest, $res['result']['protocolVersion'] );
	}

	public function test_protocol_version_header(): void {
		$ok = $this->request( 'ping', array(), array( 'MCP-Protocol-Version' => '2025-03-26' ) );
		$this->assertSame( 200, $ok->get_status() );

		$bad = $this->request( 'ping', array(), array( 'MCP-Protocol-Version' => '1999-01-01' ) );
		$this->assertSame( 400, $bad->get_status() );
		$data = $bad->get_data();
		$this->assertSame( -32600, $data['error']['code'] );
		$this->assertContains( '2025-06-18', $data['error']['data']['supported'] );

		// The header is not checked on initialize: the version is negotiated there.
		$init = $this->request( 'initialize', array( 'protocolVersion' => '2025-06-18' ), array( 'MCP-Protocol-Version' => '1999-01-01' ) );
		$this->assertSame( 200, $init->get_status() );
	}
}
