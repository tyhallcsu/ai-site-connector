<?php
/**
 * R5API-18 / R5API-20: MCP read tools must not make a capped list look
 * complete, and wp_list_users post_count must count every REST post type.
 *
 * - wp_list_block_parts returned at most 100 rows per type with no total
 *   or truncated flag; it now pages per type and reports totals.
 * - wp_list_menus listed at most 100 wp_navigation posts silently; it now
 *   reports navigation_total and navigation_truncated.
 * - wp_list_users counted only 'post' while has_published_posts used every
 *   REST post type, so page-only authors showed post_count 0.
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

	class MCP_Read_Tools_Totals_Test extends TestCase {

		protected function setUp(): void {
			WP_Mock::setUp();
			foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
				require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
			}
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		}

		protected function tearDown(): void {
			WP_Mock::tearDown();
		}

		/**
		 * @param string $method Private method.
		 * @param array  $args   Tool arguments.
		 * @return mixed
		 */
		private static function call( $method, array $args ) {
			$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Read_Tools', $method );
			if ( PHP_VERSION_ID < 80100 ) {
				$m->setAccessible( true );
			}
			return $m->invoke( null, $args );
		}

		/**
		 * 250 readable wp_block posts, served by offset like WP_Query.
		 */
		private function mock_synced_patterns( $count, $hidden = 0 ): void {
			$posts = array();
			for ( $i = 1 - $hidden; $i <= $count; $i++ ) {
				$posts[] = (object) array(
					'ID'                => 1000 + $i,
					'post_author'       => $i < 1 ? 8 : 7,
					'post_title'        => sprintf( 'Pattern %05d', $i + $hidden ),
					'post_name'         => sprintf( 'pattern-%03d', $i ),
					'post_status'       => $i < 1 ? 'draft' : 'publish',
					'post_content'      => '',
					'post_modified_gmt' => '2026-01-01 00:00:00',
				);
			}
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
			WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'name' => 'wp_block', 'show_in_rest' => true, 'rest_base' => 'blocks', 'rest_namespace' => 'wp/v2' ) );
			WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
				static function ( $cap ) {
					// Another author's drafts (ids up to 1000) stay unreadable.
					return 'edit_post' !== $cap;
				}
			);
			WP_Mock::userFunction( 'get_post_meta' )->andReturn( '' );
			WP_Mock::userFunction( 'get_posts' )->andReturnUsing(
				static function ( $query ) use ( $posts ) {
					$offset = isset( $query['offset'] ) ? (int) $query['offset'] : 0;
					$number = isset( $query['numberposts'] ) ? (int) $query['numberposts'] : 5;
					return array_slice( $posts, $offset, $number );
				}
			);
		}

		public function test_block_parts_report_total_and_truncated_past_the_cap(): void {
			$this->mock_synced_patterns( 250 );
			$out = self::call( 'list_block_parts', array( 'type' => 'wp_block' ) );
			$this->assertCount( 100, $out['items'] );
			$this->assertTrue( $out['truncated'], 'a capped list must say it is truncated' );
			$this->assertSame( 2, $out['next_page'] );
			$this->assertSame(
				array(
					'type'        => 'wp_block',
					'total'       => 250,
					'total_exact' => true,
					'returned'    => 100,
					'truncated'   => true,
				),
				$out['totals'][0]
			);
		}

		public function test_block_parts_page_reaches_the_rest(): void {
			$this->mock_synced_patterns( 250 );
			$two   = self::call( 'list_block_parts', array( 'type' => 'wp_block', 'page' => 2 ) );
			$three = self::call( 'list_block_parts', array( 'type' => 'wp_block', 'page' => 3 ) );
			$this->assertSame( 1101, $two['items'][0]['id'] );
			$this->assertCount( 50, $three['items'] );
			$this->assertSame( 1250, $three['items'][49]['id'] );
			$this->assertFalse( $three['truncated'] );
			$this->assertNull( $three['next_page'] );
		}

		public function test_unreadable_posts_past_the_scan_limit_do_not_starve_pages(): void {
			// 2200 unreadable drafts sort before 250 published patterns.
			$this->mock_synced_patterns( 250, 2200 );
			$one   = self::call( 'list_block_parts', array( 'type' => 'wp_block' ) );
			$three = self::call( 'list_block_parts', array( 'type' => 'wp_block', 'page' => 3 ) );
			$this->assertCount( 100, $one['items'] );
			$this->assertSame( 1001, $one['items'][0]['id'] );
			$this->assertTrue( $one['truncated'] );
			$this->assertCount( 50, $three['items'] );
			$this->assertFalse( $three['truncated'] );
			$this->assertSame( 250, $three['totals'][0]['total'] );
			foreach ( array_merge( $one['items'], $three['items'] ) as $item ) {
				$this->assertGreaterThan( 1000, $item['id'], 'an unreadable draft was listed' );
			}
		}

		public function test_block_parts_complete_list_is_not_truncated(): void {
			$this->mock_synced_patterns( 3 );
			$out = self::call( 'list_block_parts', array( 'type' => 'wp_block' ) );
			$this->assertCount( 3, $out['items'] );
			$this->assertFalse( $out['truncated'] );
			$this->assertSame( 3, $out['totals'][0]['total'] );
		}

		public function test_template_parts_report_total_and_page(): void {
			$parts = array();
			for ( $i = 1; $i <= 130; $i++ ) {
				$parts[] = (object) array(
					'id'             => 'theme//part-' . $i,
					'slug'           => 'part-' . $i,
					'title'          => 'Part ' . $i,
					'source'         => 'theme',
					'theme'          => 'theme',
					'wp_id'          => null,
					'has_theme_file' => true,
					'area'           => 'uncategorized',
					'content'        => '',
				);
			}
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'name' => 'wp_template_part', 'show_in_rest' => true, 'rest_base' => 'template-parts', 'rest_namespace' => 'wp/v2' ) );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_block_templates' )->andReturn( $parts );
			$one = self::call( 'list_block_parts', array( 'type' => 'wp_template_part' ) );
			$this->assertCount( 100, $one['items'] );
			$this->assertSame( 130, $one['totals'][0]['total'] );
			$this->assertTrue( $one['truncated'] );
			$two = self::call( 'list_block_parts', array( 'type' => 'wp_template_part', 'page' => 2 ) );
			$this->assertCount( 30, $two['items'] );
			$this->assertSame( 'part-101', $two['items'][0]['slug'] );
			$this->assertFalse( $two['truncated'] );
		}

		public function test_block_parts_schema_accepts_page(): void {
			$defs = array_column( \AI_Site_Connector_MCP_Read_Tools::definitions(), null, 'name' );
			$this->assertArrayHasKey( 'page', $defs['wp_list_block_parts']['input_schema']['properties'] );
		}

		public function test_navigation_list_reports_truncation(): void {
			$nav = array();
			for ( $i = 1; $i <= 101; $i++ ) {
				$nav[] = (object) array(
					'ID'          => $i,
					'post_title'  => 'Nav ' . $i,
					'post_status' => 'publish',
				);
			}
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_nav_menu_locations' )->andReturn( array() );
			WP_Mock::userFunction( 'wp_get_nav_menus' )->andReturn( array() );
			WP_Mock::userFunction( 'get_registered_nav_menus' )->andReturn( array() );
			WP_Mock::userFunction( 'post_type_exists' )->andReturn( true );
			WP_Mock::userFunction( 'get_posts' )->andReturnUsing(
				static function ( $query ) use ( $nav ) {
					return array_slice( $nav, 0, (int) $query['numberposts'] );
				}
			);
			WP_Mock::userFunction( 'wp_count_posts' )->andReturn( (object) array( 'publish' => 140, 'draft' => 5 ) );
			$out = self::call( 'list_menus', array() );
			$this->assertCount( 100, $out['navigation'] );
			$this->assertTrue( $out['navigation_truncated'] );
			$this->assertSame( 145, $out['navigation_total'] );
		}

		public function test_short_navigation_list_total_matches_the_list(): void {
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_nav_menu_locations' )->andReturn( array() );
			WP_Mock::userFunction( 'wp_get_nav_menus' )->andReturn( array() );
			WP_Mock::userFunction( 'get_registered_nav_menus' )->andReturn( array() );
			WP_Mock::userFunction( 'post_type_exists' )->andReturn( true );
			// A filter hid most posts: the list, not the global count, is the total.
			WP_Mock::userFunction( 'get_posts' )->andReturn( array( (object) array( 'ID' => 1, 'post_title' => 'Nav', 'post_status' => 'publish' ) ) );
			WP_Mock::userFunction( 'wp_count_posts' )->andReturn( (object) array( 'publish' => 140, 'draft' => 5 ) );
			$out = self::call( 'list_menus', array() );
			$this->assertFalse( $out['navigation_truncated'] );
			$this->assertSame( 1, $out['navigation_total'] );
		}

		public function test_user_post_count_covers_every_rest_post_type(): void {
			\WP_User_Query::$results = array(
				(object) array(
					'ID'            => 9,
					'display_name'  => 'Page Author',
					'user_nicename' => 'page-author',
					'roles'         => array( 'editor' ),
				),
			);
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_post_types' )->andReturn(
				array(
					'post' => 'post',
					'page' => 'page',
				)
			);
			WP_Mock::userFunction( 'get_author_posts_url' )->andReturn( 'https://example.test/author/page-author/' );
			WP_Mock::userFunction( 'count_many_users_posts' )->andReturnUsing(
				static function ( $ids, $type, $public_only ) {
					// The author published 3 pages and no posts.
					return in_array( 'page', (array) $type, true ) ? array( 9 => '3' ) : array( 9 => '0' );
				}
			);
			try {
				$out = self::call( 'list_users', array() );
			} finally {
				\WP_User_Query::$results = array();
			}
			$this->assertSame( 3, $out->items[0]['post_count'] ?? null );
		}
	}
}
