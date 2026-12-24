<?php
/**
 * One access model for tools (round 5, asc6-tools): tool_access() applies
 * the Application Password's route scopes (R5API-01), resolves routes from
 * a per-request memo (R5API-02), GET /tools reports the same verdict as
 * MCP tools/list (R5API-03), and the tools.listChanged fingerprint moves
 * with scopes and ACF/WooCommerce activation (R5API-04) and with the
 * password's expiry, IP allowlist and site allowlist (R5SEC-19).
 *
 * Each test defines rest_get_server() through WP_Mock, so each runs in its
 * own process: other suites rely on that function being absent.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Minimal REST server double that counts get_routes() calls.
 */
class ToolAccessFakeServer {
	/** @var int */
	public $calls = 0;
	/** @var array */
	public $routes = array();

	public function get_routes() {
		++$this->calls;
		return $this->routes;
	}
}

class ToolAccessModelTest extends TestCase {

	const UUID = 'TEST_FAKE_UUID';
	const USER = 7;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'params', 'app-password-meta', 'app-password-resolver', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-read.php';
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		$GLOBALS['asc_ut_user_meta'] = array();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_REST_Controller::reset_route_memo();
		$GLOBALS['asc_ut_options'] = array();
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $key, $default = false ) {
					return array_key_exists( $key, $GLOBALS['asc_ut_options'] ) ? $GLOBALS['asc_ut_options'][ $key ] : $default;
				},
			)
		);
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		$GLOBALS['asc_ut_denied_caps'] = array();
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'return' => static function ( $cap ) {
					return ! in_array( $cap, $GLOBALS['asc_ut_denied_caps'], true );
				},
			)
		);
		$user        = \Mockery::mock( 'WP_User' );
		$user->ID    = self::USER;
		$user->roles = array();
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $s ) { return rtrim( (string) $s, '/\\' ); } ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_options'], $GLOBALS['asc_ut_denied_caps'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/**
	 * A server whose plugin routes all pass their permission callback.
	 *
	 * @param string[] $paths Routes under the plugin namespace.
	 * @return ToolAccessFakeServer
	 */
	private function server( array $paths ) {
		$server = new ToolAccessFakeServer();
		foreach ( $paths as $path ) {
			$server->routes[ '/ai-site-connector/v1' . $path ] = array(
				array(
					'methods'             => array( 'GET' => true, 'POST' => true ),
					'permission_callback' => static function () {
						return true;
					},
				),
			);
		}
		// Plenty of foreign routes, as on a WooCommerce site.
		for ( $i = 0; $i < 300; $i++ ) {
			$server->routes[ '/wc/v3/thing' . $i . '/(?P<id>[\d]+)' ] = array( array( 'methods' => array( 'GET' => true ) ) );
		}
		WP_Mock::userFunction( 'rest_get_server', array( 'return' => $server ) );
		return $server;
	}

	/**
	 * Sign in with an Application Password limited to $scopes.
	 *
	 * @param array $scopes Stored route scopes.
	 */
	private function scoped_password( array $scopes, $app_id = '' ) {
		$GLOBALS['asc_ut_user_meta'][ self::USER ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array(
			self::UUID => array( 'scopes' => $scopes ),
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => $app_id ) );
	}

	/**
	 * Register the post and page post types (REST-enabled, public).
	 */
	private function post_types() {
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post', 'page' => 'page' ) ) );
		WP_Mock::userFunction(
			'get_post_type_object',
			array(
				'return' => static function ( $type ) {
					if ( ! in_array( $type, array( 'post', 'page' ), true ) ) {
						return null;
					}
					return (object) array(
						'name'         => $type,
						'rest_base'    => $type . 's',
						'show_in_rest' => true,
						'public'       => true,
					);
				},
			)
		);
	}

	private static function tool( $route, $method = 'GET' ) {
		return array(
			'name'       => trim( $route, '/' ),
			'permission' => '',
			'method'     => $method,
			'route'      => $route,
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_scoped_password_marks_out_of_scope_tools_unavailable(): void {
		$this->server( array( '/health', '/site-info', '/content/snapshots/(?P<id>[\d]+)' ) );
		$this->scoped_password(
			array(
				array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/site-info' ),
				array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/content/snapshots/*' ),
				array( 'method' => 'GET', 'route' => '/wp/v2/pages' ),
			)
		);
		$c = 'AI_Site_Connector_REST_Controller';

		$out = $c::tool_access( self::tool( '/health' ) );
		$this->assertFalse( $out['allowed'] );
		$this->assertSame( 'scope_off', $out['reason'] );

		$this->assertTrue( $c::tool_access( self::tool( '/site-info' ) )['allowed'] );
		$this->assertTrue( $c::tool_access( self::tool( '/content/snapshots/<id>' ) )['allowed'] );
		// Method matters: a GET scope does not cover POST.
		$this->assertSame( 'scope_off', $c::tool_access( self::tool( '/site-info', 'POST' ) )['reason'] );

		// Core-route tools: any one candidate route in scope is enough.
		$core = array(
			'permission' => '',
			'scope'      => array( 'method' => 'GET', 'routes' => array( '/wp/v2/posts', '/wp/v2/pages' ) ),
		);
		$this->assertTrue( $c::tool_access( $core )['allowed'] );
		$core['scope']['routes'] = array( '/wp/v2/posts' );
		$this->assertSame( 'scope_off', $c::tool_access( $core )['reason'] );

		// Without an Application Password nothing is scoped.
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$this->assertTrue( $c::tool_access( self::tool( '/health' ) )['allowed'] );
		$this->assertTrue( $c::tool_access( $core )['allowed'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_read_only_mode_marks_core_write_tools_for_ai_credentials(): void {
		$GLOBALS['asc_ut_options'][ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = true;
		$this->server( array( '/health' ) );
		$this->scoped_password( array(), \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$write = array(
			'permission' => '',
			'scope'      => array( 'method' => 'POST', 'routes' => array( '/wp/v2/posts' ) ),
		);
		$out   = \AI_Site_Connector_REST_Controller::tool_access( $write );
		$this->assertFalse( $out['allowed'] );
		$this->assertSame( 'read_only_mode', $out['reason'] );
		// Reads and plugin routes are left to their own gates.
		$write['scope']['method'] = 'GET';
		$this->assertTrue( \AI_Site_Connector_REST_Controller::tool_access( $write )['allowed'] );
		$this->assertTrue( \AI_Site_Connector_REST_Controller::tool_access( self::tool( '/health', 'POST' ) )['allowed'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unscoped_password_is_not_restricted(): void {
		$this->server( array( '/health' ) );
		$this->scoped_password( array() );
		$this->assertTrue( \AI_Site_Connector_REST_Controller::tool_access( self::tool( '/health' ) )['allowed'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_route_map_is_read_once_for_many_tools(): void {
		$paths  = array();
		$tools  = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$paths[] = '/tool' . $i . '/(?P<id>[\d]+)';
			$tools[] = self::tool( '/tool' . $i . '/<id>' );
		}
		$server = $this->server( $paths );
		foreach ( array( 1, 2 ) as $pass ) {
			foreach ( $tools as $tool ) {
				$this->assertTrue( \AI_Site_Connector_REST_Controller::tool_access( $tool )['allowed'], 'pass ' . $pass );
			}
		}
		$this->assertSame( 1, $server->calls, 'get_routes() ran once for 100 checks' );
		$this->assertSame( 1, \AI_Site_Connector_REST_Controller::route_memo_builds() );
		// An unknown route is still refused (and memoized as such).
		$this->assertSame( 'wp_cap', \AI_Site_Connector_REST_Controller::tool_access( self::tool( '/missing' ) )['reason'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_permission_callback_still_runs_on_every_check(): void {
		$allow  = true;
		$server = new ToolAccessFakeServer();
		$server->routes['/ai-site-connector/v1/health'] = array(
			array(
				'methods'             => array( 'GET' => true ),
				'permission_callback' => static function () use ( &$allow ) {
					return $allow;
				},
			),
		);
		WP_Mock::userFunction( 'rest_get_server', array( 'return' => $server ) );
		$this->assertTrue( \AI_Site_Connector_REST_Controller::tool_access( self::tool( '/health' ) )['allowed'] );
		$allow = false;
		$this->assertSame( 'wp_cap', \AI_Site_Connector_REST_Controller::tool_access( self::tool( '/health' ) )['reason'] );
		$this->assertSame( 1, $server->calls );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_get_tools_reports_the_same_verdict_as_tool_access(): void {
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return' => static function ( $data ) { return $data; } ) );
		$this->post_types();
		$catalog = \AI_Site_Connector_REST_Controller::tools_catalog();
		$paths   = array();
		foreach ( $catalog as $tool ) {
			$paths[] = preg_replace( '/<[a-z_]+>/', '(?P<id>[\d]+)', $tool['route'] );
		}
		$this->server( array_unique( $paths ) );
		$this->scoped_password( array( array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/me/capabilities' ) ) );

		$out = \AI_Site_Connector_REST_Read::route_tools_list( new \WP_REST_Request( 'GET', '/ai-site-connector/v1/tools' ) );
		$by  = array();
		foreach ( $out['tools'] as $tool ) {
			$by[ $tool['name'] ] = $tool;
		}
		$this->assertTrue( $by['whoami']['allowed'] );
		$this->assertSame( '', $by['whoami']['reason'] );
		$this->assertFalse( $by['health']['allowed'], 'out-of-scope tool must not be allowed' );
		$this->assertSame( 'scope_off', $by['health']['reason'] );
		foreach ( $catalog as $tool ) {
			$access = \AI_Site_Connector_REST_Controller::tool_access( $tool );
			$this->assertSame( $access['allowed'], $by[ $tool['name'] ]['allowed'], $tool['name'] );
			$this->assertSame( $access['reason'], $by[ $tool['name'] ]['reason'], $tool['name'] );
			$this->assertSame( $access['dry_run_only'], $by[ $tool['name'] ]['dry_run_only'], $tool['name'] );
		}
	}

	/**
	 * R21SEC-03: GET /tools is open to any signed-in user, so when the AI
	 * client last connected (admin operational data) is only shown to
	 * manage_options callers.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_get_tools_shows_last_request_only_to_admins(): void {
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return' => static function ( $data ) { return $data; } ) );
		$this->post_types();
		$this->server( array( '/me/capabilities' ) );
		$GLOBALS['asc_ut_options'][ \AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION ] = '2026-12-24T10:00:00+00:00';

		$admin = \AI_Site_Connector_REST_Read::route_tools_list( new \WP_REST_Request( 'GET', '/ai-site-connector/v1/tools' ) );
		$this->assertSame( '2026-12-24T10:00:00+00:00', $admin['last_successful_request'] );

		$GLOBALS['asc_ut_denied_caps'] = array( 'manage_options' );
		\AI_Site_Connector_REST_Controller::reset_route_memo();
		$subscriber = \AI_Site_Connector_REST_Read::route_tools_list( new \WP_REST_Request( 'GET', '/ai-site-connector/v1/tools' ) );
		$this->assertArrayNotHasKey( 'last_successful_request', $subscriber, 'a subscriber must not see when the AI client last connected' );
		$this->assertArrayHasKey( 'tools', $subscriber );
		$this->assertArrayHasKey( 'read_only_mode', $subscriber );
	}

	/**
	 * R5API-25: GET /tools also lists the MCP-only tools (the core /wp/v2
	 * proxies and the in-process read tools) with surface=mcp, the core
	 * route each mirrors and the same scope verdict MCP tools/list gives;
	 * catalog entries say whether they are REST-only or on both surfaces.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_get_tools_lists_mcp_only_tools_with_surface_and_core_route(): void {
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return' => static function ( $data ) { return $data; } ) );
		$this->post_types();
		$catalog = \AI_Site_Connector_REST_Controller::tools_catalog();
		$paths   = array( '/mcp' );
		foreach ( $catalog as $tool ) {
			$paths[] = preg_replace( '/<[a-z_]+>/', '(?P<id>[\d]+)', $tool['route'] );
		}
		$this->server( array_unique( $paths ) );
		$this->scoped_password(
			array(
				array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/me/capabilities' ),
				array( 'method' => 'POST', 'route' => '/ai-site-connector/v1/mcp' ),
				array( 'method' => 'GET', 'route' => '/wp/v2/users' ),
				array( 'method' => 'GET', 'route' => '/wp/v2/pages' ),
			)
		);

		$out = \AI_Site_Connector_REST_Read::route_tools_list( new \WP_REST_Request( 'GET', '/ai-site-connector/v1/tools' ) );
		$by  = array();
		foreach ( $out['tools'] as $tool ) {
			$this->assertArrayNotHasKey( $tool['name'], $by, 'duplicate GET /tools name ' . $tool['name'] );
			$by[ $tool['name'] ] = $tool;
		}

		$mcp_only = array_merge(
			array_column( \AI_Site_Connector_MCP_Server::core_tools(), 'name' ),
			array_column( \AI_Site_Connector_MCP_Read_Tools::definitions(), 'name' )
		);
		$this->assertCount( 11, $mcp_only );
		$this->assertSame( count( $catalog ) + count( $mcp_only ), count( $out['tools'] ) );
		foreach ( $mcp_only as $name ) {
			$this->assertArrayHasKey( $name, $by, $name . ' missing from GET /tools' );
			$this->assertSame( 'mcp', $by[ $name ]['surface'], $name );
			$this->assertSame( $name, $by[ $name ]['mcp_tool'], $name );
			$this->assertArrayHasKey( $name, \AI_Site_Connector_REST_Read::MCP_ONLY_CORE_ROUTES, $name . ' has no core route' );
			$this->assertStringStartsWith( '/wp/v2/', $by[ $name ]['core_route'], $name );
			$this->assertSame( $by[ $name ]['core_route'], $by[ $name ]['core_routes'][0], $name );
			$this->assertArrayNotHasKey( 'route', $by[ $name ], $name . ' has no plugin route' );
			$this->assertSame( 'object', $by[ $name ]['input_schema']['type'], $name );
			foreach ( array( 'allowed', 'reason', 'dry_run_only', 'permission', 'read_only', 'risk_level', 'description', 'title' ) as $key ) {
				$this->assertArrayHasKey( $key, $by[ $name ], $name . '.' . $key );
			}
		}
		$this->assertSame( array_keys( \AI_Site_Connector_REST_Read::MCP_ONLY_CORE_ROUTES ), array_values( array_intersect( array_keys( \AI_Site_Connector_REST_Read::MCP_ONLY_CORE_ROUTES ), $mcp_only ) ), 'stale core route entry' );

		$this->assertSame( array( '/wp/v2/block-patterns/patterns', '/wp/v2/blocks', '/wp/v2/template-parts', '/wp/v2/templates' ), $by['wp_list_block_parts']['core_routes'] );
		$this->assertSame( 'POST', $by['wp_create_post']['method'] );
		$this->assertSame( '/wp/v2/posts', $by['wp_create_post']['core_route'] );
		$this->assertSame( 'high', $by['wp_update_post']['risk_level'] );
		$this->assertSame( 'read', $by['wp_list_posts']['risk_level'] );

		// Same scope verdict as MCP tools/list: fixed core routes outside the
		// password's scopes are refused, the one in scope is not.
		$this->assertFalse( $by['wp_list_comments']['allowed'] );
		$this->assertSame( 'scope_off', $by['wp_list_comments']['reason'] );
		$this->assertSame( 'scope_off', $by['wp_list_menus']['reason'] );
		$this->assertTrue( $by['wp_list_users']['allowed'] );
		$this->assertSame( '', $by['wp_list_users']['reason'] );
		// Post tools: any post type route in scope is enough (as for MCP);
		// the write proxies need a POST scope, which this password lacks.
		$this->assertTrue( $by['wp_list_posts']['allowed'] );
		$this->assertTrue( $by['wp_list_pages']['allowed'] );
		$this->assertSame( 'scope_off', $by['wp_create_post']['reason'] );
		$this->assertSame( 'scope_off', $by['wp_get_post']['reason'] );

		foreach ( $catalog as $tool ) {
			$this->assertSame( empty( $tool['mcp']['name'] ) ? 'rest' : 'both', $by[ $tool['name'] ]['surface'], $tool['name'] );
		}
	}

	/**
	 * R19API-03: with AI_SITE_CONNECTOR_MCP_DISABLE no tool is reachable
	 * over MCP, so GET /tools reports every catalog tool as REST-only, with
	 * no mcp_tool, and lists no MCP-only tools.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_get_tools_reports_rest_only_when_mcp_is_disabled_r19api03(): void {
		define( 'AI_SITE_CONNECTOR_MCP_DISABLE', true );
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return' => static function ( $data ) { return $data; } ) );
		$this->post_types();
		$catalog = \AI_Site_Connector_REST_Controller::tools_catalog();
		$paths   = array();
		foreach ( $catalog as $tool ) {
			$paths[] = preg_replace( '/<[a-z_]+>/', '(?P<id>[\d]+)', $tool['route'] );
		}
		$this->server( array_unique( $paths ) );

		$out = \AI_Site_Connector_REST_Read::route_tools_list( new \WP_REST_Request( 'GET', '/ai-site-connector/v1/tools' ) );
		$this->assertCount( count( $catalog ), $out['tools'], 'no MCP-only tools' );
		$with_mcp = 0;
		foreach ( $catalog as $tool ) {
			$with_mcp += empty( $tool['mcp']['name'] ) ? 0 : 1;
		}
		$this->assertGreaterThan( 0, $with_mcp, 'the catalog has MCP-mapped tools to check' );
		foreach ( $out['tools'] as $tool ) {
			$this->assertSame( 'rest', $tool['surface'], $tool['name'] );
			$this->assertArrayNotHasKey( 'mcp_tool', $tool, $tool['name'] );
		}
	}

	/**
	 * R5API-25: an MCP-only tool is reachable only through POST /mcp, so a
	 * password scoped to its core route but not to the MCP endpoint sees
	 * it as scope_off in GET /tools.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_get_tools_mcp_only_tools_need_the_mcp_endpoint_scope(): void {
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return' => static function ( $data ) { return $data; } ) );
		$this->post_types();
		$this->server( array( '/mcp', '/me/capabilities' ) );
		$this->scoped_password( array( array( 'method' => 'GET', 'route' => '/wp/v2/users' ) ) );

		$out = \AI_Site_Connector_REST_Read::route_tools_list( new \WP_REST_Request( 'GET', '/ai-site-connector/v1/tools' ) );
		$by  = array_column( $out['tools'], null, 'name' );
		$this->assertFalse( $by['wp_list_users']['allowed'] );
		$this->assertSame( 'scope_off', $by['wp_list_users']['reason'] );
		$this->assertFalse( $by['wp_list_users']['dry_run_only'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_list_changed_fingerprint_moves_with_scopes_and_integrations(): void {
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		$f = 'AI_Site_Connector_MCP_List_Changed';

		$this->scoped_password( array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) );
		$base = $f::fingerprint();
		$this->assertSame( $base, $f::fingerprint(), 'stable' );

		$this->scoped_password( array( array( 'method' => 'GET', 'route' => '/wp/v2/pages' ) ) );
		$this->assertNotSame( $base, $f::fingerprint(), 'scope edit' );

		$this->scoped_password( array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) );
		$this->assertSame( $base, $f::fingerprint(), 'scope restored' );

		WP_Mock::onFilter( 'ai_site_connector_acf_active' )->with( false )->reply( true );
		$acf = $f::fingerprint();
		$this->assertNotSame( $base, $acf, 'ACF activation' );

		WP_Mock::onFilter( 'ai_site_connector_woocommerce_active' )->with( false )->reply( true );
		$this->assertNotSame( $acf, $f::fingerprint(), 'WooCommerce activation' );
	}

	/**
	 * Store extras for the signed-in password.
	 *
	 * @param array $extras Extras blob.
	 */
	private function password_extras( array $extras ) {
		$GLOBALS['asc_ut_user_meta'][ self::USER ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array( self::UUID => $extras );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => '' ) );
	}

	/**
	 * R5SEC-19: editing a password's expiry, IP allowlist or site allowlist
	 * moves the fingerprint; usage counters do not.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_list_changed_fingerprint_moves_with_expiry_ip_and_site_allowlists(): void {
		$f      = 'AI_Site_Connector_MCP_List_Changed';
		$scopes = array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) );
		$base   = array(
			'scopes'       => $scopes,
			'ip_allowlist' => array( '192.0.2.0/24' ),
			'blog_ids'     => array( 1 ),
			'expires_at'   => 2000000000,
		);

		$this->password_extras( $base );
		$fp = $f::fingerprint();

		$this->password_extras( array_merge( $base, array( 'usage' => array( 'requests' => 99 ), 'last_used' => 123, 'reminder_sent' => true ) ) );
		$this->assertSame( $fp, $f::fingerprint(), 'usage counters and reminder flags do not move it' );

		$this->password_extras( array_merge( $base, array( 'expires_at' => 2000000001 ) ) );
		$this->assertNotSame( $fp, $f::fingerprint(), 'expiry edit' );

		$this->password_extras( array_merge( $base, array( 'expires_at' => null ) ) );
		$this->assertNotSame( $fp, $f::fingerprint(), 'expiry removed' );

		$this->password_extras( array_merge( $base, array( 'ip_allowlist' => array( '192.0.2.0/24', '198.51.100.7/32' ) ) ) );
		$this->assertNotSame( $fp, $f::fingerprint(), 'IP allowlist widened' );

		$this->password_extras( array_merge( $base, array( 'ip_allowlist' => array() ) ) );
		$this->assertNotSame( $fp, $f::fingerprint(), 'IP allowlist cleared' );

		$this->password_extras( array_merge( $base, array( 'blog_ids' => array( 1, 2 ) ) ) );
		$this->assertNotSame( $fp, $f::fingerprint(), 'site allowlist edit' );

		$this->password_extras( array_merge( $base, array( 'scopes' => array() ) ) );
		$this->assertNotSame( $fp, $f::fingerprint(), 'scopes cleared' );

		$this->password_extras( array_merge( $base, array( 'ip_allowlist' => array( '192.0.2.0/24', '192.0.2.0/24' ) ) ) );
		$this->assertSame( $fp, $f::fingerprint(), 'order and duplicates do not move it' );
	}

	/**
	 * R5SEC-19: narrowing a password's scopes after the client listed tools
	 * queues notifications/tools/list_changed on its next SSE-capable call.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_narrowing_scopes_after_tools_list_notifies_the_client(): void {
		$GLOBALS['asc_ut_transients'] = array();
		WP_Mock::userFunction(
			'get_transient',
			array(
				'return' => static function ( $key ) {
					return isset( $GLOBALS['asc_ut_transients'][ $key ] ) ? $GLOBALS['asc_ut_transients'][ $key ] : false;
				},
			)
		);
		WP_Mock::userFunction(
			'set_transient',
			array(
				'return' => static function ( $key, $value ) {
					$GLOBALS['asc_ut_transients'][ $key ] = $value;
					return true;
				},
			)
		);
		$f   = 'AI_Site_Connector_MCP_List_Changed';
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );

		$this->password_extras( array( 'scopes' => array( array( 'method' => '*', 'route' => '/wp/v2/*' ) ), 'expires_at' => 2000000000 ) );
		$f::observe( $req, 'tools/list' );
		$f::observe( $req, 'tools/call' );
		$this->assertSame( array(), $f::pending(), 'nothing changed yet' );

		$this->password_extras( array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ), 'expires_at' => 2000000000 ) );
		$f::observe( $req, 'tools/call' );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed' ) ), $f::pending(), 'scope narrowed' );

		$this->password_extras( array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ), 'expires_at' => 1900000000 ) );
		$f::observe( $req, 'tools/call' );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed' ) ), $f::pending(), 'expiry shortened' );

		$f::observe( $req, 'tools/call' );
		$this->assertSame( array(), $f::pending(), 'told once' );
		unset( $GLOBALS['asc_ut_transients'] );
	}

	/**
	 * R23QA-01: dry runs of the content-editing tools need read_content
	 * (R22SEC-04), so with it off a dry-run-only tool is refused, and the
	 * batch tool (every call runs a dry run) is refused even with
	 * write_content on. update_content with write_content on stays usable
	 * for real runs.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_dry_run_read_requirement_is_part_of_the_access_model_r23qa01(): void {
		$this->post_types();
		$by = array();
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			$by[ $tool['name'] ] = $tool;
		}
		$names = array( 'update_content', 'rollback_content', 'edit_block', 'search_replace_content', 'batch_update_content', 'trash_content', 'update_media_metadata' );
		$paths = array();
		foreach ( $names as $name ) {
			$this->assertSame( array( \AI_Site_Connector_Permissions::TOOL_READ_CONTENT ), $by[ $name ]['dry_permissions'], $name );
			$paths[] = $by[ $name ]['route'];
		}
		$this->assertTrue( $by['batch_update_content']['dry_run_always'] );
		$this->server( $paths );
		$this->scoped_password( array() );
		$key = \AI_Site_Connector_Permissions::OPTION_KEY;

		// read_content off, write_content off: nothing works, not even dry runs.
		$GLOBALS['asc_ut_options'][ $key ] = array( 'read_content' => false, 'write_content' => false, 'upload_media' => false );
		foreach ( $names as $name ) {
			$out = \AI_Site_Connector_REST_Controller::tool_access( $by[ $name ] );
			$this->assertFalse( $out['allowed'], $name );
			$this->assertFalse( $out['dry_run_only'], $name );
			$this->assertSame( 'read_content:whitelist_off', $out['reason'], $name );
		}

		// read_content off, write_content on: real runs work, the batch never does.
		$GLOBALS['asc_ut_options'][ $key ] = array( 'read_content' => false, 'write_content' => true );
		$out = \AI_Site_Connector_REST_Controller::tool_access( $by['update_content'] );
		$this->assertTrue( $out['allowed'] );
		$this->assertFalse( $out['dry_run_only'] );
		$out = \AI_Site_Connector_REST_Controller::tool_access( $by['batch_update_content'] );
		$this->assertFalse( $out['allowed'] );
		$this->assertSame( 'read_content:whitelist_off', $out['reason'] );
		$this->assertFalse( \AI_Site_Connector_REST_Controller::tool_permitted( $by['batch_update_content'] ) );
		// A restore needs only write_content, so trash_content stays usable
		// with destructive_operations off; its dry runs need read_content,
		// which is off, so it is not dry-run-only (review D1).
		$out = \AI_Site_Connector_REST_Controller::tool_access( $by['trash_content'] );
		$this->assertTrue( $out['allowed'] );
		$this->assertFalse( $out['dry_run_only'] );
		$this->assertSame( 'destructive_operations:whitelist_off', $out['reason'] );
		$this->assertTrue( \AI_Site_Connector_REST_Controller::tool_permitted( $by['update_content'] ) );

		// read_content on, write_content off: dry runs only, as before.
		$GLOBALS['asc_ut_options'][ $key ] = array( 'read_content' => true, 'write_content' => false );
		foreach ( array( 'update_content', 'rollback_content', 'edit_block', 'search_replace_content', 'batch_update_content' ) as $name ) {
			$out = \AI_Site_Connector_REST_Controller::tool_access( $by[ $name ] );
			$this->assertTrue( $out['allowed'], $name );
			$this->assertTrue( $out['dry_run_only'], $name );
			$this->assertSame( 'write_content:whitelist_off', $out['reason'], $name );
		}
	}

	/**
	 * Review D1 (PR #427): with read_content off, write_content on and
	 * destructive_operations off, trash_content dry runs are refused by the
	 * new read gate (R23SEC-02) while a real restore works, so the tool must
	 * not be flagged "DRY RUNS ONLY; dry_run=false will be refused".
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_trash_not_flagged_dry_run_only_when_its_dry_runs_are_refused_review_d1(): void {
		$this->post_types();
		$by = array();
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			$by[ $tool['name'] ] = $tool;
		}
		$this->server( array( $by['trash_content']['route'] ) );
		$this->scoped_password( array() );
		$GLOBALS['asc_ut_options'][ \AI_Site_Connector_Permissions::OPTION_KEY ] = array( 'read_content' => false, 'write_content' => true );
		$out = \AI_Site_Connector_REST_Controller::tool_access( $by['trash_content'] );
		$this->assertFalse( $out['dry_run_only'], 'dry runs need read_content, which is off; a real restore works' );
	}

	/**
	 * Review r2 D2 (PR #427): a search_replace_content real run needs a
	 * plan_token that only a dry run mints (verify() refuses any other), and
	 * dry runs need read_content (R22SEC-04). With read_content off and
	 * write_content on every use is refused, like batch_update_content, so
	 * tool_access must not report it allowed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_search_replace_refused_without_read_content_review_r2_d2(): void {
		$this->post_types();
		$by = array();
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			$by[ $tool['name'] ] = $tool;
		}
		$this->server( array( $by['search_replace_content']['route'] ) );
		$this->scoped_password( array() );
		$GLOBALS['asc_ut_options'][ \AI_Site_Connector_Permissions::OPTION_KEY ] = array( 'read_content' => false, 'write_content' => true );
		$out = \AI_Site_Connector_REST_Controller::tool_access( $by['search_replace_content'] );
		$this->assertFalse( $out['allowed'], 'no dry run, so no plan_token, so no real run either' );
		$this->assertSame( 'read_content:whitelist_off', $out['reason'] );
	}
}
