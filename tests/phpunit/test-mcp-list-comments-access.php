<?php
/**
 * R5SEC-15 / R5SEC-16: wp_list_comments searches comment text and author
 * name only (never email, URL or IP), lists public comment types only, and
 * drops comments the caller could not read through the REST comments
 * endpoint, with a total that counts only readable comments.
 * Real-query coverage: tests/integration/test-mcp-site-structure.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPListCommentsAccessTest extends TestCase {

	/** @var mixed */
	private $saved_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'permissions', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$this->saved_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		WP_Mock::tearDown();
	}

	private static function comment( $id, $post_id, $approved = '1', $user_id = 0 ) {
		return (object) array(
			'comment_ID'         => $id,
			'comment_post_ID'    => $post_id,
			'comment_parent'     => 0,
			'comment_type'       => '',
			'comment_date_gmt'   => '2026-01-01 00:00:00',
			'comment_author'     => 'TEST_FAKE_AUTHOR',
			'comment_author_url' => '',
			'user_id'            => $user_id,
			'comment_content'    => 'Hello.',
			'comment_approved'   => $approved,
		);
	}

	private static function fake_wpdb() {
		return new class() {
			public $comments = 'wp_comments';
			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( $sql, ...$args ) {
				foreach ( $args as $arg ) {
					$sql = preg_replace( '/%s/', "'" . $arg . "'", $sql, 1 );
				}
				return $sql;
			}
		};
	}

	private static function list_comments( array $args ) {
		$method = new \ReflectionMethod( \AI_Site_Connector_MCP_Read_Tools::class, 'list_comments' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, $args );
	}

	/**
	 * Mock a site where post 11 is public and post 12 is another author's
	 * private post the caller can neither read nor edit.
	 *
	 * @param array $comments All matching comments, newest first.
	 * @param array $queries  Captured get_comments() arguments.
	 * @param array $filters  Captured remove_filter calls.
	 */
	private function mock_site( array $comments, array &$queries, array &$filters ) {
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap, $id = null ) {
				if ( 'moderate_comments' === $cap ) {
					return true;
				}
				// Only post 11 (and its comments 1-9) are the caller's to edit.
				if ( in_array( $cap, array( 'read_post', 'edit_post' ), true ) ) {
					return 11 === (int) $id;
				}
				if ( 'edit_comment' === $cap ) {
					return (int) $id < 10;
				}
				return false;
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 5 );
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) {
				return (object) array(
					'ID'            => $id,
					'post_type'     => 'post',
					'post_status'   => 11 === (int) $id ? 'publish' : 'private',
					'post_password' => '',
					'post_parent'   => 0,
				);
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'show_in_rest' => true ) );
		WP_Mock::userFunction( 'get_post_status_object' )->andReturn( (object) array( 'public' => false ) );
		WP_Mock::userFunction( 'remove_filter' )->andReturnUsing(
			static function ( $hook ) use ( &$filters ) {
				$filters[] = 'remove:' . $hook;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_comments' )->andReturnUsing(
			static function ( $query ) use ( &$queries, $comments ) {
				$queries[] = $query;
				if ( ! empty( $query['count'] ) ) {
					return count( $comments );
				}
				return array_slice( $comments, (int) $query['offset'], (int) $query['number'] );
			}
		);
		WP_Mock::userFunction( 'get_the_title' )->andReturn( 'TEST_FAKE_TITLE' );
		WP_Mock::userFunction( 'wp_get_comment_status' )->andReturn( 'approved' );
		WP_Mock::userFunction( 'get_comment_link' )->andReturn( 'https://example.test/#comment' );
	}

	public function test_comments_on_unreadable_posts_are_dropped_and_the_total_counts_readable_only(): void {
		$queries  = array();
		$filters  = array();
		$comments = array(
			self::comment( 1, 11 ),
			self::comment( 20, 12 ),          // Approved, but on a private post the caller cannot read or edit.
			self::comment( 2, 11, '0' ),      // Held on the caller's post: edit_comment allows it.
			self::comment( 21, 12, '0', 5 ),  // The caller's own comment on the private post.
			self::comment( 22, 12, '0' ),     // Someone else's held comment on the private post.
		);
		$this->mock_site( $comments, $queries, $filters );

		$result = self::list_comments( array( 'status' => 'all', 'per_page' => 2 ) );
		$this->assertSame( array( 1, 2 ), array_column( $result->items, 'id' ) );
		$this->assertSame( 3, $result->pagination['total'], 'Comments 20 and 22 are not counted.' );
		$this->assertSame( 2, $result->pagination['total_pages'] );
		$this->assertTrue( $result->pagination['total_exact'] );

		$queries = array();
		$second  = self::list_comments( array( 'status' => 'all', 'per_page' => 2, 'page' => 2 ) );
		$this->assertSame( array( 21 ), array_column( $second->items, 'id' ) );
		$this->assertFalse( $second->pagination['has_more'] );
	}

	public function test_type_defaults_to_comment_and_only_public_types_are_accepted(): void {
		$queries  = array();
		$filters  = array();
		$this->mock_site( array(), $queries, $filters );

		self::list_comments( array() );
		$this->assertSame( array( 'comment' ), $queries[0]['type__in'] );
		$this->assertArrayNotHasKey( 'type', $queries[0] );

		$queries = array();
		self::list_comments( array( 'type' => 'note' ) );
		$this->assertSame( array( 'comment' ), $queries[0]['type__in'], 'An internal type falls back to comment.' );

		$queries = array();
		self::list_comments( array( 'type' => 'all' ) );
		$this->assertSame( array( 'comment', 'pingback', 'trackback' ), $queries[0]['type__in'] );

		$queries = array();
		self::list_comments( array( 'type' => 'pingback' ) );
		$this->assertSame( array( 'pingback' ), $queries[0]['type__in'] );

		$defs = \AI_Site_Connector_MCP_Read_Tools::definitions();
		$tool = array_values( array_filter( $defs, static function ( $d ) {
			return 'wp_list_comments' === $d['name'];
		} ) )[0];
		$this->assertSame( array( 'comment', 'pingback', 'trackback', 'all' ), $tool['input_schema']['properties']['type']['enum'] );
	}

	public function test_search_is_tagged_and_the_clause_filter_is_scoped_to_the_call(): void {
		$queries  = array();
		$filters  = array();
		$this->mock_site( array( self::comment( 1, 11 ) ), $queries, $filters );
		WP_Mock::expectFilterAdded( 'comments_clauses', array( \AI_Site_Connector_MCP_Read_Tools::class, 'restrict_comment_search' ), 10, 2 );

		self::list_comments( array( 'search' => 'someone@example.test' ) );
		$this->assertSame( array( 'remove:comments_clauses' ), $filters, 'The clause filter is removed after the call.' );
		foreach ( $queries as $query ) {
			$this->assertSame( 'someone@example.test', $query['search'] );
			$this->assertSame( 'someone@example.test', $query[ \AI_Site_Connector_MCP_Read_Tools::COMMENT_SEARCH_VAR ] );
			$this->assertSame( array( 0 ), $query['comment__not_in'], 'Search results never share an unfiltered cache entry.' );
		}

		$queries = array();
		self::list_comments( array() );
		$this->assertArrayNotHasKey( \AI_Site_Connector_MCP_Read_Tools::COMMENT_SEARCH_VAR, $queries[0] );
	}

	public function test_restrict_comment_search_limits_the_match_to_content_and_author_name(): void {
		$GLOBALS['wpdb'] = self::fake_wpdb();
		$tagged          = (object) array(
			'query_vars' => array( \AI_Site_Connector_MCP_Read_Tools::COMMENT_SEARCH_VAR => 'a_b' ),
		);
		$clauses         = \AI_Site_Connector_MCP_Read_Tools::restrict_comment_search( array( 'where' => "( comment_approved = '1' ) AND (comment_author_email LIKE '%a_b%')" ), $tagged );
		$this->assertSame(
			"( comment_approved = '1' ) AND (comment_author_email LIKE '%a_b%') AND ( wp_comments.comment_content LIKE '%a\\_b%' OR wp_comments.comment_author LIKE '%a\\_b%' )",
			$clauses['where']
		);

		$other = (object) array( 'query_vars' => array( 'search' => 'a_b' ) );
		$this->assertSame(
			array( 'where' => 'x' ),
			\AI_Site_Connector_MCP_Read_Tools::restrict_comment_search( array( 'where' => 'x' ), $other ),
			'Other comment queries are left alone.'
		);
	}

	public function test_scan_stops_past_the_limit_once_the_page_is_full_and_counts_only_checked_comments(): void {
		$queries  = array();
		$filters  = array();
		$comments = array();
		$limit    = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_LIMIT;
		$chunk    = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_CHUNK;
		for ( $i = 0; $i < $limit + 3 * $chunk; $i++ ) {
			$comments[] = self::comment( 1, 11 );
		}
		$this->mock_site( $comments, $queries, $filters );

		$result = self::list_comments( array( 'per_page' => 5 ) );
		$this->assertCount( 5, $result->items );
		$this->assertFalse( $result->pagination['total_exact'] );
		$this->assertSame( $limit, $result->pagination['total'], 'Unchecked comments are not counted.' );
		$this->assertTrue( $result->pagination['has_more'] );
		$this->assertSame( 2, $result->pagination['next_page'] );
		$this->assertCount( 1 + $limit / $chunk, $queries, 'Count query plus chunks up to the scan limit.' );
	}

	public function test_scan_is_bounded_when_nothing_is_readable(): void {
		$queries  = array();
		$filters  = array();
		$comments = array();
		$limit    = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_LIMIT;
		$chunk    = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_CHUNK;
		for ( $i = 0; $i < 3 * $limit; $i++ ) {
			$comments[] = self::comment( 20, 12 );
		}
		$this->mock_site( $comments, $queries, $filters );

		$result = self::list_comments( array( 'per_page' => 5, 'page' => 3 ) );
		$this->assertSame( array(), $result->items );
		$this->assertSame( 0, $result->pagination['total'], 'Unreadable comments are never counted.' );
		$this->assertFalse( $result->pagination['total_exact'] );
		$budget = $limit + 3 * 5;
		$this->assertCount( 1 + (int) ceil( $budget / $chunk ), $queries, 'Scan stops at the limit plus the requested depth.' );
	}

	public function test_offset_paging_advances_past_an_unreadable_stretch(): void {
		$queries  = array();
		$filters  = array();
		$comments = array();
		for ( $i = 0; $i < 3 * \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_LIMIT; $i++ ) {
			$comments[] = self::comment( 20, 12 );
		}
		$this->mock_site( $comments, $queries, $filters );

		// R5API-17 / Codex review: an empty inexact page must not hand back
		// its own offset as next_offset, or a client following it loops.
		$result = self::list_comments( array( 'limit' => 5, 'offset' => 10 ) );
		$this->assertSame( array(), $result->items );
		$this->assertTrue( $result->pagination['has_more'] );
		$this->assertSame( 10, $result->pagination['offset'] );
		$this->assertSame( 15, $result->pagination['next_offset'], 'next_offset moves a full page on' );
		$this->assertArrayNotHasKey( 'next_page', $result->pagination, 'offset mode reports no page fields' );
	}
	/**
	 * R29API-01: a huge offset or page must not read the whole comment
	 * table. The scan stops at COMMENT_SCAN_MAX rows and offers no next page.
	 */
	public function test_huge_offset_or_page_stays_within_the_hard_scan_cap(): void {
		$max   = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_MAX;
		$chunk = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_CHUNK;
		$this->assertSame( 0, $max % $chunk, 'The cap is whole chunks, so no query reads past it.' );

		$comments = array();
		for ( $i = 0; $i < 2 * $max; $i++ ) {
			$comments[] = self::comment( 20, 12 ); // Unreadable: the worst case for the scan.
		}
		foreach ( array( array( 'offset' => 100000000 ), array( 'page' => 1000000 ), array( 'page' => 200 ), array( 'offset' => 12150 ) ) as $paging ) {
			$queries = array();
			$filters = array();
			$this->mock_site( $comments, $queries, $filters );
			$result  = self::list_comments( array( 'status' => 'all', 'per_page' => 100 ) + $paging );
			$scanned = 0;
			foreach ( $queries as $query ) {
				if ( empty( $query['count'] ) ) {
					$this->assertLessThan( $max, (int) $query['offset'], 'No query reads past the cap.' );
					$scanned += (int) $query['number'];
				}
			}
			$this->assertLessThanOrEqual( $max, $scanned, 'At most COMMENT_SCAN_MAX rows are read for ' . json_encode( $paging ) );
			$this->assertSame( array(), $result->items );
			$this->assertFalse( $result->pagination['has_more'], 'A capped scan offers no next page, so a client cannot loop.' );
			$this->assertNull( $result->pagination['next_offset'] );
			$this->assertFalse( $result->pagination['total_exact'] );
			$this->assertTrue( $result->pagination['scan_limit_reached'] );
			if ( isset( $paging['page'] ) ) {
				$this->assertNull( $result->pagination['next_page'] );
			}
			WP_Mock::tearDown();
			WP_Mock::setUp();
		}
	}

	public function test_offset_and_page_have_a_schema_maximum(): void {
		$defs = \AI_Site_Connector_MCP_Read_Tools::definitions();
		$tool = array_values( array_filter( $defs, static function ( $d ) {
			return 'wp_list_comments' === $d['name'];
		} ) )[0];
		$props = $tool['input_schema']['properties'];
		$this->assertSame( \AI_Site_Connector_MCP_Read_Tools::COMMENT_MAX_OFFSET, $props['offset']['maximum'] );
		$this->assertSame( \AI_Site_Connector_MCP_Read_Tools::COMMENT_MAX_OFFSET, $props['page']['maximum'] );
		$this->assertSame( 0, $props['offset']['minimum'] );
		$this->assertSame( 1, $props['page']['minimum'] );
	}
	public function test_a_full_page_near_the_cap_offers_no_next_offset_past_it(): void {
		$max      = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_MAX;
		$queries  = array();
		$filters  = array();
		$comments = array();
		for ( $i = 0; $i < 2 * $max; $i++ ) {
			$comments[] = self::comment( 1, 11 );
		}
		$this->mock_site( $comments, $queries, $filters );

		$result = self::list_comments( array( 'status' => 'all', 'limit' => 100, 'offset' => $max - 100 ) );
		$this->assertCount( 100, $result->items, 'The last reachable page is still served.' );
		$this->assertFalse( $result->pagination['has_more'], 'next_offset would exceed the schema maximum.' );
		$this->assertNull( $result->pagination['next_offset'] );
		$this->assertTrue( $result->pagination['scan_limit_reached'] );

		$queries = array();
		$earlier = self::list_comments( array( 'status' => 'all', 'limit' => 100, 'offset' => 5000 ) );
		$this->assertTrue( $earlier->pagination['has_more'] );
		$this->assertSame( 5100, $earlier->pagination['next_offset'] );
		$this->assertArrayNotHasKey( 'scan_limit_reached', $earlier->pagination );
	}
	/**
	 * Codex review: an offset at the cap answers the same whether nothing
	 * or only unreadable comments match, and reads no rows.
	 */
	public function test_an_offset_at_the_cap_does_not_reveal_unreadable_matches(): void {
		$max = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_MAX;
		$seen = array();
		foreach ( array( array(), array( self::comment( 20, 12 ) ) ) as $comments ) {
			$queries = array();
			$filters = array();
			$this->mock_site( $comments, $queries, $filters );
			$result = self::list_comments( array( 'status' => 'all', 'search' => 'TEST_FAKE_PHRASE', 'limit' => 20, 'offset' => $max ) );
			$this->assertSame( array(), $queries, 'Nothing is queried at or past the cap.' );
			$seen[] = array( $result->items, $result->pagination );
			WP_Mock::tearDown();
			WP_Mock::setUp();
		}
		$this->assertSame( $seen[0], $seen[1] );
		$this->assertTrue( $seen[0][1]['scan_limit_reached'] );
		$this->assertFalse( $seen[0][1]['total_exact'] );
	}

	/**
	 * Codex review: a scan that used up the cap without filling the page
	 * offers no next page, even when the page's own budget equalled the cap.
	 */
	public function test_a_scan_that_hits_the_cap_exactly_offers_no_next_page(): void {
		$max      = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_MAX;
		$limit    = \AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_LIMIT;
		$queries  = array();
		$filters  = array();
		$comments = array();
		for ( $i = 0; $i < 2 * $max; $i++ ) {
			$comments[] = self::comment( 20, 12 );
		}
		$this->mock_site( $comments, $queries, $filters );

		$result = self::list_comments( array( 'status' => 'all', 'limit' => 100, 'offset' => $max - $limit - 100 ) );
		$this->assertSame( array(), $result->items );
		$this->assertFalse( $result->pagination['has_more'] );
		$this->assertNull( $result->pagination['next_offset'] );
		$this->assertTrue( $result->pagination['scan_limit_reached'] );
	}
}
