<?php
/**
 * R32SEC-01: core's block renderer never draws another user's avatar or
 * author block for an AI client without list_users (core/avatar with a
 * userId, core/post-author for a post's author), and every avatar but the
 * AI client's own resolves to a Gravatar default with no email hash.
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
class SecurityR32SecTest extends TestCase {

	const USER   = 7;
	const OTHER  = 9;
	const POST   = 40;
	const ISSUER = 'https://auth.example.test';

	/** @var bool Whether the caller has list_users. */
	private $list_users = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		require_once __DIR__ . '/fixtures/class-wp-comment-stub.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$user             = new class() extends \WP_User {
			/** @var string */
			public $user_email = 'me@example.test';
		};
		$user->ID         = self::USER;
		$list_users       = &$this->list_users;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction(
			'absint',
			array(
				'return' => function ( $v ) {
					return abs( (int) $v );
				},
			)
		);
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'return' => function ( $cap ) use ( &$list_users ) {
					return 'list_users' === $cap ? $list_users : true;
				},
			)
		);
		WP_Mock::userFunction(
			'get_post_field',
			array(
				'return' => function ( $field, $post_id ) {
					return 'post_author' === $field && self::POST === (int) $post_id ? (string) self::OTHER : '';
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

	/** Sign this PHP request in with an Application Password the plugin minted. */
	private function ai_app_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	private static function render( string $block, array $query, string $method = 'GET' ): \WP_REST_Request {
		$req = new \WP_REST_Request( $method, '/wp/v2/block-renderer/' . $block );
		if ( 'GET' === $method ) {
			$req->set_query_params( $query );
		} else {
			$req->set_body_params( $query );
		}
		return $req;
	}

	private static function gate( \WP_REST_Request $req ) {
		return \AI_Site_Connector_Permissions::refuse_block_renderer_user_pii( null, null, $req );
	}

	public function test_register_hooks_adds_block_renderer_gate_and_avatar_filter(): void {
		$p = \AI_Site_Connector_Permissions::class;
		WP_Mock::expectFilterAdded( 'rest_pre_dispatch', array( $p, 'refuse_block_renderer_user_pii' ), 10, 3 );
		WP_Mock::expectFilterAdded( 'pre_get_avatar_data', array( $p, 'hash_free_avatar_data' ), PHP_INT_MAX, 2 );
		WP_Mock::expectFilterAdded( 'render_block', array( $p, 'hide_nested_user_blocks' ), PHP_INT_MAX, 3 );
		$p::register_hooks();
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}

	public function test_ai_client_cannot_render_another_users_avatar_or_author(): void {
		foreach ( array( 'ai_client', 'ai_app_password' ) as $sign_in ) {
			$this->$sign_in();
			$cases = array(
				'avatar userId'               => self::render( 'core/avatar', array( 'attributes' => array( 'userId' => self::OTHER ) ) ),
				'avatar userId string'        => self::render( 'core/avatar', array( 'attributes' => array( 'userId' => (string) self::OTHER ) ) ),
				'avatar userId JSON'          => self::render( 'core/avatar', array( 'attributes' => '{"userId":9}' ) ),
				'avatar POST body'            => self::render( 'core/avatar', array( 'attributes' => array( 'userId' => self::OTHER ) ), 'POST' ),
				'avatar from post author'     => self::render( 'core/avatar', array( 'post_id' => self::POST ) ),
				'post-author'                 => self::render( 'core/post-author', array( 'post_id' => self::POST, 'attributes' => array( 'showAvatar' => true ) ) ),
				'upper-case route'            => new \WP_REST_Request( 'GET', '/wp/v2/block-renderer/CORE/Avatar/' ),
			);
			$cases['upper-case route']->set_query_params( array( 'attributes' => array( 'userId' => self::OTHER ) ) );
			// Codex review: a name parameter outranks the route's block name.
			$cases['name query override'] = self::render( 'core/paragraph', array( 'name' => 'core/avatar', 'attributes' => array( 'userId' => self::OTHER ) ) );
			$cases['name body override']  = self::render( 'core/paragraph', array( 'name' => 'Core/Post-Author', 'post_id' => self::POST ), 'POST' );
			foreach ( $cases as $label => $req ) {
				$out = self::gate( $req );
				$this->assertInstanceOf( \WP_Error::class, $out, $sign_in . ': ' . $label );
				$this->assertSame( 'ai_site_connector_user_pii_block', $out->get_error_code() );
				$this->assertSame( 403, $out->get_error_data()['status'] );
			}
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
	}

	public function test_ai_client_keeps_own_avatar_and_list_users_and_other_blocks(): void {
		$this->ai_client();
		$this->assertNull( self::gate( self::render( 'core/avatar', array( 'attributes' => array( 'userId' => self::USER ) ) ) ), 'own avatar' );
		$this->assertNull( self::gate( self::render( 'core/avatar', array() ) ), 'no user to draw' );
		$this->assertNull( self::gate( self::render( 'core/post-author', array() ) ), 'no post' );
		$this->assertNull( self::gate( self::render( 'core/paragraph', array( 'post_id' => self::POST ) ) ), 'other block' );
		$this->assertNull( self::gate( self::render( 'core/avatar', array( 'name' => 'core/paragraph', 'attributes' => array( 'userId' => self::OTHER ) ) ) ), 'name parameter renders another block' );
		$this->assertNull( self::gate( new \WP_REST_Request( 'GET', '/wp/v2/users/' . self::OTHER ) ), 'other route' );
		$this->list_users = true;
		$this->assertNull( self::gate( self::render( 'core/avatar', array( 'attributes' => array( 'userId' => self::OTHER ) ) ) ), 'list_users caller' );
		// An earlier short-circuit stands.
		$prior = new \WP_Error( 'x', 'y' );
		$this->assertSame( $prior, \AI_Site_Connector_Permissions::refuse_block_renderer_user_pii( $prior, null, self::render( 'core/avatar', array( 'attributes' => array( 'userId' => self::OTHER ) ) ) ) );
	}

	public function test_non_ai_sign_ins_render_as_core_allows(): void {
		$req = self::render( 'core/avatar', array( 'attributes' => array( 'userId' => self::OTHER ) ) );
		$this->assertNull( self::gate( $req ), 'cookie session' );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assertNull( self::gate( $req ), 'plain Application Password' );
	}

	/** Run the render_block filter on a parsed block with the given context. */
	private static function nested( string $name, array $attrs = array(), array $context = array() ) {
		$instance          = new \stdClass();
		$instance->context = $context;
		return \AI_Site_Connector_Permissions::hide_nested_user_blocks(
			'<img alt="other-login">',
			array(
				'blockName' => $name,
				'attrs'     => $attrs,
			),
			$instance
		);
	}

	private function nested_mocks( int $current_post = 0 ): void {
		WP_Mock::userFunction( 'get_the_ID', array( 'return' => $current_post ) );
		WP_Mock::userFunction(
			'get_comment',
			array(
				'return' => function ( $id ) {
					$c          = new \WP_Comment();
					$c->user_id = 1 === (int) $id ? self::OTHER : ( 2 === (int) $id ? self::USER : 0 );
					return 3 === (int) $id ? null : $c;
				},
			)
		);
	}

	public function test_nested_user_blocks_render_empty_for_ai_client(): void {
		$this->nested_mocks( self::POST );
		foreach ( array( 'ai_client', 'ai_app_password' ) as $sign_in ) {
			$this->$sign_in();
			$cases = array(
				'avatar userId'                   => self::nested( 'core/avatar', array( 'userId' => self::OTHER ) ),
				'avatar userId string'            => self::nested( 'core/avatar', array( 'userId' => (string) self::OTHER ) ),
				'avatar userId negative'          => self::nested( 'core/avatar', array( 'userId' => -self::OTHER ) ),
				'avatar userId not numeric'       => self::nested( 'core/avatar', array( 'userId' => array( self::USER ) ) ),
				'avatar post context'             => self::nested( 'core/avatar', array(), array( 'postId' => self::POST ) ),
				'avatar current post'             => self::nested( 'core/avatar' ),
				'avatar comment by other user'    => self::nested( 'core/avatar', array(), array( 'commentId' => 1 ) ),
				'comment context outranks userId' => self::nested( 'core/avatar', array( 'userId' => self::USER ), array( 'commentId' => 1 ) ),
				'avatar unknown comment'          => self::nested( 'core/avatar', array(), array( 'commentId' => 3 ) ),
				'upper-case name'                 => self::nested( 'Core/Avatar', array( 'userId' => self::OTHER ) ),
				'post-author'                     => self::nested( 'core/post-author', array(), array( 'postId' => self::POST ) ),
				'post-author-name'                => self::nested( 'core/post-author-name', array(), array( 'postId' => self::POST ) ),
				'post-author-biography'           => self::nested( 'core/post-author-biography', array(), array( 'postId' => self::POST ) ),
			);
			foreach ( $cases as $label => $out ) {
				$this->assertSame( '', $out, $sign_in . ': ' . $label );
			}
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
	}

	public function test_nested_own_and_other_blocks_and_non_ai_render_as_core(): void {
		$this->nested_mocks();
		$markup = '<img alt="other-login">';
		$this->assertSame( $markup, self::nested( 'core/avatar', array( 'userId' => self::OTHER ) ), 'cookie session' );
		$this->ai_client();
		$this->assertSame( $markup, self::nested( 'core/avatar', array( 'userId' => self::USER ) ), 'own avatar' );
		$this->assertSame( $markup, self::nested( 'core/avatar', array(), array( 'commentId' => 2 ) ), 'own comment' );
		$this->assertSame( $markup, self::nested( 'core/avatar', array(), array( 'commentId' => 5 ) ), 'guest comment' );
		$this->assertSame( $markup, self::nested( 'core/post-author' ), 'no post' );
		$this->assertSame( $markup, self::nested( 'core/paragraph', array( 'userId' => self::OTHER ), array( 'postId' => self::POST ) ), 'other block' );
		$this->assertSame( 'x', \AI_Site_Connector_Permissions::hide_nested_user_blocks( 'x', 'not a block' ), 'no parsed block' );
		$this->list_users = true;
		$this->assertSame( $markup, self::nested( 'core/avatar', array( 'userId' => self::OTHER ) ), 'list_users caller' );
	}

	private static function avatar( $id_or_email, array $args = array() ) {
		return \AI_Site_Connector_Permissions::hash_free_avatar_data(
			$args + array(
				'size'    => 96,
				'default' => 'mystery',
				'url'     => null,
			),
			$id_or_email
		);
	}

	public function test_ai_client_gets_hash_free_avatars_for_everyone_else(): void {
		$this->ai_app_password();
		$comment          = new \WP_Comment();
		$comment->user_id = 0;
		$post             = new \WP_Post( array( 'post_author' => self::OTHER ) );
		$other            = new \WP_User();
		$other->ID        = self::OTHER;
		foreach ( array( self::OTHER, (string) self::OTHER, 'jane@example.test', $other, $post, $comment ) as $i => $who ) {
			$out = self::avatar( $who );
			$this->assertSame( 'https://secure.gravatar.com/avatar/?s=96&d=mm&f=y&r=g', $out['url'], (string) $i );
			$this->assertFalse( $out['found_avatar'] );
			$this->assertStringNotContainsString( md5( 'jane@example.test' ), $out['url'] );
		}
		$out = self::avatar( self::OTHER, array( 'size' => 48, 'default' => 'https://example.test/a b.png' ) );
		$this->assertSame( 'https://secure.gravatar.com/avatar/?s=48&d=https%3A%2F%2Fexample.test%2Fa%20b.png&f=y&r=g', $out['url'] );
	}

	public function test_own_avatar_and_non_ai_sign_ins_are_untouched(): void {
		$base = array(
			'size'    => 96,
			'default' => 'mystery',
			'url'     => null,
		);
		$this->assertSame( $base, self::avatar( self::OTHER ), 'cookie session' );
		$this->ai_client();
		$me     = new \WP_User();
		$me->ID = self::USER;
		$own    = new \WP_Post( array( 'post_author' => self::USER ) );
		foreach ( array( self::USER, 'ME@example.test', $me, $own ) as $i => $who ) {
			$this->assertSame( $base, self::avatar( $who ), 'own ' . $i );
		}
		$this->assertSame( 'x', \AI_Site_Connector_Permissions::hash_free_avatar_data( 'x', self::OTHER ) );
	}
}
