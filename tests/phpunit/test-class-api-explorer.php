<?php
/**
 * Unit tests for AI_Site_Connector_API_Explorer request validation.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ApiExplorerTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-api-explorer.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function code( $result ): string {
		return $result instanceof \WP_Error ? $result->get_error_code() : 'ok';
	}

	public function test_get_needs_no_confirmation(): void {
		$this->assertTrue( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/ai-site-connector/v1/health', false ) );
		$this->assertTrue( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/wp/v2/posts', false ) );
	}

	/**
	 * UX-04: a single click must not run a write route such as /cache/purge.
	 */
	public function test_write_methods_are_refused_without_confirmation(): void {
		foreach ( array( 'POST', 'PUT', 'PATCH', 'DELETE' ) as $method ) {
			$this->assertSame(
				'asc_explorer_unconfirmed_write',
				$this->code( \AI_Site_Connector_API_Explorer::check_request( $method, '/ai-site-connector/v1/cache/purge', false ) ),
				$method
			);
		}
	}

	public function test_write_methods_run_once_confirmed(): void {
		$this->assertTrue( \AI_Site_Connector_API_Explorer::check_request( 'POST', '/ai-site-connector/v1/cache/purge', true ) );
	}

	public function test_confirmation_does_not_bypass_the_allowlist_or_method_check(): void {
		$this->assertSame( 'asc_explorer_not_allowed', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'POST', '/wp/v2/users', true ) ) );
		$this->assertSame( 'asc_explorer_invalid_method', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'TRACE', '/wp/v2/posts', true ) ) );
		$this->assertSame( 'asc_explorer_invalid_route', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'GET', 'wp/v2/posts', true ) ) );
	}

	/**
	 * UX-05: templated routes are dispatched with their path parameters
	 * filled in, never as the literal regex (which always 404s).
	 */
	public function test_route_params_lists_named_groups(): void {
		$this->assertSame( array( 'id' ), \AI_Site_Connector_API_Explorer::route_params( '/ai-site-connector/v1/export/page/(?P<id>[\d]+)' ) );
		$this->assertSame( array( 'token' ), \AI_Site_Connector_API_Explorer::route_params( '/ai-site-connector/v1/connection-pack/(?P<token>[A-Za-z0-9]+)' ) );
		$this->assertSame( array( 'a', 'b' ), \AI_Site_Connector_API_Explorer::route_params( '/x/(?P<a>(\d|[)])+)/y/(?P<b>\w+)' ) );
		$this->assertSame( array(), \AI_Site_Connector_API_Explorer::route_params( '/wp/v2/posts' ) );
	}

	public function test_fill_route_substitutes_values(): void {
		$this->assertSame(
			'/ai-site-connector/v1/export/page/42',
			\AI_Site_Connector_API_Explorer::fill_route( '/ai-site-connector/v1/export/page/(?P<id>[\d]+)', array( 'id' => '42' ) )
		);
		$this->assertSame(
			'/x/7/y/abc',
			\AI_Site_Connector_API_Explorer::fill_route( '/x/(?P<a>\d+)/y/(?P<b>\w+)', array( 'a' => '7', 'b' => 'abc' ) )
		);
	}

	public function test_fill_route_rejects_missing_or_mismatched_values(): void {
		$route = '/ai-site-connector/v1/export/page/(?P<id>[\d]+)';
		$this->assertSame( 'asc_explorer_missing_param', $this->code( \AI_Site_Connector_API_Explorer::fill_route( $route, array() ) ) );
		$this->assertSame( 'asc_explorer_invalid_param', $this->code( \AI_Site_Connector_API_Explorer::fill_route( $route, array( 'id' => '1/../2' ) ) ) );
		$this->assertSame( 'asc_explorer_invalid_param', $this->code( \AI_Site_Connector_API_Explorer::fill_route( $route, array( 'id' => 'abc' ) ) ) );
	}

	public function test_unfilled_template_is_refused(): void {
		$this->assertSame(
			'asc_explorer_route_template',
			$this->code( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/ai-site-connector/v1/export/page/(?P<id>[\d]+)', false ) )
		);
	}
}
