<?php
/**
 * Usage lane asc20: every tools/call in a JSON-RPC batch is credited to
 * by_tool (R20API-01), and the usage tracker does not rebuild the MCP
 * tool catalog after handle() returns (R20API-02). WordPress-backed
 * behaviour is covered in tests/integration/test-usage-counters.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class UsageMcpBatchR20ApiTest extends TestCase {

	const UUID = '11111111-2222-3333-4444-555555555555';

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'rate-limiter', 'app-password-meta', 'app-password-resolver', 'usage-tracker' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta']        = array();
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'] );
		WP_Mock::tearDown();
	}

	/**
	 * Mock what handle() reads (see MCPAsc18Test::mock_site()).
	 */
	private function mock_site(): void {
		$store = array();
		$types = array( 'post', 'page' );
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
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array_combine( $types, $types ) );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $type ) use ( $types ) {
				if ( ! in_array( $type, $types, true ) ) {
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
		WP_Mock::userFunction( 'get_post_stati' )->andReturn( array( 'publish' => 'publish', 'draft' => 'draft' ) );
	}

	/**
	 * What WordPress does for one MCP HTTP request: the callback, then
	 * rest_request_after_callbacks.
	 *
	 * @param string $body Raw body.
	 * @return array Decoded reply.
	 */
	private function dispatch( $body ): array {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );
		$req->set_body( $body );
		$res = \AI_Site_Connector_MCP_Server::handle( $req );
		$this->assertSame( $res, \AI_Site_Connector_Usage_Tracker::observe_request( $res, array(), $req ) );
		return (array) $res->get_data();
	}

	private function today(): array {
		$extras = \AI_Site_Connector_App_Password_Meta::get_extras( 3, self::UUID );
		$this->assertCount( 1, $extras['usage_counters'] );
		return reset( $extras['usage_counters'] );
	}

	/**
	 * A batch of tools/call: an id argument of the wrong type is refused
	 * by the input schema after dispatch, so no tool runs, but each call
	 * is still a call to a catalogued tool, as a single message is.
	 */
	private function call( $id, $name ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $name,
				'arguments' => array( 'id' => 'TEST_FAKE_KEY' ),
			),
		);
	}

	public function test_every_tool_call_in_a_batch_is_credited_without_a_second_catalog_build(): void {
		$this->mock_site();
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );

		$batch = array(
			$this->call( 1, 'wp_get_post' ),
			$this->call( 2, 'wp_get_post' ),
			$this->call( 3, 'wp_update_post' ),
			$this->call( 4, 'TEST_FAKE_KEY' ),
			array(
				'jsonrpc' => '2.0',
				'method'  => 'tools/call',
				'params'  => array( 'name' => 'wp_get_post' ),
			),
			array(
				'jsonrpc' => '2.0',
				'id'      => 6,
				'method'  => 'tools/list',
			),
		);
		$before = \AI_Site_Connector_MCP_Server::definitions_builds();
		$reply  = $this->dispatch( (string) json_encode( $batch ) );
		$this->assertCount( 5, $reply, 'five replies (the notification gets none)' );
		$this->assertSame( 1, \AI_Site_Connector_MCP_Server::definitions_builds() - $before, 'one catalog build for the whole HTTP request, tracker included (R20API-02)' );

		$before = \AI_Site_Connector_MCP_Server::definitions_builds();
		$this->dispatch( (string) json_encode( $this->call( 7, 'wp_get_post' ) ) );
		$this->assertSame( 1, \AI_Site_Connector_MCP_Server::definitions_builds() - $before, 'one catalog build for a single tools/call, tracker included (R20API-02)' );

		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$day = $this->today();
		$this->assertSame( 2, $day['requests'], 'a batch is one HTTP request' );
		$this->assertSame( array( 'wp_get_post' => 3, 'wp_update_post' => 1 ), $day['by_tool'], 'every dispatched call to a catalogued tool' );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', (string) json_encode( $day ) );
	}
}
