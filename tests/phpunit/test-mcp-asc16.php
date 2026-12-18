<?php
/**
 * MCP lane asc16: unknown tools/call arguments are refused instead of
 * silently dropped (R16API-01), integer and boolean enums compare the
 * coerced value (R16API-02) and resources.listChanged with
 * notifications/resources/list_changed (R16API-04).
 * WordPress-backed behaviour is covered in tests/integration/test-mcp-asc16.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc16Test extends TestCase {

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
	 * @param string $method  JSON-RPC method.
	 * @param array  $params  Params.
	 * @param array  $headers Request headers.
	 * @return \WP_REST_Response
	 */
	private function request( $method, array $params = array(), array $headers = array() ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body(
			json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 7,
					'method'  => $method,
					'params'  => (object) $params,
				)
			)
		);
		foreach ( $headers as $k => $v ) {
			$req->set_header( $k, $v );
		}
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	/**
	 * @param string $tool Tool name.
	 * @param array  $args Arguments.
	 * @return string[]
	 */
	private function errors( $tool, array $args ) {
		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		return \AI_Site_Connector_MCP_Server::validate_arguments( $defs[ $tool ]['input_schema'], $args );
	}

	// --- R16API-01: unknown arguments --------------------------------------

	public function test_core_tools_refuse_unknown_arguments(): void {
		foreach ( \AI_Site_Connector_MCP_Server::core_tools() as $def ) {
			$this->assertFalse( $def['input_schema']['additionalProperties'], $def['name'] );
		}
		$this->assertSame( array( 'excerpt is not a known argument', 'slug is not a known argument' ), $this->errors( 'wp_update_post', array( 'id' => 5, 'excerpt' => 'E', 'slug' => 's' ) ) );
		$this->assertSame( array( 'parent is not a known argument' ), $this->errors( 'wp_list_posts', array( 'parent' => 3 ) ) );
		$this->assertSame( array( 'post_type is not a known argument' ), $this->errors( 'wp_list_pages', array( 'post_type' => 'post' ) ) );
		$this->assertSame( array(), $this->errors( 'wp_update_post', array( 'id' => 5, 'title' => 'T', 'date' => '2030-01-31' ) ), 'declared arguments pass' );
		$this->assertSame( array(), $this->errors( 'wp_list_posts', array( 'limit' => 5, 'offset' => 10 ) ), 'documented paging aliases pass' );
		$this->assertSame( array(), $this->errors( 'wp_list_posts', array( 'parent' => null ) ), 'null still counts as not provided' );
	}

	public function test_catalog_tools_refuse_unknown_arguments(): void {
		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		foreach ( $defs as $name => $def ) {
			$schema = $def['input_schema'];
			if ( empty( $schema['properties'] ) ) {
				continue;
			}
			$this->assertArrayHasKey( 'additionalProperties', $schema, $name );
		}
		$this->assertSame( array( 'expected_modified is not a known argument' ), $this->errors( 'wp_update_content', array( 'post_id' => 5, 'changes' => array( 'title' => 'T' ), 'expected_modified' => '2030-01-01 00:00:00' ) ), 'a typo no longer turns the concurrency guard off' );
		$this->assertSame( array( 'expected_modified is not a known argument' ), $this->errors( 'wp_edit_block', array( 'post_id' => 5, 'path' => '0', 'expected_modified' => 'x' ) ) );
		$this->assertSame( array( 'code is not a known argument' ), $this->errors( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b', 'code' => 302 ) ) );
	}

	public function test_tools_call_with_an_unknown_argument_is_an_invalid_arguments_error(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		$res = $this->request(
			'tools/call',
			array(
				'name'      => 'wp_update_post',
				'arguments' => array( 'id' => 5, 'excerpt' => 'New excerpt' ),
			)
		)->get_data();
		$this->assertTrue( $res['result']['isError'] );
		$this->assertSame( 'asc_invalid_arguments', $res['result']['structuredContent']['code'] );
		$this->assertStringContainsString( 'excerpt is not a known argument', wp_json_encode( $res['result']['structuredContent'] ) );
	}

	public function test_tools_list_advertises_additional_properties_false(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		$tools = $this->request( 'tools/list' )->get_data()['result']['tools'];
		$by    = array_column( $tools, 'inputSchema', 'name' );
		$this->assertFalse( $by['wp_update_post']['additionalProperties'] );
		$this->assertFalse( $by['wp_create_redirect']['additionalProperties'] );
	}

	// --- R16API-02: enums on the coerced value -----------------------------

	public function test_integer_enum_accepts_digit_strings_and_integral_floats(): void {
		$this->assertSame( array(), $this->errors( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b', 'status_code' => '302' ) ) );
		$this->assertSame( array(), $this->errors( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b', 'status_code' => 302.0 ) ) );
		$this->assertSame( array(), $this->errors( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b', 'status_code' => 307 ) ) );
		$this->assertSame( array( 'status_code must be one of: 301, 302, 307, 308' ), $this->errors( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b', 'status_code' => '303' ) ) );
	}

	public function test_boolean_enum_compares_the_coerced_value(): void {
		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'confirm' => array(
					'type' => 'boolean',
					'enum' => array( true ),
				),
			),
		);
		foreach ( array( true, 'true', '1', 1 ) as $ok ) {
			$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'confirm' => $ok ) ), var_export( $ok, true ) );
		}
		foreach ( array( false, 'false', '0', 0 ) as $bad ) {
			$this->assertSame( array( 'confirm must be one of: 1' ), \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'confirm' => $bad ) ), var_export( $bad, true ) );
		}
	}

	// --- R16API-04: resources.listChanged ----------------------------------

	/**
	 * Mock the access state and an in-memory transient store.
	 *
	 * @param array $state Option overrides.
	 * @param array $store Transients (by reference).
	 */
	private function mock_state( array &$state, array &$store ): void {
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $default = false ) use ( &$state ) {
				return array_key_exists( $key, $state ) ? $state[ $key ] : $default;
			}
		);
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
	}

	public function test_initialize_declares_resources_list_changed(): void {
		$caps = $this->request( 'initialize', array( 'protocolVersion' => '2025-06-18' ) )->get_data()['result']['capabilities'];
		$this->assertSame( array( 'subscribe' => false, 'listChanged' => true ), $caps['resources'] );
	}

	public function test_resources_list_changed_is_queued_once_after_an_access_change(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$f   = 'AI_Site_Connector_MCP_List_Changed';
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );

		$f::observe( $req, 'resources/list' );
		$f::observe( $req, 'ping' );
		$this->assertSame( array(), $f::pending(), 'nothing changed yet' );

		$state[ \AI_Site_Connector_Permissions::OPTION_KEY ] = array( 'export_manifest' => false );
		$f::observe( $req, 'resources/read' );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed' ) ), $f::pending(), 'resources only: tools were never listed' );

		$f::observe( $req, 'ping' );
		$this->assertSame( array(), $f::pending(), 'told once' );
	}

	public function test_both_lists_are_notified_and_relisting_one_records_only_it(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$f   = 'AI_Site_Connector_MCP_List_Changed';
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'text/event-stream' );

		$f::observe( $req, 'tools/list' );
		$f::observe( $req, 'resources/templates/list' );
		$state[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 1;
		$f::observe( $req, 'ping' );
		$this->assertSame(
			array(
				array( 'jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed' ),
				array( 'jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed' ),
			),
			$f::pending()
		);

		$state[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 0;
		$f::observe( $req, 'tools/list' );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed' ) ), $f::pending(), 're-listing tools still tells about resources' );

		// A batch records every list it fetches.
		$state[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 1;
		$f::observe( $req, array( 'tools/list', 'resources/list', 'resources/templates/list' ) );
		$this->assertSame( array(), $f::pending() );
		$f::observe( $req, 'ping' );
		$this->assertSame( array(), $f::pending(), 'both recorded by the batch' );
	}

	public function test_refetching_templates_alone_does_not_hide_a_stale_resource_list(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$f   = 'AI_Site_Connector_MCP_List_Changed';
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'text/event-stream' );

		$f::observe( $req, 'resources/list' );
		$f::observe( $req, 'resources/templates/list' );
		$state[ \AI_Site_Connector_Permissions::OPTION_KEY ] = array( 'export_manifest' => false );
		$f::observe( $req, 'resources/templates/list' );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed' ) ), $f::pending(), 'static list still stale' );
		$f::observe( $req, 'ping' );
		$this->assertSame( array(), $f::pending(), 'told once' );

		$state[ \AI_Site_Connector_Permissions::OPTION_KEY ] = array( 'export_manifest' => true );
		$f::observe( $req, 'ping' );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed' ) ), $f::pending(), 'both stale: one notification' );
	}

	public function test_every_list_fingerprint_is_covered_by_the_uninstall_prefix(): void {
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		$keys = array();
		foreach ( array_keys( \AI_Site_Connector_MCP_List_Changed::LISTS ) as $list ) {
			$key = \AI_Site_Connector_MCP_List_Changed::storage_key( $list );
			$this->assertStringStartsWith( 'asc_mcp_tools_seen_', $key, 'uninstall.php wipes asc_mcp_tools_seen_*' );
			$this->assertLessThanOrEqual( 172, strlen( $key ), 'transient name fits the options table' );
			$keys[] = $key;
		}
		$this->assertSame( $keys, array_unique( $keys ) );
		$this->assertStringContainsString( "'asc_mcp_tools_seen_'", (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) );
	}

	public function test_without_event_stream_the_resource_notification_waits(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$f = 'AI_Site_Connector_MCP_List_Changed';
		$this->request( 'resources/list', array(), array( 'Accept' => 'application/json, text/event-stream' ) );
		$state[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 1;
		$this->request( 'ping', array(), array( 'Accept' => 'application/json' ) );
		$this->assertSame( array(), $f::pending(), 'cannot be delivered without SSE' );
		$this->request( 'ping', array(), array( 'Accept' => 'application/json, text/event-stream' ) );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed' ) ), $f::pending() );
	}
}
