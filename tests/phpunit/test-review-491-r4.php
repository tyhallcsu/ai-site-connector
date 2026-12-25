<?php
/**
 * Review of PR #491, round 4 (R33SEC-02): restrict_core_user_search()
 * rewrites ordering by slug only for a list_users AI client, assuming a
 * client without list_users only ever sees public authors. Core's
 * GET /wp/v2/users?who=authors (allowed to any edit_posts caller, such as
 * the AI Site Operator role) sets no has_published_posts, so it lists
 * every author, including ones with no published posts, whose slug (by
 * default sanitize_title() of the login name) the PR hides. With
 * orderby=slug the result order still ranks those hidden slugs against
 * the public authors' known slugs.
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
class ReviewPr491R4Test extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		// AI Site Operator: edit_posts (so who=authors is allowed), no list_users.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => static function ( $cap ) { return 'list_users' !== $cap; } ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	public function test_who_authors_order_by_slug_never_ranks_hidden_slugs_for_an_ai_client(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );

		// What core's users controller hands rest_user_query for
		// GET /wp/v2/users?who=authors&orderby=slug without list_users:
		// who=authors and no has_published_posts.
		$args = \AI_Site_Connector_Permissions::restrict_core_user_search(
			array(
				'who'     => 'authors',
				'orderby' => 'user_nicename',
				'order'   => 'asc',
				'number'  => 100,
			)
		);
		$limited = ! empty( $args['has_published_posts'] );
		$by_slug = isset( $args['orderby'] ) && in_array( strtolower( (string) $args['orderby'] ), array( 'nicename', 'user_nicename' ), true );
		$this->assertTrue( $limited || ! $by_slug, 'who=authors&orderby=slug still orders non-public authors by their hidden slug for an AI client without list_users: ' . json_encode( $args ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
