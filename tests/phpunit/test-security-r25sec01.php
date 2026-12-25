<?php
/**
 * R25SEC-01: an OAuth AI client that sends its access token as an
 * access_token query or form-body parameter (RFC 6750 2.2 / 2.3) instead
 * of an Authorization: Bearer header is still an AI client, so the kill
 * switch, read-only mode and the Application Password / account credential
 * guards apply to it; and the ai_site_connector_is_bearer_ai_request
 * filter runs for token-less REST requests too, so a site owner can opt
 * those clients in.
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
class SecurityR25Sec01Test extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	/** @var array<string, mixed> Option values get_option() returns. */
	private $options = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		require_once __DIR__ . '/fixtures/wp-rest-server-raw-stub.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$GLOBALS['asc_ut_user_meta']            = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['REQUEST_METHOD'], $_SERVER['CONTENT_TYPE'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_raw_body'] );
		$_GET  = array();
		$_POST = array();

		$user     = new \WP_User();
		$user->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::passthruFunction( 'sanitize_text_field' );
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
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['REQUEST_METHOD'], $_SERVER['CONTENT_TYPE'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_raw_body'] );
		$_GET  = array();
		$_POST = array();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Configure an OAuth authorization server, as AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS does. */
	private function oauth_site(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
	}

	public function test_query_access_token_is_an_ai_request_and_hits_the_kill_switch(): void {
		$this->oauth_site();
		$_GET['access_token'] = 'TEST_FAKE_TOKEN';
		$p                    = \AI_Site_Connector_Permissions::class;
		$this->assertTrue( $p::is_bearer_ai_request() );
		$this->assertTrue( $p::is_ai_request() );
		$this->options[ $p::DISABLED_OPTION ] = 1;
		$res                                  = $p::require_core_switches( '/wp/v2/posts', 'POST' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_disabled', $res->get_error_code() );
		$this->assertSame( 'oauth2_bearer', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['auth'] );
	}

	public function test_query_access_token_client_is_held_to_read_only_mode(): void {
		$this->oauth_site();
		$_GET['access_token']                 = 'TEST_FAKE_TOKEN';
		$p                                    = \AI_Site_Connector_Permissions::class;
		$this->options[ $p::READ_ONLY_OPTION ] = 1;
		$res                                  = $p::require_core_switches( '/wp/v2/posts/12', 'PUT' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_read_only', $res->get_error_code() );
		$this->assertTrue( $p::require_core_switches( '/wp/v2/posts', 'GET' ) );
	}

	public function test_body_access_token_client_cannot_mint_passwords_or_change_login(): void {
		$this->oauth_site();
		$_POST['access_token'] = 'TEST_FAKE_TOKEN';
		$p                     = \AI_Site_Connector_Permissions::class;
		$this->assertTrue( $p::is_bearer_ai_request() );
		$res = $p::require_no_app_password_management( '/wp/v2/users/me/application-passwords', 'POST', array( 'name' => 'x' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
		foreach ( array( 'password' => 'TEST_FAKE_PASSWORD', 'email' => 'someone@example.test' ) as $field => $value ) {
			$res = $p::require_no_app_password_management( '/wp/v2/users/me', 'POST', array( $field => $value ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $field );
			$this->assertSame( array( $field ), $res->get_error_data()['fields'] );
		}
	}

	public function test_rest_gate_refuses_a_query_token_client_while_disabled(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-rest-controller.php';
		$this->oauth_site();
		$_GET['access_token'] = 'TEST_FAKE_TOKEN';
		$this->options[ \AI_Site_Connector_Permissions::DISABLED_OPTION ] = 1;
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, new \WP_REST_Request( 'POST', '/wp/v2/posts' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_disabled', $res->get_error_code() );
	}

	public function test_empty_or_non_string_access_token_and_no_issuer_do_not_count(): void {
		$p                    = \AI_Site_Connector_Permissions::class;
		$_GET['access_token'] = 'TEST_FAKE_TOKEN';
		$this->assertFalse( $p::is_bearer_ai_request(), 'no OAuth authorization server configured' );
		$this->oauth_site();
		$_GET['access_token'] = '  ';
		$this->assertFalse( $p::is_bearer_ai_request(), 'blank token' );
		$_GET['access_token'] = array( 'TEST_FAKE_TOKEN' );
		$this->assertFalse( $p::is_bearer_ai_request(), 'array token' );
	}

	public function test_cookie_session_and_application_password_win_over_an_access_token(): void {
		$this->oauth_site();
		$p                               = \AI_Site_Connector_Permissions::class;
		$_GET['access_token']            = 'TEST_FAKE_TOKEN';
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$this->assertFalse( $p::is_bearer_ai_request(), 'nonce-checked cookie session' );
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID', 'app_id' => 'TEST_FAKE_OTHER_APP' ) );
		$this->assertFalse( $p::is_bearer_ai_request(), 'Application Password' );
	}

	public function test_filter_can_opt_in_a_token_less_rest_client(): void {
		define( 'REST_REQUEST', true );
		$p = \AI_Site_Connector_Permissions::class;
		$this->assertFalse( $p::is_bearer_ai_request(), 'defaults to false without a token' );
		WP_Mock::onFilter( 'ai_site_connector_is_bearer_ai_request' )->with( false, self::USER, false )->reply( true );
		$this->assertTrue( $p::is_bearer_ai_request() );
		$this->options[ $p::DISABLED_OPTION ] = 1;
		$res                                  = $p::require_core_switches( '/wp/v2/users/me/application-passwords', 'POST' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_disabled', $res->get_error_code() );
	}

	public function test_token_less_non_rest_request_is_never_an_ai_request(): void {
		$this->oauth_site();
		WP_Mock::onFilter( 'ai_site_connector_is_bearer_ai_request' )->with( false, self::USER, false )->reply( true );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_bearer_ai_request(), 'wp-admin, admin-ajax, WP-CLI and cron are left alone' );
	}

	public function test_filter_sees_whether_a_token_was_sent(): void {
		$_POST['access_token'] = 'TEST_FAKE_TOKEN';
		WP_Mock::onFilter( 'ai_site_connector_is_bearer_ai_request' )->with( false, self::USER, true )->reply( true );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_bearer_ai_request(), 'opt-in without an issuer' );
	}

	/**
	 * PHP fills $_POST for POST only, so a PUT / PATCH / DELETE with a
	 * form-encoded body that carries access_token must be read from the raw
	 * body (through WP_REST_Server::get_raw_data()).
	 */
	public function test_form_body_token_on_put_patch_and_delete_counts(): void {
		$this->oauth_site();
		$p                       = \AI_Site_Connector_Permissions::class;
		$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded; charset=UTF-8';
		foreach ( array( 'PUT', 'PATCH', 'DELETE' ) as $method ) {
			$_SERVER['REQUEST_METHOD']     = $method;
			$GLOBALS['asc_ut_raw_body'] = 'email=someone%40example.test&access_token=TEST_FAKE_TOKEN';
			$this->assertTrue( $p::is_bearer_ai_request(), $method );
			$res = $p::require_no_app_password_management( '/wp/v2/users/me', $method, array( 'email' => 'someone@example.test' ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $method );
		}
		// Percent-encoded keys decode to access_token too.
		$_SERVER['REQUEST_METHOD'] = 'PATCH';
		foreach ( array( 'access%5Ftoken=TEST_FAKE_TOKEN', '%61ccess_token=TEST_FAKE_TOKEN' ) as $body ) {
			$GLOBALS['asc_ut_raw_body'] = $body;
			$this->assertTrue( $p::is_bearer_ai_request(), $body );
		}
	}

	public function test_raw_body_is_ignored_for_other_content_types_and_post(): void {
		$this->oauth_site();
		$p                             = \AI_Site_Connector_Permissions::class;
		$GLOBALS['asc_ut_raw_body'] = 'access_token=TEST_FAKE_TOKEN';
		$_SERVER['REQUEST_METHOD']     = 'PUT';
		$_SERVER['CONTENT_TYPE']       = 'application/json';
		$this->assertFalse( $p::is_bearer_ai_request(), 'JSON body' );
		$_SERVER['CONTENT_TYPE']   = 'application/x-www-form-urlencoded';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse( $p::is_bearer_ai_request(), 'POST reads $_POST, which is empty' );
		$GLOBALS['asc_ut_raw_body'] = 'access_token=';
		$_SERVER['REQUEST_METHOD']     = 'PATCH';
		$this->assertFalse( $p::is_bearer_ai_request(), 'blank token' );
	}
}
