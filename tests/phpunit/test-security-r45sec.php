<?php
/**
 * R45SEC-01: AI clients and restricted Application Passwords cannot open
 * user registration, or set any option outside the settings allowlist,
 * through XML-RPC wp.setOptions.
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
class SecurityR45SecTest extends TestCase {

	const USER = 7;

	/** @var \wp_xmlrpc_server */
	private $server;

	protected function setUp(): void {
		WP_Mock::setUp();
		if ( ! defined( 'AI_SITE_CONNECTOR_BASENAME' ) ) {
			define( 'AI_SITE_CONNECTOR_BASENAME', 'ai-site-connector/ai-site-connector.php' );
		}
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once __DIR__ . '/fixtures/xmlrpc-set-options-stub.php';
		foreach ( array( 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$me     = new \WP_User();
		$me->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		WP_Mock::passthruFunction( 'wp_unslash' );

		$this->server                      = new \wp_xmlrpc_server();
		$GLOBALS['wp_xmlrpc_server']       = $this->server;
		$GLOBALS['asc_ut_pre_update_option'] = array( \AI_Site_Connector_Permissions::class, 'hold_xmlrpc_option_write' );
		$methods                           = \AI_Site_Connector_Permissions::wrap_xmlrpc_set_options( array( 'wp.setOptions' => 'this:wp_setOptions', 'wp.getOptions' => 'this:wp_getOptions' ) );
		$this->assertSame( array( \AI_Site_Connector_Permissions::class, 'xmlrpc_set_options' ), $methods['wp.setOptions'] );
		$this->assertSame( 'this:wp_getOptions', $methods['wp.getOptions'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_xmlrpc_server'], $GLOBALS['asc_ut_pre_update_option'], $_SERVER['HTTP_AUTHORIZATION'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Core signs the caller in with an Application Password inside wp.setOptions. */
	private function sign_in_with( string $app_id, $extras = array() ): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'test-fake-uuid' => $extras ) ) );
		$this->server->sign_in = static function () use ( $app_id ) {
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => $app_id ) );
		};
	}

	private function call( array $options ) {
		return \AI_Site_Connector_Permissions::xmlrpc_set_options( array( 1, 'aiop', 'TEST_FAKE_KEY', $options ) );
	}

	private function assert_refused( $res ): void {
		$this->assertInstanceOf( \IXR_Error::class, $res );
		$this->assertSame( 403, $res->code );
	}

	public function test_hooks_are_registered(): void {
		WP_Mock::expectFilterAdded( 'xmlrpc_methods', array( \AI_Site_Connector_Permissions::class, 'wrap_xmlrpc_set_options' ), PHP_INT_MAX, 1 );
		\AI_Site_Connector_Permissions::register_hooks();
		$this->addToAssertionCount( 1 );
	}

	public function test_refused_names_follow_the_settings_allowlist(): void {
		$p    = \AI_Site_Connector_Permissions::class;
		$opts = $this->server->blog_options;
		$this->assertSame( array(), $p::xmlrpc_settings_refused( array( 'blog_title' => 'Hi', 'blog_tagline' => 'x' ), $opts ) );
		$this->assertSame( array( 'users_can_register' ), $p::xmlrpc_settings_refused( array( 'blog_title' => 'Hi', 'users_can_register' => '1' ), $opts ) );
		$this->assertSame( array( 'thumbnail_size_w' ), $p::xmlrpc_settings_refused( array( 'thumbnail_size_w' => 1 ), $opts ) );
		// Names core skips (read-only or unknown) write nothing.
		$this->assertSame( array(), $p::xmlrpc_settings_refused( array( 'software_version' => 'x', 'blog_url' => 'https://attacker.example', 'no_such' => 1 ), $opts ) );
		// Without blog_options, every name must map.
		$this->assertSame( array( 'no_such' ), $p::xmlrpc_settings_refused( array( 'date_format' => 'Y', 'no_such' => 1 ) ) );
		$this->assertSame( array(), $p::xmlrpc_settings_refused( 'junk', $opts ) );
	}

	public function test_users_can_register_stays_refused_whatever_the_allowlist(): void {
		WP_Mock::onFilter( 'ai_site_connector_ai_settings_allowlist' )->with( \AI_Site_Connector_Permissions::AI_SETTINGS_ALLOWLIST )->reply( array( 'users_can_register', 'title' ) );
		$this->assertSame( array( 'users_can_register', 'blog_tagline' ), \AI_Site_Connector_Permissions::xmlrpc_settings_refused( array( 'users_can_register' => '1', 'blog_title' => 'x', 'blog_tagline' => 'y' ), $this->server->blog_options ) );
	}

	public function test_ai_credential_cannot_open_registration(): void {
		$this->sign_in_with( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$this->assert_refused( $this->call( array( 'blog_title' => 'Hi', 'users_can_register' => '1' ) ) );
		// Nothing the call names was written, not even the allowed title; the
		// sign-in's own write went through and did not decide the call.
		$this->assertSame( array( '_transient_asc_ut_signin' => 1 ), $this->server->written );
		$this->assertSame( 1, $this->server->calls );
	}

	public function test_ai_credential_cannot_set_image_sizes(): void {
		$this->sign_in_with( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$this->assert_refused( $this->call( array( 'thumbnail_size_w' => 9999 ) ) );
		$this->assertArrayNotHasKey( 'thumbnail_size_w', $this->server->written );
	}

	public function test_bearer_ai_client_cannot_open_registration(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'https://auth.example.test' ) );
		$this->server->sign_in = static function () {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		};
		$this->assert_refused( $this->call( array( 'users_can_register' => '1' ) ) );
		$this->assertArrayNotHasKey( 'users_can_register', $this->server->written );
	}

	public function test_restricted_password_cannot_open_registration(): void {
		$this->sign_in_with( 'some-other-app', array( 'scopes' => array( array( 'method' => '*', 'route' => '/*' ) ) ) );
		$this->assert_refused( $this->call( array( 'users_can_register' => '1' ) ) );
		$this->assertArrayNotHasKey( 'users_can_register', $this->server->written );
	}

	public function test_ai_credential_may_set_allowed_names(): void {
		$this->sign_in_with( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$res = $this->call( array( 'blog_title' => 'Hi', 'software_version' => 'x' ) );
		$this->assertSame( array( 'core-result' => array( 'blog_title', 'software_version' ) ), $res );
		$this->assertSame( 'Hi', $this->server->written['blogname'] );
	}

	public function test_ordinary_password_is_unchanged(): void {
		$this->sign_in_with( 'some-other-app' );
		$res = $this->call( array( 'users_can_register' => '1', 'thumbnail_size_w' => 300 ) );
		$this->assertSame( array( 'core-result' => array( 'users_can_register', 'thumbnail_size_w' ) ), $res );
		$this->assertSame( '1', $this->server->written['users_can_register'] );
		$this->assertSame( 300, $this->server->written['thumbnail_size_w'] );
	}

	public function test_missing_server_fails_closed(): void {
		unset( $GLOBALS['wp_xmlrpc_server'] );
		$this->sign_in_with( 'some-other-app' );
		$res = $this->call( array( 'users_can_register' => '1' ) );
		$this->assertInstanceOf( \IXR_Error::class, $res );
		$this->assertSame( 0, $this->server->calls );
	}

	public function test_allowlist_filter_runs_after_sign_in(): void {
		// A per-credential allowlist answers only once core signed the AI
		// credential in: before that it would see an anonymous caller.
		$this->server->sign_in = static function () {
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
			WP_Mock::onFilter( 'ai_site_connector_ai_settings_allowlist' )->with( \AI_Site_Connector_Permissions::AI_SETTINGS_ALLOWLIST )->reply( array() );
		};
		$this->assert_refused( $this->call( array( 'blog_title' => 'Hi' ) ) );
		$this->assertArrayNotHasKey( 'blogname', $this->server->written );
	}

	public function test_each_call_decides_afresh(): void {
		// As in system.multicall: one refused call leaves no state behind.
		$this->sign_in_with( \AI_Site_Connector_Permissions::PLUGIN_APP_ID );
		$this->assert_refused( $this->call( array( 'users_can_register' => '1' ) ) );
		// The next call's sign-in records its own Application Password.
		$this->server->sign_in = static function () {
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		};
		$this->assertSame( array( 'core-result' => array( 'users_can_register' ) ), $this->call( array( 'users_can_register' => '1' ) ) );
		$this->assertSame( '1', $this->server->written['users_can_register'] );
	}
}
