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
		// tools/list is built from the REST tools catalog (API-09).
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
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

	public function test_explicit_null_id_is_an_invalid_request_not_a_notification(): void {
		// MCP request ids are strings or integers, never null (R5API-28).
		$res = $this->send( array( 'jsonrpc' => '2.0', 'id' => null, 'method' => 'ping' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( -32600, $res->get_data()['error']['code'] );
		$this->assertNull( $res->get_data()['id'] );
	}

	public function test_serve_accepted_suppresses_the_null_body_only_for_mcp_202(): void {
		$mcp   = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$other = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$this->assertTrue( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( null, 202 ), $mcp ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( null, 202 ), $other ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( array( 'x' => 1 ), 200 ), $mcp ) );
		$upper = new \WP_REST_Request( 'POST', '/AI-Site-Connector/v1/MCP/' );
		$this->assertTrue( \AI_Site_Connector_MCP_Server::serve_accepted( false, new \WP_REST_Response( null, 202 ), $upper ) );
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
		$res = $this->request( 'sampling/createMessage' )->get_data();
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

	private function tools(): array {
		$tools = array();
		foreach ( $this->request( 'tools/list' )->get_data()['result']['tools'] as $tool ) {
			$tools[ $tool['name'] ] = $tool;
		}
		return $tools;
	}

	private function errors( $tool, array $args ): array {
		return \AI_Site_Connector_MCP_Server::validate_arguments( $this->tools()[ $tool ]['inputSchema'], $args );
	}

	public function test_jsonrpc_errors_carry_the_request_id_once_started(): void {
		\AI_Site_Connector_Request_Id::reset();
		try {
			$before = $this->request( 'sampling/createMessage' )->get_data();
			$this->assertArrayNotHasKey( 'data', $before['error'], 'no id outside a request' );

			\AI_Site_Connector_Request_Id::start( 'mcp-trace-0099' );
			$res = $this->request( 'sampling/createMessage' )->get_data();
			$this->assertSame( -32601, $res['error']['code'] );
			$this->assertSame( 'mcp-trace-0099', $res['error']['data']['request_id'] );
		} finally {
			\AI_Site_Connector_Request_Id::reset();
		}
	}

	public function test_unknown_tool_is_invalid_params_not_internal_error(): void {
		$res = $this->request( 'tools/call', array( 'name' => 'wp_no_such_tool', 'arguments' => (object) array() ) )->get_data();
		$this->assertSame( -32602, $res['error']['code'] );
		$this->assertStringContainsString( 'wp_no_such_tool', $res['error']['message'] );

		$missing = $this->request( 'tools/call', array( 'arguments' => (object) array() ) )->get_data();
		$this->assertSame( -32602, $missing['error']['code'] );
	}

	public function test_validation_rejects_wrong_types_that_used_to_be_cast(): void {
		// (int) array(5) is 1: the old code acted on post 1.
		$this->assertNotEmpty( $this->errors( 'wp_get_post', array( 'id' => array( 5 ) ) ) );
		// (string) array() is "Array": the old code created a post titled "Array".
		$this->assertNotEmpty( $this->errors( 'wp_create_post', array( 'title' => array( 'x' ), 'content' => 'body' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_update_post', array( 'id' => 'five' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_update_post', array( 'id' => true ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_update_content', array( 'post_id' => 1, 'changes' => array( 'a', 'b' ) ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_update_content', array( 'post_id' => 1, 'changes' => array(), 'dry_run' => 'maybe' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_content_inventory', array( 'format' => 'xml' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_page_builder', array( 'post_ids' => array( 1, 'two' ) ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_page_builder', array( 'post_ids' => range( 1, 101 ) ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_health', array( 'unexpected' => 1 ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_get_post', array( 'id' => 0 ) ) );
	}

	public function test_validation_requires_required_arguments(): void {
		$this->assertSame( array( 'id is required' ), $this->errors( 'wp_get_post', array() ) );
		$this->assertSame( array( 'id is required' ), $this->errors( 'wp_get_post', array( 'id' => null ) ) );
		$this->assertCount( 2, $this->errors( 'wp_rollback_content', array() ) );
	}

	public function test_validation_accepts_well_formed_and_lenient_scalars(): void {
		$this->assertSame( array(), $this->errors( 'wp_get_post', array( 'id' => 5 ) ) );
		$this->assertSame( array(), $this->errors( 'wp_get_post', array( 'id' => '5', 'post_type' => 'page' ) ) );
		$this->assertSame( array(), $this->errors( 'wp_get_post', array( 'id' => 5.0 ) ) );
		$this->assertSame( array(), $this->errors( 'wp_update_content', array( 'post_id' => 3, 'changes' => array( 'title' => 'x' ), 'dry_run' => false ) ) );
		$this->assertSame( array(), $this->errors( 'wp_update_content', array( 'post_id' => 3, 'changes' => array(), 'dry_run' => 'false' ) ) );
		$this->assertSame( array(), $this->errors( 'wp_page_builder', array( 'post_ids' => array( 1, 2 ) ) ) );
		$this->assertSame( array(), $this->errors( 'wp_list_posts', array( 'status' => 'draft' ) ) );
		// R16API-01: an undeclared argument is refused, not ignored.
		$this->assertSame( array( 'unknown_argument is not a known argument' ), $this->errors( 'wp_list_posts', array( 'status' => 'draft', 'unknown_argument' => 1 ) ) );
		$this->assertSame( array(), $this->errors( 'wp_health', array() ) );
	}

	public function test_every_tool_schema_is_an_object_schema(): void {
		foreach ( $this->tools() as $name => $tool ) {
			$this->assertSame( 'object', $tool['inputSchema']['type'], $name );
		}
	}

	public function test_tool_result_carries_structured_content_matching_the_text(): void {
		$object = \AI_Site_Connector_MCP_Server::tool_result( array( 'status' => 'ok', 'n' => 2 ) );
		$this->assertFalse( $object['isError'] );
		$this->assertSame( array( 'status' => 'ok', 'n' => 2 ), $object['structuredContent'] );
		$this->assertSame( $object['structuredContent'], json_decode( $object['content'][0]['text'], true ) );

		// Lists keep their JSON-array text for older clients; structuredContent must be an object.
		$list = \AI_Site_Connector_MCP_Server::tool_result( array( array( 'a' => 1 ), array( 'a' => 2 ) ) );
		$this->assertSame( array( 'items' => array( array( 'a' => 1 ), array( 'a' => 2 ) ) ), $list['structuredContent'] );
		$this->assertSame( array( array( 'a' => 1 ), array( 'a' => 2 ) ), json_decode( $list['content'][0]['text'], true ) );

		$empty = \AI_Site_Connector_MCP_Server::tool_result( array() );
		$this->assertSame( '{"items":[]}', json_encode( $empty['structuredContent'] ) );

		$text = \AI_Site_Connector_MCP_Server::tool_result( 'id,title' );
		$this->assertSame( 'id,title', $text['content'][0]['text'] );
		$this->assertSame( array( 'value' => 'id,title' ), $text['structuredContent'] );
	}

	public function test_tool_result_text_is_compact_json(): void {
		$payload = array( 'items' => array( array( 'id' => 1, 'title' => 'A/B' ) ), 'n' => 2 );
		$object  = \AI_Site_Connector_MCP_Server::tool_result( $payload );
		$this->assertSame( '{"items":[{"id":1,"title":"A/B"}],"n":2}', $object['content'][0]['text'] );
		$paged = \AI_Site_Connector_MCP_Server::tool_result( new \AI_Site_Connector_MCP_Paged_Result( array( array( 'id' => 1 ) ), array( 'total' => 1 ) ) );
		$this->assertSame( '[{"id":1}]', $paged['content'][0]['text'] );
		$this->assertSame( $payload, $object['structuredContent'], 'structuredContent stays the canonical payload' );
	}

	public function test_compact_item_prefers_raw_then_rendered(): void {
		$item = array(
			'id'      => 5,
			'title'   => array( 'raw' => 'T', 'rendered' => '<b>T</b>' ),
			'content' => array( 'raw' => '<!-- wp:p -->x', 'rendered' => '<p>x</p>', 'protected' => false ),
			'excerpt' => array( 'rendered' => '<p>e</p>' ),
			'meta'    => array( 'raw' => 'source', 'other' => 'value' ),
		);
		$this->assertSame(
			array( 'id' => 5, 'title' => 'T', 'content' => '<!-- wp:p -->x', 'excerpt' => '<p>e</p>', 'meta' => array( 'raw' => 'source', 'other' => 'value' ) ),
			\AI_Site_Connector_MCP_Server::compact_item( $item )
		);
	}

	public function test_get_post_schema_offers_fields_and_compact(): void {
		$props = $this->tools()['wp_get_post']['inputSchema']['properties'];
		$this->assertSame( 'array', $props['fields']['type'] );
		$this->assertSame( 'boolean', $props['compact']['type'] );
		$this->assertSame( array(), $this->errors( 'wp_get_post', array( 'id' => 1, 'fields' => array( 'id', 'content' ), 'compact' => true ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_get_post', array( 'id' => 1, 'fields' => 'content' ) ) );
	}

	public function test_every_tool_declares_an_object_output_schema(): void {
		foreach ( $this->tools() as $name => $tool ) {
			$this->assertArrayHasKey( 'outputSchema', $tool, $name );
			$this->assertSame( 'object', $tool['outputSchema']['type'], $name );
		}
		$this->assertSame( 'array', $this->tools()['wp_list_plugins']['outputSchema']['properties']['items']['type'] );
	}

	public function test_paged_result_keeps_the_item_array_and_adds_pagination(): void {
		$items  = array( array( 'id' => 1 ), array( 'id' => 2 ) );
		$paging = array( 'total' => 250, 'total_pages' => 125, 'per_page' => 2, 'page' => 1, 'has_more' => true, 'next_page' => 2 );
		$res    = \AI_Site_Connector_MCP_Server::tool_result( new \AI_Site_Connector_MCP_Paged_Result( $items, $paging ) );
		$this->assertSame( $items, json_decode( $res['content'][0]['text'], true ) );
		$this->assertSame( array( 'pagination' => $paging ), json_decode( $res['content'][1]['text'], true ) );
		$this->assertSame( 250, $res['structuredContent']['total'] );
		$this->assertSame( $items, $res['structuredContent']['items'] );
		$this->assertArrayHasKey( 'page', $this->tools()['wp_list_posts']['inputSchema']['properties'] );
		$this->assertArrayHasKey( 'offset', $this->tools()['wp_list_pages']['inputSchema']['properties'] );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'page' => 0 ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'offset' => -1 ) ) );
	}

	public function test_every_tool_has_a_title_and_annotations(): void {
		// R35API-01: tools that contact hosts other than this site are open-world.
		$open_world = array( 'wp_upload_media', 'wp_purge_cache' );
		$writes     = array( 'wp_create_post', 'wp_update_post', 'wp_update_content', 'wp_rollback_content', 'wp_trash_content', 'wp_search_replace_content', 'wp_purge_cache', 'wp_upload_media', 'wp_upload_media_inline', 'wp_update_media_metadata', 'wp_create_redirect', 'wp_delete_redirect', 'wp_batch_update_content', 'wp_edit_block' );
		foreach ( $this->tools() as $name => $tool ) {
			$this->assertNotEmpty( $tool['title'], $name );
			$a = $tool['annotations'];
			$this->assertSame( $tool['title'], $a['title'], $name );
			$this->assertSame( ! in_array( $name, $writes, true ), $a['readOnlyHint'], $name . ' readOnlyHint' );
			$this->assertSame( in_array( $name, $open_world, true ), $a['openWorldHint'], $name . ' openWorldHint' );
			if ( $a['readOnlyHint'] ) {
				$this->assertFalse( $a['destructiveHint'], $name );
				$this->assertTrue( $a['idempotentHint'], $name );
			} else {
				$this->assertFalse( $a['idempotentHint'], $name );
			}
		}
		// Tools that can overwrite existing content must ask for confirmation.
		// A new redirect can shadow a live URL; deleting one removes site configuration.
		foreach ( array( 'wp_update_post', 'wp_update_content', 'wp_rollback_content', 'wp_trash_content', 'wp_search_replace_content', 'wp_create_redirect', 'wp_delete_redirect', 'wp_batch_update_content', 'wp_edit_block' ) as $name ) {
			$this->assertTrue( $this->tools()[ $name ]['annotations']['destructiveHint'], $name );
		}
		$this->assertFalse( $this->tools()['wp_create_post']['annotations']['destructiveHint'] );
		// Purging caches writes, but never overwrites content.
		$this->assertFalse( $this->tools()['wp_purge_cache']['annotations']['destructiveHint'] );
		// R15API-03: media uploads can replace a post's featured and social
		// images, and metadata updates overwrite alt text.
		$this->assertTrue( $this->tools()['wp_upload_media']['annotations']['destructiveHint'] );
		$this->assertTrue( $this->tools()['wp_upload_media_inline']['annotations']['destructiveHint'] );
		$this->assertTrue( $this->tools()['wp_update_media_metadata']['annotations']['destructiveHint'] );
	}

	public function test_mcp_tools_are_built_from_the_rest_catalog(): void {
		$tools   = $this->tools();
		$catalog = \AI_Site_Connector_REST_Controller::tools_catalog();
		$core    = array_merge( array_column( \AI_Site_Connector_MCP_Server::core_tools(), 'name' ), array_column( \AI_Site_Connector_MCP_Read_Tools::definitions(), 'name' ) );
		$names   = array_column( $catalog, 'name' );
		$this->assertSame( array_unique( $names ), $names, 'catalog names are unique' );

		$backed = array();
		foreach ( $catalog as $entry ) {
			if ( empty( $entry['mcp'] ) ) {
				continue;
			}
			$name = $entry['mcp']['name'];
			$this->assertArrayHasKey( $name, $tools, $entry['name'] . ' has no MCP tool' );
			$expected = isset( $entry['mcp']['input_schema'] ) ? $entry['mcp']['input_schema'] : $entry['input_schema'];
			// R16API-01: the catalog itself advertises that unknown arguments are refused.
			$this->assertFalse( $expected['additionalProperties'], $entry['name'] . ' catalog schema does not refuse unknown arguments' );
			$this->assertEquals( $expected, $tools[ $name ]['inputSchema'], $name . ' inputSchema differs from the catalog' );
			// The integration parity check compares the JSON, key order included (API-10).
			$this->assertSame( json_encode( $expected ), json_encode( $tools[ $name ]['inputSchema'] ), $name . ' inputSchema JSON differs from the catalog' );
			$this->assertSame( $entry['read_only'], $tools[ $name ]['annotations']['readOnlyHint'], $name );
			$backed[] = $name;
		}
		$this->assertSame( array(), array_intersect( $core, $backed ), 'a core proxy is also a catalog tool' );
		$listed = array_keys( $tools );
		sort( $listed );
		$expected = array_merge( $core, $backed );
		sort( $expected );
		$this->assertSame( $expected, $listed, 'tools/list is exactly the core proxies, the in-process read tools and the catalog MCP tools' );
	}

	public function test_no_argument_schemas_encode_as_json_objects(): void {
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $entry ) {
			$json = json_encode( $entry['input_schema'] );
			$this->assertSame( '{', $json[0], $entry['name'] . ' input_schema encodes as ' . $json );
			$this->assertSame( 'object', $entry['input_schema']['type'], $entry['name'] );
		}
		$this->assertSame( '{"type":"object","properties":{},"additionalProperties":false}', json_encode( \AI_Site_Connector_REST_Controller::no_arguments_schema() ) );
	}

	public function test_invalid_json_reaches_the_handler_only_on_the_mcp_route(): void {
		$mcp     = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$other   = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$invalid = new \WP_Error( 'rest_invalid_json', 'Invalid JSON body passed.' );
		$this->assertNull( \AI_Site_Connector_MCP_Server::allow_invalid_json( $invalid, array(), $mcp ) );
		$this->assertSame( $invalid, \AI_Site_Connector_MCP_Server::allow_invalid_json( $invalid, array(), $other ) );
		$forbidden = new \WP_Error( 'rest_forbidden', 'No.' );
		$this->assertSame( $forbidden, \AI_Site_Connector_MCP_Server::allow_invalid_json( $forbidden, array(), $mcp ) );
	}

	public function test_mcp_401_carries_a_www_authenticate_challenge(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		WP_Mock::userFunction(
			'rest_url',
			array(
				'return' => function ( $path = '' ) {
					return 'https://example.com/wp-json/' . ltrim( (string) $path, '/' );
				},
			)
		);
		$mcp    = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$other  = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$denied = new \WP_REST_Response( array( 'code' => 'rest_forbidden' ), 401 );
		$out    = \AI_Site_Connector_MCP_Server::add_auth_challenge( $denied, null, $mcp );
		$this->assertSame( 'Basic realm="example.com", charset="UTF-8"', $out->get_headers()['WWW-Authenticate'] );

		$elsewhere = new \WP_REST_Response( array(), 401 );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', \AI_Site_Connector_MCP_Server::add_auth_challenge( $elsewhere, null, $other )->get_headers() );
		$ok = new \WP_REST_Response( array(), 200 );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', \AI_Site_Connector_MCP_Server::add_auth_challenge( $ok, null, $mcp )->get_headers() );
	}

	// --- FEAT-07 / FEAT-08: compact lists and server-side filters ---------

	private function mock_formatting(): void {
		WP_Mock::userFunction( 'absint' )->andReturnUsing( static function ( $v ) { return abs( (int) $v ); } );
		WP_Mock::userFunction( 'sanitize_title' )->andReturnUsing( static function ( $v ) { return strtolower( preg_replace( '/[^A-Za-z0-9_-]+/', '-', trim( (string) $v ) ) ); } );
		WP_Mock::userFunction( 'wp_strip_all_tags' )->andReturnUsing( static function ( $v ) { return trim( strip_tags( (string) $v ) ); } );
	}

	public function test_list_posts_schema_offers_compact_fields_and_filters(): void {
		$posts = $this->tools()['wp_list_posts']['inputSchema']['properties'];
		foreach ( array( 'compact', 'fields', 'categories', 'tags', 'author', 'after', 'before', 'orderby', 'order', 'slug' ) as $key ) {
			$this->assertArrayHasKey( $key, $posts, $key );
		}
		$pages = $this->tools()['wp_list_pages']['inputSchema']['properties'];
		$this->assertArrayHasKey( 'compact', $pages );
		$this->assertArrayHasKey( 'orderby', $pages );
		$this->assertArrayNotHasKey( 'categories', $pages, 'pages have no categories' );

		$this->assertSame( array(), $this->errors( 'wp_list_posts', array( 'compact' => true, 'categories' => array( 3, '4' ), 'orderby' => 'modified', 'order' => 'asc', 'after' => '2026-01-01' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'orderby' => 'rand' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'order' => 'sideways' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'categories' => 'news' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'fields' => 'id,title' ) ) );
		$this->assertNotEmpty( $this->errors( 'wp_list_posts', array( 'author' => 0 ) ) );
	}

	public function test_list_query_maps_filters_to_core_params(): void {
		$this->mock_formatting();
		$query = \AI_Site_Connector_MCP_Server::list_query(
			array(
				'per_page'   => 500,
				'categories' => array( 3, '3', 7 ),
				'tags'       => array( 9 ),
				'author'     => '2',
				'after'      => '2026-01-31',
				'before'     => '2026-02-01T12:00:00',
				'slug'       => 'Hello World',
				'orderby'    => 'modified',
				'order'      => 'ASC',
			)
		);
		$this->assertSame( 100, $query['per_page'] );
		$this->assertSame( 'publish', $query['status'] );
		$this->assertSame( 1, $query['page'] );
		$this->assertSame( array( 3, 7 ), $query['categories'] );
		$this->assertSame( array( 9 ), $query['tags'] );
		$this->assertSame( 2, $query['author'] );
		$this->assertSame( '2026-01-31T00:00:00', $query['after'], 'a bare date becomes RFC 3339' );
		$this->assertSame( '2026-02-01T12:00:00', $query['before'] );
		$this->assertSame( array( 'hello-world' ), $query['slug'] );
		$this->assertSame( 'modified', $query['orderby'] );
		$this->assertSame( 'asc', $query['order'] );
		$this->assertArrayNotHasKey( 'offset', $query );

		$plain = \AI_Site_Connector_MCP_Server::list_query( array() );
		$this->assertSame( array( 'per_page' => 10, 'status' => 'publish', 'page' => 1 ), $plain, 'no filters, no extra params' );
	}

	/** R61API-01: complete dates outside core's format are rewritten for it. */
	public function test_list_query_sends_after_and_before_in_core_format(): void {
		$query = \AI_Site_Connector_MCP_Server::list_query( array( 'after' => '2026-01-31T09:00', 'before' => '20260201T120000Z' ) );
		$this->assertSame( '2026-01-31T09:00:00', $query['after'] );
		$this->assertSame( '2026-02-01T12:00:00+00:00', $query['before'] );
		$this->assertSame( '2026', \AI_Site_Connector_MCP_Server::list_query( array( 'after' => '2026' ) )['after'], 'core rejects it' );
	}

	/** R58API-04: core would read the empty slug as "no filter". */
	public function test_list_query_refuses_a_slug_that_sanitizes_to_nothing(): void {
		WP_Mock::userFunction( 'sanitize_title' )->andReturnUsing( static function ( $v ) { return trim( strtolower( preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) $v ) ), '-' ); } );
		foreach ( array( '/', '!!!', ' ', ',', 'hello,!!!' ) as $bad ) {
			try {
				\AI_Site_Connector_MCP_Server::list_query( array( 'slug' => $bad ) );
				$this->fail( 'accepted slug ' . $bad );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 400, $e->payload['status'], $bad );
				$this->assertSame( 'asc_invalid_arguments', $e->payload['code'], $bad );
				$this->assertStringContainsString( 'slug', $e->payload['message'], $bad );
			}
		}
		$this->assertArrayNotHasKey( 'slug', \AI_Site_Connector_MCP_Server::list_query( array( 'slug' => '' ) ) );
		$this->assertSame( array( 'a', 'b' ), \AI_Site_Connector_MCP_Server::list_query( array( 'slug' => 'a,b' ) )['slug'] );
	}

	public function test_negative_or_zero_term_ids_are_refused_not_remapped(): void {
		// R45API-01: categories [-5] passed validation and absint() made it
		// term 5, which was then assigned to the new post or used as a filter.
		foreach ( array( 'wp_create_post', 'wp_list_posts' ) as $tool ) {
			$base = 'wp_create_post' === $tool ? array( 'title' => 'T', 'content' => 'C' ) : array();
			foreach ( array( 'categories', 'tags' ) as $key ) {
				foreach ( array( -5, '-5', 0, '0', -5.0 ) as $bad ) {
					$this->assertSame(
						array( $key . '[1] must be >= 1' ),
						$this->errors( $tool, array_merge( $base, array( $key => array( 3, $bad ) ) ) ),
						$tool . ' ' . $key . ' ' . var_export( $bad, true )
					);
				}
				$this->assertSame( array(), $this->errors( $tool, array_merge( $base, array( $key => array( 1, '5', 9.0 ) ) ) ), $tool . ' ' . $key );
			}
		}

		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		$res = $this->request(
			'tools/call',
			array(
				'name'      => 'wp_create_post',
				'arguments' => array( 'title' => 'T', 'content' => 'C', 'categories' => array( -5 ) ),
			)
		)->get_data();
		$this->assertTrue( $res['result']['isError'] );
		$this->assertSame( 'asc_invalid_arguments', $res['result']['structuredContent']['code'] );
		$this->assertStringContainsString( 'categories[0] must be >= 1', $res['result']['structuredContent']['message'] );
	}

	public function test_term_id_mapping_never_flips_a_sign(): void {
		// R45API-01: a value that reaches the mapper unvalidated must not
		// become a different, real term id.
		$this->mock_formatting();
		WP_Mock::userFunction( 'is_object_in_taxonomy' )->andReturn( true );
		// Every id "exists", so the mapping itself is what is checked.
		WP_Mock::userFunction( 'get_term' )->andReturnUsing(
			static function ( $id ) {
				return (object) array( 'term_id' => $id );
			}
		);
		$query = \AI_Site_Connector_MCP_Server::list_query( array( 'categories' => array( -5, '7' ), 'tags' => array( '-9' ) ) );
		$this->assertSame( array( -5, 7 ), $query['categories'] );
		$this->assertSame( array( -9 ), $query['tags'] );

		$body = \AI_Site_Connector_MCP_Server::create_post_body( array( 'title' => 'T', 'content' => 'C', 'categories' => array( -5, '3' ), 'tags' => array( '-9' ) ), 'post' );
		$this->assertSame( array( -5, 3 ), $body['categories'] );
		$this->assertSame( array( -9 ), $body['tags'] );
	}

	public function test_compact_mode_keeps_five_fields_and_flattens_rendered_title(): void {
		$this->mock_formatting();
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::list_fields( array() ) );
		$this->assertSame( array( 'id', 'title', 'status', 'link', 'modified' ), \AI_Site_Connector_MCP_Server::list_fields( array( 'compact' => true ) ) );
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::list_fields( array( 'compact' => false ) ) );
		$this->assertSame( array( 'id', 'slug' ), \AI_Site_Connector_MCP_Server::list_fields( array( 'compact' => true, 'fields' => array( 'ID', 'slug', 'id' ) ) ) );

		$full  = array(
			'id'       => 5,
			'title'    => array( 'rendered' => 'Tom &amp; <em>Jerry</em>' ),
			'status'   => 'draft',
			'link'     => 'https://example.com/?p=5',
			'modified' => '2026-01-01T00:00:00',
			'content'  => array( 'rendered' => str_repeat( '<p>long body</p>', 500 ) ),
			'excerpt'  => array( 'rendered' => 'x' ),
		);
		$items = \AI_Site_Connector_MCP_Server::project_items( array( $full ), \AI_Site_Connector_MCP_Server::COMPACT_FIELDS, true );
		$this->assertSame(
			array(
				array(
					'id'       => 5,
					'title'    => 'Tom & Jerry',
					'status'   => 'draft',
					'link'     => 'https://example.com/?p=5',
					'modified' => '2026-01-01T00:00:00',
				),
			),
			$items
		);
		$this->assertLessThan( strlen( json_encode( $full ) ) / 10, strlen( json_encode( $items ) ), 'compact item is an order of magnitude smaller' );

		$raw = \AI_Site_Connector_MCP_Server::project_items( array( $full ), array( 'title', 'missing' ), false );
		$this->assertSame( array( array( 'title' => $full['title'] ) ), $raw, 'fields keep REST shapes unless compact' );
	}

	public function test_fields_accept_dotted_names_and_reject_invalid_ones(): void {
		// R26API-01: dotted names were silently dropped, leaving _fields empty
		// so the agent got the whole object back.
		$this->assertSame(
			array( 'content.raw', 'title.rendered', 'meta.My_Key', 'id' ),
			\AI_Site_Connector_MCP_Server::list_fields( array( 'fields' => array( 'content.raw', ' Title.rendered ', 'meta.My_Key', 'id', 'content.raw' ) ) )
		);
		foreach ( array( 'bad field!', 'content.', '.raw', 'a.b.c.d.e', 'content..raw', str_repeat( 'x', 65 ), '' ) as $bad ) {
			try {
				\AI_Site_Connector_MCP_Server::list_fields( array( 'fields' => array( 'id', $bad ) ) );
				$this->fail( 'accepted invalid field ' . $bad );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 'asc_invalid_arguments', $e->payload['code'], $bad );
				$this->assertSame( 400, $e->payload['status'] );
			}
		}
	}

	public function test_project_items_keeps_dotted_sub_fields_nested(): void {
		$this->mock_formatting();
		$full = array(
			'id'      => 7,
			'title'   => array( 'raw' => 'T', 'rendered' => '<b>T</b>' ),
			'content' => array( 'raw' => '<!-- wp:p -->x', 'rendered' => str_repeat( '<p>x</p>', 100 ), 'protected' => false ),
			'meta'    => array( 'a' => 1, 'b' => 2 ),
		);
		$rows = \AI_Site_Connector_MCP_Server::project_items( array( $full ), array( 'id', 'content.raw', 'meta.b', 'title.missing', 'nope.x' ), false );
		$this->assertSame( array( array( 'id' => 7, 'content' => array( 'raw' => '<!-- wp:p -->x' ), 'meta' => array( 'b' => 2 ) ) ), $rows );

		$whole = \AI_Site_Connector_MCP_Server::project_items( array( $full ), array( 'content', 'content.raw' ), false );
		$this->assertSame( array( array( 'content' => $full['content'] ) ), $whole, 'a whole parent wins over its sub-field' );

		$flat = \AI_Site_Connector_MCP_Server::project_items( array( $full ), array( 'title.rendered', 'title' ), true );
		$this->assertSame( array( array( 'title' => 'T' ) ), $flat, 'compact flattens the whole field' );

		$this->assertSame( '<!-- wp:p -->x', \AI_Site_Connector_MCP_Server::compact_item( $rows[0] )['content'], 'compact collapses a {raw} projection' );

		$only = \AI_Site_Connector_MCP_Server::project_items( array( $full ), array( 'title.rendered' ), true );
		$this->assertSame( array( array( 'title' => 'T' ) ), $only, 'compact flattens a dotted rendered field too' );

		$custom = \AI_Site_Connector_MCP_Server::project_items( array( array( 'custom' => (object) array( 'label' => 'visible', 'secret' => 'no' ) ) ), array( 'custom.label' ), false );
		$this->assertSame( array( array( 'custom' => array( 'label' => 'visible' ) ) ), $custom, 'object-valued fields project too' );
	}

	public function test_rest_fields_param_sends_parents_unless_the_controller_reads_dotted_names(): void {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'rest_fields_param' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		WP_Mock::userFunction( 'get_post_type_object' )->with( 'attachment' )->andReturn( null );
		$this->assertSame( 'id,caption,media_details', $m->invoke( null, array( 'id', 'caption.raw', 'media_details.width', 'caption' ), 'media' ), 'exact-match controllers get the parent field' );
		$this->assertSame( 'id,content', $m->invoke( null, array( 'id', 'content.raw' ), '' ), 'no post type: parents' );
	}

	// --- FEAT-09 / FEAT-13: new read tools --------------------------------

	public function test_resolve_url_and_export_tools_are_listed_read_only(): void {
		$tools = $this->tools();
		foreach ( array( 'wp_resolve_url', 'wp_media_manifest', 'wp_export_page', 'wp_site_manifest' ) as $name ) {
			$this->assertArrayHasKey( $name, $tools, $name );
			$this->assertTrue( $tools[ $name ]['annotations']['readOnlyHint'], $name );
		}
		$this->assertSame( array( 'url is required' ), $this->errors( 'wp_resolve_url', array() ) );
		$this->assertSame( array( 'id is required' ), $this->errors( 'wp_export_page', array() ) );
		$this->assertNotEmpty( $this->errors( 'wp_site_manifest', array( 'unexpected' => 1 ) ) );
	}

	// --- FEAT-11: resources -----------------------------------------------

	public function test_initialize_declares_resources(): void {
		$res = $this->request( 'initialize', array( 'protocolVersion' => '2025-06-18' ) )->get_data();
		$this->assertSame( array( 'subscribe' => false, 'listChanged' => true ), $res['result']['capabilities']['resources'] );
		$this->assertArrayHasKey( 'tools', $res['result']['capabilities'] );
	}

	public function test_resources_and_templates_are_listed(): void {
		$list = $this->request( 'resources/list' )->get_data()['result']['resources'];
		$this->assertSame( array( 'wp://site/manifest', 'wp://media/manifest' ), array_column( $list, 'uri' ) );
		foreach ( $list as $resource ) {
			$this->assertSame( 'application/json', $resource['mimeType'] );
			$this->assertNotEmpty( $resource['name'] );
		}
		$templates = $this->request( 'resources/templates/list' )->get_data()['result']['resourceTemplates'];
		$this->assertSame( array( 'wp://post/{id}' ), array_column( $templates, 'uriTemplate' ) );
	}

	public function test_resource_uris_map_to_their_rest_routes(): void {
		$this->assertSame( '/export/site-manifest', \AI_Site_Connector_MCP_Server::resource_route( 'wp://site/manifest' ) );
		$this->assertSame( '/export/media-manifest', \AI_Site_Connector_MCP_Server::resource_route( 'wp://media/manifest' ) );
		$this->assertSame( '/export/page/42', \AI_Site_Connector_MCP_Server::resource_route( 'wp://post/42' ) );
		foreach ( array( 'wp://post/0', "wp://post/42\n", 'wp://post/abc', 'wp://post/42/../1', 'wp://post/', 'wp://site', 'https://example.com/', 'WP://POST/1' ) as $uri ) {
			$this->assertNull( \AI_Site_Connector_MCP_Server::resource_route( $uri ), $uri );
		}
	}

	public function test_unknown_or_missing_resource_uri_is_a_jsonrpc_error(): void {
		$unknown = $this->request( 'resources/read', array( 'uri' => 'wp://nope' ) )->get_data();
		$this->assertSame( -32002, $unknown['error']['code'] );
		$this->assertSame( 'wp://nope', $unknown['error']['data']['uri'] );
		$missing = $this->request( 'resources/read' )->get_data();
		$this->assertSame( -32602, $missing['error']['code'] );
	}

	/**
	 * @param \WP_REST_Response|\WP_Error $resp Route result.
	 * @return array Tool error payload.
	 */
	private function tool_error_payload( $resp ): array {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'checked_data' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		try {
			$m->invoke( null, $resp );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			return $e->payload;
		}
		$this->fail( 'no tool error was thrown' );
	}

	public function test_tool_errors_keep_the_rest_error_detail(): void {
		// rest_invalid_param from core argument validation (QAL-03).
		$core = $this->tool_error_payload(
			new \WP_REST_Response(
				array(
					'code'    => 'rest_invalid_param',
					'message' => 'Invalid parameter(s): limit',
					'data'    => array( 'status' => 400, 'params' => array( 'limit' => 'limit must be between 1 and 200.' ) ),
				),
				400
			)
		);
		$this->assertSame( 400, $core['status'] );
		$this->assertSame( 'rest_invalid_param', $core['code'] );
		$this->assertSame( array( 'params' => array( 'limit' => 'limit must be between 1 and 200.' ) ), $core['data'] );

		// A plugin service WP_Error returned unconverted (WordPress < 5.7 path).
		$plugin = $this->tool_error_payload( new \WP_Error( 'asc_invalid_param', 'Unsupported post_type: nope.', array( 'status' => 400, 'param' => 'post_type' ) ) );
		$this->assertSame( 'asc_invalid_param', $plugin['code'] );
		$this->assertSame( array( 'param' => 'post_type' ), $plugin['data'] );

		// Nothing beyond the status: no empty data member.
		$plain = $this->tool_error_payload( new \WP_REST_Response( array( 'code' => 'rest_post_invalid_id', 'message' => 'Invalid post ID.', 'data' => array( 'status' => 404 ) ), 404 ) );
		$this->assertArrayNotHasKey( 'data', $plain );
	}
	public function test_get_and_delete_answer_405_with_allow_post(): void {
		$res = \AI_Site_Connector_MCP_Server::method_not_allowed();
		$this->assertSame( 405, $res->get_status() );
		$this->assertSame( 'POST', $res->headers['Allow'] );
		$this->assertSame( 'asc_mcp_method_not_allowed', $res->get_data()['code'] );
	}

	public function test_origin_is_checked_against_the_site_and_the_allow_filter(): void {
		WP_Mock::userFunction( 'site_url', array( 'return' => 'https://example.com/wp' ) );
		WP_Mock::onFilter( 'ai_site_connector_mcp_allowed_origins' )->with( array() )->reply( array( 'https://client.example.org:8443' ) );

		// No Origin: desktop and server clients.
		$this->assertTrue( \AI_Site_Connector_MCP_Server::origin_allowed( null ) );
		$this->assertTrue( \AI_Site_Connector_MCP_Server::origin_allowed( '' ) );
		// The site itself, any case, default port spelled out.
		$this->assertTrue( \AI_Site_Connector_MCP_Server::origin_allowed( 'https://example.com' ) );
		$this->assertTrue( \AI_Site_Connector_MCP_Server::origin_allowed( 'HTTPS://Example.COM:443' ) );
		$this->assertTrue( \AI_Site_Connector_MCP_Server::origin_allowed( 'https://client.example.org:8443' ) );
		// DNS rebinding and other foreign pages.
		$this->assertFalse( \AI_Site_Connector_MCP_Server::origin_allowed( 'http://example.com' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::origin_allowed( 'https://example.com:8443' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::origin_allowed( 'https://attacker.example.net' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::origin_allowed( 'https://example.com.attacker.example.net' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::origin_allowed( 'https://client.example.org' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_Server::origin_allowed( 'null' ) );
	}
	public function test_initialize_instructions_name_the_site_and_the_safe_write_flow(): void {
		$text = $this->request( 'initialize', array( 'protocolVersion' => '2025-06-18' ) )->get_data()['result']['instructions'];
		$this->assertStringContainsString( 'https://example.com/', $text );
		$this->assertStringContainsString( 'dry_run=false', $text );
		$this->assertStringContainsString( 'wp_rollback_content', $text );
		$this->assertStringContainsString( 'UNAVAILABLE', $text );
	}
}
