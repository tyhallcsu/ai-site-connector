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

	/**
	 * QA-19: the route list only exposes the plugin namespace and the curated
	 * core allowlist, never arbitrary core routes such as /wp/v2/users.
	 */
	public function test_discoverable_routes_are_confined_to_the_allowlist(): void {
		$server = new class() {
			public function get_routes() {
				return array(
					'/wp/v2/users'                     => array( array( 'methods' => array( 'GET' => true, 'POST' => true ) ) ),
					'/wp/v2/plugins'                   => array( array( 'methods' => array( 'GET' => true ) ) ),
					'/wp/v2/posts'                     => array(
						array( 'methods' => array( 'GET' => true ), 'args' => array( 'page' => array( 'description' => 'Page number.' ) ) ),
						array( 'methods' => array( 'POST' => true, 'PUT' => false ) ),
					),
					'/ai-site-connector/v1/health'     => array( array( 'methods' => array( 'GET' => true ) ) ),
					'/ai-site-connector/v1/cache/purge' => array( 'not-a-handler', array( 'methods' => array( 'POST' => true ) ) ),
					'/other-plugin/v1/secret'          => array( array( 'methods' => array( 'GET' => true ) ) ),
				);
			}
		};
		WP_Mock::userFunction( 'rest_get_server', array( 'return' => $server ) );

		$routes = \AI_Site_Connector_API_Explorer::discoverable_routes();

		$this->assertSame(
			array( '/ai-site-connector/v1/cache/purge', '/ai-site-connector/v1/health', '/wp/v2/posts' ),
			array_column( $routes, 'route' ),
			'plugin routes first, then the core allowlist only'
		);
		$this->assertSame( array( 'POST' ), $routes[0]['methods'] );
		$this->assertSame( array( 'GET', 'POST' ), $routes[2]['methods'], 'handlers collapse; disabled methods dropped' );
		$this->assertSame( 'Page number.', $routes[2]['description'] );
		$this->assertSame( 'wordpress', $routes[2]['namespace'] );
	}

	/**
	 * Stops handle_ajax() the way wp_send_json_* would (they exit).
	 */
	private function json_exits(): void {
		WP_Mock::userFunction(
			'wp_send_json_error',
			array(
				'return' => static function ( $data = null, $status = null ) {
					throw new \RuntimeException( 'json_error:' . (int) $status . ':' . wp_json_encode( $data ) );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_send_json_success',
			array(
				'return' => static function ( $data = null ) {
					throw new \RuntimeException( 'json_success:' . wp_json_encode( $data ) );
				},
			)
		);
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
	}

	private function run_ajax( array $post ): string {
		$saved = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$_POST = $post; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		try {
			\AI_Site_Connector_API_Explorer::handle_ajax();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			$_POST = $saved;
		}
		return 'no_exit';
	}

	public function test_ajax_refuses_non_admins_before_the_nonce_or_any_dispatch(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'args' => array( 'manage_options' ), 'return' => false ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );

		$this->assertStringStartsWith( 'json_error:403:', $this->run_ajax( array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/health' ) ) );
	}

	public function test_ajax_never_dispatches_an_unconfirmed_write(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'times' => 1, 'args' => array( \AI_Site_Connector_API_Explorer::NONCE, 'nonce' ), 'return' => 1 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );

		$out = $this->run_ajax( array( 'method' => 'post', 'route' => '/ai-site-connector/v1/cache/purge' ) );
		$this->assertStringStartsWith( 'json_error:400:', $out );
		$this->assertStringContainsString( 'asc_explorer_unconfirmed_write', $out );
	}

	public function test_ajax_refuses_a_route_template_that_is_not_registered(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );
		$server = new class() {
			public function get_routes() {
				return array( '/ai-site-connector/v1/export/page/(?P<id>[\\d]+)' => array( array( 'methods' => array( 'GET' => true ) ) ) );
			}
		};
		WP_Mock::userFunction( 'rest_get_server', array( 'return' => $server ) );
		WP_Mock::userFunction(
			'wp_list_pluck',
			array(
				'return' => static function ( $list, $field ) {
					return array_column( $list, $field );
				},
			)
		);

		$out = $this->run_ajax( array( 'method' => 'GET', 'route' => '/wp/v2/users/(?P<id>[\\d]+)', 'params' => array( 'id' => '1' ) ) );
		$this->assertStringStartsWith( 'json_error:400:', $out );
		$this->assertStringContainsString( 'allowlist', $out );
	}
}
