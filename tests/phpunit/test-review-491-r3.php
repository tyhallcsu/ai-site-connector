<?php
/**
 * Review of PR #491, round 3 (R33SEC-01): on WordPress 5.6 (plugin minimum,
 * in the CI matrix) core fires xmlrpc_call with the method name alone, and
 * the fix falls back to the params of the request core's server is
 * handling. Inside system.multicall that request is system.multicall, so
 * current_xmlrpc_params() returns null, the mask never runs, and an AI
 * credential still reads a non-author's login as wp_author_display_name by
 * wrapping metaWeblog.getPost in system.multicall.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-user-stub.php';

/** WP_User with core's data row. */
class ReviewPr491R3User extends \WP_User {
	/** @var object */
	public $data;
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ReviewPr491R3Test extends TestCase {

	const USER   = 7;
	const OTHER  = 9;
	const POST   = 40;
	const ISSUER = 'https://auth.example.test';

	/** @var array<int, object> Object cache, users group. */
	private $cache = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$cache = &$this->cache;
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => static function ( $cap ) { return 'list_users' !== $cap; } ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		WP_Mock::userFunction( 'count_user_posts', array( 'return' => '0' ) );
		WP_Mock::userFunction( 'wp_using_ext_object_cache', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_add_non_persistent_groups', array( 'return' => null ) );
		WP_Mock::userFunction(
			'wp_cache_set',
			array(
				'return' => static function ( $key, $data, $group = '' ) use ( &$cache ) {
					if ( 'users' === $group ) {
						$cache[ (int) $key ] = $data;
					}
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_cache_delete',
			array(
				'return' => static function ( $key, $group = '' ) use ( &$cache ) {
					if ( 'users' === $group ) {
						unset( $cache[ (int) $key ] );
					}
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => static function ( $id ) {
					return self::POST === (int) $id ? new \WP_Post( array( 'ID' => self::POST, 'post_author' => (string) self::OTHER, 'post_status' => 'draft' ) ) : null;
				},
			)
		);
		// get_userdata() as core: the users-group cache row first.
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) use ( &$cache ) {
					if ( self::OTHER !== (int) $id ) {
						return false;
					}
					$row = isset( $cache[ self::OTHER ] ) ? $cache[ self::OTHER ] : (object) array(
						'ID'            => self::OTHER,
						'user_login'    => 'ascutsiteboss',
						'display_name'  => 'ascutsiteboss',
						'user_nicename' => 'ascutsiteboss',
					);
					$u                = new ReviewPr491R3User();
					$u->ID            = self::OTHER;
					$u->data          = $row;
					$u->user_login    = $row->user_login;
					$u->display_name  = $row->display_name;
					$u->user_nicename = $row->user_nicename;
					return $u;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'], $GLOBALS['wp_xmlrpc_server'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	public function test_metaweblog_get_post_inside_multicall_masks_the_author_name_on_wordpress_5_6(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assertSame( 'ascutsiteboss', get_userdata( self::OTHER )->display_name, 'baseline: default display name is the login' );

		// The request core's server is handling: system.multicall wrapping
		// metaWeblog.getPost (IXR_Server::multiCall() keeps $server->message
		// as the outer call and runs each inner one through call()).
		$GLOBALS['wp_xmlrpc_server'] = (object) array(
			'message' => (object) array(
				'methodName' => 'system.multicall',
				'params'     => array(
					array(
						array(
							'methodName' => 'metaWeblog.getPost',
							'params'     => array( (string) self::POST, 'admin', 'TEST_FAKE_PASSWORD' ),
						),
					),
				),
			),
		);
		// WordPress 5.6 mw_getPost(): do_action( 'xmlrpc_call', 'metaWeblog.getPost' );
		\AI_Site_Connector_Permissions::mask_xmlrpc_author_names( 'metaWeblog.getPost' );

		// Then core: 'wp_author_display_name' => get_userdata( post_author )->display_name.
		$this->assertSame( '', get_userdata( self::OTHER )->display_name, 'on WordPress 5.6 metaWeblog.getPost inside system.multicall still returns a non-author\'s login as wp_author_display_name to an AI client' );
	}
}
