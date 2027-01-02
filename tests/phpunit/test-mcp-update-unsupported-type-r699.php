<?php
/**
 * wp_update_post with a post_type the tool cannot write (a typo, a
 * structural type) must say so, as wp_create_post does, and not blame the
 * title or content field of a type that is not usable at all.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPUpdateUnsupportedTypeR699Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'content-update', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$types = array(
			'post'       => (object) array( 'name' => 'post', 'public' => true, 'show_ui' => true, 'show_in_rest' => true, 'rest_base' => 'posts', 'rest_namespace' => 'wp/v2', 'rest_controller_class' => false ),
			'attachment' => (object) array( 'name' => 'attachment', 'public' => true, 'show_ui' => true, 'show_in_rest' => true, 'rest_base' => 'media', 'rest_namespace' => 'wp/v2', 'rest_controller_class' => false ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post', 'attachment' => 'attachment' ) );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		WP_Mock::userFunction( 'post_type_supports' )->andReturnUsing(
			static function ( $pt, $feature ) {
				return 'post' === $pt || ( 'attachment' === $pt && 'title' === $feature );
			}
		);
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $fallback = false ) {
				return 'ai_site_connector_tool_permissions' === $key ? array( 'write_content' => true ) : $fallback;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @dataProvider provide_types */
	public function test_update_names_the_unusable_post_type( string $tool, string $pt ): void {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'dispatch_tool' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		try {
			$m->invoke( null, array( 'name' => $tool ), array( 'id' => 5, 'post_type' => $pt, 'title' => 'T', 'content' => 'C' ) );
			$this->fail( 'accepted' );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			$this->assertSame( 'asc_unsupported_post_type', $e->payload['code'], (string) json_encode( $e->payload ) );
		}
	}

	public function provide_types(): array {
		return array(
			'create, plural typo' => array( 'wp_create_post', 'posts' ),
			'update, plural typo' => array( 'wp_update_post', 'posts' ),
			'update, media'       => array( 'wp_update_post', 'media' ),
		);
	}
}
