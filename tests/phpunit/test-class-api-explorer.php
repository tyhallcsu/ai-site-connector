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
	 * SEC2-24: allowlist prefixes end at a path boundary, so the explorer
	 * cannot proxy to a similarly named namespace or route.
	 */
	public function test_allowlist_prefixes_stop_at_a_path_boundary(): void {
		$this->assertTrue( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/wp/v2/posts/12', false ) );
		$this->assertTrue( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/ai-site-connector/v1', false ) );
		$this->assertSame( 'asc_explorer_not_allowed', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/wp/v2/posts-foo', false ) ) );
		$this->assertSame( 'asc_explorer_not_allowed', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/wp/v2/settingsx', false ) ) );
		$this->assertSame( 'asc_explorer_not_allowed', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/ai-site-connector/v1-pro/x', false ) ) );
		$this->assertSame( 'asc_explorer_not_allowed', $this->code( \AI_Site_Connector_API_Explorer::check_request( 'GET', '/ai-site-connector-pro/v1/x', false ) ) );
		$this->assertFalse( \AI_Site_Connector_API_Explorer::under_prefix( '/wp/v2/users/meta', '/wp/v2/users/me' ) );
		$this->assertTrue( \AI_Site_Connector_API_Explorer::under_prefix( '/wp/v2/users/me', '/wp/v2/users/me/' ) );
	}

	/**
	 * UX-29: a route's summary comes from the tools catalog (MCP title,
	 * else the first sentence), never from an argument description.
	 */
	public function test_route_description_uses_the_catalog_summary(): void {
		$catalog   = array(
			array( 'route' => '/export/page/<id>', 'description' => 'Export one page. Long text.', 'mcp' => array( 'title' => 'Export page' ) ),
			array( 'route' => '/redirects', 'method' => 'GET', 'description' => 'List redirects: every rule.', 'mcp' => null ),
			array( 'route' => '/redirects', 'method' => 'POST', 'description' => 'Create a redirect. It is audited.' ),
		);
		$summaries = \AI_Site_Connector_API_Explorer::route_summaries( $catalog );
		$this->assertSame( 'Export page', \AI_Site_Connector_API_Explorer::route_description( '/ai-site-connector/v1/export/page/(?P<id>\\d+)', $summaries ) );
		$this->assertSame( 'List redirects / Create a redirect', \AI_Site_Connector_API_Explorer::route_description( '/ai-site-connector/v1/redirects', $summaries ) );
		$this->assertSame( 'Posts: list or create', \AI_Site_Connector_API_Explorer::route_description( '/wp/v2/posts', $summaries ) );
		$this->assertSame( '', \AI_Site_Connector_API_Explorer::route_description( '/ai-site-connector/v1/unknown', $summaries ) );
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
		// rest_get_server() is deliberately not mocked: Patchwork would leave the
		// function defined for later suites. Without it no template is known.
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

	public function test_parse_query_builds_rest_query_params(): void {
		$this->assertSame(
			array(
				'per_page' => '5',
				'search'   => 'hello world',
				'status'   => array( 'draft', 'publish' ),
			),
			\AI_Site_Connector_API_Explorer::parse_query( '?per_page=5&search=hello+world&status[]=draft&status[]=publish' )
		);
		$this->assertSame( array(), \AI_Site_Connector_API_Explorer::parse_query( '' ) );
	}

	public function test_parse_query_keeps_values_as_typed(): void {
		$this->assertSame(
			array(
				'url'    => 'https://example.com/a%20b?x=1',
				'search' => '<b>hi</b>',
			),
			\AI_Site_Connector_API_Explorer::parse_query( 'url=' . rawurlencode( 'https://example.com/a%20b?x=1' ) . '&search=' . rawurlencode( '<b>hi</b>' ) )
		);
	}

	public function test_parse_query_refuses_an_oversized_string(): void {
		$max = \AI_Site_Connector_API_Explorer::MAX_QUERY_LENGTH;
		$this->assertSame( array( 'a' => str_repeat( 'x', $max - 2 ) ), \AI_Site_Connector_API_Explorer::parse_query( 'a=' . str_repeat( 'x', $max - 2 ) ) );
		$this->assertSame( 'asc_explorer_query_too_long', $this->code( \AI_Site_Connector_API_Explorer::parse_query( 'a=' . str_repeat( 'x', $max - 1 ) ) ) );
	}

	public function test_parse_query_drops_reserved_keys_but_keeps_rest_action(): void {
		$this->assertSame(
			array(
				'action' => 'restore',
				'search' => 'hi',
			),
			\AI_Site_Connector_API_Explorer::parse_query( '_wpnonce=TEST_FAKE_NONCE&action=restore&_method=DELETE&REST_ROUTE=/wp/v2/users&search=hi' )
		);
	}

	public function test_ajax_get_sends_query_args_and_checks_the_path_only(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'times' => 1, 'args' => array( \AI_Site_Connector_API_Explorer::NONCE, 'nonce' ), 'return' => 1 ) );
		WP_Mock::userFunction(
			'rest_do_request',
			array(
				'times'  => 1,
				'return' => static function ( $request ) {
					throw new \RuntimeException( 'dispatch:' . $request->get_method() . ' ' . $request->get_route() . ' ' . wp_json_encode( $request->get_query_params() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test spy, never rendered.
				},
			)
		);

		$out = $this->run_ajax(
			array(
				'method' => 'GET',
				'route'  => '/wp/v2/posts',
				'nonce'  => 'TEST_FAKE_NONCE',
				'query'  => 'per_page=2&search=draft&_wpnonce=TEST_FAKE_OVERRIDE',
			)
		);
		$this->assertSame( 'dispatch:GET /wp/v2/posts {"per_page":"2","search":"draft"}', $out );
	}

	public function test_ajax_refuses_an_oversized_query_before_dispatch(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );

		$out = $this->run_ajax( array( 'method' => 'GET', 'route' => '/wp/v2/posts', 'query' => 'a=' . str_repeat( 'x', \AI_Site_Connector_API_Explorer::MAX_QUERY_LENGTH ) ) );
		$this->assertStringStartsWith( 'json_error:400:', $out );
		$this->assertStringContainsString( 'asc_explorer_query_too_long', $out );
	}

	public function test_ajax_query_cannot_widen_the_allowlist(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );

		$out = $this->run_ajax( array( 'method' => 'GET', 'route' => '/wp/v2/users', 'query' => 'rest_route=/wp/v2/posts' ) );
		$this->assertStringStartsWith( 'json_error:400:', $out );
		$this->assertStringContainsString( 'asc_explorer_not_allowed', $out );
	}
	/**
	 * R14UX-01: a body that is not a JSON object is refused, never dropped.
	 */
	public function test_decode_body_refuses_anything_but_a_json_object(): void {
		foreach ( array( '{"dry_run": false,}', '{title:"x"}', '[1,2]', '"x"', '42', 'null', 'not json' ) as $body ) {
			$this->assertSame( 'asc_explorer_invalid_body', $this->code( \AI_Site_Connector_API_Explorer::decode_body( $body, 'POST' ) ), $body );
		}
		// body[]=… posts an array: refused too, never treated as no body.
		$this->assertSame( 'asc_explorer_invalid_body', $this->code( \AI_Site_Connector_API_Explorer::decode_body( array( 'dry_run' => 'false' ), 'POST' ) ) );
	}

	public function test_decode_body_accepts_objects_and_no_body(): void {
		$this->assertSame( array( 'dry_run' => false ), \AI_Site_Connector_API_Explorer::decode_body( ' {"dry_run": false} ', 'POST' ) );
		$this->assertSame( array(), \AI_Site_Connector_API_Explorer::decode_body( '{}', 'PATCH' ) );
		$this->assertNull( \AI_Site_Connector_API_Explorer::decode_body( '', 'POST' ) );
		$this->assertNull( \AI_Site_Connector_API_Explorer::decode_body( "  \n", 'POST' ) );
		$this->assertNull( \AI_Site_Connector_API_Explorer::decode_body( '{not json', 'GET' ), 'GET never carries a body' );
	}

	public function test_ajax_refuses_an_invalid_body_before_dispatch(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );

		$out = $this->run_ajax(
			array(
				'method'        => 'POST',
				'route'         => '/ai-site-connector/v1/cache/purge',
				'confirm_write' => '1',
				'body'          => '{"dry_run": false,}',
			)
		);
		$this->assertStringStartsWith( 'json_error:400:', $out );
		$this->assertStringContainsString( 'asc_explorer_invalid_body', $out );
	}

	public function test_ajax_refuses_an_array_body_before_dispatch(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'rest_do_request', array( 'times' => 0 ) );

		$out = $this->run_ajax(
			array(
				'method'        => 'POST',
				'route'         => '/ai-site-connector/v1/cache/purge',
				'confirm_write' => '1',
				'body'          => array( 'dry_run' => 'false' ),
			)
		);
		$this->assertStringContainsString( 'asc_explorer_invalid_body', $out );
	}

	public function test_ajax_sends_a_valid_body_as_body_params(): void {
		$this->json_exits();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction(
			'rest_do_request',
			array(
				'times'  => 1,
				'return' => static function ( $request ) {
					throw new \RuntimeException( 'dispatch:' . $request->get_method() . ' ' . $request->get_body() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test spy, never rendered.
				},
			)
		);

		$out = $this->run_ajax(
			array(
				'method'        => 'POST',
				'route'         => '/ai-site-connector/v1/cache/purge',
				'confirm_write' => '1',
				'body'          => '{"dry_run": false}',
			)
		);
		$this->assertSame( 'dispatch:POST {"dry_run":false}', $out );
	}
}
