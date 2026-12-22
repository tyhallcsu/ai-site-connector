<?php
/**
 * R20SEC-01 / R20SEC-02: scope and CIDR input fails closed.
 *
 * - A scope entry with an unknown method ('GTE', 'READ', 'GET,POST') or an
 *   empty route is dropped by normalize_scopes(), not widened to '*', and
 *   a list with no valid entry stores the deny-all marker instead of [].
 * - A CIDR whose prefix is not 1-3 digits ('1.2.3.4/', '1.2.3.4/x') never
 *   matches, in the connector, in the site guard and in the trusted-proxy
 *   list, instead of being cast to /0 (every address).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ScopesCidrR20SecTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function normalize_scopes( array $scopes ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_App_Password_Meta', 'normalize_scopes' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		}
		return $m->invoke( null, $scopes );
	}

	private static function allows( $method, $route, array $scopes ) {
		return \AI_Site_Connector_App_Password_Meta::route_matches_scopes( $method, $route, $scopes );
	}

	public function test_mistyped_method_is_dropped_not_widened_to_every_method(): void {
		$stored = self::normalize_scopes(
			array(
				array( 'method' => 'GTE', 'route' => '/wp/v2/posts' ),
				array( 'method' => 'get', 'route' => 'wp/v2/pages' ),
			)
		);
		$this->assertSame( array( array( 'method' => 'GET', 'route' => '/wp/v2/pages' ) ), $stored );
		$this->assertFalse( self::allows( 'POST', '/wp/v2/posts', $stored ) );
		$this->assertFalse( self::allows( 'DELETE', '/wp/v2/posts/5', $stored ) );
	}

	public function test_only_invalid_entries_store_the_deny_all_marker(): void {
		foreach ( array(
			array( array( 'method' => 'GTE', 'route' => '/wp/v2/posts' ) ),
			array( array( 'method' => 'GET,POST', 'route' => '/wp/v2/posts' ), array( 'method' => 'READ', 'route' => '/wp/v2/pages' ) ),
			array( array( 'method' => 'GET', 'route' => '' ) ),
			array( array( 'method' => 'GET' ) ),
			array( 'GET:/wp/v2/posts' ),
		) as $input ) {
			$stored = self::normalize_scopes( $input );
			$this->assertSame( array( \AI_Site_Connector_App_Password_Meta::DENY_ALL_SCOPE ), $stored, wp_json_encode_or_export( $input ) );
			foreach ( array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS' ) as $method ) {
				$this->assertFalse( self::allows( $method, '/', $stored ), $method . ' /' );
				$this->assertFalse( self::allows( $method, '/wp/v2/posts', $stored ), $method . ' /wp/v2/posts' );
			}
			// Round-trips unchanged (set_extras() re-normalizes stored scopes).
			$this->assertSame( $stored, self::normalize_scopes( $stored ) );
		}
		$this->assertSame( array(), self::normalize_scopes( array() ), 'no entries still means no restriction' );
	}

	public function test_valid_scopes_normalize_as_before(): void {
		$this->assertSame(
			array(
				array( 'method' => '*', 'route' => '/wp/v2/pages' ),
				array( 'method' => 'POST', 'route' => '/wp/v2/posts/*' ),
			),
			self::normalize_scopes(
				array(
					array( 'route' => 'wp/v2/pages' ),
					array( 'method' => ' post ', 'route' => '/wp/v2/posts/*' ),
				)
			)
		);
	}

	public function test_validate_scopes_names_each_bad_entry(): void {
		$result = \AI_Site_Connector_App_Password_Meta::validate_scopes(
			array(
				array( 'method' => 'GET', 'route' => 'wp/v2/posts' ),
				array( 'method' => 'GTE', 'route' => '/wp/v2/posts' ),
				array( 'method' => 'GET', 'route' => ' ' ),
				array( 'method' => '', 'route' => '/wp/v2/pages' ),
				array( 'method' => '*', 'route' => '/' ),
			)
		);
		$this->assertSame(
			array(
				array( 'method' => 'GET', 'route' => '/wp/v2/posts' ),
				array( 'method' => '*', 'route' => '/' ),
			),
			$result['valid']
		);
		$this->assertSame( array( 'GTE:/wp/v2/posts', 'GET:', ':/wp/v2/pages' ), $result['invalid'] );
	}

	public function test_invalid_scope_error_marks_the_scopes_field(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		$this->assertSame( 'scopes', \AI_Site_Connector_Admin_App_Passwords::generate_error_field( 'invalid_scopes' ) );
	}

	/**
	 * @dataProvider provide_bad_prefixes
	 */
	public function test_cidr_with_a_non_numeric_prefix_never_matches( string $cidr, string $ip ): void {
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( $cidr ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $ip, array( $cidr ) ), 'connector' );
		$this->assertFalse( \ai_site_connector_site_guard_ip_matches( $ip, array( $cidr ) ), 'site guard' );
	}

	public function provide_bad_prefixes(): array {
		return array(
			'v4 empty prefix'     => array( '203.0.113.9/', '198.51.100.7' ),
			'v4 letter prefix'    => array( '203.0.113.9/x', '198.51.100.7' ),
			'v4 spaced prefix'    => array( '203.0.113.0/ 0', '198.51.100.7' ),
			'v4 signed prefix'    => array( '203.0.113.0/+0', '198.51.100.7' ),
			'v4 long prefix'      => array( '203.0.113.0/0000', '198.51.100.7' ),
			'no subnet'           => array( '/x', '198.51.100.7' ),
			'bare slash'          => array( '/', '198.51.100.7' ),
			'v6 empty prefix'     => array( '2001:db8::1/', '2001:db9::5' ),
			'v6 letter prefix'    => array( '2001:db8::1/abc', '2001:db9::5' ),
			'mapped empty prefix' => array( '::ffff:203.0.113.9/', '198.51.100.7' ),
		);
	}

	public function test_allowlist_with_only_a_malformed_prefix_denies_every_ip(): void {
		$m = new \ReflectionMethod( 'AI_Site_Connector_App_Password_Meta', 'normalize_cidrs' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$stored = $m->invoke( null, array( '203.0.113.9/', '203.0.113.9/x' ) );
		$this->assertNotSame( array(), $stored, 'kept as stored, not emptied to "no restriction"' );
		foreach ( array( '203.0.113.9', '198.51.100.7', '8.8.8.8' ) as $ip ) {
			$this->assertFalse( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $ip, $stored ), $ip );
		}
	}

	public function test_malformed_trusted_proxy_entry_is_ignored(): void {
		// '10.0.0.5/' used to cast to /0, so every address counted as a
		// trusted proxy: every X-Forwarded-For hop was skipped and each
		// client behind the real proxy collapsed to the proxy's address.
		foreach ( array( '10.0.0.0/8, 10.0.0.5/', '10.0.0.0/8,10.0.0.5/x', array( '10.0.0.0/8', '/x' ) ) as $proxies ) {
			$this->assertSame( '198.51.100.7', \AI_Site_Connector_Permissions::pick_forwarded_ip( '10.0.0.2', '203.0.113.9, 198.51.100.7', $proxies ) );
		}
		// A list holding only a malformed entry names no proxy: XFF from
		// any peer is ignored.
		foreach ( array( '10.0.0.5/', array( '10.0.0.5/x' ) ) as $proxies ) {
			$this->assertSame( '198.51.100.50', \AI_Site_Connector_Permissions::pick_forwarded_ip( '198.51.100.50', '203.0.113.9', $proxies ) );
		}
	}
}

/**
 * Message helper for assertions.
 *
 * @param mixed $value Value.
 * @return string
 */
function wp_json_encode_or_export( $value ) {
	return var_export( $value, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test failure message.
}
