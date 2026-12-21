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
			'wp_unslash',
			array(
				'return' => function ( $v ) {
					return stripslashes( $v );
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

	/** GET /media/audit?limit=5 against the plain-permalink server URL. */
	public function test_glued_query_is_split_back_into_parameters(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route(
			'/ai-site-connector/v1/media/audit?limit=5',
			'rest_route=/ai-site-connector/v1/media/audit?limit=5&type=image'
		);
		$this->assertSame( '/ai-site-connector/v1/media/audit', $split['route'] );
		$this->assertSame( array( 'limit' => '5' ), $split['params'] );
	}

	/** PHP already decoded rest_route once; the glued values must not be decoded twice. */
	public function test_encoded_values_are_decoded_once(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route(
			'/ai-site-connector/v1/content/search?q=AT&T C++',
			'rest_route=/ai-site-connector/v1/content/search?q=AT%26T%20C%2B%2B'
		);
		$this->assertSame( array( 'q' => 'AT&T C++' ), $split['params'] );
	}

	public function test_without_a_raw_query_the_decoded_route_is_used(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route( '/ai-site-connector/v1/media/audit?limit=5' );
		$this->assertSame( array( 'limit' => '5' ), $split['params'] );
	}

	public function test_glued_rest_route_cannot_override_the_route(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route( '/ai-site-connector/v1/site-info?rest_route=/wp/v2/users' );
		$this->assertSame( '/ai-site-connector/v1/site-info', $split['route'] );
		$this->assertSame( array(), $split['params'] );
	}

	/** R18QA-03: core matches routes case-insensitively, so the split must too. */
	public function test_mixed_case_namespace_is_split(): void {
		$split = \AI_Site_Connector_OpenAPI::split_rest_route(
			'/AI-Site-Connector/v1/media/audit?limit=5',
			'rest_route=/AI-Site-Connector/v1/media/audit?limit=5'
		);
		$this->assertSame( '/AI-Site-Connector/v1/media/audit', $split['route'] );
		$this->assertSame( array( 'limit' => '5' ), $split['params'] );
		$this->assertNull( \AI_Site_Connector_OpenAPI::split_rest_route( '/WP/v2/posts?per_page=5' ) );
	}

	public function test_other_namespaces_and_clean_routes_are_untouched(): void {
		$this->assertNull( \AI_Site_Connector_OpenAPI::split_rest_route( '/wp/v2/posts?per_page=5' ) );
		$this->assertNull( \AI_Site_Connector_OpenAPI::split_rest_route( '/ai-site-connector/v1/site-info' ) );
		$other = array( 'rest_route' => '/wp/v2/posts?per_page=5' );
		$this->assertSame( $other, \AI_Site_Connector_OpenAPI::split_glued_rest_query( $other ) );
		$this->assertSame( array( 'p' => '1' ), \AI_Site_Connector_OpenAPI::split_glued_rest_query( array( 'p' => '1' ) ) );
	}

	/**
	 * The filter feeds $_GET (REST query params) and $_REQUEST (cookie-auth
	 * _wpnonce), slashed like WordPress superglobals, without overriding
	 * parameters sent normally.
	 */
	public function test_request_filter_fills_get_and_request(): void {
		$saved = array( $GLOBALS['_GET'], $GLOBALS['_REQUEST'], $GLOBALS['_SERVER'] );
		WP_Mock::userFunction(
			'wp_slash',
			array(
				'return' => function ( $v ) {
					return array_map( 'addslashes', $v );
				},
			)
		);
		$GLOBALS['_SERVER']['QUERY_STRING'] = "rest_route=/ai-site-connector/v1/media/audit?q=it's&_wpnonce=keep";
		$GLOBALS['_GET']                    = array(
			'rest_route' => "/ai-site-connector/v1/media/audit?q=it\\'s",
			'_wpnonce'   => 'keep',
		);
		$GLOBALS['_REQUEST']                = $GLOBALS['_GET'];
		$vars                               = \AI_Site_Connector_OpenAPI::split_glued_rest_query( array( 'rest_route' => "/ai-site-connector/v1/media/audit?q=it's" ) );
		$get                                = $GLOBALS['_GET'];
		$request                            = $GLOBALS['_REQUEST'];
		list( $GLOBALS['_GET'], $GLOBALS['_REQUEST'], $GLOBALS['_SERVER'] ) = $saved;

		$this->assertSame( '/ai-site-connector/v1/media/audit', $vars['rest_route'] );
		$this->assertSame( "it\\'s", $get['q'] );
		$this->assertSame( "it\\'s", $request['q'] );
		$this->assertSame( 'keep', $get['_wpnonce'] );
	}

	public function test_glued_nonce_reaches_request(): void {
		$saved = array( $GLOBALS['_GET'], $GLOBALS['_REQUEST'], $GLOBALS['_SERVER'] );
		WP_Mock::userFunction(
			'wp_slash',
			array(
				'return' => function ( $v ) {
					return $v;
				},
			)
		);
		$GLOBALS['_SERVER']['QUERY_STRING'] = 'rest_route=/ai-site-connector/v1/site-info?_wpnonce=TEST_FAKE_NONCE';
		$GLOBALS['_GET']                    = array( 'rest_route' => '/ai-site-connector/v1/site-info?_wpnonce=TEST_FAKE_NONCE' );
		$GLOBALS['_REQUEST']                = $GLOBALS['_GET'];
		\AI_Site_Connector_OpenAPI::split_glued_rest_query( array( 'rest_route' => '/ai-site-connector/v1/site-info?_wpnonce=TEST_FAKE_NONCE' ) );
		$request = $GLOBALS['_REQUEST'];
		list( $GLOBALS['_GET'], $GLOBALS['_REQUEST'], $GLOBALS['_SERVER'] ) = $saved;
		$this->assertSame( 'TEST_FAKE_NONCE', $request['_wpnonce'] );
	}

	public function test_glued_list_entries_are_merged_not_dropped(): void {
		$merged = \AI_Site_Connector_OpenAPI::merge_glued_params(
			array(
				'post_ids' => array( '20' ),
				'limit'    => '9',
			),
			array(
				'post_ids' => array( '10' ),
				'limit'    => '5',
				'offset'   => '2',
			)
		);
		$this->assertSame( array( '10', '20' ), $merged['post_ids'] );
		$this->assertSame( '9', $merged['limit'] );
		$this->assertSame( '2', $merged['offset'] );
	}

	/** wp_magic_quotes() slashes $_SERVER['QUERY_STRING']; a glued value must not keep that slash. */
	public function test_slashed_query_string_is_unslashed_before_parsing(): void {
		$saved = array( $GLOBALS['_GET'], $GLOBALS['_REQUEST'], $GLOBALS['_SERVER'] );
		WP_Mock::userFunction(
			'wp_slash',
			array(
				'return' => function ( $v ) {
					return $v;
				},
			)
		);
		$GLOBALS['_SERVER']['QUERY_STRING'] = "rest_route=/ai-site-connector/v1/media/audit?q=it\\'s";
		$GLOBALS['_GET']                    = array();
		$GLOBALS['_REQUEST']                = array();
		\AI_Site_Connector_OpenAPI::split_glued_rest_query( array( 'rest_route' => "/ai-site-connector/v1/media/audit?q=it's" ) );
		$get = $GLOBALS['_GET'];
		list( $GLOBALS['_GET'], $GLOBALS['_REQUEST'], $GLOBALS['_SERVER'] ) = $saved;
		$this->assertSame( "it's", $get['q'] );
	}

	public function test_split_is_hooked_on_the_request_filter(): void {
		WP_Mock::expectFilterAdded( 'request', array( \AI_Site_Connector_OpenAPI::class, 'split_glued_rest_query' ) );
		\AI_Site_Connector_OpenAPI::register_hooks();
		$this->addToAssertionCount( 1 );
	}
}
