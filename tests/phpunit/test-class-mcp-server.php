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
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'redirects', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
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
		$this->assertSame( array(), $this->errors( 'wp_list_posts', array( 'status' => 'draft', 'unknown_but_allowed' => 1 ) ) );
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
		$writes = array( 'wp_create_post', 'wp_update_post', 'wp_update_content', 'wp_rollback_content', 'wp_purge_cache', 'wp_upload_media', 'wp_upload_media_inline', 'wp_update_media_metadata', 'wp_create_redirect', 'wp_delete_redirect' );
		foreach ( $this->tools() as $name => $tool ) {
			$this->assertNotEmpty( $tool['title'], $name );
			$a = $tool['annotations'];
			$this->assertSame( $tool['title'], $a['title'], $name );
			$this->assertSame( ! in_array( $name, $writes, true ), $a['readOnlyHint'], $name . ' readOnlyHint' );
			$this->assertFalse( $a['openWorldHint'], $name );
			if ( $a['readOnlyHint'] ) {
				$this->assertFalse( $a['destructiveHint'], $name );
				$this->assertTrue( $a['idempotentHint'], $name );
			} else {
				$this->assertFalse( $a['idempotentHint'], $name );
			}
		}
		// Tools that can overwrite existing content must ask for confirmation.
		// A new redirect can shadow a live URL; deleting one removes site configuration.
		foreach ( array( 'wp_update_post', 'wp_update_content', 'wp_rollback_content', 'wp_create_redirect', 'wp_delete_redirect' ) as $name ) {
			$this->assertTrue( $this->tools()[ $name ]['annotations']['destructiveHint'], $name );
		}
		$this->assertFalse( $this->tools()['wp_create_post']['annotations']['destructiveHint'] );
		// Purging caches and adding media write, but never overwrite content.
		$this->assertFalse( $this->tools()['wp_purge_cache']['annotations']['destructiveHint'] );
		$this->assertFalse( $this->tools()['wp_upload_media']['annotations']['destructiveHint'] );
		$this->assertFalse( $this->tools()['wp_upload_media_inline']['annotations']['destructiveHint'] );
		$this->assertFalse( $this->tools()['wp_update_media_metadata']['annotations']['destructiveHint'] );
	}

	public function test_mcp_tools_are_built_from_the_rest_catalog(): void {
		$tools   = $this->tools();
		$catalog = \AI_Site_Connector_REST_Controller::tools_catalog();
		$core    = array_column( \AI_Site_Connector_MCP_Server::core_tools(), 'name' );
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
			$this->assertEquals( $expected, $tools[ $name ]['inputSchema'], $name . ' inputSchema differs from the catalog' );
			$this->assertSame( $entry['read_only'], $tools[ $name ]['annotations']['readOnlyHint'], $name );
			$backed[] = $name;
		}
		$this->assertSame( array(), array_intersect( $core, $backed ), 'a core proxy is also a catalog tool' );
		$listed = array_keys( $tools );
		sort( $listed );
		$expected = array_merge( $core, $backed );
		sort( $expected );
		$this->assertSame( $expected, $listed, 'tools/list is exactly the core proxies plus the catalog MCP tools' );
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
