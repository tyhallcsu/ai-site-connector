<?php
/**
 * R35SEC-01: AI clients cannot install, activate, deactivate or delete
 * any plugin through core's /wp/v2/plugins routes (default deny), since
 * an installed plugin can run code that switches the connector off. The
 * ai_site_connector_allow_ai_plugin_management filter opts other plugins
 * back in; the connector itself stays protected (R34SEC-01).
 *
 * R48SEC-01: Application Passwords with restrictions (expiry, scopes, IP
 * or site allowlist) are refused the same way, whatever their app_id, as
 * the site guard mu-plugin refuses them.
 *
 * R62SEC-02: WooCommerce's own plugin and theme install and activate
 * routes (/wc-admin/plugins, /wc-admin/themes and others) are held to the same rule.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SecurityR35SecTest extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	protected function setUp(): void {
		WP_Mock::setUp();
		if ( ! defined( 'AI_SITE_CONNECTOR_BASENAME' ) ) {
			define( 'AI_SITE_CONNECTOR_BASENAME', 'ai-site-connector/ai-site-connector.php' );
		}
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'idempotency', 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$me               = new \WP_User();
		$me->ID           = self::USER;
		$me->user_login   = 'aiop';
		$me->display_name = 'aiop';
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Sign this PHP request in as an OAuth Bearer AI client. */
	private function ai_client(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** Sign this PHP request in with an Application Password the plugin minted. */
	private function ai_app_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** @return array<int, array{0: string, 1: string, 2: array<string, string>}> Plugin writes that are not about the connector. */
	private static function plugin_writes(): array {
		return array(
			// Install from wordpress.org, and activate it in one go.
			array( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets', 'status' => 'active' ) ),
			array( 'POST', '/wp/v2/plugins/', array( 'slug' => 'code-snippets' ) ),
			array( 'post', '/WP/V2/Plugins', array( 'slug' => 'code-snippets' ) ),
			array( 'POST', 'wp/v2/plugins', array( 'slug' => 'code-snippets' ) ),
			array( 'POST', "/wp/v2/plugins\n", array( 'slug' => 'code-snippets' ) ),
			array( 'POST', '/wp/v2/plugin%73', array( 'slug' => 'code-snippets' ) ),
			// Activate, deactivate or delete another plugin.
			array( 'PUT', '/wp/v2/plugins/code-snippets/code-snippets', array( 'status' => 'active' ) ),
			array( 'POST', '/wp/v2/plugins/hello', array( 'status' => 'active' ) ),
			array( 'PATCH', '/wp/v2/plugins/akismet/akismet', array( 'status' => 'inactive' ) ),
			array( 'DELETE', '/wp/v2/plugins/hello', array() ),
			// R62SEC-02: WooCommerce's routes.
			array( 'POST', '/wc-admin/plugins/install', array( 'plugins' => 'code-snippets' ) ),
			array( 'put', '/WC-Admin/Plugins/Activate/', array( 'plugins' => 'code-snippets' ) ),
			array( 'PATCH', "wc-admin/plugins/activate\n", array( 'plugins' => 'code-snippets' ) ),
			array( 'POST', '/wc-admin/plugin%73/install', array( 'plugins' => 'code-snippets' ) ),
			array( 'POST', '/wc-admin/onboarding/plugins/install-and-activate', array( 'plugins' => array( 'code-snippets' ) ) ),
			array( 'POST', '/wc-admin/onboarding/plugins/install-and-activate-async', array( 'plugins' => array( 'code-snippets' ) ) ),
			array( 'POST', '/wc-admin/marketing/overview/activate-plugin', array( 'plugin' => 'code-snippets' ) ),
			array( 'POST', '/wc/v3/marketplace/subscriptions/activate', array( 'product_key' => 'TEST_FAKE_KEY' ) ),
			array( 'POST', '/wc/v3/marketplace/subscriptions/activate-plugin', array( 'product_key' => 'TEST_FAKE_KEY' ) ),
			array( 'POST', '/wc/v3/marketplace/subscriptions/auto-update', array( 'product_key' => 'TEST_FAKE_KEY', 'enabled' => '1' ) ),
			// Themes are code too.
			array( 'POST', '/wc-admin/themes', array() ),
			array( 'put', '/WC-Admin/Theme%73/', array() ),
			array( 'POST', '/wc-admin/onboarding/themes/install', array( 'theme' => 'some-theme' ) ),
			array( 'PATCH', "/wc-admin/onboarding/themes/activate\n", array( 'theme' => 'some-theme' ) ),
			// WooCommerce.com's product installer, in each version.
			array( 'POST', '/wccom-site/v1/installer', array() ),
			array( 'PUT', '/wccom-site/v3/installer', array( 'product-id' => '1' ) ),
			array( 'POST', '/wccom-site/v3/installer/reset', array( 'product-id' => '1' ) ),
			// An inbox note's button can install Jetpack.
			array( 'POST', '/wc-analytics/admin/notes/12/action/34', array() ),
		);
	}

	public function test_ai_client_cannot_install_or_activate_plugins(): void {
		$this->ai_client();
		foreach ( self::plugin_writes() as $case ) {
			$res = \AI_Site_Connector_Permissions::require_no_connector_plugin_change( $case[1], $case[0], $case[2] );
			$label = $case[0] . ' ' . $case[1];
			$this->assertInstanceOf( \WP_Error::class, $res, $label );
			$this->assertSame( 'ai_site_connector_plugin_protected', $res->get_error_code(), $label );
			$this->assertSame( 403, $res->get_error_data()['status'], $label );
			$this->assertSame( 'plugin_management', $res->get_error_data()['reason'], $label );
		}
	}

	/** The REST gate's answer to a request, whichever rule refuses it. */
	private function assert_gate_refuses( string $method, string $route, array $params ): void {
		$request = new \WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res, $method . ' ' . $route );
		$this->assertSame( 403, $res->get_error_data()['status'], $method . ' ' . $route );
	}

	/** WooCommerce's POST /wc-admin/themes unpacks an uploaded zip of PHP. */
	public function test_wc_theme_zip_upload_is_refused(): void {
		$this->ai_client();
		$this->assert_gate_refuses( 'POST', '/wc-admin/themes', array() );
	}

	/** WooCommerce's onboarding routes install and switch to any theme. */
	public function test_wc_onboarding_theme_install_and_activate_are_refused(): void {
		$this->ai_client();
		$this->assert_gate_refuses( 'POST', '/wc-admin/onboarding/themes/install', array( 'theme' => 'some-theme' ) );
		$this->assert_gate_refuses( 'POST', '/wc-admin/onboarding/themes/activate', array( 'theme' => 'some-theme' ) );
	}

	public function test_ai_app_password_cannot_install_plugins(): void {
		$this->ai_app_password();
		$res = \AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'plugin_management', $res->get_error_data()['reason'] );
	}

	/**
	 * Sign this PHP request in with an Application Password that is not the
	 * plugin's own (app_id) but carries the given restrictions.
	 *
	 * @param array<string, mixed> $extras Stored restrictions (expires_at, scopes, ip_allowlist, blog_ids).
	 */
	private function other_app_password( array $extras ): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'test-fake-uuid' => $extras ) ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** @return array<string, array<string, mixed>> One restriction of each kind the site guard counts. */
	private static function restrictions(): array {
		return array(
			'expires_at'   => array( 'expires_at' => time() + 3600 ),
			'scopes'       => array( 'scopes' => array( 'GET /wp/v2/*' ) ),
			'ip_allowlist' => array( 'ip_allowlist' => array( '203.0.113.7' ) ),
			'blog_ids'     => array( 'blog_ids' => array( 1 ) ),
		);
	}

	/** R48SEC-01: a restricted non-AI Application Password is refused like the site guard refuses it. */
	public function test_restricted_app_password_cannot_install_or_activate_plugins(): void {
		$this->other_app_password( array( 'scopes' => array( 'GET /wp/v2/*' ) ) );
		foreach ( self::plugin_writes() as $case ) {
			$res   = \AI_Site_Connector_Permissions::require_no_connector_plugin_change( $case[1], $case[0], $case[2] );
			$label = $case[0] . ' ' . $case[1];
			$this->assertInstanceOf( \WP_Error::class, $res, $label );
			$this->assertSame( 'ai_site_connector_plugin_protected', $res->get_error_code(), $label );
			$this->assertSame( 'plugin_management', $res->get_error_data()['reason'], $label );
			$this->assertStringContainsString( 'restricted Application Passwords', $res->get_error_message(), $label );
		}
		$res = \AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site-connector', 'PUT', array( 'status' => 'inactive' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'connector_plugin_change', $res->get_error_data()['reason'] );
	}

	/** R48SEC-01: each kind of restriction is enough on its own. */
	public function test_each_restriction_kind_refuses_plugin_install(): void {
		$meta = array();
		foreach ( self::restrictions() as $kind => $extras ) {
			$meta[ 'test-fake-' . $kind ] = $extras;
		}
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => $meta ) );
		foreach ( array_keys( self::restrictions() ) as $kind ) {
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-' . $kind, 'app_id' => 'some-other-app' ) );
			$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request(), $kind );
			$res = \AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets', 'status' => 'active' ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $kind );
			$this->assertSame( 'plugin_management', $res->get_error_data()['reason'], $kind );
		}
	}

	/** R48SEC-01: the REST gate refuses the restricted password before core runs the install. */
	public function test_rest_gate_refuses_restricted_app_password_install(): void {
		$this->other_app_password( array( 'expires_at' => time() + 3600 ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/plugins' );
		$request->set_body_params( array( 'slug' => 'code-snippets', 'status' => 'active' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_plugin_protected', $res->get_error_code() );
	}

	/** R48SEC-01: the allow filter opts a restricted password in for other plugins, never for the connector. */
	public function test_filter_opts_restricted_password_in_but_never_the_connector(): void {
		$this->other_app_password( array( 'scopes' => array( 'GET /wp/v2/*' ) ) );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_plugin_management' )
			->with( false, '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) )
			->reply( true );
		$p = \AI_Site_Connector_Permissions::class;
		$this->assertNull( $p::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) ) );
		$res = $p::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site-connector', 'PUT', array( 'status' => 'inactive' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'connector_plugin_change', $res->get_error_data()['reason'] );
	}

	/** R48SEC-01: an Application Password with no restrictions and another app_id may still manage plugins. */
	public function test_unrestricted_other_app_password_may_manage_plugins(): void {
		$this->other_app_password( array() );
		foreach ( self::plugin_writes() as $case ) {
			$this->assertNull( \AI_Site_Connector_Permissions::require_no_connector_plugin_change( $case[1], $case[0], $case[2] ), $case[0] . ' ' . $case[1] );
		}
	}

	public function test_rest_gate_refuses_installing_a_plugin(): void {
		$this->ai_client();
		$request = new \WP_REST_Request( 'POST', '/wp/v2/plugins' );
		$request->set_body_params( array( 'slug' => 'code-snippets', 'status' => 'active' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_plugin_protected', $res->get_error_code() );
		$this->assertNull( \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, new \WP_REST_Request( 'GET', '/wp/v2/plugins' ) ) );
	}

	public function test_reads_and_other_routes_stay_allowed(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertNull( $p::require_no_connector_plugin_change( '/wp/v2/plugins', $method ), $method );
			$this->assertNull( $p::require_no_connector_plugin_change( '/wp/v2/plugins/hello', $method ), $method );
			$this->assertNull( $p::require_no_connector_plugin_change( '/wc-admin/plugins/active', $method ), $method );
		}
		foreach ( array( '/wc-admin/pluginsx', '/wc-admin/themesx', '/wc-admin/onboarding/themesx', '/wc-analytics/admin/notes/12', '/wc-analytics/admin/notes/delete/12', '/wccom-site/v3/status', '/wc-admin/onboarding/profile', '/wc-admin/marketing/overview', '/wc/v3/marketplace/subscriptions/disconnect', '/wc/v3/products', '/wp/v2/pluginsx', '/wp/v2/posts', '/wp/v2/themes', '/ai-site-connector/v1/plugins' ) as $route ) {
			$this->assertNull( $p::require_no_connector_plugin_change( $route, 'POST' ), $route );
		}
	}

	public function test_other_sign_ins_may_manage_plugins(): void {
		foreach ( self::plugin_writes() as $case ) {
			$this->assertNull( \AI_Site_Connector_Permissions::require_no_connector_plugin_change( $case[1], $case[0], $case[2] ), $case[0] . ' ' . $case[1] );
		}
	}

	public function test_filter_opts_other_plugins_in_but_never_the_connector(): void {
		$this->ai_client();
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_plugin_management' )
			->with( false, '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) )
			->reply( true );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_plugin_management' )
			->with( false, '/wp/v2/plugins/ai-site-connector/ai-site-connector', 'PUT', array( 'status' => 'inactive' ) )
			->reply( true );
		$p = \AI_Site_Connector_Permissions::class;
		$this->assertNull( $p::require_no_connector_plugin_change( '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) ) );
		$res = $p::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site-connector', 'PUT', array( 'status' => 'inactive' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'connector_plugin_change', $res->get_error_data()['reason'] );
	}
}
