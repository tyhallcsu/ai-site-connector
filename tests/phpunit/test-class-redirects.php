<?php
/**
 * Redirect source guard regression tests (R48SEC-02, R50SEC-01).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class RedirectsSourceGuardTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-redirects.php';
		WP_Mock::userFunction( 'rest_get_url_prefix', array( 'return' => 'wp-json' ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function urls( $home, $site ): void {
		WP_Mock::userFunction(
			'home_url',
			array(
				'return' => function ( $path = '' ) use ( $home ) {
					return $home . $path;
				},
			)
		);
		WP_Mock::userFunction(
			'site_url',
			array(
				'return' => function ( $path = '' ) use ( $site ) {
					return $site . $path;
				},
			)
		);
	}

	private function normalize( $source ) {
		$method = new \ReflectionMethod( \AI_Site_Connector_Redirects::class, 'normalize_source' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, $source );
	}

	public static function core_shortcut_sources(): array {
		return array(
			'login'           => array( '/login' ),
			'login slash'     => array( '/login/' ),
			'login upper'     => array( '/LOGIN' ),
			'login query'     => array( '/login?x=1' ),
			'login.php'       => array( '/login.php' ),
			'wp-login'        => array( '/wp-login' ),
			'admin'           => array( '/admin' ),
			'admin slash'     => array( '/Admin/' ),
			'dashboard'       => array( '/dashboard' ),
			'same-host login' => array( 'https://example.com/login' ),
		);
	}

	/**
	 * @dataProvider core_shortcut_sources
	 */
	public function test_core_admin_location_shortcuts_are_refused( $source ): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		$res = $this->normalize( $source );
		$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
		$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code() );
	}

	public function test_shortcuts_are_refused_under_home_and_site_paths(): void {
		$this->urls( 'https://example.com/blog', 'https://example.com/wp' );
		foreach ( array( '/blog/login', '/blog/admin/', '/wp/dashboard', '/wp/login', '/wp/wp-login', '/login' ) as $source ) {
			$res = $this->normalize( $source );
			$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
			$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code(), $source );
		}
	}

	public function test_paths_that_only_start_with_a_shortcut_stay_allowed(): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		foreach ( array( '/login-help', '/admin/old-page', '/dashboards', '/blog/login', '/old-page' ) as $source ) {
			$this->assertSame( $source, $this->normalize( $source ), $source );
		}
	}

	public function test_existing_protected_prefixes_still_refused(): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		foreach ( array( '/', '/wp-admin/', '/wp-login.php', '/wp-json/wp/v2/posts' ) as $source ) {
			$res = $this->normalize( $source );
			$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
			$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code(), $source );
		}
	}

	public static function rest_route_sources(): array {
		return array(
			'index.php mcp'      => array( '/index.php?rest_route=/ai-site-connector/v1/mcp' ),
			'index.php core'     => array( '/index.php?rest_route=/wp/v2/posts' ),
			'page rest_route'    => array( '/some-page?rest_route=/ai-site-connector/v1/mcp' ),
			'second param'       => array( '/some-page?a=1&rest_route=/wp/v2/users' ),
			'encoded key'        => array( '/some-page?rest%5Froute=/wp/v2/posts' ),
			'upper key'          => array( '/some-page?REST_ROUTE=/wp/v2/posts' ),
			'empty value'        => array( '/some-page?rest_route=' ),
			'same-host absolute' => array( 'https://example.com/index.php?rest_route=/ai-site-connector/v1/mcp' ),
			'path_info rest'     => array( '/index.php/wp-json/ai-site-connector/v1/mcp' ),
		);
	}

	/**
	 * R50SEC-01: on plain permalinks rest_url() is home/index.php?rest_route=...,
	 * so a rest_route query must be refused on any path.
	 *
	 * @dataProvider rest_route_sources
	 */
	public function test_rest_route_sources_are_refused( $source ): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		$res = $this->normalize( $source );
		$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
		$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code(), $source );
	}

	public function test_index_php_is_guarded_like_the_site_root(): void {
		$this->urls( 'https://example.com/blog', 'https://example.com/wp' );
		foreach ( array( '/index.php', '/INDEX.PHP', '/index.php?x=1', '/blog/index.php', '/wp/index.php/' ) as $source ) {
			$res = $this->normalize( $source );
			$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
			$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code(), $source );
		}
	}

	public function test_similar_queries_and_index_paths_stay_allowed(): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		foreach ( array( '/index.php/old-page', '/old/index.php', '/some-page?route=/x', '/some-page?my_rest_route=1' ) as $source ) {
			$this->assertSame( $source, $this->normalize( $source ), $source );
		}
	}

	public static function encoded_protected_sources(): array {
		return array(
			'wp-login'          => array( '/wp%2Dlogin.php' ),
			'wp-login lower'    => array( '/wp%2dlogin%2ephp' ),
			'double encoded'    => array( '/wp%252Dlogin.php' ),
			'triple encoded'    => array( '/wp%25252Dlogin.php' ),
			'login'             => array( '/%6Cogin' ),
			'upper case letter' => array( '/%4Cogin/' ),
			'wp-admin'          => array( '/wp%2Dadmin/' ),
			'rest'              => array( '/wp%2Djson/ai-site-connector/v1/mcp' ),
			'path_info rest'    => array( '/index%2Ephp/wp-json/wp/v2/posts' ),
			'index.php'         => array( '/index%2Ephp' ),
			'encoded query'     => array( '/login%3Fx=1' ),
			'encoded fragment'  => array( '/login%23x' ),
			'encoded root'      => array( '/%3Fx=1' ),
			'encoded rest_route' => array( '/some-page%3Frest_route=/wp/v2/posts' ),
			'same-host url'     => array( 'https://example.com/wp%2Dlogin.php' ),
		);
	}

	/**
	 * R62SEC-03: protected paths are compared percent-decoded too.
	 *
	 * @dataProvider encoded_protected_sources
	 */
	public function test_percent_encoded_protected_paths_are_refused_r62sec03( $source ): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		$res = $this->normalize( $source );
		$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
		$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code(), $source );
	}

	public function test_encoded_base_paths_are_guarded_in_both_forms_r62sec03(): void {
		$this->urls( 'https://example.com/caf%C3%A9', 'https://example.com/caf%C3%A9' );
		foreach ( array( '/caf%C3%A9/login', '/caf%c3%a9/wp%2Dlogin.php', "/caf\xC3\xA9/wp-admin/", '/c%61f%C3%A9/' ) as $source ) {
			$res = $this->normalize( $source );
			$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
			$this->assertSame( 'asc_redirect_protected_source', $res->get_error_code(), $source );
		}
	}

	public function test_encoded_slashes_and_dot_segments_are_refused_r62sec03(): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		$sources = array( '/%2Fwp-login.php', '/wp-json%2Fwp/v2/posts', '/a%252Fb', '/a%5Cb', '/a/../wp-login.php', '/./login', '/a/%2E%2E/wp-login.php', '/a/.%252e/login', '/a/..', '/a/%2E%2E%3Fx' );
		foreach ( $sources as $source ) {
			$res = $this->normalize( $source );
			$this->assertInstanceOf( \WP_Error::class, $res, $source . ' was accepted' );
			$this->assertSame( 'asc_redirect_invalid_source', $res->get_error_code(), $source );
		}
	}

	public function test_harmless_encoded_paths_are_returned_unchanged_r62sec03(): void {
		$this->urls( 'https://example.com', 'https://example.com' );
		foreach ( array( '/old%20page', '/caf%C3%A9/?x=%2F', '/100%25-off', '/what%3F', '/login%2Dhelp', '/.well-known/old', '/a..b/c...', '/50%-off' ) as $source ) {
			$this->assertSame( $source, $this->normalize( $source ), $source );
		}
	}
}
