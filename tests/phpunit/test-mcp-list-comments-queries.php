<?php
/**
 * R5API-06: wp_list_comments primes the parent post cache in the page
 * query and builds each link without get_page_of_comment()'s per-row
 * COUNT query. Query counts on a real site are covered by
 * tests/integration/test-mcp-site-structure.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPListCommentsQueriesTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'permissions', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function comment( $id, $post_id ) {
		return (object) array(
			'comment_ID'         => $id,
			'comment_post_ID'    => $post_id,
			'comment_parent'     => 0,
			'comment_type'       => '',
			'comment_date_gmt'   => '2026-01-01 00:00:00',
			'comment_author'     => 'TEST_FAKE_AUTHOR',
			'comment_author_url' => '',
			'user_id'            => 0,
			'comment_content'    => 'Hello.',
			'comment_approved'   => '1',
		);
	}

	public function test_page_query_primes_post_cache_and_links_skip_the_page_lookup(): void {
		$queries = array();
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'get_comments' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return ! empty( $query['count'] ) ? 2 : array( self::comment( 7, 11 ), self::comment( 8, 12 ) );
			}
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) {
				return (object) array(
					'ID'            => $id,
					'post_type'     => 'post',
					'post_status'   => 'publish',
					'post_password' => '',
					'post_parent'   => 0,
				);
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'show_in_rest' => true ) );
		WP_Mock::userFunction( 'remove_filter' )->andReturn( true );
		WP_Mock::userFunction( 'get_the_title' )->andReturn( 'TEST_FAKE_TITLE' );
		WP_Mock::userFunction( 'wp_get_comment_status' )->andReturn( 'unapproved' );
		$link_args = array();
		WP_Mock::userFunction( 'get_comment_link' )->andReturnUsing(
			static function ( $comment, $args = array() ) use ( &$link_args ) {
				$link_args[] = $args;
				return 'https://example.test/?p=' . $comment->comment_post_ID . '#comment-' . $comment->comment_ID;
			}
		);

		$method = new \ReflectionMethod( \AI_Site_Connector_MCP_Read_Tools::class, 'list_comments' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$result = $method->invoke( null, array( 'per_page' => 100 ) );

		$this->assertCount( 2, $queries );
		$this->assertArrayNotHasKey( 'update_comment_post_cache', $queries[0], 'The count query loads no posts.' );
		$this->assertTrue( $queries[1]['update_comment_post_cache'], 'Parent posts are primed in the page query.' );
		$this->assertSame( array( array( 'cpage' => 0 ), array( 'cpage' => 0 ) ), $link_args, 'cpage 0 skips get_page_of_comment().' );
		$items = $result->items;
		$this->assertSame( 'https://example.test/?p=12#comment-8', $items[1]['link'] );
	}
}
