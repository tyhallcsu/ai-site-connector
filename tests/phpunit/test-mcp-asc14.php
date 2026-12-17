<?php
/**
 * MCP lane asc14: attachment listing default status (R14API-01), Throwable
 * guard for every JSON-RPC method (R14API-02), -32600 for valid non-object
 * JSON (R14API-05) and unencodable resources/read content (R14API-06).
 * WordPress-backed behaviour is covered in tests/integration/test-mcp-asc14.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc14Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'rate-limiter' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed', 'completions' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param mixed $body Body (JSON-encoded unless a string).
	 * @return \WP_REST_Response
	 */
	private function send( $body ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( is_string( $body ) ? $body : json_encode( $body ) );
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	// --- R14API-01: attachments default to status inherit -----------------

	public function test_attachment_listing_defaults_to_inherit_not_publish(): void {
		foreach ( array( 'attachment', 'media' ) as $pt ) {
			$this->assertSame( 'inherit', \AI_Site_Connector_MCP_Server::list_query( array( 'post_type' => $pt ) )['status'], $pt . ' argument' );
			$this->assertSame( 'inherit', \AI_Site_Connector_MCP_Server::list_query( array(), $pt )['status'], $pt . ' resolved type' );
		}
		$this->assertSame( 'publish', \AI_Site_Connector_MCP_Server::list_query( array( 'post_type' => 'page' ) )['status'] );
		$this->assertSame( 'publish', \AI_Site_Connector_MCP_Server::list_query( array(), 'post' )['status'] );
		$this->assertSame( 'private', \AI_Site_Connector_MCP_Server::list_query( array( 'status' => 'private' ), 'attachment' )['status'], 'an explicit status wins' );
	}

	// --- R14API-05: valid JSON that is not a message ----------------------

	public function test_valid_non_object_json_is_invalid_request_not_parse_error(): void {
		foreach ( array( '5', '"x"', 'true', 'false', 'null', '1.5' ) as $body ) {
			$res  = $this->send( $body );
			$data = $res->get_data();
			$this->assertSame( 200, $res->get_status(), $body );
			$this->assertSame( -32600, $data['error']['code'], $body );
			$this->assertNull( $data['id'], $body );
		}
	}

	public function test_invalid_json_is_still_a_parse_error(): void {
		foreach ( array( '', '{', '{"jsonrpc":"2.0",}', 'nope', '[1,' ) as $body ) {
			$data = $this->send( $body )->get_data();
			$this->assertSame( -32700, $data['error']['code'], var_export( $body, true ) );
			$this->assertNull( $data['id'] );
		}
	}

	// --- R14API-06: unencodable resource content --------------------------

	public function test_unencodable_resource_is_an_audited_error_not_empty_text(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request' )->andReturn( new \WP_REST_Response( array( 'value' => INF ), 200 ) );
		$res  = $this->send( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/read', 'params' => array( 'uri' => 'wp://site/manifest' ) ) );
		$data = $res->get_data();
		$this->assertArrayNotHasKey( 'result', $data );
		$this->assertSame( -32603, $data['error']['code'] );
		$this->assertSame( 'ai_site_connector_result_not_encodable', $data['error']['data']['code'] );
		$this->assertStringContainsString( 'Inf and NaN', $data['error']['data']['reason'] );
		$this->assertSame( 'wp://site/manifest', $data['error']['data']['uri'] );
		$this->assertNotFalse( json_encode( $data ), 'the error reply itself encodes' );
		$this->assertSame( array( 'mcp_resource_error' ), array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ), 'audited as an error, not mcp_resource_read' );
	}

	// --- R14API-02: Throwable outside tools/call --------------------------

	/**
	 * @param array  $reply  JSON-RPC reply.
	 * @param string $action Expected audit action.
	 */
	private function assert_internal_failure( array $reply, $action ): void {
		$this->assertSame( -32603, $reply['error']['code'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $reply['error']['data']['error_id'] );
		$this->assertStringNotContainsString( 'synthetic', $reply['error']['message'], 'exception text never reaches the client' );
		$rows = \AI_Site_Connector_Audit_Log::$recorded;
		$this->assertCount( 1, $rows );
		$this->assertSame( $action, $rows[0][0] );
		$this->assertSame( \AI_Site_Connector_Audit_Log::STATUS_FAILURE, $rows[0][1]['status'] );
		$this->assertSame( $reply['error']['data']['error_id'], $rows[0][1]['meta']['error_id'] );
		$this->assertStringContainsString( 'synthetic', $rows[0][1]['meta']['detail'], 'detail kept in the local meta' );
		$this->assertStringNotContainsString( 'synthetic', $rows[0][1]['message'], 'not in the forwarded message' );
	}

	public function test_error_thrown_during_resource_read_is_a_json_rpc_error(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function () {
				throw new \TypeError( 'synthetic type error' );
			}
		);
		$data = $this->send( array( 'jsonrpc' => '2.0', 'id' => 'r', 'method' => 'resources/read', 'params' => array( 'uri' => 'wp://site/manifest' ) ) )->get_data();
		$this->assert_internal_failure( $data, 'mcp_resource_failed' );
		$this->assertSame( 'r', $data['id'] );
		$this->assertSame( 'wp://site/manifest', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['uri'] );
		$this->assertSame( 'TypeError', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['class'] );
	}

	public function test_error_thrown_during_completion_is_a_json_rpc_error(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'get_post_types' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'synthetic filter failure' );
			}
		);
		$data = $this->send(
			array(
				'jsonrpc' => '2.0',
				'id'      => 4,
				'method'  => 'completion/complete',
				'params'  => array(
					'ref'      => array(
						'type' => 'ref/prompt',
						'name' => 'fix_broken_links',
					),
					'argument' => array(
						'name'  => 'post_type',
						'value' => 'p',
					),
				),
			)
		)->get_data();
		$this->assert_internal_failure( $data, 'mcp_completion_failed' );
		$this->assertSame( 4, $data['id'] );
	}

	public function test_failure_actions_per_method(): void {
		$fail = new \ReflectionMethod( \AI_Site_Connector_MCP_Server::class, 'internal_failure' );
		if ( PHP_VERSION_ID < 80100 ) {
			$fail->setAccessible( true );
		}
		$cases = array(
			'prompts/get'    => 'mcp_prompt_failed',
			'tools/list'     => 'mcp_request_failed',
			'tools/call'     => 'mcp_tool_failed',
			'resources/read' => 'mcp_resource_failed',
		);
		foreach ( $cases as $method => $action ) {
			\AI_Site_Connector_Audit_Log::$recorded = array();
			$reply = $fail->invoke( null, 1, $method, array( 'name' => 'wp_health' ), new \Error( 'synthetic error' ) )->get_data();
			$this->assert_internal_failure( $reply, $action );
			$row = \AI_Site_Connector_Audit_Log::$recorded[0][1];
			$this->assertSame( $method, $row['meta']['method'] );
			if ( 'tools/call' === $method ) {
				$this->assertSame( 'wp_health', $row['tool'], 'tools/call keeps the tool name' );
			}
		}
	}

	public function test_errors_inside_a_batch_only_fail_their_own_element(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function () {
				throw new \Error( 'synthetic error' );
			}
		);
		$data = $this->send( '[{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{"uri":"wp://site/manifest"}},{"jsonrpc":"2.0","id":2,"method":"ping"}]' )->get_data();
		$this->assertCount( 2, $data );
		$this->assertSame( -32603, $data[0]['error']['code'] );
		$this->assertArrayHasKey( 'result', $data[1] );
	}
}
