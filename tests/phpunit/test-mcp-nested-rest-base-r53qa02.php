<?php
/**
 * R53QA-02: core registers wp_font_face with the nested rest_base
 * "font-families/(?P<font_family_id>[\d]+)/font-faces". The core proxies
 * used that rest_base as a literal route, so wp_list_posts and
 * wp_get_post with post_type wp_font_face dispatched to
 * "/wp/v2/font-families/(?P<font_family_id>[\d]+)/font-faces" and got a
 * confusing 404 rest_no_route. Such a type is now refused up front with
 * asc_unsupported_post_type, and is left out of the proxy route lists,
 * while the preset scopes stay as they were.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPNestedRestBaseR53QA02Test extends TestCase {

	/** @var string[] Routes rest_do_request() was called with. */
	private $dispatched = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'content-update', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$type  = static function ( $name, $base, $public ) {
			return (object) array( 'name' => $name, 'public' => $public, 'show_ui' => true, 'show_in_rest' => true, 'rest_base' => $base, 'rest_namespace' => 'wp/v2' );
		};
		$types = array(
			'post'           => $type( 'post', 'posts', true ),
			'wp_font_family' => $type( 'wp_font_family', 'font-families', false ),
			'wp_font_face'   => $type( 'wp_font_face', 'font-families/(?P<font_family_id>[\d]+)/font-faces', false ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturnUsing(
			static function ( $args = array() ) use ( $types ) {
				$out = array();
				foreach ( $types as $name => $obj ) {
					foreach ( (array) $args as $k => $v ) {
						if ( (bool) $obj->$k !== (bool) $v ) {
							continue 2;
						}
					}
					$out[ $name ] = $name;
				}
				return $out;
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $fallback = false ) {
				return $fallback;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
			}
		);
		$dispatched = &$this->dispatched;
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function ( $req ) use ( &$dispatched ) {
				$dispatched[] = $req->get_route();
				return new \WP_REST_Response( array(), 404 );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param string $method Private static method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private static function call( $method, ...$args ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, ...$args );
	}

	/**
	 * @param string $name Tool name.
	 * @param array  $args Tool arguments.
	 * @return \AI_Site_Connector_MCP_Tool_Error|null The error thrown, null when none.
	 */
	private static function tool_error( $name, array $args ) {
		try {
			self::call( 'dispatch_tool', array( 'name' => $name ), $args );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			return $e;
		}
		return null;
	}

	public function test_list_and_get_refuse_a_nested_rest_base(): void {
		foreach ( array( 'wp_list_posts' => array( 'post_type' => 'wp_font_face' ), 'wp_get_post' => array( 'post_type' => 'wp_font_face', 'id' => 9 ) ) as $name => $args ) {
			$e = self::tool_error( $name, $args );
			$this->assertNotNull( $e, "{$name} with wp_font_face did not fail" );
			$this->assertSame( 'asc_unsupported_post_type', $e->payload['code'], $name );
			$this->assertSame( 400, $e->payload['status'], $name );
			$this->assertStringContainsString( 'font-families/(?P<font_family_id>', $e->payload['message'], $name . ': names the nested route' );
		}
		$this->assertSame( array(), $this->dispatched, 'no request reached core with a regex route' );
	}

	public function test_route_lists_skip_a_nested_rest_base(): void {
		$routes = self::call( 'post_type_routes' );
		$this->assertContains( '/wp/v2/posts', $routes );
		$this->assertContains( '/wp/v2/font-families', $routes );
		foreach ( $routes as $route ) {
			$this->assertDoesNotMatchRegularExpression( '/[(<]/', $route );
		}
		$this->assertNull( \AI_Site_Connector_MCP_Server::post_rest_route( 'wp_font_face' ), 'completions skip it' );
		$this->assertSame( '/wp/v2/font-families', \AI_Site_Connector_MCP_Server::post_rest_route( 'wp_font_family' ) );
	}

	public function test_preset_and_legacy_scopes_still_see_the_nested_type(): void {
		$keys = array();
		foreach ( \AI_Site_Connector_MCP_Server::dispatched_scopes() as $scope ) {
			$keys[] = $scope['method'] . ' ' . $scope['route'];
		}
		$this->assertContains( 'GET /wp/v2/font-families/*', $keys );
		$this->assertContains( 'GET /wp/v2/font-families/(?P/*', \AI_Site_Connector_MCP_Server::legacy_fragment_scopes(), 'R52UX-01 detection still rebuilds the 0.64.0 fragment' );
	}
}
