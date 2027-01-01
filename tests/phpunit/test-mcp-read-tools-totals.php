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

		/** get_posts() calls made by the mocked wp_block query. */
		private $get_posts_calls = 0;

		/**
		 * $count readable wp_block posts after $hidden unreadable drafts,
		 * served by offset like WP_Query. Each chunk is built on demand so
		 * a 13000-post table stays within the suite's memory limit.
		 */
		private function mock_synced_patterns( $count, $hidden = 0 ): void {
			$this->get_posts_calls = 0;
			$calls                 = &$this->get_posts_calls;
			$post                  = static function ( $i ) use ( $hidden ) {
				return (object) array(
					'ID'                => 1000 + $i,
					'post_author'       => $i < 1 ? 8 : 7,
					'post_title'        => sprintf( 'Pattern %05d', $i + $hidden ),
					'post_name'         => sprintf( 'pattern-%03d', $i ),
					'post_status'       => $i < 1 ? 'draft' : 'publish',
					'post_content'      => '',
					'post_modified_gmt' => '2026-01-01 00:00:00',
				);
			};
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
				static function ( $query ) use ( $post, $count, $hidden, &$calls ) {
					++$calls;
					$offset = isset( $query['offset'] ) ? (int) $query['offset'] : 0;
					$number = isset( $query['numberposts'] ) ? (int) $query['numberposts'] : 5;
					$rows   = array();
					for ( $n = $offset; $n < $offset + $number && $n < $hidden + $count; $n++ ) {
						$rows[] = $post( $n + 1 - $hidden );
					}
					return $rows;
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

		/**
		 * A WP_Query stand-in holding query vars.
		 *
		 * @param array $vars Query vars.
		 * @return object
		 */
		private static function query( array $vars ) {
			return new class( $vars ) {
				private $vars;
				public function __construct( $vars ) {
					$this->vars = $vars;
				}
				public function get( $name ) {
					return isset( $this->vars[ $name ] ) ? $this->vars[ $name ] : '';
				}
			};
		}

		/** R60API-04: the wp_block search runs with the title/slug filter on, and only then. */
		public function test_synced_pattern_search_runs_with_the_title_and_slug_filter(): void {
			$callback = array( 'AI_Site_Connector_MCP_Read_Tools', 'synced_pattern_search' );
			$seen     = array();
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
			WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'name' => 'wp_block', 'show_in_rest' => true, 'rest_base' => 'blocks', 'rest_namespace' => 'wp/v2' ) );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_posts' )->andReturnUsing(
				static function ( $query ) use ( &$seen ) {
					$seen[] = $query;
					return array();
				}
			);
			WP_Mock::expectFilterAdded( 'posts_search', $callback, 10, 2 );
			WP_Mock::userFunction( 'remove_filter', array( 'times' => 1, 'args' => array( 'posts_search', $callback, 10 ) ) )->andReturn( true );
			self::call( 'list_block_parts', array( 'type' => 'wp_block', 'search' => ' Hero ' ) );
			self::call( 'list_block_parts', array( 'type' => 'wp_block' ) );
			$this->assertSame( 'Hero', $seen[0]['s'] );
			$this->assertSame( 'Hero', $seen[0][ \AI_Site_Connector_MCP_Read_Tools::PART_SEARCH_VAR ] );
			$this->assertFalse( $seen[0]['suppress_filters'] );
			$this->assertArrayNotHasKey( 's', $seen[1] );
			WP_Mock::assertHooksAdded();
		}

		/** R60API-04: every term must be in the title or slug; content is not searched. */
		public function test_synced_pattern_search_sql_covers_title_and_slug_only(): void {
			$prev            = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
			$GLOBALS['wpdb'] = new class() {
				public $posts = 'wp_posts';
				public function esc_like( $text ) {
					return addcslashes( $text, '_%\\' );
				}
				public function prepare( $sql, ...$args ) {
					return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
				}
			};
			$var             = \AI_Site_Connector_MCP_Read_Tools::PART_SEARCH_VAR;
			$core            = " AND ((wp_posts.post_content LIKE '%x%'))";
			try {
				$sql = \AI_Site_Connector_MCP_Read_Tools::synced_pattern_search( $core, self::query( array( $var => 'hero 5%', 'search_terms' => array( 'hero', '5%' ) ) ) );
				$this->assertSame(
					" AND ( wp_posts.post_title LIKE '%hero%' OR wp_posts.post_name LIKE '%hero%' ) AND ( wp_posts.post_title LIKE '%5\\%%' OR wp_posts.post_name LIKE '%5\\%%' )",
					$sql
				);
				// Core skips the search "0" and sets no terms: still filtered.
				$this->assertSame(
					" AND ( wp_posts.post_title LIKE '%0%' OR wp_posts.post_name LIKE '%0%' )",
					\AI_Site_Connector_MCP_Read_Tools::synced_pattern_search( '', self::query( array( $var => '0' ) ) )
				);
				$this->assertSame( $core, \AI_Site_Connector_MCP_Read_Tools::synced_pattern_search( $core, self::query( array( 'search_terms' => array( 'x' ) ) ) ), 'other queries are untouched' );
			} finally {
				$GLOBALS['wpdb'] = $prev;
			}
		}

		/** R60API-02: template titles match whatever the case of non-ASCII letters. */
		public function test_template_search_folds_non_ascii_case(): void {
			$parts = array();
			foreach ( array( 'École', 'Москва', 'Footer' ) as $i => $title ) {
				$parts[] = (object) array(
					'id'             => 'theme//part-' . $i,
					'slug'           => 'part-' . $i,
					'title'          => $title,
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
			foreach ( array( 'école' => 'École', 'МОСКВА' => 'Москва', 'PART-2' => 'Footer' ) as $search => $title ) {
				$out = self::call( 'list_block_parts', array( 'type' => 'wp_template_part', 'search' => $search ) );
				$this->assertSame( array( $title ), array_column( $out['items'], 'title' ), $search );
			}
		}

		public function test_block_parts_schema_accepts_page(): void {
			$defs = array_column( \AI_Site_Connector_MCP_Read_Tools::definitions(), null, 'name' );
			$this->assertArrayHasKey( 'page', $defs['wp_list_block_parts']['input_schema']['properties'] );
		}

		public function test_block_parts_page_has_a_schema_maximum(): void {
			// R30API-01: MCP rejects a page past the scan cap.
			$defs = array_column( \AI_Site_Connector_MCP_Read_Tools::definitions(), null, 'name' );
			$page = $defs['wp_list_block_parts']['input_schema']['properties']['page'];
			$this->assertSame( \AI_Site_Connector_MCP_Read_Tools::PART_MAX_PAGE, $page['maximum'] );
			$this->assertSame( 1, $page['minimum'] );
			$this->assertLessThanOrEqual(
				\AI_Site_Connector_MCP_Read_Tools::PART_SCAN_MAX,
				( $page['maximum'] - 1 ) * \AI_Site_Connector_MCP_Read_Tools::MAX_PARTS_PER_TYPE,
				'the deepest page must start inside the scan cap'
			);
		}

		public function test_deep_block_parts_page_reads_nothing(): void {
			// R30API-01: page=100000000 (WP-CLI skips the schema) used to
			// read every wp_block post, one deeper OFFSET per 200 rows.
			$this->mock_synced_patterns( 250 );
			$out = self::call( 'list_block_parts', array( 'type' => 'wp_block', 'page' => 100000000 ) );
			$this->assertSame( 0, $this->get_posts_calls, 'a page past the cap must not query' );
			$this->assertSame( array(), $out['items'] );
			$this->assertFalse( $out['truncated'] );
			$this->assertNull( $out['next_page'] );
			$this->assertTrue( $out['scan_limit_reached'] );
			$this->assertTrue( $out['totals'][0]['scan_limit_reached'] );
			$this->assertFalse( $out['totals'][0]['truncated'] );
			$this->assertFalse( $out['totals'][0]['total_exact'] );
		}

		public function test_block_parts_scan_stops_at_the_hard_cap(): void {
			// R30API-01: 13000 unreadable drafts sort before 250 published
			// patterns; one call reads at most PART_SCAN_MAX of them.
			$this->mock_synced_patterns( 250, 13000 );
			$out = self::call( 'list_block_parts', array( 'type' => 'wp_block' ) );
			$this->assertSame(
				\AI_Site_Connector_MCP_Read_Tools::PART_SCAN_MAX / \AI_Site_Connector_MCP_Read_Tools::PART_SCAN_CHUNK,
				$this->get_posts_calls,
				'the scan must stop at the hard cap'
			);
			$this->assertSame( array(), $out['items'] );
			$this->assertFalse( $out['truncated'] );
			$this->assertNull( $out['next_page'] );
			$this->assertTrue( $out['scan_limit_reached'] );
			$this->assertSame( 0, $out['totals'][0]['total'] );
			$this->assertTrue( $out['totals'][0]['scan_limit_reached'] );
		}

		public function test_last_block_parts_page_offers_no_next_page(): void {
			// R30API-01: page 122 ends at the cap, so it returns its rows but
			// offers no page 123, which would start past it.
			$this->mock_synced_patterns( 12500 );
			$out = self::call( 'list_block_parts', array( 'type' => 'wp_block', 'page' => \AI_Site_Connector_MCP_Read_Tools::PART_MAX_PAGE ) );
			$this->assertCount( 100, $out['items'] );
			$this->assertSame( 13101, $out['items'][0]['id'] );
			$this->assertFalse( $out['truncated'] );
			$this->assertNull( $out['next_page'] );
			$this->assertTrue( $out['scan_limit_reached'] );
			$this->assertLessThanOrEqual( 61, $this->get_posts_calls );
		}

		public function test_block_parts_page_inside_the_cap_still_pages_on(): void {
			// Page 121 of 12500 readable patterns: a full page with more
			// after it, inside the cap, so no scan_limit_reached.
			$this->mock_synced_patterns( 12500 );
			$out = self::call( 'list_block_parts', array( 'type' => 'wp_block', 'page' => 121 ) );
			$this->assertCount( 100, $out['items'] );
			$this->assertTrue( $out['truncated'] );
			$this->assertSame( 122, $out['next_page'] );
			$this->assertArrayNotHasKey( 'scan_limit_reached', $out );
			$this->assertArrayNotHasKey( 'scan_limit_reached', $out['totals'][0] );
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

		/**
		 * R37API-01: display_name alone is not unique, so offset pages could
		 * overlap or skip users that share one; ID must break the tie.
		 */
		public function test_user_list_order_has_an_id_tiebreak(): void {
			\WP_User_Query::$results = array();
			\WP_User_Query::$last    = null;
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post' ) );
			WP_Mock::userFunction( 'count_many_users_posts' )->andReturn( array() );
			self::call( 'list_users', array( 'limit' => 2, 'offset' => 2 ) );
			$this->assertSame(
				array(
					'display_name' => 'ASC',
					'ID'           => 'ASC',
				),
				\WP_User_Query::$last['orderby'] ?? null
			);
			$this->assertSame( 2, \WP_User_Query::$last['offset'] ?? null );
		}

		/** R58API-04: WP_User_Query skips an empty() role and lists everyone. */
		public function test_user_list_refuses_a_role_that_sanitizes_to_nothing(): void {
			\WP_User_Query::$results = array();
			WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
			WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
			WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post' ) );
			WP_Mock::userFunction( 'count_many_users_posts' )->andReturn( array() );
			foreach ( array( '!!!', '文', ' ', '0' ) as $bad ) {
				\WP_User_Query::$last = null;
				try {
					self::call( 'list_users', array( 'role' => $bad ) );
					$this->fail( 'accepted role ' . $bad );
				} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
					$this->assertSame( 400, $e->payload['status'], $bad );
					$this->assertSame( 'asc_invalid_arguments', $e->payload['code'], $bad );
					$this->assertNull( \WP_User_Query::$last, 'no query runs for ' . $bad );
				}
			}
			self::call( 'list_users', array( 'role' => 'editor' ) );
			$this->assertSame( 'editor', \WP_User_Query::$last['role'] ?? null );
			self::call( 'list_users', array( 'role' => '' ) );
			$this->assertArrayNotHasKey( 'role', \WP_User_Query::$last );
		}
	}
}
