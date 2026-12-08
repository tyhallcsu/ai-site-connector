<?php
/**
 * OpenAPI operation building (API-16).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class OpenApiTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-openapi.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';
	}

	/** Operations of one route, built without a live REST server. */
	private function operations( string $path, string $method, array $args = array() ): array {
		$collect = new \ReflectionMethod( \AI_Site_Connector_OpenAPI::class, 'collect_operations' );
		if ( PHP_VERSION_ID < 80100 ) {
			$collect->setAccessible( true );
		}
		$handlers = array(
			array(
				'methods' => array( $method => true ),
				'args'    => $args,
			),
		);
		$used     = array();
		return $collect->invokeArgs( null, array( $handlers, array(), $path, array(), &$used ) );
	}

	public function test_mcp_post_describes_the_json_rpc_envelope(): void {
		$op     = $this->operations( '/mcp', 'POST' )['post'];
		$schema = $op['requestBody']['content']['application/json']['schema'];
		$this->assertSame( array( 'jsonrpc', 'method' ), $schema['required'] );
		$this->assertSame( array( 'jsonrpc', 'id', 'method', 'params' ), array_keys( $schema['properties'] ) );
		$this->assertSame( 'MCP-Protocol-Version', $op['parameters'][0]['name'] );
		$this->assertArrayHasKey( '202', $op['responses'] );
		$this->assertArrayHasKey( 'content', $op['responses']['200'] );
	}

	public function test_other_mcp_methods_get_no_body(): void {
		$this->assertArrayNotHasKey( 'requestBody', $this->operations( '/mcp', 'GET' )['get'] );
	}

	public function test_argument_limits_are_copied(): void {
		$limits = array(
			'type'      => 'string',
			'minLength' => 2,
			'maxLength' => 9,
			'pattern'   => '^a',
		);
		$list   = array(
			'type'     => 'array',
			'minItems' => 1,
			'maxItems' => 3,
		);
		$number = array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => 500,
		);
		$op     = $this->operations(
			'/x',
			'POST',
			array(
				's' => $limits,
				'l' => $list,
				'n' => $number,
			)
		)['post'];
		$props  = $op['requestBody']['content']['application/json']['schema']['properties'];
		$this->assertEquals( $limits, $props['s'] );
		$this->assertEquals( $list, $props['l'] );
		$this->assertEquals( $number, $props['n'] );
	}
}
