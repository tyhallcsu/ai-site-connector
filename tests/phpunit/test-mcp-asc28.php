<?php
/**
 * MCP lane asc28: a JSON number passed for a string-typed argument of a
 * catalog tool reaches the REST route as a string (R28API-01), so the call
 * MCP validation accepts is not then refused by core REST type checks.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc28Test extends TestCase {

	/** @var array<int,array> Body/query params of each dispatched REST request. */
	public $sent = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$this->sent                             = array();
		$self                                   = $this;
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		// Core REST validation of a 'type' => 'string' arg: a non-string is
		// rest_invalid_type (400), as rest_validate_value_from_schema() does.
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function ( $req ) use ( $self ) {
				$params       = $req->get_params();
				$self->sent[] = $params;
				if ( array_key_exists( 'path', $params ) && ! is_string( $params['path'] ) ) {
					return new \WP_REST_Response(
						array(
							'code'    => 'rest_invalid_param',
							'message' => 'Invalid parameter(s): path',
							'data'    => array( 'status' => 400, 'params' => array( 'path' => 'path is not of type string.' ) ),
						),
						400
					);
				}
				return new \WP_REST_Response( array( 'ok' => true ), 200 );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param string $tool Tool name.
	 * @param array  $args Arguments.
	 * @return array JSON-RPC reply.
	 */
	private function call( $tool, array $args ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body(
			json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'tools/call',
					'params'  => array(
						'name'      => $tool,
						'arguments' => (object) $args,
					),
				)
			)
		);
		return \AI_Site_Connector_MCP_Server::handle( $req )->get_data();
	}

	public function test_numeric_block_path_reaches_wp_edit_block_as_a_string(): void {
		$reply = $this->call( 'wp_edit_block', array( 'post_id' => 5, 'path' => 2, 'action' => 'remove' ) );
		$this->assertArrayHasKey( 'result', $reply, (string) json_encode( $reply ) );
		$this->assertFalse( $reply['result']['isError'], (string) json_encode( $reply['result'] ) );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( '2', $this->sent[0]['path'] );
		$this->assertSame( 5, $this->sent[0]['post_id'], 'integer arguments stay integers' );
	}

	public function test_float_and_string_paths_reach_the_route_as_strings(): void {
		$this->call( 'wp_edit_block', array( 'post_id' => 5, 'path' => 1.5, 'action' => 'remove' ) );
		$this->call( 'wp_edit_block', array( 'post_id' => 5, 'path' => '0.1', 'action' => 'remove' ) );
		$this->assertSame( array( '1.5', '0.1' ), array_column( $this->sent, 'path' ) );
	}

	public function test_numbers_for_string_types_are_stringified_in_nested_objects_and_lists(): void {
		$schema = array(
			'type'       => 'object',
			'properties' => array(
				's'    => array( 'type' => 'string' ),
				'n'    => array( 'type' => 'integer' ),
				'list' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'obj'  => array(
					'type'       => 'object',
					'properties' => array( 'inner' => array( 'type' => 'string' ) ),
				),
			),
		);
		$m = new \ReflectionMethod( \AI_Site_Connector_MCP_Server::class, 'stringify_numbers' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$out = $m->invoke(
			null,
			$schema,
			array(
				's'     => 7,
				'n'     => 8,
				'list'  => array( 1, 'two', 3.25 ),
				'obj'   => array(
					'inner' => 9,
					'other' => 10,
				),
				'extra' => 11,
			)
		);
		$this->assertSame(
			array(
				's'     => '7',
				'n'     => 8,
				'list'  => array( '1', 'two', '3.25' ),
				'obj'   => array(
					'inner' => '9',
					'other' => 10,
				),
				'extra' => 11,
			),
			$out
		);
	}
}
