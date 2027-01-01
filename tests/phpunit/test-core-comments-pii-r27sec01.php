<?php
/**
 * R27SEC-01: AI clients (AI credentials and OAuth Bearer AI clients) never
 * get commenters' emails, IPs or user agents from core's comments routes:
 * the fields are stripped from context=edit responses, the author_email
 * filter is refused, and a search must also match the comment text or
 * author name, so counts cannot confirm an email or IP. The same fields
 * are stripped from XML-RPC wp.getComment / wp.getComments too
 * (R28QA-01, R28SEC-01), and so are the Gravatar author_avatar_urls
 * (a hash of the email) on core REST in every context (R29SEC-01).
 * WooCommerce's product review routes follow the same rules (R61SEC-01).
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
class CoreCommentsPiiR27Sec01Test extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	/** @var array<string, mixed> Option values get_option() returns. */
	private $options = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$user     = new \WP_User();
		$user->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		$options = &$this->options;
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $fallback = false ) use ( &$options ) {
					return array_key_exists( $name, $options ) ? $options[ $name ] : $fallback;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Sign this PHP request in as an OAuth Bearer AI client. */
	private function ai_client(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** A comment as core's controller prepares it for context=edit. */
	private function edit_context_comment(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'id'                 => 5,
				'post'               => 12,
				'author_name'        => 'Visitor',
				'author_email'       => 'visitor@example.test',
				'author_ip'          => '192.0.2.10',
				'author_user_agent'  => 'TestAgent/1.0',
				'author_avatar_urls' => self::avatar_urls(),
				'content'            => array( 'raw' => 'Nice post' ),
			)
		);
	}

	/** Gravatar URLs as rest_get_avatar_urls() builds them (hash of the email). */
	private static function avatar_urls(): array {
		$hash = md5( 'visitor@example.test' );
		return array(
			'24' => 'https://secure.gravatar.com/avatar/' . $hash . '?s=24&d=mm&r=g',
			'48' => 'https://secure.gravatar.com/avatar/' . $hash . '?s=48&d=mm&r=g',
			'96' => 'https://secure.gravatar.com/avatar/' . $hash . '?s=96&d=mm&r=g',
		);
	}

	/** A comment as core's controller prepares it for context=view (no email, IP or agent). */
	private function view_context_comment(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'id'                 => 5,
				'post'               => 12,
				'author_name'        => 'Visitor',
				'author_avatar_urls' => self::avatar_urls(),
				'content'            => array( 'rendered' => '<p>Nice post</p>' ),
			)
		);
	}

	public function test_register_hooks_filters_core_comment_responses_and_queries(): void {
		WP_Mock::expectFilterAdded( 'rest_prepare_comment', array( \AI_Site_Connector_Permissions::class, 'strip_comment_pii' ), PHP_INT_MAX, 3 );
		WP_Mock::expectFilterAdded( 'rest_comment_query', array( \AI_Site_Connector_Permissions::class, 'restrict_core_comment_search' ), 10, 2 );
		WP_Mock::expectFilterAdded( 'xmlrpc_prepare_comment', array( \AI_Site_Connector_Permissions::class, 'strip_xmlrpc_comment_pii' ), PHP_INT_MAX, 2 );
		\AI_Site_Connector_Permissions::register_hooks();
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}

	public function test_ai_client_gets_no_commenter_email_ip_or_user_agent(): void {
		$this->ai_client();
		$res  = \AI_Site_Connector_Permissions::strip_comment_pii( $this->edit_context_comment(), null, new \WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$data = $res->get_data();
		foreach ( array( 'author_email', 'author_ip', 'author_user_agent', 'author_avatar_urls' ) as $field ) {
			$this->assertArrayNotHasKey( $field, $data, $field );
		}
		$this->assertSame( 'Visitor', $data['author_name'] );
		$this->assertSame( 'Nice post', $data['content']['raw'] );
	}

	public function test_ai_client_gets_no_email_hash_in_view_context_avatars(): void {
		$this->ai_client();
		$data = \AI_Site_Connector_Permissions::strip_comment_pii( $this->view_context_comment() )->get_data();
		$this->assertArrayNotHasKey( 'author_avatar_urls', $data, 'R29SEC-01: Gravatar URL carries a hash of the email' );
		$this->assertSame( 'Visitor', $data['author_name'] );
	}

	public function test_cookie_session_still_sees_what_core_allows(): void {
		$data = \AI_Site_Connector_Permissions::strip_comment_pii( $this->edit_context_comment() )->get_data();
		$this->assertSame( 'visitor@example.test', $data['author_email'] );
		$this->assertSame( '192.0.2.10', $data['author_ip'] );
		$this->assertSame( 'TestAgent/1.0', $data['author_user_agent'] );
		$this->assertSame( self::avatar_urls(), $data['author_avatar_urls'] );
		$view = \AI_Site_Connector_Permissions::strip_comment_pii( $this->view_context_comment() )->get_data();
		$this->assertSame( self::avatar_urls(), $view['author_avatar_urls'] );
	}

	public function test_non_response_input_passes_through(): void {
		$this->ai_client();
		$error = new \WP_Error( 'x', 'y' );
		$this->assertSame( $error, \AI_Site_Connector_Permissions::strip_comment_pii( $error ) );
	}

	public function test_author_email_filter_is_refused_for_ai_clients(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( array( '/wp/v2/comments', '/WP/V2/Comments/' ) as $route ) {
			$res = $p::require_no_comment_pii_query( $route, 'GET', array( 'author_email' => 'visitor@example.test' ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $route );
			$this->assertSame( 'ai_site_connector_comment_pii_filter', $res->get_error_code() );
			$this->assertSame( 403, $res->get_error_data()['status'] );
		}
		$this->assertNull( $p::require_no_comment_pii_query( '/wp/v2/comments', 'GET', array( 'search' => 'hello' ) ) );
		$this->assertNull( $p::require_no_comment_pii_query( '/wp/v2/comments', 'POST', array( 'author_email' => 'me@example.test' ) ), 'writing a comment may set its own email' );
		$this->assertNull( $p::require_no_comment_pii_query( '/wp/v2/posts', 'GET', array( 'author_email' => 'visitor@example.test' ) ) );
	}

	public function test_author_email_filter_stays_for_cookie_sessions(): void {
		$this->assertNull( \AI_Site_Connector_Permissions::require_no_comment_pii_query( '/wp/v2/comments', 'GET', array( 'author_email' => 'visitor@example.test' ) ) );
	}

	public function test_rest_gate_refuses_the_author_email_filter(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-rest-controller.php';
		$this->ai_client();
		$request = new \WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_query_params( array( 'author_email' => 'visitor@example.test' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_comment_pii_filter', $res->get_error_code() );
	}

	public function test_ai_client_search_is_restricted_to_content_and_author_name(): void {
		$this->ai_client();
		WP_Mock::expectFilterAdded( 'comments_clauses', array( 'AI_Site_Connector_MCP_Read_Tools', 'restrict_comment_search' ), 10, 2 );
		$args = \AI_Site_Connector_Permissions::restrict_core_comment_search(
			array(
				'search'          => 'visitor@example.test',
				'comment__not_in' => array( 3 ),
			)
		);
		$this->assertSame( 'visitor@example.test', $args[ \AI_Site_Connector_MCP_Read_Tools::COMMENT_SEARCH_VAR ] );
		$this->assertSame( 'ai_site_connector_restricted_search', $args['cache_domain'], 'kept apart from unrestricted query cache entries' );
		$this->assertSame( array( 3 ), $args['comment__not_in'], 'exclude is left as asked' );
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}

	public function test_search_is_untouched_for_cookie_sessions_and_empty_searches(): void {
		$p    = \AI_Site_Connector_Permissions::class;
		$args = array( 'search' => 'visitor@example.test' );
		$this->assertSame( $args, $p::restrict_core_comment_search( $args ) );
		$this->ai_client();
		$this->assertSame( array( 'search' => ' ' ), $p::restrict_core_comment_search( array( 'search' => ' ' ) ) );
		$this->assertSame( array( 'post' => array( 12 ) ), $p::restrict_core_comment_search( array( 'post' => array( 12 ) ) ) );
	}

	public function test_register_hooks_filters_woocommerce_review_responses_and_queries(): void {
		WP_Mock::expectFilterAdded( 'woocommerce_rest_prepare_product_review', array( \AI_Site_Connector_Permissions::class, 'strip_wc_review_pii' ), PHP_INT_MAX, 1 );
		WP_Mock::expectFilterAdded( 'woocommerce_rest_product_review_query', array( \AI_Site_Connector_Permissions::class, 'restrict_core_comment_search' ), PHP_INT_MAX, 2 );
		\AI_Site_Connector_Permissions::register_hooks();
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}

	/** A review as WooCommerce's wc/v3 (and wc-analytics) controller prepares it. */
	private function wc_v3_review(): array {
		return array(
			'id'                   => 9,
			'product_id'           => 31,
			'status'               => 'approved',
			'reviewer'             => 'Visitor',
			'reviewer_email'       => 'visitor@example.test',
			'review'               => '<p>Nice product</p>',
			'rating'               => 5,
			'verified'             => true,
			'reviewer_avatar_urls' => self::avatar_urls(),
		);
	}

	/** A review as WooCommerce's wc/v1 and wc/v2 controllers prepare it. */
	private function wc_v2_review(): array {
		return array(
			'id'       => 9,
			'review'   => 'Nice product',
			'rating'   => 5,
			'name'     => 'Visitor',
			'email'    => 'visitor@example.test',
			'verified' => true,
		);
	}

	public function test_ai_client_gets_no_reviewer_email_or_avatar_hash(): void {
		$this->ai_client();
		$v3 = $this->wc_v3_review();
		unset( $v3['reviewer_email'], $v3['reviewer_avatar_urls'] );
		$this->assertSame( $v3, \AI_Site_Connector_Permissions::strip_wc_review_pii( new \WP_REST_Response( $this->wc_v3_review() ) )->get_data() );
		$v2 = $this->wc_v2_review();
		unset( $v2['email'] );
		$this->assertSame( $v2, \AI_Site_Connector_Permissions::strip_wc_review_pii( new \WP_REST_Response( $this->wc_v2_review() ) )->get_data() );
		$error = new \WP_Error( 'x', 'y' );
		$this->assertSame( $error, \AI_Site_Connector_Permissions::strip_wc_review_pii( $error ) );
	}

	public function test_cookie_session_still_sees_reviewer_email(): void {
		foreach ( array( $this->wc_v3_review(), $this->wc_v2_review() ) as $review ) {
			$this->assertSame( $review, \AI_Site_Connector_Permissions::strip_wc_review_pii( new \WP_REST_Response( $review ) )->get_data() );
		}
	}

	public function test_reviewer_email_filter_is_refused_for_ai_clients(): void {
		$p      = \AI_Site_Connector_Permissions::class;
		$params = array( 'reviewer_email' => 'visitor@example.test' );
		$this->assertNull( $p::require_no_comment_pii_query( '/wc/v3/products/reviews', 'GET', $params ), 'cookie session' );
		$this->ai_client();
		foreach ( array( '/wc/v3/products/reviews', '/WC/V3/Products/Reviews/', '/wc-analytics/products/reviews' ) as $route ) {
			foreach ( array( 'GET', 'HEAD' ) as $method ) {
				$res = $p::require_no_comment_pii_query( $route, $method, $params );
				$this->assertInstanceOf( \WP_Error::class, $res, $method . ' ' . $route );
				$this->assertSame( 'ai_site_connector_comment_pii_filter', $res->get_error_code() );
				$this->assertSame( 403, $res->get_error_data()['status'] );
			}
		}
		$this->assertNull( $p::require_no_comment_pii_query( '/wc/v3/products/reviews', 'GET', array( 'search' => 'nice' ) ) );
		$this->assertNull( $p::require_no_comment_pii_query( '/wc/v3/products/reviews', 'POST', $params ), 'writing a review needs an email' );
		$this->assertNull( $p::require_no_comment_pii_query( '/wc/v3/products', 'GET', $params ) );
	}

	/** A comment as core's wp_xmlrpc_server::_prepare_comment() builds it. */
	private function xmlrpc_comment(): array {
		return array(
			'comment_id'   => '5',
			'post_id'      => '12',
			'author'       => 'Visitor',
			'author_url'   => 'https://visitor.example.test',
			'author_email' => 'visitor@example.test',
			'author_ip'    => '192.0.2.10',
			'content'      => 'Nice post',
			'type'         => 'comment',
		);
	}

	/** Sign this PHP request in with an Application Password the plugin minted (XML-RPC sign-in). */
	private function ai_app_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	public function test_xmlrpc_comment_loses_commenter_email_and_ip_for_ai_credentials(): void {
		$this->ai_app_password();
		$out = \AI_Site_Connector_Permissions::strip_xmlrpc_comment_pii( $this->xmlrpc_comment(), null );
		foreach ( array( 'author_email', 'author_ip', 'author_user_agent' ) as $field ) {
			$this->assertArrayNotHasKey( $field, $out, $field );
		}
		$this->assertSame( 'Visitor', $out['author'] );
		$this->assertSame( 'https://visitor.example.test', $out['author_url'] );
		$this->assertSame( 'Nice post', $out['content'] );
	}

	public function test_xmlrpc_comment_loses_commenter_pii_for_bearer_ai_clients(): void {
		$this->ai_client();
		$out = \AI_Site_Connector_Permissions::strip_xmlrpc_comment_pii( $this->xmlrpc_comment() + array( 'author_user_agent' => 'TestAgent/1.0' ) );
		$this->assertArrayNotHasKey( 'author_email', $out );
		$this->assertArrayNotHasKey( 'author_ip', $out );
		$this->assertArrayNotHasKey( 'author_user_agent', $out );
	}

	public function test_xmlrpc_comment_is_untouched_for_other_sign_ins(): void {
		$this->assertSame( $this->xmlrpc_comment(), \AI_Site_Connector_Permissions::strip_xmlrpc_comment_pii( $this->xmlrpc_comment() ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assertSame( $this->xmlrpc_comment(), \AI_Site_Connector_Permissions::strip_xmlrpc_comment_pii( $this->xmlrpc_comment() ) );
	}

	public function test_xmlrpc_non_array_input_passes_through(): void {
		$this->ai_app_password();
		$this->assertSame( 'x', \AI_Site_Connector_Permissions::strip_xmlrpc_comment_pii( 'x' ) );
	}
}
