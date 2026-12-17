<?php
/**
 * Review proof for PR #231 (r1 D1): wp_list_users must not search the
 * user_login column for a caller without list_users. Core's
 * WP_REST_Users_Controller::get_items() narrows search_columns to
 * ID, user_nicename and display_name for such callers, so login names
 * cannot be enumerated (brute-force aid); the MCP tool searches
 * user_login regardless.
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

	class Review231R1Test extends TestCase {

		protected function setUp(): void {
			WP_Mock::setUp();
			foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'rest-controller', 'mcp-server' ) as $file ) {
				require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
			}
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		}

		protected function tearDown(): void {
			WP_Mock::tearDown();
		}

		public function test_user_search_without_list_users_does_not_match_user_login(): void {
			WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 5 );
			WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post' ) );
			$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Read_Tools', 'list_users' );
			if ( PHP_VERSION_ID < 80100 ) {
				$m->setAccessible( true );
			}
			$m->invoke( null, array( 'search' => 'adm' ) );
			$args = \WP_User_Query::$last;
			$this->assertIsArray( $args );
			$this->assertNotContains( 'user_login', (array) $args['search_columns'], 'login names are searchable by a caller without list_users: ' . json_encode( $args['search_columns'] ) );
		}
	}
}
