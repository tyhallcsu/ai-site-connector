<?php
/**
 * MCP lane asc9: JSON-RPC batches for the protocol revisions that allow
 * them (R5API-09), the full inputSchema subset in the argument validator
 * (R5API-16) and no caller-chosen audit targets on refused calls
 * (R5SEC-10). WordPress-backed behaviour is covered in
 * tests/integration/test-mcp-asc9.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc9Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param mixed $body    Body (JSON-encoded unless a string).
	 * @param array $headers Request headers.
	 * @return \WP_REST_Response
	 */
	private function send( $body, array $headers = array() ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( is_string( $body ) ? $body : json_encode( $body ) );
		foreach ( $headers as $k => $v ) {
			$req->set_header( $k, $v );
		}
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	private function ping( $id ): array {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => 'ping' );
	}

	// --- R5API-09: batches ------------------------------------------------

	public function test_batch_answers_each_request_and_skips_notifications(): void {
		$res = $this->send(
			array(
				$this->ping( 1 ),
				array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ),
				array( 'jsonrpc' => '2.0', 'id' => 'b', 'method' => 'no/such' ),
				$this->ping( 3 ),
			),
			array( 'MCP-Protocol-Version' => '2025-03-26' )
		);
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( array( 1, 'b', 3 ), array_column( $data, 'id' ) );
		$this->assertArrayHasKey( 'result', $data[0] );
		$this->assertSame( -32601, $data[1]['error']['code'] );
	}

	public function test_batch_is_allowed_for_2024_11_05_and_without_a_header(): void {
		foreach ( array( array( 'MCP-Protocol-Version' => '2024-11-05' ), array() ) as $headers ) {
			$data = $this->send( array( $this->ping( 1 ) ), $headers )->get_data();
			$this->assertSame( 1, $data[0]['id'] );
			$this->assertArrayHasKey( 'result', $data[0] );
		}
	}

	public function test_batch_of_only_notifications_gets_202(): void {
		$res = $this->send( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) ) );
		$this->assertSame( 202, $res->get_status() );
		$this->assertNull( $res->get_data() );
	}

	public function test_batch_is_rejected_for_protocol_versions_without_batching(): void {
		foreach ( array( '2025-06-18', '2025-11-25' ) as $version ) {
			$res  = $this->send( array( $this->ping( 1 ) ), array( 'MCP-Protocol-Version' => $version ) );
			$data = $res->get_data();
			$this->assertSame( 200, $res->get_status(), $version );
			$this->assertSame( -32600, $data['error']['code'], $version );
			$this->assertNull( $data['id'], $version );
		}
		$bad = $this->send( array( $this->ping( 1 ) ), array( 'MCP-Protocol-Version' => '1999-01-01' ) );
		$this->assertSame( 400, $bad->get_status() );
	}

	public function test_empty_oversized_and_malformed_batches(): void {
		$empty = $this->send( '[]' )->get_data();
		$this->assertSame( -32600, $empty['error']['code'] );
		$this->assertNull( $empty['id'] );

		$big = array();
		for ( $i = 0; $i <= \AI_Site_Connector_MCP_Server::MAX_BATCH; $i++ ) {
			$big[] = $this->ping( $i );
		}
		$over = $this->send( $big )->get_data();
		$this->assertSame( -32600, $over['error']['code'] );
		$this->assertSame( \AI_Site_Connector_MCP_Server::MAX_BATCH, $over['error']['data']['max_batch'] );

		$junk = $this->send( '[1, "x", [2]]' )->get_data();
		$this->assertCount( 3, $junk );
		foreach ( $junk as $entry ) {
			$this->assertSame( -32600, $entry['error']['code'] );
			$this->assertNull( $entry['id'] );
		}

		// An empty object is still a single (invalid) message, not a batch.
		$obj = $this->send( '{}' )->get_data();
		$this->assertSame( -32600, $obj['error']['code'] );
		$this->assertArrayNotHasKey( 0, $obj );
	}

	public function test_initialize_may_not_be_batched(): void {
		$data = $this->send( array( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'initialize', 'params' => array( 'protocolVersion' => '2025-03-26' ) ), $this->ping( 6 ) ) )->get_data();
		$this->assertSame( 5, $data[0]['id'] );
		$this->assertSame( -32600, $data[0]['error']['code'] );
		$this->assertArrayHasKey( 'result', $data[1] );
	}

	public function test_rejected_batch_messages_do_not_record_the_tools_list(): void {
		$store = array();
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'allcaps' => array( 'edit_posts' => true ) ) );
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			static function ( $key ) use ( &$store ) {
				return isset( $store[ $key ] ) ? $store[ $key ] : false;
			}
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			static function ( $key, $value ) use ( &$store ) {
				$store[ $key ] = $value;
				return true;
			}
		);
		$this->send(
			array(
				array( 'jsonrpc' => '1.0', 'id' => 1, 'method' => 'tools/list' ),
				array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize' ),
			)
		);
		$this->assertSame( array(), $store, 'no list fingerprint recorded' );
		$this->send( array( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list' ) ) );
		$this->assertCount( 1, $store, 'a valid batched tools/list records it' );
	}

	public function test_each_batched_tool_call_is_audited(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		$call = static function ( $id ) {
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => array( 'name' => 'wp_get_post', 'arguments' => array( 'id' => 'nope' ) ) );
		};
		$data = $this->send( array( $call( 1 ), $call( 2 ) ) )->get_data();
		$this->assertTrue( $data[0]['result']['isError'] );
		$this->assertTrue( $data[1]['result']['isError'] );
		$this->assertCount( 2, \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_request_weight_counts_batch_messages(): void {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( json_encode( $this->ping( 1 ) ) );
		$this->assertSame( 1, \AI_Site_Connector_MCP_Server::request_weight( $req ) );
		$req->set_body( json_encode( array( $this->ping( 1 ), $this->ping( 2 ), $this->ping( 3 ) ) ) );
		$this->assertSame( 3, \AI_Site_Connector_MCP_Server::request_weight( $req ) );
		$req->set_body( json_encode( array_fill( 0, 500, $this->ping( 1 ) ) ) );
		$this->assertSame( \AI_Site_Connector_MCP_Server::MAX_BATCH, \AI_Site_Connector_MCP_Server::request_weight( $req ) );
		$req->set_body( '[not json' );
		$this->assertSame( 1, \AI_Site_Connector_MCP_Server::request_weight( $req ) );
	}

	// --- R5API-16: validator ---------------------------------------------

	private function validate( array $props, array $args, array $required = array() ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => $props,
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		return \AI_Site_Connector_MCP_Server::validate_arguments( $schema, $args );
	}

	public function test_string_length_and_pattern_are_enforced(): void {
		$props = array(
			'key'    => array( 'type' => 'string', 'maxLength' => 5 ),
			'search' => array( 'type' => 'string', 'minLength' => 3 ),
			'token'  => array( 'type' => 'string', 'pattern' => '^[0-9]{4}-[a-z]+$' ),
		);
		$this->assertSame( array(), $this->validate( $props, array( 'key' => 'abcde', 'search' => 'abc', 'token' => '2026-ok' ) ) );
		$this->assertSame( array( 'key must be at most 5 characters long' ), $this->validate( $props, array( 'key' => 'abcdef' ) ) );
		$this->assertSame( array( 'search must be at least 3 characters long' ), $this->validate( $props, array( 'search' => 'ab' ) ) );
		$this->assertSame( array( 'token does not match pattern ^[0-9]{4}-[a-z]+$' ), $this->validate( $props, array( 'token' => 'x2026-ok' ) ) );
		// Characters, not bytes.
		$this->assertSame( array(), $this->validate( $props, array( 'key' => 'ééééé' ) ) );
		// A # in the pattern is literal, not the delimiter.
		$this->assertSame( array(), $this->validate( array( 'h' => array( 'type' => 'string', 'pattern' => '^#[0-9a-f]{3}$' ) ), array( 'h' => '#fff' ) ) );
		// A pattern that does not compile is left to the REST route.
		$this->assertSame( array(), $this->validate( array( 'b' => array( 'type' => 'string', 'pattern' => '([' ) ), array( 'b' => 'x' ) ) );
	}

	public function test_min_items_and_nested_object_shape_are_enforced(): void {
		$schema = \AI_Site_Connector_MCP_Server::tool_definitions()['wp_batch_update_content']['input_schema'];
		$v      = static function ( array $args ) use ( $schema ) {
			return \AI_Site_Connector_MCP_Server::validate_arguments( $schema, $args );
		};
		$this->assertSame( array(), $v( array( 'items' => array( array( 'post_id' => 3, 'changes' => array( 'title' => 'x' ) ) ) ) ) );
		$this->assertSame( array( 'items must have at least 1 items' ), $v( array( 'items' => array() ) ) );
		$this->assertSame( array( 'items[0].changes is required' ), $v( array( 'items' => array( array( 'post_id' => 3 ) ) ) ) );
		$this->assertSame( array( 'items[1].post_id must be >= 1' ), $v( array( 'items' => array( array( 'post_id' => 3, 'changes' => array() ), array( 'post_id' => 0, 'changes' => array() ) ) ) ) );
		$this->assertSame( array( 'items[0].changes must be an object' ), $v( array( 'items' => array( array( 'post_id' => 3, 'changes' => array( 'a', 'b' ) ) ) ) ) );
	}

	public function test_nested_objects_honour_additional_properties_and_ignore_boolean_required(): void {
		$props = array(
			'opts' => array(
				'type'                 => 'object',
				'required'             => true,
				'additionalProperties' => false,
				'properties'           => array( 'a' => array( 'type' => 'integer' ) ),
			),
		);
		$this->assertSame( array(), $this->validate( $props, array( 'opts' => array( 'a' => 1 ) ) ) );
		$this->assertSame( array( 'opts.b is not a known argument' ), $this->validate( $props, array( 'opts' => array( 'b' => 1 ) ) ) );
	}

	public function test_idempotency_key_max_length_is_enforced_on_create_post(): void {
		$schema = \AI_Site_Connector_MCP_Server::tool_definitions()['wp_create_post']['input_schema'];
		$errors = \AI_Site_Connector_MCP_Server::validate_arguments(
			$schema,
			array(
				'title'           => 't',
				'content'         => 'c',
				'idempotency_key' => str_repeat( 'k', \AI_Site_Connector_Idempotency::MAX_KEY_LENGTH + 1 ),
			)
		);
		$this->assertSame( array( 'idempotency_key must be at most ' . \AI_Site_Connector_Idempotency::MAX_KEY_LENGTH . ' characters long' ), $errors );
	}

	// --- R5SEC-10: audit targets ------------------------------------------

	public function test_refused_and_failed_calls_record_no_target(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'allcaps' => array( 'edit_posts' => true ) ) );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
		$res = $this->send(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => 'wp_update_post',
					'arguments' => array( 'id' => 4242, 'title' => 'x' ),
				),
			)
		)->get_data();
		$this->assertArrayHasKey( 'result', $res, (string) wp_json_encode( \AI_Site_Connector_Audit_Log::$recorded ) );
		$this->assertTrue( $res['result']['isError'] );
		$this->assertSame( 403, $res['result']['structuredContent']['status'] );

		// A validation failure is answered before any access check, too.
		$this->send(
			array(
				'jsonrpc' => '2.0',
				'id'      => 2,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => 'wp_get_post',
					'arguments' => array( 'id' => 4242, 'fields' => 'nope' ),
				),
			)
		);

		$rows = array_values(
			array_filter(
				\AI_Site_Connector_Audit_Log::$recorded,
				static function ( $row ) {
					return 0 === strpos( $row[0], 'mcp_' );
				}
			)
		);
		$this->assertSame( array( 'mcp_tool_denied', 'mcp_tool_error' ), array_column( $rows, 0 ) );
		foreach ( $rows as $row ) {
			$this->assertArrayNotHasKey( 'target_type', $row[1], $row[0] );
			$this->assertArrayNotHasKey( 'target_id', $row[1], $row[0] );
			$this->assertSame( 4242, $row[1]['meta']['requested_id'], $row[0] );
		}
	}
}
