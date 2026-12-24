<?php
/**
 * R14SEC-01: AI or restricted Application Passwords cannot manage
 * Application Passwords through core's REST routes.
 * R14SEC-02: usage counters key on the matched route pattern and cap the
 * number of route keys per day.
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
class SecurityR14SecTest extends TestCase {

	const UUID = '11111111-2222-3333-4444-555555555555';
	const USER = 7;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-usage-tracker.php';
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

	private function check( $app_id, $route, $method ) {
		return \AI_Site_Connector_Permissions::check_app_password_management( self::USER, self::UUID, $app_id, $route, $method );
	}

	public function test_management_request_matches_core_password_routes_for_writes_only(): void {
		$p = \AI_Site_Connector_Permissions::class;
		$this->assertTrue( $p::is_app_password_management_request( '/wp/v2/users/me/application-passwords', 'POST' ) );
		$this->assertTrue( $p::is_app_password_management_request( '/wp/v2/users/12/application-passwords/' . self::UUID, 'DELETE' ) );
		$this->assertTrue( $p::is_app_password_management_request( '/wp/v2/users/12/application-passwords', 'DELETE' ) );
		$this->assertTrue( $p::is_app_password_management_request( '/WP/V2/Users/me/Application-Passwords', 'post' ) );
		$this->assertTrue( $p::is_app_password_management_request( 'wp/v2/users/me/application-passwords/' . self::UUID, 'PUT' ) );
		$this->assertTrue( $p::is_app_password_management_request( '/wp/v2/users/me/application-passwords/', 'PATCH' ) );
		$this->assertFalse( $p::is_app_password_management_request( '/wp/v2/users/me/application-passwords', 'GET' ) );
		$this->assertFalse( $p::is_app_password_management_request( '/wp/v2/users/me/application-passwords/introspect', 'GET' ) );
		$this->assertFalse( $p::is_app_password_management_request( '/wp/v2/users/me/application-passwords', 'OPTIONS' ) );
		$this->assertFalse( $p::is_app_password_management_request( '/wp/v2/users/me', 'POST' ) );
		$this->assertFalse( $p::is_app_password_management_request( '/wp/v2/users/me/application-passwordsx', 'POST' ) );
		$this->assertFalse( $p::is_app_password_management_request( '/ai-site-connector/v1/wp/v2/users/me/application-passwords', 'POST' ) );
	}

	public function test_ai_credential_cannot_mint_or_revoke_passwords(): void {
		foreach ( array( 'POST' => '/wp/v2/users/me/application-passwords', 'DELETE' => '/wp/v2/users/7/application-passwords/' . self::UUID ) as $method => $route ) {
			$res = $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, $route, $method );
			$this->assertInstanceOf( \WP_Error::class, $res, $method );
			$this->assertSame( 'rest_forbidden_app_password_auth', $res->get_error_code() );
			$this->assertSame( 403, $res->get_error_data()['status'] );
		}
		$this->assertSame( 'application_password_management_refused', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 'denied', \AI_Site_Connector_Audit_Log::$recorded[0][1]['status'] );
	}

	public function test_restricted_password_with_other_app_id_is_refused(): void {
		foreach ( array( array( 'expires_at' => time() + 3600 ), array( 'scopes' => array( 'POST /wp/v2/*' ) ), array( 'ip_allowlist' => array( '203.0.113.0/24' ) ), array( 'blog_ids' => array( 1 ) ) ) as $extras ) {
			$this->extras( $extras );
			$res = $this->check( 'some-other-app', '/wp/v2/users/me/application-passwords', 'POST' );
			$this->assertInstanceOf( \WP_Error::class, $res, (string) wp_json_encode( $extras ) );
		}
	}

	public function test_unrestricted_ordinary_password_and_reads_are_left_alone(): void {
		$this->extras( array( 'usage_counters' => array() ) );
		$this->assertTrue( $this->check( 'some-other-app', '/wp/v2/users/me/application-passwords', 'POST' ) );
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/users/me/application-passwords', 'GET' ) );
		$this->assertTrue( $this->check( \AI_Site_Connector_Permissions::PLUGIN_APP_ID, '/wp/v2/posts', 'POST' ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_pattern_label_replaces_named_groups_including_nested_ones(): void {
		$t = \AI_Site_Connector_Usage_Tracker::class;
		$this->assertSame( '/wp/v2/posts/{id}', $t::pattern_label( '/wp/v2/posts/(?P<id>[\d]+)' ) );
		$this->assertSame( '/wp/v2/types/{type}', $t::pattern_label( '/wp/v2/types/(?P<type>[\w-]+)' ) );
		$this->assertSame( '/wp/v2/users/{user_id}/application-passwords/{uuid}', $t::pattern_label( '/wp/v2/users/(?P<user_id>(?:[\d]+|me))/application-passwords/(?P<uuid>[\w\-]+)' ) );
		$this->assertSame( '/wp/v2/templates/{id}', $t::pattern_label( '/wp/v2/templates/(?P<id>([^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)[\/\w%-]+)' ) );
		$this->assertSame( '/ai-site-connector/v1/health', $t::pattern_label( '/ai-site-connector/v1/health' ) );
	}

	public function test_observer_counts_the_matched_route_pattern_not_the_raw_path(): void {
		$routes = array(
			'/'                             => array(),
			'/wp/v2/types'                  => array(),
			'/wp/v2/types/(?P<type>[\w-]+)' => array(),
			'/wp/v2/posts/(?P<id>[\d]+)'    => array(),
		);
		$server = new class( $routes ) {
			private $routes;
			public function __construct( $routes ) {
				$this->routes = $routes;
			}
			public function get_routes() {
				return $this->routes;
			}
		};
		WP_Mock::userFunction( 'rest_get_server', array( 'return' => $server ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$response = new \WP_HTTP_Response( array(), 404 );
		$paths    = array( '/wp/v2/posts/42' );
		for ( $i = 0; $i < 120; $i++ ) {
			$paths[] = '/wp/v2/types/random-' . $i;
		}
		foreach ( $paths as $path ) {
			$request = new \WP_REST_Request( 'GET', $path );
			\AI_Site_Connector_Usage_Tracker::start_timer( null, array(), $request );
			\AI_Site_Connector_Usage_Tracker::observe_request( $response, array(), $request );
		}
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		$extras = \AI_Site_Connector_App_Password_Meta::get_extras( self::USER, self::UUID );
		$this->assertCount( 1, $extras['usage_counters'], 'one day bucket (flush day, not the clock when asserting)' );
		$day    = reset( $extras['usage_counters'] );
		$this->assertSame( 121, $day['requests'] );
		$this->assertSame( array( '/wp/v2/posts/{id}' => 1, '/wp/v2/types/{type}' => 120 ), $day['by_route'] );
		$this->assertSame( array( '/wp/v2/posts/{id}', '/wp/v2/types/{type}' ), array_keys( $day['latency_by_route'] ) );
	}

	public function test_overlapping_routes_are_told_apart_by_handler_and_method(): void {
		$get_handler  = array( 'methods' => array( 'GET' => true ), 'callback' => 'asc_get' );
		$post_handler = array( 'methods' => array( 'POST' => true ), 'callback' => 'asc_post' );
		$routes       = array(
			'/x/(?P<slug>[\w-]+)' => array( $get_handler ),
			'/x/(?P<name>[\w-]+)' => array( $post_handler ),
			'/y/(?P<one>[\w-]+)'  => array( $get_handler ),
			'/y/(?P<two>[\w-]+)'  => array( $post_handler ),
		);
		$server       = new class( $routes ) {
			private $routes;
			public function __construct( $routes ) {
				$this->routes = $routes;
			}
			public function get_routes() {
				return $this->routes;
			}
		};
		WP_Mock::userFunction( 'rest_get_server', array( 'return' => $server ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$ok = new \WP_REST_Response( array(), 200 );
		// Handler core dispatched to wins.
		\AI_Site_Connector_Usage_Tracker::observe_request( $ok, $post_handler, new \WP_REST_Request( 'POST', '/x/a' ) );
		\AI_Site_Connector_Usage_Tracker::observe_request( $ok, $get_handler, new \WP_REST_Request( 'GET', '/x/a' ) );
		// Without a handler, the first route accepting the method (HEAD falls back to GET).
		\AI_Site_Connector_Usage_Tracker::observe_request( $ok, array(), new \WP_REST_Request( 'POST', '/y/b' ) );
		\AI_Site_Connector_Usage_Tracker::observe_request( $ok, array(), new \WP_REST_Request( 'HEAD', '/y/b' ) );
		\AI_Site_Connector_Usage_Tracker::observe_request( $ok, array(), new \WP_REST_Request( 'GET', '/nowhere' ) );
		\AI_Site_Connector_Usage_Tracker::flush_buffer();
		// The one bucket written (the flush day), not the clock now: UTC midnight cannot break it.
		$day = reset( \AI_Site_Connector_App_Password_Meta::get_extras( self::USER, self::UUID )['usage_counters'] );
		$this->assertEquals(
			array( '/x/{name}' => 1, '/x/{slug}' => 1, '/y/{two}' => 1, '/y/{one}' => 1, \AI_Site_Connector_App_Password_Meta::OTHER_ROUTE_KEY => 1 ),
			$day['by_route']
		);
	}

	public function test_add_usage_caps_route_keys_per_day(): void {
		$meta  = \AI_Site_Connector_App_Password_Meta::class;
		$batch = array();
		$lat   = array();
		for ( $i = 0; $i < $meta::MAX_ROUTES_PER_DAY + 30; $i++ ) {
			$batch[ '/route/r' . $i ] = 1;
			$lat[ '/route/r' . $i ]   = array( 'ms' => 5, 'n' => 1, 'max' => 5 );
		}
		$batch[ '/' . str_repeat( 'a', $meta::MAX_ROUTE_KEY_LENGTH + 1 ) ] = 1;
		$meta::add_usage( self::USER, self::UUID, count( $batch ), 0, $batch, array( 'latency_by_route' => $lat ) );
		// A second flush adds a new route and an already-counted one.
		$meta::add_usage( self::USER, self::UUID, 2, 0, array( '/route/new' => 1, '/route/r0' => 1 ), array( 'latency_by_route' => array( '/route/new' => array( 'ms' => 1, 'n' => 1, 'max' => 1 ) ) ) );

		$counters = $meta::get_extras( self::USER, self::UUID )['usage_counters'];
		$day      = reset( $counters ); // The one bucket written, not the clock now.
		$this->assertCount( $meta::MAX_ROUTES_PER_DAY + 1, $day['by_route'] );
		$this->assertSame( 32, $day['by_route'][ $meta::OTHER_ROUTE_KEY ] );
		$this->assertSame( 2, $day['by_route']['/route/r0'] );
		$this->assertArrayNotHasKey( '/route/new', $day['by_route'] );
		$this->assertCount( $meta::MAX_ROUTES_PER_DAY + 1, $day['latency_by_route'] );
		$this->assertSame( 31, $day['latency_by_route'][ $meta::OTHER_ROUTE_KEY ]['n'] );
		$this->assertSame( array_sum( $day['by_route'] ), $day['requests'] );
	}
}
