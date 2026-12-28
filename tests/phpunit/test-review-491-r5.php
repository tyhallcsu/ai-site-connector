<?php
/**
 * Review of PR #491, round 5 (R33SEC-02): the PR hides the nicename (slug,
 * by default sanitize_title() of the login name) of users who are not
 * public authors from XML-RPC wp.getUsers for an AI credential, and on
 * core's /wp/v2/users it rewrites a list_users client's slug ordering to
 * display name ("never orders by slug"). But wp.getUsers passes the
 * caller's filter orderby straight to get_users(), and
 * hide_xmlrpc_author_logins() only rewrites login and email ordering, so
 * wp.getUsers with orderby=nicename still ranks the hidden slugs (and so
 * the login names) against the public authors' known slugs.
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
class ReviewPr491R5Test extends TestCase {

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
		// wp.getUsers needs list_users.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		$GLOBALS['wpdb'] = (object) array(
			'users' => 'wp_users',
			'posts' => 'wp_posts',
		);
		// R56SEC-01: with list_users the order runs on the masked display name.
		WP_Mock::userFunction( 'get_posts_by_author_sql', array( 'return' => "WHERE ( ( post_type = 'post' AND ( post_status = 'publish' ) ) )" ) );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'], $GLOBALS['wpdb'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	public function test_xmlrpc_get_users_never_orders_by_the_hidden_slug_for_an_ai_credential(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
		$p = \AI_Site_Connector_Permissions::class;
		// wp.getUsers with filter orderby=nicename (or user_nicename):
		// WP_User_Query builds ORDER BY user_nicename.
		$p::watch_xmlrpc_get_authors( 'wp.getUsers' );
		$query = new \WP_User_Query( array( 'fields' => 'all_with_meta', 'orderby' => 'nicename' ), 'wp_users.ID', 'ORDER BY user_nicename ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertDoesNotMatchRegularExpression( '/user_nicename/i', $query->query_orderby, 'wp.getUsers still orders by the slug it hides (R33SEC-02) for an AI credential: ' . $query->query_orderby );
		$this->assertStringStartsWith( 'ORDER BY ( CASE WHEN wp_users.ID <> 7 AND CAST( LOWER( TRIM( wp_users.display_name ) ) AS BINARY ) = CAST( LOWER( TRIM( wp_users.user_login ) ) AS BINARY )', $query->query_orderby, 'and never by a display name it blanks (R56SEC-01)' );
	}
}
