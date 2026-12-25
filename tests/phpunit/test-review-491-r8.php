<?php
/**
 * Review of PR #491, round 8 (R33SEC-01): XML-RPC wp.getAuthors (any
 * edit_posts caller, so the AI Site Operator role without list_users)
 * lists every user. The PR blanks a display name that is the login name in
 * the SELECT list, but hide_xmlrpc_author_logins() orders the query by the
 * raw wp_users.display_name column (it rewrites ORDER BY user_login to
 * it). A qualified column in ORDER BY is the table column, not the masked
 * alias, so the rows still come back sorted by each hidden user's login
 * name, ranked against the known names of public authors and the
 * caller's own (editable) display name. The PR closes the same order
 * leak on core's /wp/v2/users?who=authors by ordering by ID instead.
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
class ReviewPr491R8Test extends TestCase {

	const USER = 7;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		// AI Site Operator: edit_posts (wp.getAuthors), no list_users.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => static function ( $cap ) { return 'list_users' !== $cap; } ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		$GLOBALS['wpdb'] = (object) array( 'users' => 'wp_users' );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'], $GLOBALS['wpdb'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	public function test_xmlrpc_get_authors_never_orders_by_a_hidden_login_name_display_name(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
		$p = \AI_Site_Connector_Permissions::class;
		// wp_getAuthors(): get_users( array( 'fields' => array( 'ID', 'user_login', 'display_name' ) ) ),
		// default orderby login.
		$p::watch_xmlrpc_get_authors( 'wp.getAuthors' );
		$query = new \WP_User_Query( array( 'fields' => array( 'ID', 'user_login', 'display_name' ) ), 'wp_users.ID,wp_users.user_login,wp_users.display_name', 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertStringContainsString( "THEN '' ELSE wp_users.display_name END AS display_name", $query->query_fields, 'sanity: the PR masks the selected display name' );
		// The raw column (qualified, so not the masked alias) still holds the
		// login name for every user whose display name is core's default.
		$this->assertDoesNotMatchRegularExpression( '/wp_users\.(?:display_name|user_login|user_nicename)|(?<![\w.])user_(?:login|nicename)/i', $query->query_orderby, 'wp.getAuthors still sorts every user by the raw display name, i.e. by the hidden login name, for an AI client without list_users: ' . $query->query_orderby );
	}
}
