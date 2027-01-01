<?php
/**
 * OpenAPI operation building (API-16).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class OpenApiTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-openapi.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-integrations.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** A route registry shaped like WP_REST_Server::get_routes(). */
	private static function routes( bool $acf ): array {
		$routes = array(
			'/ai-site-connector/v1/site-info' => array( array( 'methods' => array( 'GET' => true ) ) ),
			'/wp/v2/posts'                    => array( array( 'methods' => array( 'GET' => true ) ) ),
		);
		if ( $acf ) {
			$routes['/ai-site-connector/v1/integrations/acf/(?P<id>\\d+)'] = array( array( 'methods' => array( 'GET' => true ) ) );
		}
		return $routes;
	}

	public function test_cache_is_dropped_when_plugins_change(): void {
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ) as $hook ) {
			WP_Mock::expectActionAdded( $hook, array( \AI_Site_Connector_OpenAPI::class, 'invalidate_cache' ) );
		}
		\AI_Site_Connector_OpenAPI::register_hooks();

		WP_Mock::userFunction( 'delete_transient' )->once()->with( \AI_Site_Connector_OpenAPI::CACHE_TRANSIENT )->andReturn( true );
		\AI_Site_Connector_OpenAPI::invalidate_cache();
		$this->addToAssertionCount( 1 );
	}

	public function test_fingerprint_follows_conditional_routes(): void {
		$without = \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) );
		$this->assertSame( $without, \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) ) );
		$this->assertNotSame( $without, \AI_Site_Connector_OpenAPI::fingerprint( self::routes( true ) ) );

		// Routes outside the plugin namespace do not churn the cache.
		$other                  = self::routes( false );
		$other['/wp/v2/pages']  = array( array( 'methods' => array( 'GET' => true ) ) );
		$this->assertSame( $without, \AI_Site_Connector_OpenAPI::fingerprint( $other ) );

		// A method added to an existing route does.
		$post = self::routes( false );
		$post['/ai-site-connector/v1/site-info'][] = array( 'methods' => array( 'POST' => true ) );
		$this->assertNotSame( $without, \AI_Site_Connector_OpenAPI::fingerprint( $post ) );
	}

	public function test_fingerprint_follows_integration_flags(): void {
		$before = \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) );
		WP_Mock::onFilter( 'ai_site_connector_woocommerce_active' )->with( false )->reply( true );
		$this->assertNotSame( $before, \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) ) );
	}

	public function test_cached_spec_is_rejected_after_routes_change(): void {
		$server = 'https://example.com/wp-json/ai-site-connector/v1';
		$old    = \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) );
		$cached = array(
			'version'     => AI_SITE_CONNECTOR_VERSION,
			'revision'    => \AI_Site_Connector_OpenAPI::SPEC_REVISION,
			'server'      => $server,
			'fingerprint' => $old,
			'spec'        => array( 'openapi' => '3.0.3' ),
		);
		WP_Mock::userFunction( 'get_transient' )->with( \AI_Site_Connector_OpenAPI::CACHE_TRANSIENT )->andReturn( $cached );

		$this->assertSame( $cached['spec'], \AI_Site_Connector_OpenAPI::cached_spec( $server, $old ) );
		$this->assertNull( \AI_Site_Connector_OpenAPI::cached_spec( $server, \AI_Site_Connector_OpenAPI::fingerprint( self::routes( true ) ) ) );
	}

	/** R23API-01: documents cached before explode=false (revision 7) are rebuilt. */
	public function test_cached_spec_from_revision_7_is_rejected_r23api01(): void {
		$this->assertGreaterThanOrEqual( 8, \AI_Site_Connector_OpenAPI::SPEC_REVISION );
		$server = 'https://example.com/wp-json/ai-site-connector/v1';
		$print  = \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) );
		WP_Mock::userFunction( 'get_transient' )->with( \AI_Site_Connector_OpenAPI::CACHE_TRANSIENT )->andReturn(
			array(
				'version'     => AI_SITE_CONNECTOR_VERSION,
				'revision'    => 7,
				'server'      => $server,
				'fingerprint' => $print,
				'spec'        => array( 'openapi' => '3.0.3' ),
			)
		);
		$this->assertNull( \AI_Site_Connector_OpenAPI::cached_spec( $server, $print ) );
	}

	public function test_cache_written_before_the_fingerprint_is_rebuilt(): void {
		$server = 'https://example.com/wp-json/ai-site-connector/v1';
		WP_Mock::userFunction( 'get_transient' )->andReturn(
			array(
				'version'  => AI_SITE_CONNECTOR_VERSION,
				'revision' => \AI_Site_Connector_OpenAPI::SPEC_REVISION,
				'server'   => $server,
				'spec'     => array( 'openapi' => '3.0.3' ),
			)
		);
		$this->assertNull( \AI_Site_Connector_OpenAPI::cached_spec( $server, \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) ) ) );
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
		$schema = $op['requestBody']['content']['application/json']['schema']['oneOf'][0];
		$this->assertSame( array( 'jsonrpc', 'method' ), $schema['required'] );
		$this->assertSame( array( 'jsonrpc', 'id', 'method', 'params' ), array_keys( $schema['properties'] ) );
		$this->assertSame( 'MCP-Protocol-Version', $op['parameters'][0]['name'] );
		$this->assertArrayHasKey( '202', $op['responses'] );
		$this->assertArrayHasKey( 'content', $op['responses']['200'] );
	}

	public function test_mcp_post_documents_batches_every_method_and_origin_refusals(): void {
		$op    = $this->operations( '/mcp', 'POST' )['post'];
		$one   = $op['requestBody']['content']['application/json']['schema']['oneOf'];
		$batch = $one[1];
		$this->assertCount( 2, $one );
		$this->assertSame( 'array', $batch['type'] );
		$this->assertSame( $one[0], $batch['items'] );
		$this->assertSame( \AI_Site_Connector_MCP_Server::MAX_BATCH, $batch['maxItems'] );
		foreach ( \AI_Site_Connector_MCP_Server::BATCH_PROTOCOL_VERSIONS as $version ) {
			$this->assertStringContainsString( $version, $batch['description'] );
		}
		$this->assertStringNotContainsString( 'no batches', $op['description'] );
		foreach ( \AI_Site_Connector_MCP_Server::METHODS as $method ) {
			$this->assertStringContainsString( $method, $op['description'] );
		}
		$this->assertStringContainsString( 'asc_mcp_origin_forbidden', $op['responses']['403']['description'] );
		$this->assertSame( 'array', $op['responses']['200']['content']['application/json']['schema']['oneOf'][1]['type'] );
	}

	public function test_mcp_methods_constant_matches_the_dispatch_switch(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php' );
		$start = strpos( $src, 'private static function dispatch_method(' );
		$this->assertNotFalse( $start );
		$body = substr( $src, $start, strpos( $src, 'default:', $start ) - $start );
		preg_match_all( "/case '([^']+)':/", $body, $m );
		$this->assertSame( \AI_Site_Connector_MCP_Server::METHODS, $m[1] );
	}

	public function test_other_mcp_methods_get_no_body(): void {
		$this->assertArrayNotHasKey( 'requestBody', $this->operations( '/mcp', 'GET' )['get'] );
	}

	/** R18API-03: GET and DELETE /mcp always answer 405 with Allow: POST. */
	public function test_mcp_get_and_delete_document_405_not_200(): void {
		foreach ( array( 'GET', 'DELETE' ) as $method ) {
			$op = $this->operations( '/mcp', $method )[ strtolower( $method ) ];
			$this->assertArrayNotHasKey( '200', $op['responses'], $method );
			$this->assertArrayHasKey( '405', $op['responses'], $method );
			$allow = $op['responses']['405']['headers']['Allow'];
			$this->assertSame( 'string', $allow['schema']['type'], $method );
			// Core's rest_send_allow_header() may add GET and DELETE: no POST-only enum.
			$this->assertArrayNotHasKey( 'enum', $allow['schema'], $method );
			$this->assertStringContainsString( 'POST', $allow['description'], $method );
			$this->assertStringContainsString( 'asc_mcp_method_not_allowed', $op['responses']['405']['description'], $method );
			$this->assertArrayHasKey( '401', $op['responses'], $method );
		}
		// Other routes keep their 200.
		$this->assertArrayHasKey( '200', $this->operations( '/site-info', 'GET' )['get']['responses'] );
		$this->assertArrayNotHasKey( '405', $this->operations( '/site-info', 'GET' )['get']['responses'] );
	}

	/** R18API-03: a pending list_changed notification turns the POST reply into an SSE stream. */
	public function test_mcp_post_200_documents_the_event_stream_reply(): void {
		$content = $this->operations( '/mcp', 'POST' )['post']['responses']['200']['content'];
		$this->assertSame( array( 'application/json', 'text/event-stream' ), array_keys( $content ) );
		$this->assertSame( 'string', $content['text/event-stream']['schema']['type'] );
		$this->assertStringContainsString( 'list_changed', $content['text/event-stream']['schema']['description'] );
		$this->assertArrayNotHasKey( '405', $this->operations( '/mcp', 'POST' )['post']['responses'] );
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
			'items'    => array( 'type' => 'integer' ),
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
	/**
	 * R23API-01: PHP keeps only the last of repeated query keys, so array
	 * query params must be declared comma-separated (explode=false).
	 */
	public function test_array_query_params_are_comma_separated_r23api01(): void {
		$op    = $this->operations(
			'/export/recent-changes',
			'GET',
			array(
				'post_types' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'since'      => array( 'type' => 'string' ),
			)
		)['get'];
		$by    = array_column( $op['parameters'], null, 'name' );
		$types = $by['post_types'];
		$this->assertSame( 'query', $types['in'] );
		$this->assertSame( 'form', $types['style'] );
		$this->assertFalse( $types['explode'], 'explode=true would send ?post_types=a&post_types=b, which PHP collapses to b' );
		$this->assertArrayNotHasKey( 'explode', $by['since'] );
		$this->assertArrayNotHasKey( 'style', $by['since'] );
	}

	public function test_conflict_size_and_idempotency_errors_are_documented_r19api02(): void {
		$update = $this->operations( '/content/update', 'POST' )['post']['responses'];
		$this->assertSame( '#/components/responses/Conflict', $update['409']['$ref'] );
		$this->assertArrayNotHasKey( '413', $update );
		$upload = $this->operations( '/media/upload', 'POST' )['post']['responses'];
		foreach ( array( '409' => 'Conflict', '413' => 'PayloadTooLarge', '422' => 'UnprocessableEntity' ) as $code => $name ) {
			$this->assertSame( '#/components/responses/' . $name, $upload[ $code ]['$ref'], (string) $code );
		}
		$this->assertSame( array( 200, 400, 401, 403, 404, 409, 413, 415, 422, 429, 501, 503 ), array_keys( $upload ), 'codes stay sorted' );
		foreach ( array( '/site-info' => 'GET', '/content/blocks/{id}' => 'GET' ) as $path => $method ) {
			$read = $this->operations( $path, $method )[ strtolower( $method ) ]['responses'];
			$this->assertArrayNotHasKey( '409', $read, $path );
			$this->assertArrayNotHasKey( '422', $read, $path );
		}
	}

	/** R59API-04: the 410, 415, 501 and 502 answers are declared where routes return them. */
	public function test_gone_file_type_and_download_errors_are_documented_r59api04(): void {
		// Documents cached before these responses (revision 8) are rebuilt.
		$this->assertGreaterThanOrEqual( 9, \AI_Site_Connector_OpenAPI::SPEC_REVISION );
		$expected = array(
			'POST /media/sideload'          => array( '415' => 'UnsupportedMediaType', '502' => 'BadGateway' ),
			'POST /media/upload'            => array( '415' => 'UnsupportedMediaType', '501' => 'NotImplemented' ),
			'GET /connection-pack/{token}'  => array( '410' => 'Gone' ),
			'POST /connection-pack/{token}' => array( '410' => 'Gone' ),
			'POST /content/search-replace'  => array( '410' => 'Gone' ),
			'POST /content/batch-update'    => array( '410' => 'Gone' ),
			'GET /media/duplicates'         => array( '410' => 'Gone' ),
		);
		foreach ( $expected as $key => $codes ) {
			list( $method, $path ) = explode( ' ', $key, 2 );
			$responses             = $this->operations( $path, $method )[ strtolower( $method ) ]['responses'];
			foreach ( $codes as $code => $name ) {
				$this->assertSame( '#/components/responses/' . $name, $responses[ $code ]['$ref'] ?? null, $key . ' ' . $code );
			}
		}
		$read = $this->operations( '/site-info', 'GET' )['get']['responses'];
		foreach ( array( '410', '415', '501', '502' ) as $code ) {
			$this->assertArrayNotHasKey( $code, $read );
		}
	}

	/** Call a private static method of the generator. */
	private static function call( string $method, array $args ) {
		$reflection = new \ReflectionMethod( \AI_Site_Connector_OpenAPI::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}
		return $reflection->invokeArgs( null, $args );
	}

	/** R60API-01: OpenAPI 3.0 requires items on every array schema, at any depth. */
	public function test_bare_arrays_get_an_empty_items_schema_r60api01(): void {
		// Documents cached before this (revision 9) are rebuilt.
		$this->assertGreaterThanOrEqual( 10, \AI_Site_Connector_OpenAPI::SPEC_REVISION );
		$schema = self::call(
			'to_openapi_schema',
			array(
				array(
					'type'       => 'object',
					'properties' => array(
						'bare'     => array( 'type' => 'array' ),
						'nullable' => array( 'type' => array( 'array', 'null' ) ),
						'empty'    => array( 'type' => 'array', 'items' => array() ),
						'nested'   => array( 'type' => 'array', 'items' => array( 'type' => 'array' ) ),
						'typed'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'text'     => array( 'type' => 'string' ),
					),
				),
			)
		);
		$this->assertSame(
			'{"type":"object","properties":{"bare":{"type":"array","items":{}},"nullable":{"type":"array","nullable":true,"items":{}},"empty":{"type":"array","items":{}},"nested":{"type":"array","items":{"type":"array","items":{}}},"typed":{"type":"array","items":{"type":"string"}},"text":{"type":"string"}}}',
			json_encode( $schema )
		);

		// Argument schemas go through the same conversion.
		$op = $this->operations( '/x', 'POST', array( 'ids' => array( 'type' => 'array' ) ) )['post'];
		$this->assertEquals( new \stdClass(), $op['requestBody']['content']['application/json']['schema']['properties']['ids']['items'] );
	}

	private function generate_without_routes(): array {
		WP_Mock::userFunction( 'rest_url' )->andReturnUsing(
			static function ( $path = '' ) {
				return 'https://example.com/wp-json/' . ltrim( (string) $path, '/' );
			}
		);
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			static function ( $url ) {
				return rtrim( (string) $url, '/' ) . '/';
			}
		);
		return \AI_Site_Connector_OpenAPI::generate();
	}

	/** R60API-05: without an authorization server only Basic is listed. */
	public function test_only_basic_auth_without_oauth_r60api05(): void {
		$doc = $this->generate_without_routes();
		$this->assertSame( array( 'basicAuth' ), array_keys( $doc['components']['securitySchemes'] ) );
		$this->assertSame( array( array( 'basicAuth' => array() ) ), $doc['security'] );
		$this->assertStringNotContainsString( 'Bearer', $doc['info']['description'] );
		$this->assertStringNotContainsString( 'Bearer', $doc['components']['responses']['Unauthorized']['description'] );
	}

	/** R60API-05: a site whose discovery lists oauth2_bearer offers it as an alternative. */
	public function test_bearer_is_an_alternative_when_oauth_is_configured_r60api05(): void {
		$before = \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) );
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'https://auth.example.org' ) );
		$doc = $this->generate_without_routes();
		$this->assertSame( 'http', $doc['components']['securitySchemes']['bearerAuth']['type'] );
		$this->assertSame( 'bearer', $doc['components']['securitySchemes']['bearerAuth']['scheme'] );
		$this->assertSame( array( array( 'basicAuth' => array() ), array( 'bearerAuth' => array() ) ), $doc['security'], 'separate entries are alternatives' );
		$this->assertStringContainsString( 'Bearer', $doc['info']['description'] );
		$this->assertStringContainsString( 'Bearer', $doc['components']['responses']['Unauthorized']['description'] );
		$this->assertNotSame( $before, \AI_Site_Connector_OpenAPI::fingerprint( self::routes( false ) ), 'a document cached before OAuth was configured must be rebuilt' );
	}

	public function test_every_extra_error_code_has_a_shared_response_r19api02(): void {
		$components = new \ReflectionMethod( \AI_Site_Connector_OpenAPI::class, 'error_responses' );
		if ( PHP_VERSION_ID < 80100 ) {
			$components->setAccessible( true );
		}
		$shared = $components->invoke( null );
		foreach ( \AI_Site_Connector_OpenAPI::EXTRA_ERROR_CODES as $key => $codes ) {
			foreach ( $codes as $code ) {
				$this->assertArrayHasKey( \AI_Site_Connector_OpenAPI::ERROR_RESPONSES[ $code ], $shared, $key . ' ' . $code );
			}
		}
		$this->assertSame( array_values( \AI_Site_Connector_OpenAPI::ERROR_RESPONSES ), array_keys( $shared ), 'one component per mapped status' );
	}
}
