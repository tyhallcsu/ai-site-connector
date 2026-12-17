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
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		$user        = \Mockery::mock( 'WP_User' );
		$user->ID    = self::USER;
		$user->roles = array();
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $s ) { return rtrim( (string) $s, '/\\' ); } ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_options'] );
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
}
