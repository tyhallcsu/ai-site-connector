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
}
