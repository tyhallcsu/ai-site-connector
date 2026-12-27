<?php
/**
 * Redirect source guard regression tests (R48SEC-02).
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
}
