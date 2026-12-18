<?php
/**
 * MCP lane asc17: the listChanged fingerprint follows the plugin version
 * and the tool and resource definitions (R17API-02), and resources/read
 * maps REST refusals to JSON-RPC codes other than -32603 (R17API-03).
 * WordPress-backed behaviour is covered in tests/integration/test-mcp-asc17.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc17Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'rate-limiter' ) as $file ) {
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

	// --- R17API-02: fingerprint follows version and definitions -----------

	/**
	 * Mock options, the user and the transient store, plus the registered
	 * post types and statuses (both feed tools/list).
	 *
	 * @param array $state Options by key.
	 * @param array $store Transients by key.
	 * @param array $site  'types' => post type slugs, 'stati' => status slugs.
	 */
	private function mock_site( array &$state, array &$store, array &$site ): void {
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
		WP_Mock::userFunction( 'get_post_types' )->andReturnUsing(
			static function () use ( &$site ) {
				return array_combine( $site['types'], $site['types'] );
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $type ) use ( &$site ) {
				if ( ! in_array( $type, $site['types'], true ) ) {
					return null;
				}
				return (object) array(
					'name'         => $type,
					'rest_base'    => $type . 's',
					'show_in_rest' => true,
					'public'       => true,
				);
			}
		);
		WP_Mock::userFunction( 'get_post_stati' )->andReturnUsing(
			static function () use ( &$site ) {
				return array_combine( $site['stati'], $site['stati'] );
			}
		);
	}

	public function test_fingerprint_state_carries_the_plugin_version_and_a_definitions_hash(): void {
		$state = array();
		$store = array();
		$site  = array( 'types' => array( 'post', 'page' ), 'stati' => array( 'publish', 'draft' ) );
		$this->mock_site( $state, $store, $site );
		$f = 'AI_Site_Connector_MCP_List_Changed';

		$fp = $f::state();
		$this->assertSame( AI_SITE_CONNECTOR_VERSION, $fp['version'] );
		$this->assertSame( \AI_Site_Connector_MCP_Server::list_signature(), $fp['definitions'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $fp['definitions'] );
		$this->assertSame( $f::fingerprint(), $f::fingerprint(), 'stable' );

		// An upgrade (another version, same everything else) moves it.
		$older            = $fp;
		$older['version'] = '0.0.1-test';
		$this->assertNotSame( substr( md5( (string) wp_json_encode( $older ) ), 0, 16 ), $f::fingerprint() );
	}

	public function test_list_signature_moves_with_tool_set_statuses_and_post_types(): void {
		$state = array();
		$store = array();
		$site  = array( 'types' => array( 'post', 'page' ), 'stati' => array( 'publish', 'draft' ) );
		$this->mock_site( $state, $store, $site );
		$f    = 'AI_Site_Connector_MCP_List_Changed';
		$base = $f::fingerprint();
		$sig  = \AI_Site_Connector_MCP_Server::list_signature();

		$site['stati'][] = 'asc_test_review';
		$this->assertNotSame( $sig, \AI_Site_Connector_MCP_Server::list_signature(), 'a new post status re-schemas the status enums' );
		$this->assertNotSame( $base, $f::fingerprint(), 'a new post status' );

		$site['stati'] = array( 'publish', 'draft' );
		$this->assertSame( $base, $f::fingerprint(), 'status removed again' );

		$site['types'][] = 'asc_test_book';
		$this->assertNotSame( $base, $f::fingerprint(), 'a new REST post type changes the scope route lists' );

		$site['types'] = array( 'page', 'post' );
		$this->assertSame( $base, $f::fingerprint(), 'registration order does not matter' );
	}

	public function test_a_changed_definitions_hash_notifies_each_listed_list_once(): void {
		$state = array();
		$store = array();
		$site  = array( 'types' => array( 'post', 'page' ), 'stati' => array( 'publish', 'draft' ) );
		$this->mock_site( $state, $store, $site );
		$f   = 'AI_Site_Connector_MCP_List_Changed';
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );

		$f::observe( $req, array( 'tools/list', 'resources/list' ) );
		$f::observe( $req, 'ping' );
		$this->assertSame( array(), $f::pending(), 'nothing changed yet' );

		// Only the definitions move (as after an upgrade or a CPT plugin).
		$site['types'][] = 'asc_test_book';
		$f::observe( $req, 'ping' );
		$this->assertSame( array( 'notifications/tools/list_changed', 'notifications/resources/list_changed' ), array_column( $f::pending(), 'method' ), 'one notification per listed list' );
		$f::observe( $req, 'ping' );
		$this->assertSame( array(), $f::pending(), 'told once' );
	}

	public function test_a_fingerprint_stored_by_an_older_version_notifies_once(): void {
		$state = array();
		$store = array();
		$site  = array( 'types' => array( 'post', 'page' ), 'stati' => array( 'publish', 'draft' ) );
		$this->mock_site( $state, $store, $site );
		$f   = 'AI_Site_Connector_MCP_List_Changed';
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'text/event-stream' );

		$older            = $f::state();
		$older['version'] = '0.0.1-test';
		$store[ $f::storage_key( '' ) ] = substr( md5( (string) wp_json_encode( $older ) ), 0, 16 );

		$f::observe( $req, 'tools/call' );
		$this->assertSame( array( 'notifications/tools/list_changed' ), array_column( $f::pending(), 'method' ), 'only the list this credential fetched' );
		$f::observe( $req, 'tools/call' );
		$this->assertSame( array(), $f::pending(), 'told once' );
	}

	// --- R17API-03: resources/read error codes ----------------------------

	/**
	 * Read one resource while its REST route answers with an error.
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   WordPress error code.
	 * @param string $uri    Resource URI.
	 * @return array JSON-RPC reply.
	 */
	private function read_failing( $status, $code, $uri = 'wp://post/42' ): array {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request' )->andReturn(
			new \WP_REST_Response(
				array(
					'code'    => $code,
					'message' => 'Synthetic refusal',
					'data'    => array( 'status' => $status ),
				),
				$status
			)
		);
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( (string) json_encode( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/read', 'params' => array( 'uri' => $uri ) ) ) );
		return \AI_Site_Connector_MCP_Server::handle( $req )->get_data();
	}

	/**
	 * @return array[]
	 */
	public function status_cases(): array {
		return array(
			'unauthenticated'   => array( 401, 'rest_not_logged_in', -32001 ),
			'forbidden'         => array( 403, 'rest_forbidden', -32001 ),
			'tool disabled'     => array( 403, 'asc_tool_disabled', -32001 ),
			'out of scope'      => array( 403, 'asc_route_scope_denied', -32001 ),
			'rate limited'      => array( 429, 'asc_rate_limited', -32003 ),
			'unavailable'       => array( 503, 'ai_site_connector_disabled', -32003 ),
			'missing'           => array( 404, 'asc_post_not_found', -32002 ),
			'bad request'       => array( 400, 'rest_invalid_param', -32602 ),
			'conflict'          => array( 409, 'asc_conflict', -32602 ),
			'server error'      => array( 500, 'db_error', -32603 ),
			'bad gateway'       => array( 502, 'upstream_error', -32603 ),
		);
	}

	/**
	 * @dataProvider status_cases
	 *
	 * @param int    $status   HTTP status of the REST reply.
	 * @param string $wp_code  WordPress error code.
	 * @param int    $expected JSON-RPC error code.
	 */
	public function test_resource_read_error_code_follows_the_rest_status( $status, $wp_code, $expected ): void {
		$data = $this->read_failing( $status, $wp_code );
		$this->assertArrayNotHasKey( 'result', $data );
		$this->assertSame( $expected, $data['error']['code'] );
		$this->assertSame( $status, $data['error']['data']['status'], 'HTTP status kept in error.data' );
		$this->assertSame( $wp_code, $data['error']['data']['code'], 'WordPress error code kept in error.data' );
		$this->assertSame( 'wp://post/42', $data['error']['data']['uri'] );
		$this->assertSame( $expected, \AI_Site_Connector_MCP_Server::resource_error_code( $status ) );
	}

	public function test_only_server_failures_are_internal_errors(): void {
		foreach ( array( 401, 403, 404, 400, 409, 422, 429, 503 ) as $status ) {
			$this->assertNotSame( -32603, \AI_Site_Connector_MCP_Server::resource_error_code( $status ), (string) $status );
		}
		foreach ( array( 500, 501, 502, 504 ) as $status ) {
			$this->assertSame( -32603, \AI_Site_Connector_MCP_Server::resource_error_code( $status ), (string) $status );
		}
	}

	public function test_denied_read_is_still_audited_as_denied(): void {
		$data = $this->read_failing( 403, 'rest_forbidden', 'wp://site/manifest' );
		$this->assertSame( -32001, $data['error']['code'] );
		$this->assertSame( array( 'mcp_resource_denied' ), array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ) );
	}
}
