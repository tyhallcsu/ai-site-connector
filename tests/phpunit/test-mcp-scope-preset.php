<?php
/**
 * SEC-24: the "MCP (all tools)" scope preset covers the MCP endpoint and
 * every route the MCP tools and resources dispatch to, and nothing that
 * an MCP-only password should not reach. The tool-by-tool runtime check
 * lives in tests/integration/test-mcp-scope-preset.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPScopePresetTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'content-update', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$type = static function ( $name, $base, $public, $ns = 'wp/v2' ) {
			return (object) array( 'name' => $name, 'public' => $public, 'show_ui' => true, 'show_in_rest' => true, 'rest_base' => $base, 'rest_namespace' => $ns );
		};
		$types = array(
			'post'             => $type( 'post', 'posts', true ),
			'page'             => $type( 'page', 'pages', true ),
			'attachment'       => $type( 'attachment', 'media', true ),
			'book'             => $type( 'book', 'books', true, 'library/v1' ),
			'wp_block'         => $type( 'wp_block', 'blocks', false ),
			'wp_template'      => $type( 'wp_template', 'templates', false ),
			'wp_global_styles' => $type( 'wp_global_styles', 'global-styles', false ),
			'wp_navigation'    => $type( 'wp_navigation', 'navigation', false ),
			'wp_font_family'   => $type( 'wp_font_family', 'font-families', false ),
			'wp_font_face'     => $type( 'wp_font_face', 'font-families/(?P<font_family_id>[\d]+)/font-faces', false ),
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
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function allows( $method, $route ) {
		return \AI_Site_Connector_App_Password_Meta::route_matches_scopes( $method, $route, \AI_Site_Connector_MCP_Server::dispatched_scopes() );
	}

	/** A concrete request path for a catalog route ("<id>" becomes 123). */
	private static function concrete( $route ) {
		return '/ai-site-connector/v1' . preg_replace( '/<[^>]+>/', '123', $route );
	}

	/**
	 * Drift guard: a new core /wp/v2 proxy tool must declare the method it
	 * dispatches with, or dispatched_scopes() would leave its route out.
	 */
	public function test_every_core_tool_declares_its_dispatch_method(): void {
		$names = array();
		foreach ( \AI_Site_Connector_MCP_Server::core_tools() as $def ) {
			$names[] = $def['name'];
			$this->assertArrayHasKey( $def['name'], \AI_Site_Connector_MCP_Server::CORE_TOOL_METHODS, "core tool {$def['name']} has no CORE_TOOL_METHODS entry" );
			$expected = $def['read_only'] ? 'GET' : 'POST';
			$this->assertSame( $expected, \AI_Site_Connector_MCP_Server::CORE_TOOL_METHODS[ $def['name'] ], "{$def['name']} method" );
		}
		$this->assertSame( array(), array_values( array_diff( array_keys( \AI_Site_Connector_MCP_Server::CORE_TOOL_METHODS ), $names ) ), 'stale CORE_TOOL_METHODS entry' );
	}

	/**
	 * Drift guard: every catalog-backed MCP tool and resource route is
	 * covered with its own method.
	 */
	public function test_every_catalog_tool_and_resource_route_is_covered(): void {
		$this->assertTrue( $this->allows( 'POST', '/ai-site-connector/v1/mcp' ), 'MCP endpoint' );
		$checked = 0;
		foreach ( \AI_Site_Connector_MCP_Server::tool_definitions() as $def ) {
			if ( empty( $def['catalog'] ) ) {
				continue;
			}
			$route = self::concrete( $def['catalog']['route'] );
			$this->assertTrue( $this->allows( $def['catalog']['method'], $route ), "{$def['name']}: {$def['catalog']['method']} {$route} not covered" );
			++$checked;
		}
		$this->assertGreaterThan( 20, $checked, 'catalog tools were not enumerated' );
		foreach ( \AI_Site_Connector_MCP_Server::resource_definitions() as $res ) {
			$uri   = isset( $res['uri'] ) ? $res['uri'] : str_replace( '{id}', '123', $res['uriTemplate'] );
			$route = \AI_Site_Connector_MCP_Server::resource_route( $uri );
			$this->assertNotNull( $route, "resource {$uri} has no route" );
			$this->assertTrue( $this->allows( 'GET', '/ai-site-connector/v1' . $route ), "resource {$uri} not covered" );
		}
	}

	public function test_core_proxies_read_every_rest_post_type_and_write_only_public_content_types(): void {
		foreach ( array( '/wp/v2/posts', '/wp/v2/pages', '/library/v1/books' ) as $base ) {
			foreach ( array( 'GET', 'POST' ) as $method ) {
				$this->assertTrue( $this->allows( $method, $base ), "{$method} {$base}" );
				$this->assertTrue( $this->allows( $method, $base . '/5' ), "{$method} {$base}/5" );
			}
			$this->assertFalse( $this->allows( 'DELETE', $base . '/5' ), "DELETE {$base}/5 allowed" );
		}
		$this->assertTrue( $this->allows( 'GET', '/wp/v2/media/5' ), 'GET media' );
	}

	/**
	 * R5SEC-01: the preset never lets the password itself write site
	 * structure the guarded tools refuse (templates, global styles, fonts,
	 * navigation, reusable blocks, attachments).
	 */
	public function test_preset_does_not_grant_writes_to_structural_post_types(): void {
		foreach ( array( '/wp/v2/media', '/wp/v2/blocks', '/wp/v2/templates', '/wp/v2/global-styles', '/wp/v2/navigation', '/wp/v2/font-families' ) as $base ) {
			$this->assertFalse( $this->allows( 'POST', $base ), "POST {$base}" );
			$this->assertFalse( $this->allows( 'POST', $base . '/5' ), "POST {$base}/5" );
		}
		$this->assertTrue( $this->allows( 'GET', '/wp/v2/templates/5' ), 'reads stay available' );
	}

	/**
	 * R5SEC-23: inspect the stored scope list itself, not only the matcher.
	 * No POST scope may name a structural type's collection or item route,
	 * and every withheld write scope is one the preset does not store.
	 */
	public function test_dispatched_scopes_hold_no_post_scope_on_structural_routes(): void {
		$stored = array();
		foreach ( \AI_Site_Connector_MCP_Server::dispatched_scopes() as $scope ) {
			$stored[ $scope['method'] . ' ' . $scope['route'] ] = true;
		}
		foreach ( array( 'templates', 'global-styles', 'font-families', 'navigation', 'blocks', 'media' ) as $base ) {
			foreach ( array( '/wp/v2/' . $base, '/wp/v2/' . $base . '/*' ) as $route ) {
				$this->assertArrayNotHasKey( 'POST ' . $route, $stored, "POST {$route} stored in the preset" );
			}
		}
		$this->assertArrayHasKey( 'POST /wp/v2/posts/*', $stored, 'public content writes must stay granted' );
		$withheld = \AI_Site_Connector_MCP_Server::withheld_write_scopes();
		foreach ( array( 'POST /wp/v2/templates/*', 'POST /wp/v2/global-styles/*', 'POST /wp/v2/font-families/*' ) as $key ) {
			$this->assertContains( $key, $withheld, "{$key} not reported as withheld" );
			$this->assertArrayNotHasKey( $key, $stored, "{$key} is both withheld and stored" );
		}
	}

	/**
	 * R52UX-01: core registers wp_font_face with the rest_base
	 * "font-families/(?P<font_family_id>[\d]+)/font-faces". The preset
	 * used to cut that route at the first "<" and store the dead scope
	 * "GET /wp/v2/font-families/(?P/*". A regex group now collapses to
	 * the font family prefix scope, and no stored or withheld scope
	 * holds a pattern fragment.
	 */
	public function test_preset_scopes_hold_no_regex_fragment(): void {
		$stored = array();
		foreach ( \AI_Site_Connector_MCP_Server::dispatched_scopes() as $scope ) {
			$stored[] = $scope['method'] . ' ' . $scope['route'];
		}
		foreach ( array_merge( $stored, \AI_Site_Connector_MCP_Server::withheld_write_scopes() ) as $key ) {
			$this->assertDoesNotMatchRegularExpression( '/[()<>\[\]]|\?P/', $key, "pattern fragment in scope {$key}" );
		}
		$this->assertContains( 'GET /wp/v2/font-families/*', $stored );
		$this->assertSame( 1, count( preg_grep( '#^GET /wp/v2/font-families#', $stored ) ), 'font faces collapse into the font family scope' );
		$this->assertTrue( $this->allows( 'GET', '/wp/v2/font-families/7/font-faces' ), 'font faces stay readable' );
		$this->assertTrue( $this->allows( 'GET', '/wp/v2/font-families/7/font-faces/9' ), 'single font face stays readable' );
		$this->assertFalse( $this->allows( 'POST', '/wp/v2/font-families/7/font-faces' ), 'font face writes stay withheld' );
	}

	private static function write_route( $pt ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'writable_post_type_route' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, $pt );
	}

	/**
	 * R5SEC-01: wp_create_post and wp_update_post resolve their route
	 * through the same public + show_in_rest rule as wp_update_content.
	 */
	public function test_write_proxies_refuse_structural_post_types(): void {
		$this->assertSame( '/wp/v2/posts', self::write_route( 'post' ) );
		$this->assertSame( '/wp/v2/pages', self::write_route( 'page' ) );
		$this->assertSame( '/library/v1/books', self::write_route( 'book' ) );
		$this->assertSame( \AI_Site_Connector_Content_Update::writable_post_types(), array( 'book', 'page', 'post' ) );
		foreach ( array( 'media', 'attachment', 'wp_block', 'wp_template', 'wp_global_styles', 'wp_navigation', 'wp_font_family' ) as $pt ) {
			try {
				self::write_route( $pt );
				$this->fail( "post_type {$pt} was writable through the core proxies" );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 'asc_unsupported_post_type', $e->payload['code'], $pt );
				$this->assertSame( 400, $e->payload['status'], $pt );
			}
		}
	}

	public function test_create_and_update_dispatch_through_the_writable_route(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php' );
		$this->assertSame( 2, substr_count( $src, 'self::writable_post_type_route( $pt )' ), 'wp_create_post and wp_update_post must both use writable_post_type_route' );
		$this->assertDoesNotMatchRegularExpression( "/dispatch\\( 'POST', self::post_type_route/", $src );
	}

	public function test_in_process_read_tool_routes_are_covered_exactly(): void {
		foreach ( \AI_Site_Connector_MCP_Read_Tools::scopes() as $scope ) {
			$this->assertTrue( $this->allows( $scope['method'], $scope['route'] ), $scope['route'] );
			$this->assertFalse( $this->allows( 'POST', $scope['route'] ), 'POST ' . $scope['route'] );
		}
		$this->assertFalse( $this->allows( 'GET', '/wp/v2/users/1' ), 'single user' );
		$this->assertFalse( $this->allows( 'GET', '/wp/v2/comments/5' ), 'single comment' );
		// Revisions and block trees use the post type item routes.
		$this->assertTrue( $this->allows( 'GET', '/wp/v2/posts/5/revisions' ) );
	}

	public function test_preset_stays_narrow(): void {
		$this->assertFalse( $this->allows( 'POST', '/wp/v2/users/1' ), 'users' );
		$this->assertFalse( $this->allows( 'GET', '/wp/v2/users/me' ), 'users/me is not an MCP dispatch' );
		$this->assertFalse( $this->allows( 'POST', '/wp/v2/settings' ), 'settings' );
		$this->assertFalse( $this->allows( 'POST', '/wp/v2/plugins' ), 'plugins' );
		$this->assertFalse( $this->allows( 'POST', '/wp/v2/posts-evil' ), 'sibling route' );
		$this->assertFalse( $this->allows( 'POST', '/ai-site-connector/v1/health' ), 'wrong method on a GET tool' );
		$this->assertFalse( $this->allows( 'DELETE', '/ai-site-connector/v1/redirects' ), 'DELETE on a plugin route' );
		foreach ( \AI_Site_Connector_MCP_Server::dispatched_scopes() as $scope ) {
			$this->assertNotSame( '*', $scope['method'], 'wildcard method in ' . $scope['route'] );
			$this->assertNotSame( '/*', $scope['route'], 'catch-all route' );
			$this->assertNotSame( '/ai-site-connector/v1/*', $scope['route'], 'whole plugin namespace' );
		}
	}

	private static function parse( $raw ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_Admin_Page', 'parse_scopes_input' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		}
		return $m->invoke( null, $raw );
	}

	public function test_preset_checkbox_expands_to_ordinary_scopes_on_save(): void {
		$out = self::parse( array( 'preset:' . \AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		$this->assertIsArray( $out );
		$this->assertEqualsCanonicalizing( \AI_Site_Connector_MCP_Server::dispatched_scopes(), $out );
		foreach ( $out as $scope ) {
			$this->assertSame( array( 'method', 'route' ), array_keys( $scope ) );
		}
	}

	public function test_single_scope_presets_still_parse_alongside_a_multi_scope_preset(): void {
		$out = self::parse( array( 'GET:/wp/v2/users/me', 'preset:' . \AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		$this->assertSame( array( 'method' => 'GET', 'route' => '/wp/v2/users/me' ), $out[0] );
		$this->assertCount( 1 + count( \AI_Site_Connector_MCP_Server::dispatched_scopes() ), $out );
	}

	public function test_unknown_preset_fails_closed_instead_of_leaving_the_password_unrestricted(): void {
		$out = self::parse( array( 'preset:no_such_preset' ) );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'asc_unknown_scope_preset', $out->get_error_code() );
	}

	public function test_advanced_scope_input_refuses_unknown_methods_and_empty_routes(): void {
		foreach ( array(
			'GTE:/wp/v2/posts',
			"GET,POST:/wp/v2/posts\nGET:/wp/v2/pages",
			'[{"method":"READ","route":"/wp/v2/posts"}]',
			'[{"method":"GET","route":""}]',
		) as $raw ) {
			$out = self::parse( $raw );
			$this->assertInstanceOf( \WP_Error::class, $out, $raw );
			$this->assertSame( 'invalid_scopes', $out->get_error_code(), $raw );
		}
		$this->assertSame( array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ), self::parse( '[{"method":"get","route":"wp/v2/posts"}]' ) );
	}

	public function test_presets_filter_receives_the_mcp_preset_and_legacy_presets_are_unchanged(): void {
		$m = new \ReflectionMethod( 'AI_Site_Connector_Admin_App_Passwords', 'scope_presets' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$presets = $m->invoke( null );
		$mcp     = array_values(
			array_filter(
				$presets,
				static function ( $p ) {
					return isset( $p['id'] ) && \AI_Site_Connector_Admin_Page::MCP_PRESET_ID === $p['id'];
				}
			)
		);
		$this->assertCount( 1, $mcp );
		$this->assertSame( 'POST', $mcp[0]['method'] );
		$this->assertSame( '/ai-site-connector/v1/mcp', $mcp[0]['route'] );
		foreach ( $presets as $p ) {
			if ( empty( $p['scopes'] ) ) {
				$this->assertArrayHasKey( 'method', $p );
				$this->assertArrayHasKey( 'route', $p );
			}
		}
		$this->assertSame( '*', $presets[7]['method'] );
		$this->assertSame( '/ai-site-connector/v1/*', $presets[7]['route'] );
	}
}
