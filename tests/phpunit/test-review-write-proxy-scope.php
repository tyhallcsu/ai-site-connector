<?php
/**
 * Review proof (PR #261, D2): wp_create_post / wp_update_post can only
 * write public post types (R5SEC-01, writable_post_type_route()), but
 * their MCP access verdict counts every show_in_rest post type route as a
 * candidate. A password scoped to POST /wp/v2/media (core media uploads)
 * with write_content on sees wp_create_post as allowed, while every call
 * is refused: post/page are out of scope and attachment is not writable.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewWriteProxyScopeTest extends TestCase {

	const UUID = 'TEST_FAKE_UUID';
	const USER = 7;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'params', 'app-password-meta', 'app-password-resolver', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$GLOBALS['asc_ut_user_meta'] = array();
		// write_content on, so only the route scope decides.
		$GLOBALS['asc_ut_options'] = array(
			\AI_Site_Connector_Permissions::OPTION_KEY => array( \AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT => true ),
		);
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
		$user->roles = array( 'administrator' );
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $s ) { return rtrim( (string) $s, '/\\' ); } ) );
		WP_Mock::userFunction(
			'get_post_types',
			array(
				'return' => static function () {
					return array( 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' );
				},
			)
		);
		WP_Mock::userFunction(
			'get_post_type_object',
			array(
				'return' => static function ( $pt ) {
					$bases           = array( 'post' => 'posts', 'page' => 'pages', 'attachment' => 'media' );
					$o               = new \stdClass();
					$o->name         = $pt;
					$o->show_in_rest = true;
					$o->public       = true;
					$o->rest_base    = isset( $bases[ $pt ] ) ? $bases[ $pt ] : $pt;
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
	public function test_wp_create_post_is_scope_off_when_only_media_upload_is_in_scope(): void {
		$scopes = array( array( 'method' => 'POST', 'route' => '/wp/v2/media' ) );
		$GLOBALS['asc_ut_user_meta'][ self::USER ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array(
			self::UUID => array( 'scopes' => $scopes ),
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => '' ) );

		// Preconditions: attachment is not a writable type for the proxies,
		// and the post/page write routes are out of scope.
		$this->assertNotContains( 'attachment', \AI_Site_Connector_Content_Inventory::writable_post_types(), 'precondition: attachment not writable' );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'POST', '/wp/v2/posts', $scopes ), 'precondition: posts out of scope' );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'POST', '/wp/v2/pages', $scopes ), 'precondition: pages out of scope' );

		$access = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'access' );
		if ( PHP_VERSION_ID < 80100 ) {
			$access->setAccessible( true );
		}
		$out = $access->invoke( null, array( 'name' => 'wp_create_post', 'permission' => \AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT ) );
		$this->assertFalse( $out['allowed'], 'wp_create_post flagged allowed although no post type it may write is in scope' );
		$this->assertSame( 'scope_off', $out['reason'] );
	}
}
