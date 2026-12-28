<?php
/**
 * R15SEC-01: AI or restricted Application Passwords cannot change a user's
 * login password, email or roles through core's /wp/v2/users routes.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/** Minimal WP_User stand-in for the REST gate test. */
class SecurityR15SecTestUser {
	/** @var int */
	public $ID = 0;
	/** @var array */
	public $roles = array();
}
if ( ! class_exists( 'WP_User' ) ) {
	class_alias( SecurityR15SecTestUser::class, 'WP_User' );
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SecurityR15SecTest extends TestCase {

	const UUID = '11111111-2222-3333-4444-555555555555';
	const USER = 7;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$GLOBALS['asc_ut_user_meta']        = array();
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	private function extras( array $extras ): void {
		$GLOBALS['asc_ut_user_meta'][ self::USER ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array( self::UUID => $extras );
	}

	private function check( $app_id, $route, $method, array $params ) {
		return \AI_Site_Connector_Permissions::check_app_password_management( self::USER, self::UUID, $app_id, $route, $method, $params );
	}

	public function test_credential_fields_on_user_routes_are_detected_for_writes_only(): void {
		$p   = \AI_Site_Connector_Permissions::class;
		$pwd = array( 'password' => 'TEST_FAKE_PASSWORD' );
		$this->assertSame( array( 'password' ), $p::account_credential_fields( '/wp/v2/users/me', 'POST', $pwd ) );
		$this->assertSame( array( 'password' ), $p::account_credential_fields( '/wp/v2/users/12', 'PUT', $pwd ) );
		$this->assertSame( array( 'password' ), $p::account_credential_fields( '/WP/V2/Users/ME', 'patch', $pwd ) );
		$this->assertSame( array( 'password' ), $p::account_credential_fields( 'wp/v2/users/me/', 'POST', $pwd ) );
		$this->assertSame( array( 'password' ), $p::account_credential_fields( '/wp/v2/users', 'POST', $pwd ) );
		$this->assertSame(
			array( 'password', 'email', 'roles' ),
			$p::account_credential_fields( '/wp/v2/users/12', 'POST', array( 'roles' => array( 'administrator' ), 'email' => 'someone@example.test', 'password' => 'TEST_FAKE_PASSWORD', 'name' => 'x' ) )
		);
		// A null value still counts: core treats a present key as set.
		$this->assertSame( array( 'email', 'roles' ), $p::account_credential_fields( '/wp/v2/users/me', 'POST', array( 'roles' => null, 'email' => null ) ) );
		// Reads, other fields, other routes and the plugin namespace are not credential changes.
		$this->assertSame( array(), $p::account_credential_fields( '/wp/v2/users/me', 'GET', $pwd ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wp/v2/users/me', 'OPTIONS', $pwd ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wp/v2/users/me', 'POST', array( 'description' => 'hello' ) ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wp/v2/posts/12', 'POST', $pwd ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wp/v2/users/me/application-passwords', 'POST', $pwd ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wp/v2/usersx/me', 'POST', $pwd ) );
		$this->assertSame( array(), $p::account_credential_fields( '/ai-site-connector/v1/wp/v2/users/me', 'POST', $pwd ) );
	}

	public function test_ai_credential_cannot_change_password_email_or_roles(): void {
		$cases = array(
			array( '/wp/v2/users/me', 'POST', array( 'password' => 'TEST_FAKE_PASSWORD' ) ),
			array( '/wp/v2/users/12', 'PUT', array( 'email' => 'someone@example.test' ) ),
			array( '/WP/V2/USERS/Me', 'PATCH', array( 'roles' => array( 'administrator' ) ) ),
			array( '/wp/v2/users', 'POST', array( 'username' => 'x', 'email' => 'someone@example.test', 'password' => 'TEST_FAKE_PASSWORD' ) ),
		);
		foreach ( $cases as $i => $case ) {
			$res = $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, $case[0], $case[1], $case[2] );
			$this->assertInstanceOf( \WP_Error::class, $res, $case[0] );
			$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
			$this->assertSame( 403, $res->get_error_data()['status'] );
			$this->assertSame( 'application_password_management_refused', \AI_Site_Connector_Audit_Log::$recorded[ $i ][0] );
		}
		$this->assertSame( array( 'password' ), \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['fields'] );
		$this->assertSame( array( 'username', 'email', 'password' ), array_keys( $cases[3][2] ) );
		$this->assertSame( array( 'password', 'email' ), \AI_Site_Connector_Audit_Log::$recorded[3][1]['meta']['fields'] );
	}

	public function test_restricted_password_with_other_app_id_is_refused(): void {
		foreach ( array( array( 'expires_at' => time() + 3600 ), array( 'scopes' => array( '* /*' ) ), array( 'ip_allowlist' => array( '203.0.113.0/24' ) ), array( 'blog_ids' => array( 1 ) ) ) as $extras ) {
			$this->extras( $extras );
			$res = $this->check( 'some-other-app', '/wp/v2/users/me', 'POST', array( 'password' => 'TEST_FAKE_PASSWORD' ) );
			$this->assertInstanceOf( \WP_Error::class, $res, (string) wp_json_encode( $extras ) );
		}
	}

	public function test_profile_edits_and_unrestricted_passwords_are_left_alone(): void {
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/me', 'POST', array( 'description' => 'hello' ) ) );
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/me', 'GET', array( 'password' => 'TEST_FAKE_PASSWORD' ) ) );
		$this->extras( array( 'usage_counters' => array() ) );
		$this->assertTrue( $this->check( 'some-other-app', '/wp/v2/users/me', 'POST', array( 'password' => 'TEST_FAKE_PASSWORD' ) ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_filter_can_allow_the_change(): void {
		WP_Mock::onFilter( 'ai_site_connector_block_app_password_management' )
			->with( true, self::USER, self::UUID, \AI_Site_Connector_Permissions::PLUGIN_APP_ID )
			->reply( false );
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/me', 'POST', array( 'email' => 'someone@example.test' ) ) );
	}

	/**
	 * R49SEC-01: DELETE /wp/v2/users/<id> of another user is refused (any
	 * case, slashes, URL-encoded, trailing line break); the caller's own
	 * account, reads and other methods are not.
	 */
	public function test_foreign_user_delete_is_detected(): void {
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( array( '/wp/v2/users/1', 'wp/v2/users/1', '/wp/v2/users/1/', '/WP/V2/Users/1', "/wp/v2/users/1\n", '/wp/v2/users/%31', '/wp/v2/users/abc' ) as $route ) {
			$this->assertTrue( $p::is_foreign_user_delete_request( $route, 'DELETE', self::USER ), $route );
		}
		$this->assertTrue( $p::is_foreign_user_delete_request( '/wp/v2/users/1', 'delete', self::USER ) );
		$this->assertTrue( $p::is_foreign_user_delete_request( '/wp/v2/users/7', 'DELETE', 0 ), 'no caller means no own account' );
		foreach ( array( '/wp/v2/users/me', '/WP/V2/Users/ME', '/wp/v2/users/7', '/wp/v2/users/007', "/wp/v2/users/7\n", '/wp/v2/users/me/' ) as $route ) {
			$this->assertFalse( $p::is_foreign_user_delete_request( $route, 'DELETE', self::USER ), $route );
		}
		// Core deletes $request['id'], and a body or query id outranks the route's (Codex review).
		$this->assertTrue( $p::is_foreign_user_delete_request( '/wp/v2/users/7', 'DELETE', self::USER, array( 'id' => 1 ) ) );
		$this->assertTrue( $p::is_foreign_user_delete_request( '/wp/v2/users/7', 'DELETE', self::USER, array( 'id' => '1' ) ) );
		$this->assertTrue( $p::is_foreign_user_delete_request( '/wp/v2/users/7', 'DELETE', self::USER, array( 'id' => array( 1 ) ) ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/users/7', 'DELETE', self::USER, array( 'id' => '7' ) ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/users/me', 'DELETE', self::USER, array( 'id' => 1 ) ), 'core deletes the current user for /me' );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/users/1', 'POST', self::USER ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/users/1', 'GET', self::USER ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/users', 'DELETE', self::USER ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/users/1/application-passwords', 'DELETE', self::USER ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wp/v2/posts/1', 'DELETE', self::USER ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/ai-site-connector/v1/wp/v2/users/1', 'DELETE', self::USER ) );
	}

	public function test_ai_or_restricted_credential_cannot_delete_another_user(): void {
		$params = array( 'force' => true, 'reassign' => self::USER );
		$res    = $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/1', 'DELETE', $params );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
		$this->assertSame( 'application_password_management_refused', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 'delete_user', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['action'] );
		$this->assertSame( 'DELETE', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['method'] );
		$this->extras( array( 'expires_at' => time() + 3600 ) );
		$this->assertInstanceOf( \WP_Error::class, $this->check( 'some-other-app', "/WP/V2/USERS/2\n", 'DELETE', $params ) );
		// Own account, and an unrestricted ordinary password, are left alone.
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/me', 'DELETE', $params ) );
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/' . self::USER, 'DELETE', $params ) );
		$this->assertInstanceOf( \WP_Error::class, $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/' . self::USER, 'DELETE', $params + array( 'id' => 1 ) ) );
		$this->extras( array( 'usage_counters' => array() ) );
		$this->assertTrue( $this->check( 'some-other-app', '/wp/v2/users/1', 'DELETE', $params ) );
		$this->assertCount( 3, \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_rest_gate_refuses_a_user_delete(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-rest-controller.php';
		$user     = new \WP_User();
		$user->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => 0 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$request = new \WP_REST_Request( 'DELETE', '/wp/v2/users/1' );
		$request->set_query_params( array( 'force' => 'true', 'reassign' => (string) self::USER ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
	}

	public function test_rest_gate_reads_the_request_params(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-rest-controller.php';
		$user     = new \WP_User();
		$user->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => 0 ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me' );
		$request->set_body_params( array( 'password' => 'TEST_FAKE_PASSWORD' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
	}

	/** R57SEC-01: WooCommerce's customers routes set the same fields on any user. */
	public function test_wc_customer_writes_count_as_credential_changes(): void {
		$p   = \AI_Site_Connector_Permissions::class;
		$pwd = array( 'password' => 'TEST_FAKE_PASSWORD' );
		foreach ( array( '/wc/v1/customers/1', '/wc/v2/customers/1', '/wc/v3/customers/1', 'wc/v3/customers/1/', '/WC/V3/Customers/1', "/wc/v3/customers/1\n", '/wc/v3/customer%73/1', '/wc/v3/customers' ) as $route ) {
			$this->assertSame( array( 'password' ), $p::account_credential_fields( $route, 'POST', $pwd ), $route );
		}
		$this->assertSame( array( 'email' ), $p::account_credential_fields( '/wc/v3/customers/1', 'PUT', array( 'email' => null ) ) );
		// Raw user meta: capabilities, Application Passwords, the limits themselves.
		$this->assertSame( array( 'meta_data' ), $p::account_credential_fields( '/wc/v3/customers/7', 'PATCH', array( 'meta_data' => array( array( 'key' => 'wp_capabilities', 'value' => 'x' ) ) ) ) );
		// Batch items never reach rest_pre_dispatch on their own.
		$batch = '/wc/v3/customers/batch';
		$this->assertSame( array( 'password' ), $p::account_credential_fields( $batch, 'POST', array( 'update' => array( array( 'id' => 2, 'first_name' => 'x' ), array( 'id' => 1 ) + $pwd ) ) ) );
		$this->assertSame( array( 'password', 'email' ), $p::account_credential_fields( $batch, 'PUT', array( 'create' => array( array( 'email' => 'someone@example.test' ) ), 'update' => array( array( 'id' => 1 ) + $pwd ) ) ) );
		$this->assertSame( array( 'email' ), $p::account_credential_fields( $batch, 'POST', array( 'email' => 'someone@example.test', 'create' => array( array( 'username' => 'x' ) ) ) ), 'query params reach created items' );
		// Left alone: reads, other fields, other routes.
		$this->assertSame( array(), $p::account_credential_fields( '/wc/v3/customers', 'GET', array( 'email' => 'someone@example.test' ) ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wc/v3/customers/1', 'PUT', array( 'billing' => array( 'email' => 'someone@example.test' ) ) ) );
		$this->assertSame( array(), $p::account_credential_fields( $batch, 'POST', array( 'update' => array( array( 'id' => 1, 'first_name' => 'x' ) ), 'create' => 'junk', 'delete' => 'junk' ) ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wc/v3/orders/1', 'PUT', array( 'meta_data' => array() ) ) );
		$this->assertSame( array(), $p::account_credential_fields( '/wc/v3/customersx/1', 'PUT', $pwd ) );
	}

	public function test_wc_customer_delete_of_another_user_is_detected(): void {
		$p     = \AI_Site_Connector_Permissions::class;
		$batch = '/wc/v3/customers/batch';
		foreach ( array( '/wc/v1/customers/1', '/wc/v3/customers/1/', '/WC/v3/Customers/1', "/wc/v3/customers/1\n", '/wc/v3/customers/%31' ) as $route ) {
			$this->assertTrue( $p::is_foreign_user_delete_request( $route, 'DELETE', self::USER ), $route );
		}
		$this->assertTrue( $p::is_foreign_user_delete_request( '/wc/v3/customers/7', 'DELETE', self::USER, array( 'id' => 1 ) ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wc/v3/customers/7', 'DELETE', self::USER ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wc/v3/customers/1', 'PUT', self::USER ) );
		$this->assertTrue( $p::is_foreign_user_delete_request( $batch, 'POST', self::USER, array( 'delete' => array( 7, 1 ) ) ) );
		$this->assertTrue( $p::is_foreign_user_delete_request( $batch, 'PATCH', self::USER, array( 'delete' => array( array( 'id' => '1', 'reassign' => 7 ) ) ) ) );
		$this->assertTrue( $p::is_foreign_user_delete_request( $batch, 'POST', self::USER, array( 'delete' => array( array( 'reassign' => 7 ) ) ) ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( $batch, 'POST', self::USER, array( 'delete' => array( 7, '7' ) ) ) );
		$this->assertFalse( $p::is_foreign_user_delete_request( '/wc/v3/products/batch', 'POST', self::USER, array( 'delete' => array( 1 ) ) ) );
	}

	/**
	 * WooCommerce before 10.x casts each batch delete item with (int), and
	 * (int) of a non-empty array is 1: {"delete":[{"id":7}]} sent by user 7
	 * deletes user 1, not user 7.
	 */
	public function test_wc_batch_delete_object_with_own_id_is_a_foreign_delete(): void {
		$params = array( 'delete' => array( array( 'id' => self::USER ) ) );
		$this->extras( array() );
		$res = $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wc/v3/customers/batch', 'POST', $params );
		$this->assertInstanceOf( \WP_Error::class, $res, 'WooCommerce 8.0 and 9.4 delete user 1 for this request' );
	}

	public function test_ai_or_restricted_credential_is_refused_on_wc_customers(): void {
		$ai    = \AI_Site_Connector_Permissions::PLUGIN_APP_ID;
		$cases = array(
			array( '/wc/v3/customers/1', 'PUT', array( 'password' => 'TEST_FAKE_PASSWORD' ) ),
			array( '/wc/v3/customers/batch', 'POST', array( 'update' => array( array( 'id' => 1, 'email' => 'someone@example.test' ) ) ) ),
			array( '/wc/v3/customers/1', 'DELETE', array( 'force' => true, 'reassign' => self::USER ) ),
			array( '/wc/v3/customers/batch', 'POST', array( 'delete' => array( 1 ) ) ),
		);
		foreach ( $cases as $case ) {
			$this->extras( array() );
			$res = $this->check( $ai, $case[0], $case[1], $case[2] );
			$this->assertInstanceOf( \WP_Error::class, $res, $case[1] . ' ' . $case[0] );
			$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
			$this->assertTrue( $this->check( 'some-other-app', $case[0], $case[1], $case[2] ), 'unrestricted ordinary password' );
			$this->extras( array( 'expires_at' => time() + 3600 ) );
			$this->assertInstanceOf( \WP_Error::class, $this->check( 'some-other-app', $case[0], $case[1], $case[2] ), 'time-boxed password' );
		}
		$this->assertTrue( $this->check( $ai, '/wc/v3/customers/1', 'PUT', array( 'first_name' => 'x' ) ) );
	}
}
