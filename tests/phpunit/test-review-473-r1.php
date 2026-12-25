<?php
/**
 * Review of PR #473 (R30SEC-01): an AI client must not be able to confirm
 * another user's login name through a user search hit count. The PR keeps
 * core's /wp/v2/users search off user_login for AI clients, but the
 * plugin's own wp_list_users MCP tool (always an AI client) still searches
 * user_login for a list_users credential, so its total confirms a login.
 *
 * @package AI_Site_Connector_Tests
 */

namespace {
	if ( ! class_exists( 'WP_User_Query' ) ) {
		class WP_User_Query {
			public static $last    = null;
			public static $results = array();
			public function __construct( $args ) { self::$last = $args; }
			public function get_results() { return self::$results; }
			public function get_total() { return count( self::$results ); }
		}
	}
}

namespace AISiteConnector\Tests {

	use PHPUnit\Framework\TestCase;
	use WP_Mock;

	class Review473R1Test extends TestCase {

		protected function setUp(): void {
			WP_Mock::setUp();
			foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
				require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
			}
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		}

		protected function tearDown(): void {
			\WP_User_Query::$last    = null;
			\WP_User_Query::$results = array();
			WP_Mock::tearDown();
		}

		public function test_wp_list_users_search_never_matches_login_names(): void {
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post' ) );
			$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Read_Tools', 'list_users' );
			if ( PHP_VERSION_ID < 80100 ) {
				$m->setAccessible( true );
			}
			$m->invoke( null, array( 'search' => 'jdoe' ) );
			$columns = (array) ( \WP_User_Query::$last['search_columns'] ?? array() );
			$this->assertNotContains( 'user_login', $columns, 'an AI client must not search login names it cannot see (R30SEC-01)' );
			$this->assertNotContains( 'user_email', $columns );
		}
	}
}
