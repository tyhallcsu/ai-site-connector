<?php
/**
 * MCP lane asc56: a null argument of a catalog tool counts as not provided
 * (object_errors() skips it), so it is not forwarded to the REST route
 * either (R56API-01). Core REST type-checks every present param, null
 * included, and would answer 400 for a call validation just accepted.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc56Test extends TestCase {

	/** @var array<int,array> Params of each dispatched REST request. */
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
		// Core sanitize_params() runs rest_parse_request_arg() on every
		// present param: a null for a typed arg is rest_invalid_param (400).
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function ( $req ) use ( $self ) {
				$params       = $req->get_params();
				$self->sent[] = $params;
				$nulls        = self::null_paths( $params, '' );
				if ( $nulls ) {
					return new \WP_REST_Response(
						array(
							'code'    => 'rest_invalid_param',
							'message' => 'Invalid parameter(s): ' . implode( ', ', $nulls ),
							'data'    => array( 'status' => 400 ),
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
	 * @param array  $value  Params.
	 * @param string $prefix Path prefix.
	 * @return string[] Paths of null values.
	 */
	private static function null_paths( array $value, $prefix ) {
		$out = array();
		foreach ( $value as $k => $v ) {
			if ( null === $v ) {
				$out[] = $prefix . $k;
			} elseif ( is_array( $v ) ) {
				$out = array_merge( $out, self::null_paths( $v, $prefix . $k . '.' ) );
			}
		}
		return $out;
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

	public function test_null_optional_argument_of_a_catalog_tool_is_not_forwarded(): void {
		$reply = $this->call( 'wp_media_audit', array( 'issue' => null, 'only_issues' => true ) );
		$this->assertArrayHasKey( 'result', $reply, (string) json_encode( $reply ) );
		$this->assertFalse( $reply['result']['isError'], (string) json_encode( $reply['result'] ) );
		$this->assertCount( 1, $this->sent );
		$this->assertArrayNotHasKey( 'issue', $this->sent[0] );
		$this->assertTrue( $this->sent[0]['only_issues'], 'non-null arguments are still sent' );
	}

	public function test_null_declared_property_inside_list_items_is_not_forwarded(): void {
		$reply = $this->call(
			'wp_batch_update_content',
			array(
				'items'      => array(
					array(
						'post_id'               => 5,
						'changes'               => array( 'title' => 'T' ),
						'expected_modified_gmt' => null,
					),
				),
				'plan_token' => null,
			)
		);
		$this->assertFalse( $reply['result']['isError'], (string) json_encode( $reply['result'] ) );
		$this->assertCount( 1, $this->sent );
		$this->assertArrayNotHasKey( 'plan_token', $this->sent[0] );
		$this->assertSame(
			array(
				array(
					'post_id' => 5,
					'changes' => array( 'title' => 'T' ),
				),
			),
			$this->sent[0]['items']
		);
	}

	public function test_null_in_a_free_form_object_is_kept(): void {
		// changes has no declared properties; changes.meta {key: null}
		// deletes the meta key, so that null must reach the route.
		$this->call(
			'wp_update_content',
			array(
				'post_id' => 5,
				'changes' => array( 'meta' => array( 'k' => null ) ),
				'dry_run' => null,
			)
		);
		$this->assertCount( 1, $this->sent );
		$this->assertArrayNotHasKey( 'dry_run', $this->sent[0] );
		$this->assertSame( array( 'meta' => array( 'k' => null ) ), $this->sent[0]['changes'] );
	}

	public function test_stringify_numbers_drops_declared_nulls_and_keeps_undeclared_keys(): void {
		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'a'   => array( 'type' => 'string' ),
				'obj' => array(
					'type'       => 'object',
					'properties' => array( 'inner' => array( 'type' => 'string' ) ),
				),
			),
		);
		$m      = new \ReflectionMethod( \AI_Site_Connector_MCP_Server::class, 'stringify_numbers' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$out = $m->invoke(
			null,
			$schema,
			array(
				'a'   => null,
				'obj' => array(
					'inner' => null,
					'free'  => null,
				),
			)
		);
		$this->assertSame( array( 'obj' => array( 'free' => null ) ), $out, 'only declared properties are dropped' );
	}
}
