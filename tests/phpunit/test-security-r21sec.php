<?php
/**
 * R21SEC-01: AI clients signed in with an OAuth Bearer token (no
 * Application Password) are held to the kill switch, read-only mode, rate
 * limits and the Application Password / account credential guards on core
 * REST routes, like AI credentials' Application Passwords.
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
class SecurityR21SecTest extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	/** @var array<string, mixed> Option values get_option() returns. */
	private $options = array();

	/** @var int Signed-in user ID. */
	private $user_id = self::USER;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$GLOBALS['asc_ut_user_meta']            = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$user     = new \WP_User();
		$user->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		$user_id = &$this->user_id;
		WP_Mock::userFunction(
			'get_current_user_id',
			array(
				'return' => function () use ( &$user_id ) {
					return $user_id;
				},
			)
		);
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		$options = &$this->options;
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $fallback = false ) use ( &$options ) {
					return array_key_exists( $name, $options ) ? $options[ $name ] : $fallback;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Configure an OAuth authorization server, as AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS does. */
	private function oauth_site(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
	}

	/** Sign this PHP request in the way an OAuth server plugin does: Bearer header, no Application Password. */
	private function bearer(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
	}

	public function test_bearer_request_on_an_oauth_site_is_an_ai_request(): void {
		$this->oauth_site();
		$this->bearer();
		$this->assertTrue( \AI_Site_Connector_Permissions::is_bearer_ai_request() );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	public function test_bearer_header_after_a_rewrite_counts_too(): void {
		$this->oauth_site();
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_bearer_ai_request() );
	}

	public function test_bearer_request_without_an_oauth_issuer_is_not_an_ai_request(): void {
		$p = \AI_Site_Connector_Permissions::class;
		$this->bearer();
		$this->assertFalse( $p::is_bearer_ai_request(), 'no OAuth authorization server configured' );
	}

	public function test_basic_auth_and_cookie_sessions_are_not_bearer_ai_requests(): void {
		$this->oauth_site();
		$p                             = \AI_Site_Connector_Permissions::class;
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic VEVTVF9GQUtFOlRFU1RfRkFLRQ==';
		$this->assertFalse( $p::is_bearer_ai_request(), 'Basic header' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ';
		$this->assertFalse( $p::is_bearer_ai_request(), 'empty token' );
		$this->bearer();
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$this->assertFalse( $p::is_bearer_ai_request(), 'nonce-checked cookie session' );
		$this->assertNull( $p::require_core_switches( '/wp/v2/posts', 'POST' ) );
	}

	public function test_signed_out_bearer_request_is_not_an_ai_request(): void {
		$this->oauth_site();
		$this->bearer();
		$this->user_id = 0;
		$this->assertFalse( \AI_Site_Connector_Permissions::is_bearer_ai_request() );
	}

	public function test_filter_can_mark_a_bearer_request_as_ai_without_an_issuer(): void {
		$this->bearer();
		WP_Mock::onFilter( 'ai_site_connector_is_bearer_ai_request' )->with( false, self::USER, true )->reply( true );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_bearer_ai_request() );
	}

	public function test_kill_switch_blocks_bearer_client_on_core_routes(): void {
		$this->oauth_site();
		$this->bearer();
		$this->options[ \AI_Site_Connector_Permissions::DISABLED_OPTION ] = 1;
		$res = \AI_Site_Connector_Permissions::require_core_switches( '/wp/v2/posts/12', 'DELETE' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_disabled', $res->get_error_code() );
		$this->assertSame( 503, $res->get_error_data()['status'] );
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Permissions::require_core_switches( '/batch/v1', 'POST' ) );
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Permissions::require_core_switches( '/wp/v2/posts', 'GET' ) );
		$this->assertSame( 'ai_credential_blocked', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 'oauth2_bearer', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['auth'] );
	}

	public function test_read_only_mode_blocks_bearer_writes_but_not_reads(): void {
		$this->oauth_site();
		$this->bearer();
		$this->options[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 1;
		$res = \AI_Site_Connector_Permissions::require_core_switches( '/wp/v2/posts', 'POST' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_read_only', $res->get_error_code() );
		$this->assertTrue( \AI_Site_Connector_Permissions::require_core_switches( '/wp/v2/posts', 'GET' ) );
	}

	public function test_switches_leave_a_bearer_request_alone_on_a_site_without_oauth(): void {
		$this->bearer();
		$this->options[ \AI_Site_Connector_Permissions::DISABLED_OPTION ] = 1;
		$this->assertNull( \AI_Site_Connector_Permissions::require_core_switches( '/wp/v2/posts', 'POST' ) );
	}

	public function test_bearer_client_cannot_mint_passwords_or_change_login(): void {
		$this->oauth_site();
		$this->bearer();
		$p   = \AI_Site_Connector_Permissions::class;
		$res = $p::require_no_app_password_management( '/wp/v2/users/me/application-passwords', 'POST', array( 'name' => 'x', 'app_id' => 'TEST_FAKE_APP' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
		foreach ( array( 'password' => 'TEST_FAKE_PASSWORD', 'email' => 'someone@example.test' ) as $field => $value ) {
			$res = $p::require_no_app_password_management( '/wp/v2/users/me', 'POST', array( $field => $value ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $field );
			$this->assertSame( array( $field ), $res->get_error_data()['fields'] );
		}
		$this->assertTrue( $p::require_no_app_password_management( '/wp/v2/users/me/application-passwords', 'GET' ) );
		$this->assertTrue( $p::require_no_app_password_management( '/wp/v2/posts', 'POST', array( 'title' => 'x' ) ) );
	}

	public function test_rest_gate_refuses_a_bearer_client_while_disabled(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-rest-controller.php';
		$this->oauth_site();
		$this->bearer();
		$this->options[ \AI_Site_Connector_Permissions::DISABLED_OPTION ] = 1;
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, new \WP_REST_Request( 'POST', '/wp/v2/posts' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_disabled', $res->get_error_code() );
	}

	/**
	 * R22QA-01 / R22SEC-01: the plugin's own POST /credentials/rotate-password
	 * mints a new Application Password and returns its plaintext, so a Bearer
	 * AI client is refused there too (same rule as SEC-08), before any lookup.
	 */
	public function test_bearer_client_cannot_rotate_passwords_through_the_plugin_route(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-connection.php';
		$this->oauth_site();
		$this->bearer();
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/credentials/rotate-password' );
		$res = \AI_Site_Connector_REST_Connection::route_rotate_password( $req );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
		$this->assertSame( 'application_password_rotation_refused', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 'oauth2_bearer', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['auth'] );
	}

	public function test_application_password_takes_precedence_over_the_bearer_path(): void {
		$this->oauth_site();
		$this->bearer();
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID', 'app_id' => 'TEST_FAKE_OTHER_APP' ) );
		$this->options[ \AI_Site_Connector_Permissions::DISABLED_OPTION ] = 1;
		$this->assertFalse( \AI_Site_Connector_Permissions::is_bearer_ai_request() );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request(), 'ordinary password' );
		$this->assertTrue( \AI_Site_Connector_Permissions::require_core_switches( '/wp/v2/posts', 'POST' ) );
	}
}
