<?php
/**
 * R16SEC-01: the must-use site guard enforces expiry, IP allowlist and
 * route scopes (not only the site allowlist) wherever the connector does
 * not run, on single-site and multisite, and an unrestricted password
 * keeps working. Runs in separate processes so the connector's classes
 * are not loaded, as on a site where the connector is inactive.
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
class SiteGuardLimitsTest extends TestCase {

	const USER = 7;
	const UUID = 'uuid-guard-limits';
	const NOW  = 1800000000;

	/** @var int User get_current_user_id() answers. */
	private $current_user = 0;
	/** @var bool Whether get_current_user_id() is mocked in this test. */
	private $current_user_mocked = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		WP_Mock::tearDown();
	}

	private static function refusal( $entry, bool $multisite = false, int $blog_id = 1, string $ip = '203.0.113.9' ): string {
		return \ai_site_connector_site_guard_refusal( $entry, $blog_id, $multisite, $ip, self::NOW );
	}

	public function test_unrestricted_password_keeps_working(): void {
		$this->assertSame( '', self::refusal( null ) );
		$this->assertSame( '', self::refusal( array() ) );
		$this->assertSame( '', self::refusal( array( 'created_by' => 1, 'scopes' => array(), 'ip_allowlist' => array(), 'blog_ids' => array(), 'expires_at' => null ) ) );
		$this->assertSame( '', self::refusal( array( 'created_by' => 1 ), true, 3 ) );
	}

	public function test_expired_password_is_refused(): void {
		$this->assertSame( 'rest_application_password_expired', self::refusal( array( 'expires_at' => self::NOW - 1 ) ) );
		$this->assertSame( 'rest_application_password_expired', self::refusal( array( 'expires_at' => self::NOW ) ) );
		$this->assertSame( '', self::refusal( array( 'expires_at' => self::NOW + DAY_IN_SECONDS ) ) );
	}

	public function test_scoped_password_is_refused_outside_the_connector(): void {
		$scopes = array( array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/*' ) );
		$this->assertSame( 'rest_forbidden_scope', self::refusal( array( 'scopes' => $scopes ) ) );
		$this->assertSame( 'rest_forbidden_scope', self::refusal( array( 'scopes' => $scopes ), true, 1 ) );
	}

	public function test_ip_limited_password_only_works_from_its_allowlist(): void {
		$this->assertSame( '', self::refusal( array( 'ip_allowlist' => array( '203.0.113.0/24' ) ) ) );
		$this->assertSame( '', self::refusal( array( 'ip_allowlist' => array( '198.51.100.7', '203.0.113.9' ) ) ) );
		$this->assertSame( 'rest_forbidden_ip', self::refusal( array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) ) );
		$this->assertSame( 'rest_forbidden_ip', self::refusal( array( 'ip_allowlist' => array( '203.0.113.0/24' ) ), false, 1, '' ) );
		$this->assertSame( 'rest_forbidden_ip', self::refusal( array( 'ip_allowlist' => 'junk' ) ) );
	}

	public function test_site_allowlist_applies_on_multisite_only(): void {
		$this->assertSame( 'rest_forbidden_site', self::refusal( array( 'blog_ids' => array( 1 ) ), true, 2 ) );
		$this->assertSame( '', self::refusal( array( 'blog_ids' => array( 1, 2 ) ), true, 2 ) );
		$this->assertSame( '', self::refusal( array( 'blog_ids' => array( 2 ) ), false, 1 ) );
	}

	/**
	 * The guard's self-contained CIDR matcher answers like the connector's.
	 *
	 * @dataProvider provide_ip_cases
	 */
	public function test_ip_matcher_matches_the_connector( string $ip, array $cidrs ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		$this->assertSame(
			\AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $ip, $cidrs ),
			\ai_site_connector_site_guard_ip_matches( $ip, $cidrs )
		);
	}

	public function provide_ip_cases(): array {
		return array(
			'v4 in /24'            => array( '192.0.2.10', array( '192.0.2.0/24' ) ),
			'v4 out of /24'        => array( '192.0.3.10', array( '192.0.2.0/24' ) ),
			'v4 /23 partial byte'  => array( '192.0.3.10', array( '192.0.2.0/23' ) ),
			'v4 /0'                => array( '8.8.8.8', array( '0.0.0.0/0' ) ),
			'v4 bare equal'        => array( '192.0.2.1', array( '192.0.2.1' ) ),
			'v4 bare other'        => array( '192.0.2.2', array( '192.0.2.1' ) ),
			'v6 in /32'            => array( '2001:db8::1', array( '2001:db8::/32' ) ),
			'v6 out of /32'        => array( '2001:db9::1', array( '2001:db8::/32' ) ),
			'mapped ip, v4 cidr'   => array( '::ffff:192.0.2.5', array( '192.0.2.0/24' ) ),
			'v4 ip, mapped cidr'   => array( '192.0.2.5', array( '::ffff:192.0.2.0/120' ) ),
			'family mismatch'      => array( '192.0.2.5', array( '2001:db8::/32' ) ),
			'bad mask'             => array( '192.0.2.5', array( '192.0.2.0/40' ) ),
			'empty prefix'         => array( '192.0.2.5', array( '203.0.113.9/' ) ),
			'letter prefix'        => array( '192.0.2.5', array( '203.0.113.9/x' ) ),
			'v6 empty prefix'      => array( '2001:db9::1', array( '2001:db8::/' ) ),
			'invalid ip'           => array( 'not-an-ip', array( '192.0.2.0/24' ) ),
			'empty list'           => array( '192.0.2.5', array() ),
		);
	}

	/**
	 * Run the real hook callback with the connector not loaded.
	 *
	 * @param mixed $entry     Stored extras for the password.
	 * @param bool  $multisite Network or single site.
	 * @return string[] Error codes the guard added.
	 */
	private function run_guard( $entry, bool $multisite = false, array $item = array(), array $roles = array() ): array {
		$this->assertFalse( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) );
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => null === $entry ? '' : array( self::UUID => $entry ) ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 2 ) );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => $multisite ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		$error = new class() extends \WP_Error {
			/** @var string[] */
			public $added = array();
			public function add( $code, $message = '', $data = null ) {
				$this->added[] = $code;
			}
		};
		$user        = new \WP_User();
		$user->ID    = self::USER;
		$user->roles = $roles;
		\ai_site_connector_site_guard_check( $error, $user, array_merge( array( 'uuid' => self::UUID ), $item ) );
		return $error->added;
	}

	/**
	 * Behind a declared trusted proxy the guard cannot tell the client IP
	 * from REMOTE_ADDR, so an IP-limited password is refused even when the
	 * proxy's own address is in the allowlist.
	 */
	public function test_forwarded_request_behind_trusted_proxy_fails_closed(): void {
		define( 'WP_TRUSTED_PROXIES', '203.0.113.9' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.20';
		try {
			$this->assertSame( array( 'rest_forbidden_ip' ), $this->run_guard( array( 'ip_allowlist' => array( '203.0.113.0/24' ) ) ) );
		} finally {
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		}
	}

	/**
	 * @dataProvider provide_hook_cases
	 */
	public function test_hook_enforces_limits_where_the_connector_is_not_loaded( $entry, bool $multisite, array $expected ): void {
		if ( is_array( $entry ) && isset( $entry['expires_at'] ) ) {
			$entry['expires_at'] += time();
		}
		$this->assertSame( $expected, $this->run_guard( $entry, $multisite ) );
	}

	public function provide_hook_cases(): array {
		return array(
			'expired'                 => array( array( 'expires_at' => -60 ), false, array( 'rest_application_password_expired' ) ),
			'scoped'                  => array( array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/*' ) ) ), false, array( 'rest_forbidden_scope' ) ),
			'ip outside allowlist'    => array( array( 'ip_allowlist' => array( '198.51.100.0/24' ) ), false, array( 'rest_forbidden_ip' ) ),
			'other site of network'   => array( array( 'blog_ids' => array( 1 ) ), true, array( 'rest_forbidden_site' ) ),
			'scoped on network'       => array( array( 'scopes' => array( array( 'method' => '*', 'route' => '/*' ) ) ), true, array( 'rest_forbidden_scope' ) ),
			'no extras'               => array( null, false, array() ),
			'unrestricted extras'     => array( array( 'created_by' => 1 ), false, array() ),
			'unexpired, ip allowed'   => array( array( 'expires_at' => DAY_IN_SECONDS, 'ip_allowlist' => array( '203.0.113.0/24' ) ), false, array() ),
			'allowlisted site'        => array( array( 'blog_ids' => array( 2 ) ), true, array() ),
		);
	}

	/**
	 * Dispatch a REST request through the guard's rest_pre_dispatch
	 * callback as the user the guard just authenticated.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route.
	 * @param array  $params Body params.
	 * @return string|null Error code, or null when dispatch continues.
	 */
	private function dispatch( string $method, string $route, array $params = array(), int $current_user = self::USER ): ?string {
		$this->current_user = $current_user;
		if ( ! $this->current_user_mocked ) {
			$this->current_user_mocked = true;
			WP_Mock::userFunction(
				'get_current_user_id',
				array(
					'return' => function () {
						return $this->current_user;
					},
				)
			);
		}
		$request = new \WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		$result = \ai_site_connector_site_guard_pre_dispatch( null, null, $request );
		if ( $result instanceof \WP_REST_Response ) {
			$data = $result->get_data();
			return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'unexpected response';
		}
		return $result instanceof \WP_Error ? $result->get_error_code() : null;
	}

	/**
	 * R18QA-02: WordPress 5.6 has no rest_convert_error_to_response(), and
	 * a /batch/v1 sub-request calls ->get_status() on whatever
	 * rest_pre_dispatch returned, so a bare WP_Error is a fatal error. The
	 * guard builds core's error envelope itself there.
	 */
	public function test_refusal_is_a_response_without_core_converter(): void {
		$this->assertFalse( function_exists( 'rest_convert_error_to_response' ), 'runs as on WordPress 5.6' );
		$this->assertSame( array(), $this->run_guard( null, false, array( 'app_id' => 'ai-site-connector' ) ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me/application-passwords' );
		$request->set_body_params( array( 'name' => 'TEST_FAKE_NAME' ) );
		$result = \ai_site_connector_site_guard_pre_dispatch( null, null, $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$data = $result->get_data();
		$this->assertSame( array( 'code', 'message', 'data' ), array_keys( $data ) );
		$this->assertSame( 'rest_forbidden_app_password_auth', $data['code'] );
		$this->assertNotSame( '', $data['message'] );
		$this->assertSame( array( 'status' => 403, 'reason' => 'app_password_auth' ), $data['data'] );

		$no_status = \ai_site_connector_site_guard_error_response( new \WP_Error( 'TEST_FAKE_CODE', 'x' ) );
		$this->assertSame( 500, $no_status->get_status() );
	}

	/**
	 * R18-01: the guard resolves the REST user before core's
	 * rest_application_password_check_errors (priority 90) reports the
	 * collected Application Password error, so clients get the guard's own
	 * code instead of 401 rest_not_logged_in. It never changes the result.
	 */
	public function test_rest_user_is_resolved_before_core_reports_password_errors(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php' );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'rest_authentication_errors',\\s*'ai_site_connector_site_guard_resolve_user',\\s*(\\d+)\\s*\\)/", $source, $m ) );
		$this->assertLessThan( 90, (int) $m[1], 'runs before rest_application_password_check_errors' );

		$calls = 0;
		WP_Mock::userFunction(
			'is_user_logged_in',
			array(
				'return' => static function () use ( &$calls ) {
					++$calls;
					return false;
				},
			)
		);
		$this->assertNull( \ai_site_connector_site_guard_resolve_user( null ), 'no credentials' );
		$this->assertSame( 0, $calls, 'a request without Basic credentials is left alone' );

		$_SERVER['PHP_AUTH_USER'] = 'TEST_FAKE_USER';
		try {
			$this->assertNull( \ai_site_connector_site_guard_resolve_user( null ) );
			$this->assertSame( 1, $calls, 'Basic credentials: the user is resolved' );
			$earlier = new \WP_Error( 'TEST_FAKE_CODE' );
			$this->assertSame( $earlier, \ai_site_connector_site_guard_resolve_user( $earlier ) );
			$this->assertTrue( \ai_site_connector_site_guard_resolve_user( true ) );
			$this->assertSame( 1, $calls, 'a decided result is left alone' );
		} finally {
			unset( $_SERVER['PHP_AUTH_USER'] );
		}
	}

	/**
	 * A batch request does not convert a WP_Error from rest_pre_dispatch,
	 * so where core can build it the guard answers with the 403 response.
	 */
	public function test_refusal_is_a_response_where_core_can_convert_it(): void {
		$this->assertSame( array(), $this->run_guard( array( 'expires_at' => time() + DAY_IN_SECONDS ) ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction(
			'rest_convert_error_to_response',
			array(
				'times'  => 1,
				'return' => static function ( $error ) {
					$data = $error->get_error_data();
					return new \WP_REST_Response( array( 'code' => $error->get_error_code() ), $data['status'] );
				},
			)
		);
		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me' );
		$request->set_body_params( array( 'password' => 'TEST_FAKE_KEY' ) );
		$result = \ai_site_connector_site_guard_pre_dispatch( null, null, $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$this->assertSame( array( 'code' => 'rest_forbidden_app_password_auth' ), $result->get_data() );
	}

	/**
	 * Core leaves a role whose definition was removed out of $user->roles;
	 * the stored operator grant still makes the password an AI credential.
	 */
	public function test_operator_grant_counts_without_the_role_definition(): void {
		$user        = new \WP_User();
		$user->ID    = self::USER;
		$user->caps  = array( 'ai_site_operator' => true );
		$this->assertTrue( \ai_site_connector_site_guard_blocks_management( $user, array( 'uuid' => self::UUID, 'app_id' => 'TEST_FAKE_APP' ), null ) );
		$user->caps = array( 'subscriber' => true );
		$this->assertFalse( \ai_site_connector_site_guard_blocks_management( $user, array( 'uuid' => self::UUID, 'app_id' => 'TEST_FAKE_APP' ), null ) );
	}

	/**
	 * R17SEC-01: where the connector does not run, an AI or restricted
	 * Application Password cannot mint, change or delete Application
	 * Passwords or set a login password, email or roles through core's
	 * REST routes; reads, other fields and unrestricted human passwords
	 * keep working.
	 *
	 * @dataProvider provide_management_cases
	 */
	public function test_ai_or_restricted_password_cannot_manage_credentials_without_the_connector( $entry, bool $multisite, array $item, array $roles, string $method, string $route, array $params, ?string $expected ): void {
		if ( is_array( $entry ) && isset( $entry['expires_at'] ) ) {
			$entry['expires_at'] += time();
		}
		$this->assertSame( array(), $this->run_guard( $entry, $multisite, $item, $roles ), 'the password itself is accepted' );
		$this->assertSame( $expected, $this->dispatch( $method, $route, $params ) );
	}

	public function provide_management_cases(): array {
		$denied  = 'rest_forbidden_app_password_auth';
		$expiry  = array( 'expires_at' => DAY_IN_SECONDS );
		$ip      = array( 'ip_allowlist' => array( '203.0.113.0/24' ) );
		$site    = array( 'blog_ids' => array( 2 ) );
		$human   = array( 'app_id' => 'TEST_FAKE_APP' );
		$ai      = array( 'app_id' => 'ai-site-connector' );
		$mint    = array( 'POST', '/wp/v2/users/me/application-passwords', array( 'name' => 'x' ) );
		$reassign = array( 'force' => true, 'reassign' => self::USER );
		return array(
			'expiring mints a password'          => array_merge( array( $expiry, false, $human, array() ), $mint, array( $denied ) ),
			'ip-limited sets the login password' => array( $ip, false, $human, array(), 'POST', '/wp/v2/users/me', array( 'password' => 'TEST_FAKE_KEY' ), $denied ),
			'site-limited deletes a password'    => array( $site, true, $human, array(), 'DELETE', '/wp/v2/users/7/application-passwords/abc', array(), $denied ),
			'site-limited, mixed case route'     => array( $site, true, $human, array(), 'PUT', '/WP/V2/Users/7/Application-Passwords', array(), $denied ),
			'expiring changes email'             => array( $expiry, false, $human, array(), 'PUT', '/wp/v2/users/7', array( 'email' => 'x@example.com' ), $denied ),
			'expiring changes roles via create'  => array( $expiry, false, $human, array(), 'POST', '/wp/v2/users', array( 'roles' => array( 'administrator' ) ), $denied ),
			'AI app id, no extras, mints'        => array_merge( array( null, false, $ai, array() ), $mint, array( $denied ) ),
			'operator role, no extras, email'    => array( null, false, $human, array( 'ai_site_operator' ), 'PATCH', '/wp/v2/users/me', array( 'email' => null ), $denied ),
			'expiring lists passwords'           => array( $expiry, false, $human, array(), 'GET', '/wp/v2/users/me/application-passwords', array(), null ),
			'expiring edits display name'        => array( $expiry, false, $human, array(), 'POST', '/wp/v2/users/me', array( 'name' => 'x' ), null ),
			'expiring writes a post'             => array( $expiry, false, $human, array(), 'POST', '/wp/v2/posts', array( 'password' => 'x' ), null ),
			'unrestricted human mints'           => array_merge( array( null, false, $human, array() ), $mint, array( null ) ),
			'unrestricted extras, human, email'  => array( array( 'created_by' => 1 ), false, $human, array(), 'POST', '/wp/v2/users/me', array( 'email' => 'x@example.com' ), null ),
			// R49SEC-01: deleting another user (force + reassign to the AI account).
			'AI deletes another user'            => array( null, false, $ai, array(), 'DELETE', '/wp/v2/users/1', $reassign, $denied ),
			'AI deletes, mixed case, line break' => array( null, false, $ai, array(), 'delete', "/WP/V2/Users/1\n", $reassign, $denied ),
			'AI deletes, encoded id'             => array( null, false, $ai, array(), 'DELETE', '/wp/v2/users/%31', $reassign, $denied ),
			'operator role deletes a user'       => array( null, false, $human, array( 'ai_site_operator' ), 'DELETE', 'wp/v2/users/1/', array(), $denied ),
			'expiring deletes another user'      => array( $expiry, false, $human, array(), 'DELETE', '/wp/v2/users/1', $reassign, $denied ),
			'AI deletes its own account'         => array( null, false, $ai, array(), 'DELETE', '/wp/v2/users/' . self::USER, $reassign, null ),
			'AI deletes another via id param'    => array( null, false, $ai, array(), 'DELETE', '/wp/v2/users/' . self::USER, array( 'id' => 1 ) + $reassign, $denied ),
			'AI deletes /users/me'               => array( null, false, $ai, array(), 'DELETE', '/wp/v2/users/me', $reassign, null ),
			'unrestricted human deletes a user'  => array( null, false, $human, array(), 'DELETE', '/wp/v2/users/1', $reassign, null ),
		);
	}

	/**
	 * The refusal only applies to the user the password authenticated, and
	 * a password the guard refused never counts as authenticated.
	 */
	public function test_management_refusal_follows_the_authenticated_password(): void {
		$this->assertSame( null, $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords' ), 'no Application Password used' );
		$this->assertSame( array(), $this->run_guard( null, false, array( 'app_id' => 'ai-site-connector' ) ) );
		$this->assertSame( null, $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords', array(), 0 ), 'not signed in' );
		$this->assertSame( null, $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords', array(), self::USER + 1 ), 'another user' );
		$this->assertSame( 'rest_forbidden_app_password_auth', $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords' ) );
	}

	public function test_refused_password_never_counts_as_authenticated(): void {
		$this->assertSame( array( 'rest_application_password_expired' ), $this->run_guard( array( 'expires_at' => time() - 60 ) ) );
		$this->assertSame( array(), \ai_site_connector_site_guard_authenticated() );
		$this->assertSame( null, $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords' ) );
	}

	/**
	 * The guard's route and field rules answer like the connector's.
	 *
	 * @dataProvider provide_route_cases
	 */
	public function test_management_routes_match_the_connector( string $method, string $route, array $params ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		$fields   = \AI_Site_Connector_Permissions::account_credential_fields( $route, $method, $params );
		$expected = \AI_Site_Connector_Permissions::is_app_password_management_request( $route, $method ) ? 'application_passwords' : ( array() === $fields ? '' : $fields );
		if ( \AI_Site_Connector_Permissions::is_foreign_user_delete_request( $route, $method, self::USER, $params ) ) {
			$expected = 'delete_user';
		}
		$this->assertSame( $expected, \ai_site_connector_site_guard_management_request( $route, $method, $params, self::USER ) );
	}

	public function provide_route_cases(): array {
		return array(
			'mint'               => array( 'POST', '/wp/v2/users/me/application-passwords', array() ),
			'mint, no slash'     => array( 'POST', 'wp/v2/users/me/application-passwords', array() ),
			'introspect'         => array( 'GET', '/wp/v2/users/me/application-passwords/introspect', array() ),
			'delete one'         => array( 'DELETE', '/wp/v2/users/3/application-passwords/abc', array() ),
			'head'               => array( 'HEAD', '/wp/v2/users/3/application-passwords', array() ),
			'password'           => array( 'POST', '/wp/v2/users/me', array( 'password' => 'x' ) ),
			'all fields'         => array( 'PUT', '/wp/v2/users/3/', array( 'roles' => array(), 'email' => '', 'password' => null ) ),
			'create user'        => array( 'POST', '/wp/v2/users', array( 'email' => 'x@example.com' ) ),
			'name only'          => array( 'POST', '/wp/v2/users/me', array( 'name' => 'x' ) ),
			'read with password' => array( 'GET', '/wp/v2/users/me', array( 'password' => 'x' ) ),
			'other route'        => array( 'POST', '/wp/v2/users/me/sessions', array( 'password' => 'x' ) ),
			'delete other user'  => array( 'DELETE', '/wp/v2/users/1', array( 'force' => true, 'reassign' => 7 ) ),
			'delete, line break' => array( 'DELETE', "/WP/V2/users/1\n", array() ),
			'delete, encoded'    => array( 'DELETE', '/wp/v2/users/%31', array() ),
			'delete own account' => array( 'DELETE', '/wp/v2/users/7', array() ),
			'delete me'          => array( 'DELETE', '/wp/v2/users/me', array() ),
			'delete own, id=1'   => array( 'DELETE', '/wp/v2/users/7', array( 'id' => 1 ) ),
			'delete own, id=7'   => array( 'DELETE', '/wp/v2/users/7', array( 'id' => '7' ) ),
			'delete collection'  => array( 'DELETE', '/wp/v2/users', array() ),
			'wc password'        => array( 'PUT', '/wc/v3/customers/1', array( 'password' => 'x' ) ),
			'wc all fields'      => array( 'POST', "/WC/V2/Customers/1\n", array( 'meta_data' => array(), 'email' => null, 'password' => 'x' ) ),
			'wc encoded'         => array( 'POST', '/wc/v1/customer%73/1', array( 'email' => 'x@example.com' ) ),
			'wc create'          => array( 'POST', '/wc/v3/customers', array( 'email' => 'x@example.com' ) ),
			'wc name only'       => array( 'PUT', '/wc/v3/customers/1', array( 'first_name' => 'x' ) ),
			'wc read by email'   => array( 'GET', '/wc/v3/customers', array( 'email' => 'x@example.com' ) ),
			'wc delete other'    => array( 'DELETE', '/wc/v3/customers/1', array( 'force' => true ) ),
			'wc delete own'      => array( 'DELETE', '/wc/v3/customers/7', array() ),
			'wc delete, id=1'    => array( 'DELETE', '/wc/v3/customers/7', array( 'id' => 1 ) ),
			'wc batch update'    => array( 'POST', '/wc/v3/customers/batch', array( 'update' => array( array( 'id' => 1, 'password' => 'x' ) ) ) ),
			'wc batch create'    => array( 'POST', '/wc/v3/customers/batch', array( 'email' => 'x@example.com', 'create' => array( array( 'username' => 'x' ) ) ) ),
			'wc batch delete'    => array( 'POST', '/wc/v3/customers/batch', array( 'delete' => array( 7, array( 'id' => 1 ) ) ) ),
			'wc batch own'       => array( 'POST', '/wc/v3/customers/batch', array( 'delete' => array( 7 ) ) ),
			'wc batch junk'      => array( 'POST', '/wc/v3/customers/batch', array( 'update' => 'x', 'create' => array( 'x' ), 'delete' => 1 ) ),
			'wc other route'     => array( 'PUT', '/wc/v3/orders/1', array( 'meta_data' => array() ) ),
		);
	}

	/** WooCommerce before 10.x reads the object as (int) array = user 1. */
	public function test_wc_batch_delete_object_with_own_id_is_refused_without_the_connector(): void {
		$this->assertSame( array(), $this->run_guard( null, false, array( 'app_id' => 'ai-site-connector' ) ) );
		$this->assertSame( 'rest_forbidden_app_password_auth', $this->dispatch( 'POST', '/wc/v3/customers/batch', array( 'delete' => array( array( 'id' => self::USER ) ) ) ) );
	}

	/** R57SEC-01: the guard refuses account changes through WooCommerce's customers routes. */
	public function test_wc_customer_changes_are_refused_without_the_connector(): void {
		$this->assertSame( array(), $this->run_guard( null, false, array( 'app_id' => 'ai-site-connector' ) ) );
		$denied = 'rest_forbidden_app_password_auth';
		$this->assertSame( $denied, $this->dispatch( 'PUT', '/wc/v3/customers/1', array( 'password' => 'TEST_FAKE_PASSWORD' ) ) );
		$this->assertSame( $denied, $this->dispatch( 'DELETE', '/wc/v3/customers/1', array( 'force' => true ) ) );
		$this->assertSame( $denied, $this->dispatch( 'POST', '/wc/v3/customers/batch', array( 'update' => array( array( 'id' => 1, 'email' => 'x@example.com' ) ) ) ) );
		$this->assertSame( $denied, $this->dispatch( 'POST', '/wc/v3/customers/batch', array( 'delete' => array( 1 ) ) ) );
		$this->assertNull( $this->dispatch( 'PUT', '/wc/v3/customers/1', array( 'first_name' => 'x' ) ) );
	}

	/**
	 * R38SEC-02: where the connector does not run (a sibling site of a
	 * network), an AI or restricted Application Password cannot install,
	 * activate, deactivate or delete plugins through core's /wp/v2/plugins
	 * routes, in any case, URL-encoded, or as a batch sub-request (which
	 * runs rest_pre_dispatch the same way); reads and unrestricted human
	 * passwords keep working.
	 *
	 * @dataProvider provide_plugin_cases
	 */
	public function test_ai_or_restricted_password_cannot_manage_plugins_without_the_connector( $entry, array $item, array $roles, string $method, string $route, array $params, ?string $expected ): void {
		if ( is_array( $entry ) && isset( $entry['expires_at'] ) ) {
			$entry['expires_at'] += time();
		}
		$this->assertSame( array(), $this->run_guard( $entry, true, $item, $roles ), 'the password itself is accepted' );
		$this->assertSame( $expected, $this->dispatch( $method, $route, $params ) );
	}

	/** WooCommerce's POST /wc-admin/themes unpacks an uploaded zip of PHP. */
	public function test_wc_theme_zip_upload_is_refused(): void {
		$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
		$this->assertNotNull( $this->dispatch( 'POST', '/wc-admin/themes', array() ) );
	}

	/** WooCommerce's onboarding routes install and switch to any theme. */
	public function test_wc_onboarding_theme_install_and_activate_are_refused(): void {
		$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
		$this->assertNotNull( $this->dispatch( 'POST', '/wc-admin/onboarding/themes/install', array( 'theme' => 'some-theme' ) ) );
		$this->assertNotNull( $this->dispatch( 'POST', '/wc-admin/onboarding/themes/activate', array( 'theme' => 'some-theme' ) ) );
	}

	public function provide_plugin_cases(): array {
		$denied  = 'ai_site_connector_plugin_protected';
		$ai      = array( 'app_id' => 'ai-site-connector' );
		$human   = array( 'app_id' => 'TEST_FAKE_APP' );
		$expiry  = array( 'expires_at' => DAY_IN_SECONDS );
		$install = array( 'slug' => 'code-snippets', 'status' => 'active' );
		return array(
			'AI installs and activates'       => array( null, $ai, array(), 'POST', '/wp/v2/plugins', $install, $denied ),
			'AI installs, trailing slash'     => array( null, $ai, array(), 'POST', '/wp/v2/plugins/', $install, $denied ),
			'AI installs, mixed case'         => array( null, $ai, array(), 'post', '/WP/V2/Plugins', $install, $denied ),
			'AI installs, no leading slash'   => array( null, $ai, array(), 'POST', 'wp/v2/plugins', $install, $denied ),
			'AI installs, line break'         => array( null, $ai, array(), 'POST', "/wp/v2/plugins\n", $install, $denied ),
			'AI installs, encoded route'      => array( null, $ai, array(), 'POST', '/wp/v2/plugin%73', $install, $denied ),
			'AI activates another plugin'     => array( null, $ai, array(), 'PUT', '/wp/v2/plugins/code-snippets/code-snippets', array( 'status' => 'active' ), $denied ),
			'operator role deletes a plugin'  => array( null, $human, array( 'ai_site_operator' ), 'DELETE', '/wp/v2/plugins/hello', array(), $denied ),
			'expiring human activates'        => array( $expiry, $human, array(), 'PATCH', '/wp/v2/plugins/akismet/akismet', array( 'status' => 'active' ), $denied ),
			'AI installs via WooCommerce'     => array( null, $ai, array(), 'POST', '/wc-admin/plugins/install', array( 'plugins' => 'code-snippets' ), $denied ),
			'AI activates via WooCommerce'    => array( null, $ai, array(), 'PUT', '/WC-Admin/plugin%73/activate', array( 'plugins' => 'code-snippets' ), $denied ),
			'expiring human, WC onboarding'   => array( $expiry, $human, array(), 'POST', '/wc-admin/onboarding/plugins/install-and-activate', array( 'plugins' => array( 'code-snippets' ) ), $denied ),
			'AI uploads a theme zip'          => array( null, $ai, array(), 'POST', '/wc-admin/themes', array(), $denied ),
			'expiring human, WC theme'        => array( $expiry, $human, array(), 'POST', '/wc-admin/onboarding/themes/activate', array( 'theme' => 'some-theme' ), $denied ),
			'AI WooCommerce.com installer'    => array( null, $ai, array(), 'POST', '/wccom-site/v3/installer', array( 'product-id' => 1 ), $denied ),
			'AI clicks a WooCommerce note'    => array( null, $ai, array(), 'POST', '/wc-analytics/admin/notes/12/action/34', array(), $denied ),
			'AI sets WC auto-update'          => array( null, $ai, array(), 'POST', '/wc/v3/marketplace/subscriptions/auto-update', array( 'enabled' => true ), $denied ),
			'unrestricted human, WC theme'    => array( null, $human, array(), 'POST', '/wc-admin/themes', array(), null ),
			'AI lists WooCommerce plugins'    => array( null, $ai, array(), 'GET', '/wc-admin/plugins/active', array(), null ),
			'unrestricted human, WooCommerce' => array( null, $human, array(), 'POST', '/wc-admin/plugins/install', array( 'plugins' => 'code-snippets' ), null ),
			'AI lists plugins'                => array( null, $ai, array(), 'GET', '/wp/v2/plugins', array(), null ),
			'AI reads one plugin'             => array( null, $ai, array(), 'GET', '/wp/v2/plugins/hello', array(), null ),
			'AI writes a post'                => array( null, $ai, array(), 'POST', '/wp/v2/posts', array( 'title' => 'x' ), null ),
			'unrestricted human installs'     => array( null, $human, array(), 'POST', '/wp/v2/plugins', $install, null ),
		);
	}

	/**
	 * A /batch/v1 sub-request goes through the same rest_pre_dispatch
	 * callback and gets a 403 response, not a bare WP_Error.
	 */
	public function test_plugin_refusal_is_a_response_for_batch_sub_requests(): void {
		$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/plugins' );
		$request->set_body_params( array( 'slug' => 'code-snippets', 'status' => 'active' ) );
		$result = \ai_site_connector_site_guard_pre_dispatch( null, null, $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$this->assertSame( 'ai_site_connector_plugin_protected', $result->get_data()['code'] );
		$this->assertSame( array( 'status' => 403, 'reason' => 'plugin_management' ), $result->get_data()['data'] );
	}

	/**
	 * ai_site_connector_allow_ai_plugin_management opts other plugins back
	 * in, as where the connector runs (R35SEC-01); the connector itself
	 * stays protected, since deleting it on one site deletes its files for
	 * the whole network.
	 */
	public function test_filter_opts_other_plugins_in_but_never_the_connector(): void {
		$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'plugin_basename',
			array(
				'return' => static function ( $file ) {
					return ltrim( (string) $file, '/' );
				},
			)
		);
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_plugin_management' )->with( false, '/wp/v2/plugins', 'POST', array( 'slug' => 'code-snippets' ) )->reply( true );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_plugin_management' )->with( false, '/wp/v2/plugins/hello', 'DELETE', array() )->reply( true );
		$this->assertNull( $this->dispatch( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets' ) ) );
		$this->assertNull( $this->dispatch( 'DELETE', '/wp/v2/plugins/hello' ) );
		$this->assertSame( 'ai_site_connector_plugin_protected', $this->dispatch( 'PUT', '/wp/v2/plugins/akismet/akismet', array( 'status' => 'active' ) ), 'not opted in' );
		foreach ( array( '/wp/v2/plugins/ai-site-connector/ai-site-connector', '/wp/v2/plugins/AI-Site-Connector/AI-Site-Connector.php', '/wp/v2/plugins/ai-site-connector%2Fai-site-connector', '/wp/v2/plugins/renamed/ai-site-connector' ) as $route ) {
			$this->assertTrue( \ai_site_connector_site_guard_names_connector( $route, array() ), $route );
			$this->assertSame( 'ai_site_connector_plugin_protected', $this->dispatch( 'DELETE', $route ), $route );
		}
		$this->assertFalse( \ai_site_connector_site_guard_names_connector( '/wp/v2/plugins/hello', array() ) );
		$this->assertFalse( \ai_site_connector_site_guard_names_connector( '/wp/v2/plugins/ai-site-connector-extra/main', array() ) );
	}

	/**
	 * The guard's plugin route rule answers like the connector's.
	 *
	 * @dataProvider provide_plugin_route_cases
	 */
	public function test_plugin_routes_match_the_connector( string $method, string $route ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		$this->assertSame(
			\AI_Site_Connector_Permissions::is_plugin_management_request( $route, $method ),
			\ai_site_connector_site_guard_plugin_request( $route, $method )
		);
	}

	public function provide_plugin_route_cases(): array {
		return array(
			'install'          => array( 'POST', '/wp/v2/plugins' ),
			'install, encoded' => array( 'POST', '/wp/v2/plugin%73' ),
			'line break'       => array( 'POST', "/wp/v2/plugins\n" ),
			'activate'         => array( 'PUT', '/wp/v2/plugins/hello' ),
			'delete'           => array( 'DELETE', '/WP/V2/PLUGINS/a/b' ),
			'list'             => array( 'GET', '/wp/v2/plugins' ),
			'head'             => array( 'HEAD', '/wp/v2/plugins/hello' ),
			'prefix only'      => array( 'POST', '/wp/v2/pluginsx' ),
			'themes'           => array( 'POST', '/wp/v2/themes' ),
			'wc install'       => array( 'POST', '/wc-admin/plugins/install' ),
			'wc onboarding'    => array( 'POST', '/WC-Admin/onboarding/plugins/install-and-activate' ),
			'wc marketing'     => array( 'POST', '/wc-admin/marketing/overview/activate-plugin' ),
			'wc marketplace'   => array( 'POST', '/wc/v3/marketplace/subscriptions/activate-plugin' ),
			'wc subscription'  => array( 'POST', "/wc/v3/marketplace/subscriptions/activate\n" ),
			'wc disconnect'    => array( 'POST', '/wc/v3/marketplace/subscriptions/disconnect' ),
			'wc active list'   => array( 'GET', '/wc-admin/plugins/active' ),
			'wc prefix only'   => array( 'POST', '/wc-admin/pluginsx' ),
			'wc auto-update'   => array( 'POST', '/wc/v3/marketplace/subscriptions/auto-update' ),
			'wc theme upload'  => array( 'POST', '/wc-admin/theme%73' ),
			'wc theme install' => array( 'POST', '/wc-admin/onboarding/themes/install' ),
			'wc theme prefix'  => array( 'POST', '/wc-admin/themesx' ),
			'wccom installer'  => array( 'POST', '/wccom-site/v3/installer' ),
			'wccom status'     => array( 'POST', '/wccom-site/v3/status' ),
			'wc note action'   => array( 'POST', '/wc-analytics/admin/notes/12/action/34' ),
			'wc note update'   => array( 'PUT', '/wc-analytics/admin/notes/12' ),
		);
	}

	/**
	 * R62SEC-01: the guard's option route rule answers like the connector's.
	 *
	 * @dataProvider provide_option_route_cases
	 */
	public function test_option_routes_match_the_connector( string $method, string $route, bool $expected ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		$this->assertSame( $expected, \AI_Site_Connector_Permissions::is_option_write_request( $route, $method ) );
		$this->assertSame( $expected, \ai_site_connector_site_guard_option_write_request( $route, $method ) );
	}

	public function provide_option_route_cases(): array {
		return array(
			'write'         => array( 'POST', '/wc-admin/options', true ),
			'mixed case'    => array( 'put', 'WC-Admin/Options/', true ),
			'line break'    => array( 'PATCH', "/wc-admin/options\n", true ),
			'encoded'       => array( 'POST', '/wc-admin/option%73', true ),
			'blueprint'     => array( 'POST', '/wc-admin/blueprint/import-step', true ),
			'import 9.3'    => array( 'POST', '/blueprint/import', true ),
			'import 9.7'    => array( 'POST', '/wc-admin/blueprint/import', true ),
			'queue 9.7'     => array( 'POST', '/wc-admin/blueprint/queue', true ),
			'process 9.7'   => array( 'POST', '/wc-admin/blueprint/process', true ),
			'export'        => array( 'POST', '/wc-admin/blueprint/export', false ),
			'export 9.3'    => array( 'POST', '/blueprint/export', false ),
			'read'          => array( 'GET', '/wc-admin/options', false ),
			'prefix only'   => array( 'POST', '/wc-admin/optionsx', false ),
			'core settings' => array( 'POST', '/wp/v2/settings', false ),
		);
	}

	/**
	 * R38SEC-02 review: the plugin refusal does not follow
	 * ai_site_connector_block_app_password_management, which only decides
	 * credential management: returning false there still leaves AI
	 * credentials unable to manage plugins, and returning true for an
	 * unrestricted human password does not refuse its plugin requests.
	 */
	public function test_plugin_refusal_ignores_the_credential_management_filter(): void {
		WP_Mock::onFilter( 'ai_site_connector_block_app_password_management' )->with( true, self::USER, self::UUID, 'ai-site-connector' )->reply( false );
		$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
		$this->assertSame( 'ai_site_connector_plugin_protected', $this->dispatch( 'DELETE', '/wp/v2/plugins/ai-site-connector/ai-site-connector' ) );
		$this->assertSame( 'ai_site_connector_plugin_protected', $this->dispatch( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets' ) ) );
		$this->assertNull( $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords', array( 'name' => 'x' ) ), 'credential filter still applies to credentials' );

		WP_Mock::onFilter( 'ai_site_connector_block_app_password_management' )->with( false, self::USER, self::UUID, 'TEST_FAKE_APP' )->reply( true );
		$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'TEST_FAKE_APP' ) ) );
		$this->assertNull( $this->dispatch( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets' ) ), 'unrestricted human manages plugins' );
		$this->assertSame( 'rest_forbidden_app_password_auth', $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords', array( 'name' => 'x' ) ) );
	}

	/** Core's single-site REST settings, as register_initial_settings() names them. */
	private static function mock_core_settings( array $extra = array() ): void {
		$settings = array(
			'blogname'       => array( 'show_in_rest' => array( 'name' => 'title' ) ),
			'siteurl'        => array( 'show_in_rest' => array( 'name' => 'url' ) ),
			'admin_email'    => array( 'show_in_rest' => array( 'name' => 'email' ) ),
			'posts_per_page' => array( 'show_in_rest' => true ),
			'default_role'   => array( 'show_in_rest' => false ),
		);
		WP_Mock::userFunction( 'get_registered_settings', array( 'return' => array_merge( $settings, $extra ) ) );
	}

	/**
	 * R44SEC-01: where the connector does not run, an AI or restricted
	 * Application Password cannot set url (siteurl), email (admin_email) or
	 * an unlisted setting through core's /wp/v2/settings route, in any
	 * case, URL-encoded or as a batch sub-request; allowlisted settings,
	 * reads and unrestricted human passwords keep working.
	 *
	 * @dataProvider provide_settings_cases
	 */
	public function test_ai_or_restricted_password_cannot_repoint_the_site_without_the_connector( $entry, array $item, array $roles, string $method, string $route, array $params, ?string $expected ): void {
		self::mock_core_settings( array( 'some_plugin_option' => array( 'show_in_rest' => true ) ) );
		if ( is_array( $entry ) && isset( $entry['expires_at'] ) ) {
			$entry['expires_at'] += time();
		}
		$this->assertSame( array(), $this->run_guard( $entry, false, $item, $roles ), 'the password itself is accepted' );
		$this->assertSame( $expected, $this->dispatch( $method, $route, $params ) );
	}

	public function provide_settings_cases(): array {
		$denied = 'ai_site_connector_settings_protected';
		$ai     = array( 'app_id' => 'ai-site-connector' );
		$human  = array( 'app_id' => 'TEST_FAKE_APP' );
		$expiry = array( 'expires_at' => DAY_IN_SECONDS );
		$url    = array( 'url' => 'https://attacker.example' );
		return array(
			'AI sets the site address'       => array( null, $ai, array(), 'POST', '/wp/v2/settings', $url, $denied ),
			'AI sets the admin email'        => array( null, $ai, array(), 'PUT', '/wp/v2/settings', array( 'email' => 'x@attacker.example' ), $denied ),
			'AI, mixed case'                 => array( null, $ai, array(), 'patch', '/WP/V2/Settings', $url, $denied ),
			'AI, trailing slash'             => array( null, $ai, array(), 'POST', 'wp/v2/settings/', $url, $denied ),
			'AI, line break'                 => array( null, $ai, array(), 'POST', "/wp/v2/settings\n", $url, $denied ),
			'AI, encoded route'              => array( null, $ai, array(), 'POST', '/wp/v2/setting%73', $url, $denied ),
			'AI sets an unlisted setting'    => array( null, $ai, array(), 'POST', '/wp/v2/settings', array( 'some_plugin_option' => '1' ), $denied ),
			'operator role sets the address' => array( null, $human, array( 'ai_site_operator' ), 'POST', '/wp/v2/settings', $url, $denied ),
			'expiring human sets the email'  => array( $expiry, $human, array(), 'POST', '/wp/v2/settings', array( 'email' => 'x@attacker.example' ), $denied ),
			'AI sets an option via WC'       => array( null, $ai, array(), 'POST', '/wc-admin/options', array( 'siteurl' => 'https://attacker.example' ), $denied ),
			'AI, WC options, empty body'     => array( null, $ai, array(), 'POST', '/WC-Admin/option%73/', array(), $denied ),
			'expiring human, WC blueprint'   => array( $expiry, $human, array(), 'POST', '/wc-admin/blueprint/import-step', array( 'step_definition' => array() ), $denied ),
			'AI reads WC options'            => array( null, $ai, array(), 'GET', '/wc-admin/options', array( 'options' => 'siteurl' ), null ),
			'unrestricted human, WC options' => array( null, $human, array(), 'POST', '/wc-admin/options', array( 'siteurl' => 'https://example.test' ), null ),
			'AI sets the title'              => array( null, $ai, array(), 'POST', '/wp/v2/settings', array( 'title' => 'Hi', 'posts_per_page' => 5, 'not_a_setting' => 'x' ), null ),
			'AI reads settings'              => array( null, $ai, array(), 'GET', '/wp/v2/settings', $url, null ),
			'AI writes a post'               => array( null, $ai, array(), 'POST', '/wp/v2/posts', $url, null ),
			'unrestricted human sets it'     => array( null, $human, array(), 'POST', '/wp/v2/settings', $url, null ),
		);
	}

	/**
	 * The settings refusal is a 403 response (batch sub-requests), names
	 * the refused settings, and the allowlist filter opens other settings
	 * but never url or email.
	 */
	public function test_settings_refusal_is_a_response_and_follows_the_allowlist(): void {
		self::mock_core_settings( array( 'some_plugin_option' => array( 'show_in_rest' => true ) ) );
		$this->assertSame( array(), $this->run_guard( null, false, array( 'app_id' => 'ai-site-connector' ) ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( array( 'title' => 'Hi', 'url' => 'https://attacker.example', 'email' => 'x@attacker.example' ) );
		$result = \ai_site_connector_site_guard_pre_dispatch( null, null, $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$this->assertSame( 'ai_site_connector_settings_protected', $result->get_data()['code'] );
		$this->assertSame( array( 'status' => 403, 'reason' => 'site_settings', 'fields' => array( 'url', 'email' ) ), $result->get_data()['data'] );

		// The guard's default list is the connector's: the filter only
		// answers when it is handed exactly that list.
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		WP_Mock::onFilter( 'ai_site_connector_ai_settings_allowlist' )->with( \AI_Site_Connector_Permissions::AI_SETTINGS_ALLOWLIST )->reply( array( 'title', 'some_plugin_option', 'url', 'email' ) );
		$this->assertSame( array(), \ai_site_connector_site_guard_settings_request( '/wp/v2/settings', 'POST', array( 'some_plugin_option' => '1' ) ) );
		$this->assertSame( array( 'url', 'email' ), \ai_site_connector_site_guard_settings_request( '/wp/v2/settings', 'POST', array( 'url' => 'x', 'email' => 'y' ) ) );
	}

	/**
	 * Sign the guard's authenticated user in as core does ($current_user).
	 *
	 * @param int $user_id User ID, 0 for none.
	 */
	private static function set_current_user( int $user_id ): void {
		if ( 0 === $user_id ) {
			unset( $GLOBALS['current_user'] );
			return;
		}
		$user                    = new \WP_User();
		$user->ID                = $user_id;
		$GLOBALS['current_user'] = $user;
	}

	/**
	 * R39SEC-01: where the connector does not run, an AI credential keeps
	 * no unfiltered_html or unfiltered_upload for its own user (a super
	 * admin is the only role holding them on a network), so core's
	 * kses_init() turns kses on for what it saves. Other capabilities,
	 * other users, human passwords and requests before the user is set are
	 * left alone.
	 */
	public function test_ai_credential_loses_unfiltered_caps_without_the_connector(): void {
		$super = array( 'unfiltered_html' );
		try {
			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
			$this->assertSame( $super, \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER ), 'user not set yet' );
			self::set_current_user( self::USER );
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER ) );
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_upload' ), 'unfiltered_upload', self::USER ) );
			$this->assertSame( array( 'edit_posts' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'edit_posts' ), 'edit_posts', self::USER ), 'other capability' );
			// R58SEC-02: core maps edit_css to the unfiltered_html primitive.
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'edit_css', self::USER ), 'custom CSS' );
			$this->assertSame( $super, \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER + 1 ), 'another user' );

			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'TEST_FAKE_APP' ), array( 'ai_site_operator' ) ) );
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER ), 'operator role' );

			$this->assertSame( array(), $this->run_guard( array( 'expires_at' => time() + DAY_IN_SECONDS ), true, array( 'app_id' => 'TEST_FAKE_APP' ) ) );
			$this->assertSame( $super, \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER ), 'restricted human password is not an AI credential' );
			$this->assertSame( $super, \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'edit_css', self::USER ), 'human password keeps edit_css' );
		} finally {
			self::set_current_user( 0 );
		}
	}

	/**
	 * ai_site_connector_allow_ai_unfiltered_html opts an AI credential back
	 * in, as where the connector runs (R38SEC-01).
	 */
	public function test_unfiltered_html_filter_opts_ai_credentials_back_in(): void {
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_unfiltered_html' )->with( false, 'unfiltered_html', self::USER )->reply( true );
		try {
			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
			self::set_current_user( self::USER );
			$this->assertSame( array( 'unfiltered_html' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_html' ), 'unfiltered_html', self::USER ) );
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_upload' ), 'unfiltered_upload', self::USER ), 'not opted in' );
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_html' ), 'edit_css', self::USER ), 'edit_css is decided on its own' );
			WP_Mock::onFilter( 'ai_site_connector_allow_ai_unfiltered_html' )->with( false, 'edit_css', self::USER )->reply( true );
			$this->assertSame( array( 'unfiltered_html' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_html' ), 'edit_css', self::USER ), 'edit_css opted in' );
		} finally {
			self::set_current_user( 0 );
		}
	}

	/**
	 * R39SEC-01: the guard hooks map_meta_cap last, and rest_pre_dispatch
	 * turns kses on for an AI credential when it is off (a user core set
	 * before the guard recorded the password); a human password is left
	 * alone.
	 */
	public function test_rest_dispatch_turns_kses_on_for_ai_credentials(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php' );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'map_meta_cap',\\s*'ai_site_connector_site_guard_drop_unfiltered_caps',\\s*PHP_INT_MAX,\\s*3\\s*\\)/", $source ) );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'rest_pre_dispatch',\\s*'ai_site_connector_site_guard_refresh_kses',\\s*0,\\s*1\\s*\\)/", $source ) );

		$kses = 0;
		WP_Mock::userFunction(
			'kses_init',
			array(
				'return' => static function () use ( &$kses ) {
					++$kses;
				},
			)
		);
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );
		try {
			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'TEST_FAKE_APP' ) ) );
			self::set_current_user( self::USER );
			$this->assertNull( \ai_site_connector_site_guard_refresh_kses( null ) );
			$this->assertSame( 0, $kses, 'human password' );

			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
			$this->assertNull( \ai_site_connector_site_guard_refresh_kses( null ) );
			$this->assertSame( 1, $kses, 'AI credential' );
		} finally {
			self::set_current_user( 0 );
		}
	}

	/**
	 * R58SEC-02: core's block custom CSS filters (WordPress 7.0+) are set
	 * up apart from kses_init(), so the same late refresh turns them on,
	 * also when kses is already on.
	 */
	public function test_rest_dispatch_turns_block_css_filters_on_for_ai_credentials(): void {
		$css = 0;
		WP_Mock::userFunction(
			'wp_custom_css_kses_init',
			array(
				'return' => static function () use ( &$css ) {
					++$css;
				},
			)
		);
		WP_Mock::userFunction( 'kses_init', array( 'times' => 0 ) );
		WP_Mock::userFunction(
			'has_filter',
			array(
				'return' => static function ( $hook, $callback ) {
					return 'wp_filter_post_kses' === $callback ? 10 : false;
				},
			)
		);
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );
		try {
			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'TEST_FAKE_APP' ) ) );
			self::set_current_user( self::USER );
			$this->assertNull( \ai_site_connector_site_guard_refresh_kses( null ) );
			$this->assertSame( 0, $css, 'human password' );

			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
			$this->assertNull( \ai_site_connector_site_guard_refresh_kses( null ) );
			$this->assertSame( 1, $css, 'AI credential' );
		} finally {
			self::set_current_user( 0 );
		}
	}

	/**
	 * R39SEC-01 review: with kses on, wp_update_post() re-saves every field
	 * of the stored post, so an AI credential's title-only update would
	 * strip a human admin's iframe from content it never sent. A field
	 * submitted unchanged keeps its stored value; a changed field keeps
	 * core's filtered value; human passwords and new posts are left alone.
	 */
	public function test_unchanged_fields_keep_stored_markup_for_ai_credentials(): void {
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php' );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'wp_insert_post_data',\\s*'ai_site_connector_site_guard_keep_unchanged_fields',\\s*PHP_INT_MAX,\\s*4\\s*\\)/", $source ) );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'wp_insert_attachment_data',\\s*'ai_site_connector_site_guard_keep_unchanged_fields',\\s*PHP_INT_MAX,\\s*4\\s*\\)/", $source ), 'attachments too' );

		$stored_content = '<p>Hi</p><iframe src="https://example.invalid/embed"></iframe>';
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => new \WP_Post(
					array(
						'ID'           => 42,
						'post_title'   => 'Old title',
						'post_content' => $stored_content,
					)
				),
			)
		);
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		$data        = array( 'post_title' => 'New title', 'post_content' => '<p>Hi</p>' );
		$unsanitized = array( 'ID' => 42, 'post_title' => 'New title', 'post_content' => $stored_content );
		$kept        = array( 'post_title' => 'New title', 'post_content' => $stored_content );
		try {
			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'ai-site-connector' ) ) );
			self::set_current_user( self::USER );
			$this->assertSame( $kept, \ai_site_connector_site_guard_keep_unchanged_fields( $data, array(), $unsanitized, true ) );
			$this->assertSame( $kept, \ai_site_connector_site_guard_keep_unchanged_fields( $data, array(), $unsanitized ), 'WordPress 5.6-5.9 passes three arguments' );
			$this->assertSame( $data, \ai_site_connector_site_guard_keep_unchanged_fields( $data, array(), $unsanitized, false ), 'new post' );
			$changed = array_merge( $unsanitized, array( 'post_content' => $stored_content . '<script>x</script>' ) );
			$this->assertSame( $data, \ai_site_connector_site_guard_keep_unchanged_fields( $data, array(), $changed, true ), 'changed content stays filtered' );

			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'TEST_FAKE_APP' ) ) );
			$this->assertSame( $data, \ai_site_connector_site_guard_keep_unchanged_fields( $data, array(), $unsanitized, true ), 'human password' );
		} finally {
			self::set_current_user( 0 );
		}
	}

	/**
	 * Sign a request in the way an OAuth server plugin does: $current_user
	 * set, no Application Password, a Bearer token in the request.
	 *
	 * @param string $where header, query, post or body.
	 */
	private static function bearer_request( string $where = 'header' ): void {
		self::set_current_user( self::USER );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'wp_parse_url',
			array(
				'return' => static function ( $url ) {
					return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test double for wp_parse_url().
				},
			)
		);
		if ( 'header' === $where ) {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_KEY';
		} elseif ( 'redirect' === $where ) {
			$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bearer TEST_FAKE_KEY';
		} elseif ( 'query' === $where ) {
			$_GET['access_token'] = 'TEST_FAKE_KEY';
		} elseif ( 'post' === $where ) {
			$_POST['access_token'] = 'TEST_FAKE_KEY';
		} elseif ( 'body' === $where ) {
			require_once __DIR__ . '/fixtures/wp-rest-server-raw-stub.php';
			$_SERVER['REQUEST_METHOD']  = 'PUT';
			$_SERVER['CONTENT_TYPE']    = 'application/x-www-form-urlencoded; charset=UTF-8';
			$GLOBALS['asc_ut_raw_body'] = 'title=x&access_token=TEST_FAKE_KEY';
		}
	}

	private static function end_bearer_request(): void {
		self::set_current_user( 0 );
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['REQUEST_METHOD'], $_SERVER['CONTENT_TYPE'], $_GET['access_token'], $_POST['access_token'], $GLOBALS['asc_ut_raw_body'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['wp_rest_application_password_uuid'] );
	}

	/**
	 * R42SEC-01: where the connector does not run, an OAuth Bearer AI
	 * client (a Bearer token on a site whose network-wide constant names
	 * an authorization server) gets the AI credential record, so it is
	 * refused plugin and credential management and keeps no
	 * unfiltered_html, as is_bearer_ai_request() decides where the
	 * connector runs. Every token form RFC 6750 allows counts.
	 *
	 * @dataProvider provide_bearer_token_forms
	 */
	public function test_bearer_ai_client_is_held_to_ai_rules_without_the_connector( string $where ): void {
		define( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS', 'https://auth.example.invalid' );
		$kses = 0;
		WP_Mock::userFunction(
			'kses_init',
			array(
				'return' => static function () use ( &$kses ) {
					++$kses;
				},
			)
		);
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );
		$super = array( 'unfiltered_html' );
		try {
			$this->assertSame( $super, \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER ), 'no user signed in yet' );
			self::bearer_request( $where );
			$this->assertSame(
				array( 'user_id' => self::USER, 'blocked' => true, 'plugins_blocked' => true, 'ai' => true ),
				\ai_site_connector_site_guard_authenticated()
			);
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER ) );
			$this->assertSame( array( 'do_not_allow' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_upload' ), 'unfiltered_upload', self::USER ) );
			$this->assertSame( $super, \ai_site_connector_site_guard_drop_unfiltered_caps( $super, 'unfiltered_html', self::USER + 1 ), 'another user' );
			$this->assertSame( 'ai_site_connector_plugin_protected', $this->dispatch( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets', 'status' => 'active' ) ) );
			$this->assertSame( 'rest_forbidden_app_password_auth', $this->dispatch( 'POST', '/wp/v2/users/me/application-passwords', array( 'name' => 'x' ) ) );
			$this->assertSame( 'rest_forbidden_app_password_auth', $this->dispatch( 'POST', '/wp/v2/users/me', array( 'password' => 'TEST_FAKE_KEY' ) ) );
			$this->assertNull( $this->dispatch( 'GET', '/wp/v2/plugins' ), 'reads stay allowed' );
			$this->assertNull( \ai_site_connector_site_guard_refresh_kses( null ) );
			$this->assertSame( 1, $kses, 'kses turned on before dispatch' );
		} finally {
			self::end_bearer_request();
		}
	}

	public function provide_bearer_token_forms(): array {
		return array(
			'Authorization header'          => array( 'header' ),
			'header after a rewrite'        => array( 'redirect' ),
			'access_token query parameter'  => array( 'query' ),
			'access_token POST body'        => array( 'post' ),
			'access_token form body on PUT' => array( 'body' ),
		);
	}

	/**
	 * R42SEC-01: a Bearer token alone is not an AI client: the site must
	 * name an authorization server (constant or filter) or opt the request
	 * in through ai_site_connector_is_bearer_ai_request. An Application
	 * Password, a nonce-checked cookie session or no signed-in user is
	 * never a Bearer AI client.
	 */
	public function test_bearer_client_needs_a_configured_server_or_the_filter(): void {
		try {
			self::bearer_request();
			$this->assertSame( array(), \ai_site_connector_site_guard_authenticated(), 'no authorization server configured' );
			$this->assertSame( array( 'unfiltered_html' ), \ai_site_connector_site_guard_drop_unfiltered_caps( array( 'unfiltered_html' ), 'unfiltered_html', self::USER ) );
			$this->assertNull( $this->dispatch( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets' ) ) );

			WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'http://auth.example.invalid', 'https://auth.example.invalid/?x=1' ) );
			$this->assertSame( array(), \ai_site_connector_site_guard_authenticated(), 'only invalid issuers' );

			WP_Mock::onFilter( 'ai_site_connector_is_bearer_ai_request' )->with( false, self::USER, true )->reply( true );
			$this->assertTrue( \ai_site_connector_site_guard_authenticated()['ai'] ?? false, 'opted in by the filter' );

			$GLOBALS['wp_rest_auth_cookie'] = true;
			$this->assertSame( array(), \ai_site_connector_site_guard_authenticated(), 'nonce-checked cookie session' );
			unset( $GLOBALS['wp_rest_auth_cookie'] );

			$GLOBALS['wp_rest_application_password_uuid'] = self::UUID;
			$this->assertSame( array(), \ai_site_connector_site_guard_authenticated(), 'signed in with an Application Password' );
			unset( $GLOBALS['wp_rest_application_password_uuid'] );

			self::set_current_user( 0 );
			$this->assertSame( array(), \ai_site_connector_site_guard_authenticated(), 'not signed in' );
		} finally {
			self::end_bearer_request();
		}
	}

	/**
	 * Without a token only a REST request can be an AI client, and only
	 * when ai_site_connector_is_bearer_ai_request opts it in (an OAuth or
	 * JWT plugin that reads its own header), as in the connector.
	 */
	public function test_tokenless_rest_request_counts_only_when_the_filter_opts_in(): void {
		WP_Mock::onFilter( 'ai_site_connector_is_bearer_ai_request' )->with( false, self::USER, false )->reply( true );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		try {
			self::set_current_user( self::USER );
			$this->assertSame( array(), \ai_site_connector_site_guard_authenticated(), 'not a REST request' );
			define( 'REST_REQUEST', true );
			$this->assertSame( self::USER, \ai_site_connector_site_guard_authenticated()['user_id'] ?? 0 );
		} finally {
			self::end_bearer_request();
		}
	}

	/**
	 * An accepted Application Password keeps its own record: a human
	 * password that also sends a Bearer-looking access_token is not turned
	 * into an AI client.
	 */
	public function test_application_password_record_wins_over_bearer_signals(): void {
		define( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS', 'https://auth.example.invalid' );
		try {
			self::bearer_request( 'query' );
			$this->assertSame( array(), $this->run_guard( null, true, array( 'app_id' => 'TEST_FAKE_APP' ) ) );
			$this->assertFalse( \ai_site_connector_site_guard_authenticated()['ai'] );
			$this->assertNull( $this->dispatch( 'POST', '/wp/v2/plugins', array( 'slug' => 'code-snippets' ) ) );
		} finally {
			self::end_bearer_request();
		}
	}

	/**
	 * The guard reads the configured authorization servers as the
	 * connector's discovery does.
	 *
	 * @dataProvider provide_issuer_cases
	 */
	public function test_oauth_servers_match_the_connector( array $servers ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( $servers );
		WP_Mock::userFunction(
			'wp_parse_url',
			array(
				'return' => static function ( $url ) {
					return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test double for wp_parse_url().
				},
			)
		);
		$this->assertSame( \AI_Site_Connector_Discovery::oauth_authorization_servers(), \ai_site_connector_site_guard_oauth_servers() );
	}

	public function provide_issuer_cases(): array {
		return array(
			'https'          => array( array( 'https://auth.example.invalid' ) ),
			'http localhost' => array( array( 'http://localhost:8080', 'http://127.0.0.1' ) ),
			'http remote'    => array( array( 'http://auth.example.invalid' ) ),
			'query'          => array( array( 'https://auth.example.invalid/?a=1' ) ),
			'fragment'       => array( array( 'https://auth.example.invalid/#x' ) ),
			'no host'        => array( array( 'https:///x', '' ) ),
			'padded, mixed'  => array( array( ' https://a.example.invalid ', 42, 'HTTPS://b.example.invalid' ) ),
		);
	}

	/**
	 * Run wp.setOptions through the guard's wrapper (R45SEC-01), with core
	 * signing in a client the guard recorded as $auth.
	 *
	 * @return array{0: mixed, 1: \wp_xmlrpc_server}
	 */
	private function guard_set_options( array $options, array $auth ): array {
		require_once __DIR__ . '/fixtures/xmlrpc-set-options-stub.php';
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		$server                              = new \wp_xmlrpc_server();
		$GLOBALS['wp_xmlrpc_server']         = $server;
		$GLOBALS['asc_ut_pre_update_option'] = 'ai_site_connector_site_guard_hold_option_write';
		$server->sign_in                     = static function () use ( $auth ) {
			\ai_site_connector_site_guard_authenticated( $auth );
		};
		$methods = \ai_site_connector_site_guard_wrap_xmlrpc_set_options( array( 'wp.setOptions' => 'this:wp_setOptions' ) );
		$this->assertSame( 'ai_site_connector_site_guard_xmlrpc_set_options', $methods['wp.setOptions'] );
		try {
			$res = \ai_site_connector_site_guard_xmlrpc_set_options( array( 1, 'aiop', 'TEST_FAKE_KEY', $options ) );
		} finally {
			unset( $GLOBALS['wp_xmlrpc_server'], $GLOBALS['asc_ut_pre_update_option'] );
		}
		return array( $res, $server );
	}

	public function test_guard_refuses_ai_registration_over_xmlrpc(): void {
		list( $res, $server ) = $this->guard_set_options(
			array( 'blog_title' => 'Hi', 'users_can_register' => '1' ),
			array( 'user_id' => self::USER, 'blocked' => true, 'plugins_blocked' => true, 'ai' => true )
		);
		$this->assertInstanceOf( \IXR_Error::class, $res );
		$this->assertSame( 403, $res->code );
		// Nothing the call names was written; the sign-in's own write was.
		$this->assertSame( array( '_transient_asc_ut_signin' => 1 ), $server->written );
	}

	public function test_guard_refuses_image_sizes_for_a_restricted_password(): void {
		list( $res, $server ) = $this->guard_set_options(
			array( 'thumbnail_size_w' => 9999 ),
			array( 'user_id' => self::USER, 'blocked' => true, 'plugins_blocked' => true, 'ai' => false )
		);
		$this->assertInstanceOf( \IXR_Error::class, $res );
		$this->assertArrayNotHasKey( 'thumbnail_size_w', $server->written );
	}

	public function test_guard_reads_the_allowlist_after_sign_in(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		require_once __DIR__ . '/fixtures/xmlrpc-set-options-stub.php';
		$auth                                = array( 'user_id' => self::USER, 'blocked' => true, 'plugins_blocked' => true, 'ai' => true );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		$server                              = new \wp_xmlrpc_server();
		$GLOBALS['wp_xmlrpc_server']         = $server;
		$GLOBALS['asc_ut_pre_update_option'] = 'ai_site_connector_site_guard_hold_option_write';
		$server->sign_in                     = static function () use ( $auth ) {
			\ai_site_connector_site_guard_authenticated( $auth );
			WP_Mock::onFilter( 'ai_site_connector_ai_settings_allowlist' )->with( array( 'title', 'description', 'timezone', 'date_format', 'time_format', 'start_of_week', 'language', 'use_smilies', 'default_category', 'default_post_format', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts', 'default_ping_status', 'default_comment_status', 'site_logo', 'site_icon' ) )->reply( array() );
		};
		\ai_site_connector_site_guard_wrap_xmlrpc_set_options( array( 'wp.setOptions' => 'this:wp_setOptions' ) );
		try {
			$res = \ai_site_connector_site_guard_xmlrpc_set_options( array( 1, 'aiop', 'TEST_FAKE_KEY', array( 'blog_title' => 'Hi' ) ) );
		} finally {
			unset( $GLOBALS['wp_xmlrpc_server'], $GLOBALS['asc_ut_pre_update_option'] );
		}
		$this->assertInstanceOf( \IXR_Error::class, $res );
		$this->assertArrayNotHasKey( 'blogname', $server->written );
	}

	public function test_guard_lets_ai_set_allowed_names_over_xmlrpc(): void {
		list( $res, $server ) = $this->guard_set_options(
			array( 'blog_title' => 'Hi', 'software_version' => 'x' ),
			array( 'user_id' => self::USER, 'blocked' => true, 'plugins_blocked' => true, 'ai' => true )
		);
		$this->assertSame( array( 'core-result' => array( 'blog_title', 'software_version' ) ), $res );
		$this->assertSame( 'Hi', $server->written['blogname'] );
	}

	public function test_guard_leaves_ordinary_passwords_alone_over_xmlrpc(): void {
		list( $res, $server ) = $this->guard_set_options(
			array( 'users_can_register' => '1' ),
			array( 'user_id' => self::USER, 'blocked' => false, 'plugins_blocked' => false, 'ai' => false )
		);
		$this->assertSame( array( 'core-result' => array( 'users_can_register' ) ), $res );
		$this->assertSame( '1', $server->written['users_can_register'] );
	}

	public function test_guard_xmlrpc_rule_matches_the_connector(): void {
		require_once __DIR__ . '/fixtures/xmlrpc-set-options-stub.php';
		$server = new \wp_xmlrpc_server();
		$cases  = array(
			array( 'blog_title' => 'a', 'blog_tagline' => 'b', 'time_zone' => '1', 'date_format' => 'Y', 'time_format' => 'H', 'default_comment_status' => 'open', 'default_ping_status' => 'open' ),
			array( 'users_can_register' => '1', 'thumbnail_size_w' => 1, 'medium_size_h' => 2, 'no_such' => 3, 'software_version' => 'x' ),
		);
		$this->assertSame( array(), \ai_site_connector_site_guard_xmlrpc_settings_refused( $cases[0] ) );
		$this->assertSame( array( 'users_can_register', 'thumbnail_size_w' ), \ai_site_connector_site_guard_xmlrpc_settings_refused( $cases[1], $server->blog_options ) );
		$this->assertSame( array( 'users_can_register', 'thumbnail_size_w', 'medium_size_h', 'no_such', 'software_version' ), \ai_site_connector_site_guard_xmlrpc_settings_refused( $cases[1] ) );
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		foreach ( $cases as $case ) {
			foreach ( array( null, $server->blog_options ) as $blog_options ) {
				$this->assertSame( \AI_Site_Connector_Permissions::xmlrpc_settings_refused( $case, $blog_options ), \ai_site_connector_site_guard_xmlrpc_settings_refused( $case, $blog_options ) );
			}
		}
	}

	public function test_guard_does_not_wrap_where_the_connector_runs(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		$methods = array( 'wp.setOptions' => 'this:wp_setOptions' );
		$this->assertSame( $methods, \ai_site_connector_site_guard_wrap_xmlrpc_set_options( $methods ) );
	}

	/**
	 * R63SEC-01: where the connector does not run, an AI or restricted
	 * password cannot create, change or delete WooCommerce webhooks.
	 *
	 * @dataProvider provide_webhook_cases
	 */
	public function test_ai_or_restricted_password_cannot_write_webhooks_without_the_connector( $entry, array $item, string $method, string $route, ?string $expected ): void {
		if ( is_array( $entry ) && isset( $entry['expires_at'] ) ) {
			$entry['expires_at'] += time();
		}
		$this->assertSame( array(), $this->run_guard( $entry, false, $item ), 'the password itself is accepted' );
		$this->assertSame( $expected, $this->dispatch( $method, $route, array( 'topic' => 'order.created' ) ) );
	}

	public function provide_webhook_cases(): array {
		$denied = 'ai_site_connector_webhook_protected';
		$ai     = array( 'app_id' => 'ai-site-connector' );
		$human  = array( 'app_id' => 'TEST_FAKE_APP' );
		return array(
			'AI creates'         => array( null, $ai, 'POST', '/wc/v3/webhooks', $denied ),
			'AI updates'         => array( null, $ai, 'PUT', '/wc/v2/webhooks/12', $denied ),
			'AI batch'           => array( null, $ai, 'POST', '/wc/v3/webhooks/batch', $denied ),
			'expiring human'     => array( array( 'expires_at' => DAY_IN_SECONDS ), $human, 'POST', '/wc/v3/webhooks', $denied ),
			'AI reads'           => array( null, $ai, 'GET', '/wc/v3/webhooks', null ),
			'unrestricted human' => array( null, $human, 'POST', '/wc/v3/webhooks', null ),
		);
	}

	/**
	 * R63SEC-01: the guard's refusal is a 403 response, and the opt-out
	 * filter lifts it.
	 */
	public function test_webhook_refusal_is_a_response_and_follows_the_filter(): void {
		$this->assertSame( array(), $this->run_guard( null, false, array( 'app_id' => 'ai-site-connector' ) ) );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_woocommerce_webhooks' )->with( false, '/wc/v3/webhooks', 'POST', array() )->reply( true );
		$this->assertNull( $this->dispatch( 'POST', '/wc/v3/webhooks' ) );
		$result = \ai_site_connector_site_guard_pre_dispatch( null, null, new \WP_REST_Request( 'DELETE', '/wc/v3/webhooks/12' ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$this->assertSame( array( 'status' => 403, 'reason' => 'woocommerce_webhook' ), $result->get_data()['data'] );
	}

	/**
	 * R63SEC-01: the guard's webhook route rule answers like the connector's.
	 *
	 * @dataProvider provide_webhook_route_cases
	 */
	public function test_webhook_routes_match_the_connector( string $method, string $route, bool $expected ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		$this->assertSame( $expected, \AI_Site_Connector_Permissions::is_woocommerce_webhook_write_request( $route, $method ) );
		$this->assertSame( $expected, \ai_site_connector_site_guard_webhook_request( $route, $method ) );
	}

	public function provide_webhook_route_cases(): array {
		return array(
			'create'      => array( 'POST', '/wc/v3/webhooks', true ),
			'item'        => array( 'DELETE', '/wc/v1/webhooks/12', true ),
			'batch'       => array( 'POST', '/wc/v2/webhooks/batch', true ),
			'mixed case'  => array( 'put', 'WC/V3/Webhooks/', true ),
			'line break'  => array( 'PATCH', "/wc/v3/webhooks\n", true ),
			'encoded'     => array( 'POST', '/wc/v3/webhook%73', true ),
			'read'        => array( 'GET', '/wc/v3/webhooks', false ),
			'prefix only' => array( 'POST', '/wc/v3/webhooksx', false ),
			'paypal'      => array( 'POST', '/wc/v3/paypal-webhooks', false ),
		);
	}
}
