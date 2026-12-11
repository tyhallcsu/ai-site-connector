<?php
/**
 * Review proof (PR #261, D1): wp_list_pages only ever calls /wp/v2/pages,
 * but its MCP access verdict treats every REST post type route as a
 * candidate, so a password scoped to GET /wp/v2/posts sees wp_list_pages
 * as allowed while the live scope gate refuses the call.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewListPagesScopeTest extends TestCase {

	const UUID = 'TEST_FAKE_UUID';
	const USER = 7;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'params', 'app-password-meta', 'app-password-resolver', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$GLOBALS['asc_ut_user_meta'] = array();
		$GLOBALS['asc_ut_options']   = array();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_REST_Controller::reset_route_memo();
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $key, $default = false ) {
					return array_key_exists( $key, $GLOBALS['asc_ut_options'] ) ? $GLOBALS['asc_ut_options'][ $key ] : $default;
				},
			)
		);
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		$user        = \Mockery::mock( 'WP_User' );
		$user->ID    = self::USER;
		$user->roles = array();
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $s ) { return rtrim( (string) $s, '/\\' ); } ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post', 'page' => 'page' ) ) );
		WP_Mock::userFunction(
			'get_post_type_object',
			array(
				'return' => static function ( $pt ) {
					$o               = new \stdClass();
					$o->name         = $pt;
					$o->show_in_rest = true;
					$o->rest_base    = 'post' === $pt ? 'posts' : ( 'page' === $pt ? 'pages' : $pt );
					return $o;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_options'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_list_pages_is_scope_off_when_only_posts_is_in_scope(): void {
		$GLOBALS['asc_ut_user_meta'][ self::USER ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array(
			self::UUID => array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) ),
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => '' ) );

		$access = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'access' );
		if ( PHP_VERSION_ID < 80100 ) {
			$access->setAccessible( true );
		}
		$def = array( 'name' => 'wp_list_pages', 'permission' => '' );

		// The live gate would refuse GET /wp/v2/pages for this password.
		$this->assertFalse(
			\AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/pages', array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) ),
			'precondition: /wp/v2/pages is out of scope'
		);
		$out = $access->invoke( null, $def );
		$this->assertFalse( $out['allowed'], 'wp_list_pages flagged allowed although its only route /wp/v2/pages is out of scope' );
		$this->assertSame( 'scope_off', $out['reason'] );
	}
}
