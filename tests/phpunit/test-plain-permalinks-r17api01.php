<?php
/**
 * R17API-01: on plain-permalink sites rest_url() is
 * home/index.php?rest_route=/, so the OpenAPI server URL and the discovery
 * rest_base carry a query string. Clients that join server URL + path +
 * '?' + query would glue the query onto rest_route; the documents must say
 * so, and the plugin must accept the glued form for its own routes.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class PlainPermalinksR17Api01Test extends TestCase {

	/** @var string */
	private $rest_root = 'https://example.com/index.php?rest_route=/';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-openapi.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';
		$root            = &$this->rest_root;
		WP_Mock::userFunction(
			'rest_url',
			array(
				'return' => function ( $path = '' ) use ( &$root ) {
					return $root . ltrim( (string) $path, '/' );
				},
			)
		);
		WP_Mock::userFunction(
			'trailingslashit',
			array(
				'return' => function ( $s ) {
					return rtrim( (string) $s, '/' ) . '/';
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_openapi_server_carries_rest_route_style_hint_on_plain_permalinks(): void {
		$spec   = \AI_Site_Connector_OpenAPI::generate();
		$server = $spec['servers'][0];
		$this->assertSame( 'https://example.com/index.php?rest_route=/ai-site-connector/v1', $server['url'] );
		$this->assertSame( 'query', $server['x-rest-route-style'] );
		$this->assertStringContainsString( 'join operation query parameters with &', $server['description'] );
	}

	public function test_openapi_server_is_unchanged_on_pretty_permalinks(): void {
		$this->rest_root = 'https://example.com/wp-json/';
		$spec            = \AI_Site_Connector_OpenAPI::generate();
		$this->assertSame(
			array(
				'url'         => 'https://example.com/wp-json/ai-site-connector/v1',
				'description' => 'example.com',
			),
			$spec['servers'][0]
		);
	}

	public function test_discovery_flags_query_style_rest_base_on_plain_permalinks(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame( 'https://example.com/index.php?rest_route=/ai-site-connector/v1', $payload['rest_base'] );
		$this->assertSame( 'query', $payload['rest_route_style'] );
	}

	public function test_discovery_payload_has_no_style_key_on_pretty_permalinks(): void {
		$this->rest_root = 'https://example.com/wp-json/';
		$payload         = \AI_Site_Connector_Discovery::build_payload();
		$this->assertArrayNotHasKey( 'rest_route_style', $payload );
	}

	/**
	 * What an OpenAPI client sends for GET /media/audit?limit=5&type=image
	 * against the plain-permalink server URL, after PHP has parsed the query
	 * string, plus a type parameter sent separately.
	 */
	public function test_glued_query_is_split_back_into_parameters(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route(
			'/ai-site-connector/v1/media/audit?limit=5&type=image',
			array(
				'rest_route' => '/ai-site-connector/v1/media/audit?limit=5&type=image',
				'type'       => 'video',
			)
		);
		$this->assertSame( '/ai-site-connector/v1/media/audit', $split['route'] );
		$this->assertSame( '5', $split['get']['limit'] );
		// A parameter sent separately wins over the glued copy.
		$this->assertSame( 'video', $split['get']['type'] );
	}

	public function test_glued_rest_route_cannot_override_the_route(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route( '/ai-site-connector/v1/site-info?rest_route=/wp/v2/users', array() );
		$this->assertSame( '/ai-site-connector/v1/site-info', $split['route'] );
		$this->assertArrayNotHasKey( 'rest_route', $split['get'] );
	}

	public function test_other_namespaces_and_clean_routes_are_untouched(): void {
		$this->assertNull( \AI_Site_Connector_OpenAPI::split_rest_route( '/wp/v2/posts?per_page=5', array() ) );
		$this->assertNull( \AI_Site_Connector_OpenAPI::split_rest_route( '/ai-site-connector/v1/site-info', array() ) );
		$other = array( 'rest_route' => '/wp/v2/posts?per_page=5' );
		$this->assertSame( $other, \AI_Site_Connector_OpenAPI::split_glued_rest_query( $other ) );
		$this->assertSame( array( 'p' => '1' ), \AI_Site_Connector_OpenAPI::split_glued_rest_query( array( 'p' => '1' ) ) );
	}

	public function test_request_filter_rewrites_the_route_and_query(): void {
		$saved            = $GLOBALS['_GET'];
		$GLOBALS['_GET'] = array( 'rest_route' => '/ai-site-connector/v1/media/audit?limit=5' );
		$vars             = \AI_Site_Connector_OpenAPI::split_glued_rest_query( array( 'rest_route' => '/ai-site-connector/v1/media/audit?limit=5' ) );
		$get              = $GLOBALS['_GET'];
		$GLOBALS['_GET'] = $saved;
		$this->assertSame( '/ai-site-connector/v1/media/audit', $vars['rest_route'] );
		$this->assertSame( '5', $get['limit'] );
	}

	public function test_split_is_hooked_on_the_request_filter(): void {
		WP_Mock::expectFilterAdded( 'request', array( \AI_Site_Connector_OpenAPI::class, 'split_glued_rest_query' ) );
		\AI_Site_Connector_OpenAPI::register_hooks();
		$this->addToAssertionCount( 1 );
	}
}
