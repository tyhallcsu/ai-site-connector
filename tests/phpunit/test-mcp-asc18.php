<?php
/**
 * MCP lane asc18: mcp_tool_called rows name the right target per tool
 * (R18API-02), and the tool catalog is built once per MCP HTTP request
 * (R18QA-04). WordPress-backed behaviour is covered in
 * tests/integration/test-mcp-asc18.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc18Test extends TestCase {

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

	// --- R18API-02: audit target per tool ---------------------------------

	/**
	 * @param string $name    Tool name.
	 * @param array  $args    Arguments.
	 * @param mixed  $content Tool result.
	 * @return array
	 */
	private function target( $name, array $args, $content ): array {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'audit_target' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, $name, $args, $content );
	}

	public function test_a_redirect_id_is_not_logged_as_a_post(): void {
		$this->assertSame( array( 'redirect', 12 ), $this->target( 'wp_delete_redirect', array( 'id' => 12 ), array( 'deleted' => true ) ) );
		$this->assertSame( array( 'redirect', 12 ), $this->target( 'wp_delete_redirect', array( 'id' => 12 ), null ), 'requested id of a failed call' );
		// AI_Site_Connector_Redirects::create() shape: the row under redirect.
		$this->assertSame( array( 'redirect', 9 ), $this->target( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b' ), array( 'applied' => true, 'plugin' => 'redirection', 'redirect' => array( 'id' => '9', 'source' => '/a' ) ) ) );
		$this->assertSame( array( '', 0 ), $this->target( 'wp_create_redirect', array( 'source' => '/a', 'target' => '/b', 'dry_run' => true ), array( 'applied' => false, 'redirect' => array( 'id' => 0 ) ) ), 'a dry run creates nothing' );
	}

	public function test_an_upload_names_the_created_attachment_not_the_parent_post(): void {
		$args = array( 'url' => 'https://example.com/a.png', 'post_id' => 5 );
		$this->assertSame( array( 'attachment', 77 ), $this->target( 'wp_upload_media', $args, array( 'attachment_id' => 77, 'url' => 'https://example.com/a.png' ) ) );
		$this->assertSame( array( 'attachment', 78 ), $this->target( 'wp_upload_media_inline', array( 'data' => 'TEST_FAKE_DATA', 'filename' => 'a.png', 'post_id' => 5 ), array( 'attachment_id' => 78 ) ) );
		$this->assertSame( array( '', 0 ), $this->target( 'wp_upload_media', $args, null ), 'a failed upload has no target; the parent is not it' );
	}

	public function test_post_tools_keep_their_post_target(): void {
		$this->assertSame( array( 'post', 4 ), $this->target( 'wp_update_post', array( 'id' => 4, 'title' => 'T' ), array( 'id' => 4 ) ) );
		$this->assertSame( array( 'post', 4 ), $this->target( 'wp_get_post', array( 'id' => '4' ), null ) );
		$this->assertSame( array( 'post', 31 ), $this->target( 'wp_create_post', array( 'title' => 'T' ), array( 'id' => 31 ) ) );
		$this->assertSame( array( 'post', 8 ), $this->target( 'wp_update_content', array( 'post_id' => 8 ), array( 'post_id' => 8 ) ) );
		$this->assertSame( array( '', 0 ), $this->target( 'wp_some_future_tool', array( 'id' => 3 ), array( 'id' => 3 ) ), 'an unmapped tool has no target' );
	}

	public function test_media_metadata_names_the_single_item_it_updated(): void {
		$one = array( 'items' => array( array( 'attachment_id' => 6, 'status' => 'updated' ) ) );
		$this->assertSame( array( 'attachment', 6 ), $this->target( 'wp_update_media_metadata', array( 'attachment_id' => 6, 'alt_text' => 'A' ), $one ) );
		$this->assertSame( array( 'attachment', 6 ), $this->target( 'wp_update_media_metadata', array( 'attachment_id' => 99, 'items' => array( array( 'attachment_id' => 6 ) ) ), $one ), 'items wins over attachment_id' );
		$failed = array( 'items' => array( array( 'attachment_id' => 6, 'status' => 'error' ) ) );
		$this->assertSame( array( '', 0 ), $this->target( 'wp_update_media_metadata', array( 'attachment_id' => 6 ), $failed ), 'a refused item is not the target' );
		$two = array( 'items' => array( array( 'attachment_id' => 6, 'status' => 'updated' ), array( 'attachment_id' => 7, 'status' => 'updated' ) ) );
		$this->assertSame( array( '', 0 ), $this->target( 'wp_update_media_metadata', array(), $two ), 'several items: no single target' );
		$this->assertSame( array( '', 0 ), $this->target( 'wp_update_media_metadata', array( 'attachment_id' => 6 ), null ), 'an error result has none' );
	}

	public function test_every_tool_with_an_id_argument_is_mapped(): void {
		WP_Mock::onFilter( 'ai_site_connector_acf_active' )->with( false )->reply( true );
		WP_Mock::onFilter( 'ai_site_connector_woocommerce_active' )->with( false )->reply( true );
		$s     = 'AI_Site_Connector_MCP_Server';
		$defs  = $s::tool_definitions();
		$known = array_merge( array_keys( $s::AUDIT_ARG_TARGETS ), array_keys( $s::AUDIT_RESULT_TARGETS ), array_keys( $s::AUDIT_ITEM_TARGETS ), $s::AUDIT_UNTARGETED_ARGS );
		foreach ( $known as $name ) {
			$this->assertArrayHasKey( $name, $defs, 'audit map names an unknown tool' );
		}
		foreach ( $s::AUDIT_ARG_TARGETS as $name => $spec ) {
			$props = (array) $defs[ $name ]['input_schema']['properties'];
			$this->assertArrayHasKey( $spec[1], $props, $name );
		}
		foreach ( $defs as $name => $def ) {
			$props = array_keys( (array) ( isset( $def['input_schema']['properties'] ) ? $def['input_schema']['properties'] : array() ) );
			if ( array_intersect( $props, array( 'id', 'post_id', 'attachment_id' ) ) ) {
				$this->assertTrue(
					isset( $s::AUDIT_ARG_TARGETS[ $name ] ) || in_array( $name, $s::AUDIT_UNTARGETED_ARGS, true ),
					$name . ' takes an id argument but has no audit target mapping'
				);
			}
		}
	}

	// --- R18QA-04: one catalog build per request --------------------------

	/**
	 * Mock what handle() reads: options, the user, transients, post types
	 * and statuses (see MCPAsc17Test::mock_site()).
	 *
	 * @param array $store Transients by key.
	 * @param array $site  'types' => post type slugs, 'stati' => status slugs.
	 */
	private function mock_site( array &$store, array &$site ): void {
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $default = false ) {
				return $default;
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'allcaps' => array( 'edit_posts' => true ) ) );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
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

	/**
	 * @param array|string $body JSON-RPC message(s), or a raw body.
	 * @return \WP_REST_Response
	 */
	private function send( $body ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );
		$req->set_body( is_string( $body ) ? $body : (string) json_encode( $body ) );
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	public function test_a_request_builds_the_tool_catalog_at_most_once(): void {
		$store = array();
		$site  = array( 'types' => array( 'post', 'page' ), 'stati' => array( 'publish', 'draft' ) );
		$this->mock_site( $store, $site );
		$s = 'AI_Site_Connector_MCP_Server';

		$before = $s::definitions_builds();
		$list   = $this->send( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ) )->get_data();
		$this->assertArrayHasKey( 'tools', $list['result'], (string) wp_json_encode( $list ) );
		$this->assertSame( 1, $s::definitions_builds() - $before, 'tools/list: the list_changed check and the list share one build' );

		$before = $s::definitions_builds();
		$this->send( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping' ) );
		$this->assertLessThanOrEqual( 1, $s::definitions_builds() - $before, 'ping' );

		$before = $s::definitions_builds();
		$this->send( '[{"jsonrpc":"2.0","id":3,"method":"ping"},{"jsonrpc":"2.0","id":4,"method":"tools/list"},{"jsonrpc":"2.0","id":5,"method":"tools/list"}]' );
		$this->assertSame( 1, $s::definitions_builds() - $before, 'one build per batch' );

		// Outside a request nothing is memoized.
		$before = $s::definitions_builds();
		$s::tool_definitions();
		$s::tool_definitions();
		$this->assertSame( 2, $s::definitions_builds() - $before, 'no memo outside handle()' );
	}

	public function test_the_memo_does_not_outlive_a_request(): void {
		$store = array();
		$site  = array( 'types' => array( 'post', 'page' ), 'stati' => array( 'publish', 'draft' ) );
		$this->mock_site( $store, $site );
		$f = 'AI_Site_Connector_MCP_List_Changed';

		$this->send( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ) );
		$this->send( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping' ) );
		$this->assertSame( array(), $f::pending(), 'nothing changed' );

		// A post type registered between two requests (a CPT plugin).
		$site['types'][] = 'asc_test_book';
		$this->send( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping' ) );
		$this->assertSame( array( 'notifications/tools/list_changed' ), array_column( $f::pending(), 'method' ), 'the next request sees the new definitions' );

		$this->send( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'ping' ) );
		$this->assertSame( array(), $f::pending(), 'told once' );

		// A new post status, too.
		$site['stati'][] = 'asc_test_review';
		$this->send( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping' ) );
		$this->assertSame( array( 'notifications/tools/list_changed' ), array_column( $f::pending(), 'method' ), 'a new post status' );
	}
}
