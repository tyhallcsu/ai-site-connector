<?php
/**
 * R5SEC-17: a replayed wp_create_post idempotency key re-reads the post
 * through the core REST route with the current caller's permissions,
 * instead of returning a copy stored at creation time.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPIdempotencyReplayTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function post_exists( $id ) {
		$post     = new \stdClass();
		$post->ID = $id;
		WP_Mock::userFunction( 'get_post' )->with( $id )->andReturn( $post );
	}

	public function test_caller_without_edit_access_gets_403_and_no_read(): void {
		$this->post_exists( 42 );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_post', 42 )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );
		$res = \AI_Site_Connector_MCP_Server::replay_created_post( '/wp/v2/posts', array( 'id' => 42 ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_idempotency_replay_forbidden', $res->code );
		$this->assertSame( 403, $res->data['status'] );
	}

	public function test_caller_with_access_gets_the_post_as_it_is_now(): void {
		$this->post_exists( 42 );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_post', 42 )->andReturn( true );
		$seen = null;
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			function ( $req ) use ( &$seen ) {
				$seen = $req;
				return new \WP_REST_Response(
					array(
						'id'      => 42,
						'status'  => 'draft',
						'content' => array( 'raw' => 'current body' ),
					),
					200
				);
			}
		);
		$res = \AI_Site_Connector_MCP_Server::replay_created_post( '/wp/v2/posts', array( 'id' => 42 ) );
		$this->assertSame( 'GET', $seen->get_method() );
		$this->assertSame( '/wp/v2/posts/42', $seen->get_route() );
		$this->assertSame( 'current body', $res['content']['raw'] );
	}

	public function test_deleted_post_is_404(): void {
		WP_Mock::userFunction( 'get_post' )->with( 42 )->andReturn( null );
		WP_Mock::userFunction( 'current_user_can', array( 'times' => 0 ) );
		$res = \AI_Site_Connector_MCP_Server::replay_created_post( '/wp/v2/posts', array( 'id' => 42 ) );
		$this->assertSame( 'asc_idempotency_replay_missing', $res->code );
		$this->assertSame( 404, $res->data['status'] );
	}
}
