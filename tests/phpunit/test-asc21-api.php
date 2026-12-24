<?php
/**
 * REST/MCP lane asc21:
 * - R21API-01: recent-changes pages with a (post_modified, ID) keyset
 *   cursor and says has_more / next_cursor instead of silently stopping
 *   at limit.
 * - R21API-02: MCP list methods reject a cursor with -32602 (this server
 *   never issues one).
 *
 * WordPress-backed behaviour is covered in tests/integration/test-export.php
 * and tests/integration/test-mcp-asc18.php.
 *
 * Runs in separate processes: the WP_Query and wpdb doubles below must not
 * leak into other suites.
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
class Asc21ApiTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'params', 'content-inventory', 'export' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once __DIR__ . '/fixtures/asc21-wp-query-double.php';
		$GLOBALS['wpdb'] = new Asc21FakeWpdb();
		\WP_Query::$rows  = array();
		\WP_Query::$built = 0;
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post', 'page' => 'page' ) );
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'sanitize_key' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'remove_filter' )->andReturn( true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		WP_Mock::tearDown();
	}

	/**
	 * Seven posts, three sharing one modified time (ID breaks the tie);
	 * post 4 is one the caller cannot edit.
	 */
	private function seed(): void {
		$rows = array(
			array( 1, '2026-01-01 10:00:00' ),
			array( 2, '2026-01-02 10:00:00' ),
			array( 3, '2026-01-02 10:00:00' ),
			array( 4, '2026-01-02 10:00:00' ),
			array( 5, '2026-01-03 10:00:00' ),
			array( 6, '2026-01-04 10:00:00' ),
			array( 7, '2026-01-05 10:00:00' ),
		);
		foreach ( $rows as $r ) {
			\WP_Query::$rows[] = (object) array(
				'ID'                => $r[0],
				'post_type'         => 'post',
				'post_status'       => 'publish',
				'post_title'        => 'T' . $r[0],
				'post_name'         => 't' . $r[0],
				'post_modified'     => $r[1],
				'post_modified_gmt' => $r[1],
				'post_author'       => 1,
				'post_content'      => 'c' . $r[0],
			);
		}
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			function ( $cap, $id = 0 ) {
				return 4 !== $id;
			}
		);
		$GLOBALS['asc21_transients'] = array();
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $key, $value ) {
				$GLOBALS['asc21_transients'][ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			function ( $key ) {
				return isset( $GLOBALS['asc21_transients'][ $key ] ) ? $GLOBALS['asc21_transients'][ $key ] : false;
			}
		);
		$GLOBALS['asc21_user'] = 5;
		WP_Mock::userFunction( 'get_current_user_id' )->andReturnUsing(
			function () {
				return $GLOBALS['asc21_user'];
			}
		);
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/p' );
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );
	}

	public function test_recent_changes_pages_through_every_row_once_with_a_cursor(): void {
		$this->seed();
		$seen   = array();
		$cursor = '';
		$pages  = 0;
		do {
			$res = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 2, 'cursor' => $cursor ) );
			$this->assertIsArray( $res );
			$this->assertArrayHasKey( 'has_more', $res, 'recent-changes must say whether more rows exist' );
			$this->assertArrayHasKey( 'next_cursor', $res );
			foreach ( $res['items'] as $item ) {
				$seen[] = $item['id'];
			}
			$cursor = (string) $res['next_cursor'];
			++$pages;
			if ( $res['has_more'] ) {
				$this->assertNotSame( '', $cursor, 'has_more without a cursor cannot be resumed' );
			} else {
				$this->assertNull( $res['next_cursor'] );
			}
		} while ( $res['has_more'] && $pages < 10 );

		// Newest first, ties by ID DESC, post 4 omitted, none repeated or skipped.
		$this->assertSame( array( 7, 6, 5, 3, 2, 1 ), $seen );
		$this->assertSame( 4, $pages );
	}

	public function test_a_full_first_page_reports_has_more(): void {
		$this->seed();
		$res = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 6 ) );
		$this->assertTrue( $res['has_more'], 'count == limit with one row left must not look complete' );
		$this->assertSame( 5, $res['count'], 'post 4 is omitted but still counts toward the page' );
		$this->assertSame( 1, $res['omitted_forbidden'] );
		$last = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 6, 'cursor' => $res['next_cursor'] ) );
		$this->assertSame( array( 1 ), array_column( $last['items'], 'id' ) );
		$this->assertFalse( $last['has_more'] );

		$all = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 7 ) );
		$this->assertFalse( $all['has_more'] );
		$this->assertNull( $all['next_cursor'] );
	}

	public function test_a_page_ending_on_a_hidden_post_does_not_reveal_it_in_the_cursor(): void {
		$this->seed();
		// Pages of 2: [7,6] [5,3] [2,1] with 4 hidden; limit 4 ends on 4: [7,6,5,4].
		$res = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 4 ) );
		$this->assertTrue( $res['has_more'] );
		$this->assertSame( array( 7, 6, 5 ), array_column( $res['items'], 'id' ) );
		$this->assertMatchesRegularExpression( '/^t[a-f0-9]{32}$/', $res['next_cursor'] );
		$this->assertStringNotContainsString( '20260102100000', $res['next_cursor'], 'hidden post modified time leaked' );
		$this->assertStringNotContainsString( '-4', $res['next_cursor'], 'hidden post id leaked' );

		$next = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 4, 'cursor' => $res['next_cursor'] ) );
		$this->assertSame( array( 3, 2, 1 ), array_column( $next['items'], 'id' ), 'the token resumes right after the hidden post' );
		$this->assertFalse( $next['has_more'] );

		// Another user cannot replay it, and an unknown token is a 400.
		$GLOBALS['asc21_user'] = 6;
		$other = \AI_Site_Connector_Export::recent_changes( array( 'limit' => 4, 'cursor' => $res['next_cursor'] ) );
		$this->assertInstanceOf( \WP_Error::class, $other );
		$GLOBALS['asc21_user'] = 5;
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Export::recent_changes( array( 'cursor' => 't' . str_repeat( 'a', 32 ) ) ) );
	}

	public function test_an_invalid_cursor_is_a_400_and_runs_no_query(): void {
		foreach ( array( 'not a cursor!', '20260101100000-0', '20260101100000', '2026-01-01 10:00:00-1', '20260101100000-1 OR 1=1', "20260101100000-1\n" ) as $bad ) {
			$res = \AI_Site_Connector_Export::recent_changes( array( 'cursor' => $bad ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $bad );
			$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
			$data = $res->get_error_data();
			$this->assertSame( 400, $data['status'] );
			$this->assertSame( 'cursor', $data['param'] );
		}
		$this->assertSame( 0, \WP_Query::$built );
	}

	public function test_cursor_round_trips(): void {
		$c = \AI_Site_Connector_Export::encode_recent_cursor( '2026-01-02 10:00:00', 3 );
		$this->assertSame( '20260102100000-3', $c );
		$this->assertSame( array( 'modified' => '2026-01-02 10:00:00', 'id' => 3 ), \AI_Site_Connector_Export::decode_recent_cursor( $c ) );
	}
}

/**
 * Minimal wpdb for prepare().
 */
class Asc21FakeWpdb {
	/** @var string */
	public $posts = 'wp_posts';

	public function prepare( $query, ...$args ) {
		$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
		$i    = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( $m ) use ( $args, &$i ) {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
			},
			$query
		);
	}
}

/**
 * R21API-02: MCP list methods reject a cursor this server never issued.
 */
class Asc21McpCursorTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'rate-limiter' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function dispatch( $method, array $params ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'dispatch_method' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, 9, $method, $params )->get_data();
	}

	public function test_every_list_method_rejects_a_cursor(): void {
		$methods = array( 'tools/list', 'resources/list', 'resources/templates/list', 'prompts/list' );
		$this->assertSame( $methods, \AI_Site_Connector_MCP_Server::LIST_METHODS );
		foreach ( $methods as $method ) {
			foreach ( array( 'eyJwYWdlIjoyfQ', 'stale', 0, 2, false, null, array( 'page' => 2 ) ) as $cursor ) {
				$out = $this->dispatch( $method, array( 'cursor' => $cursor ) );
				$label = $method . ' ' . var_export( $cursor, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- assertion label.
				$this->assertArrayHasKey( 'error', $out, $label . ' must not return a first page' );
				$this->assertSame( -32602, $out['error']['code'], $label );
				$this->assertSame( 'Invalid params: unknown cursor', $out['error']['message'], $label );
				$this->assertSame( 9, $out['id'] );
			}
		}
	}

	public function test_a_rejected_list_call_is_not_observed_as_a_list_fetch(): void {
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'observed_method' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		// A rejected tools/list returns no list, so list_changed must not
		// record it as fetched (that would swallow the next notification).
		$this->assertSame( '', $m->invoke( null, 'tools/list', array( 'cursor' => 'stale' ) ) );
		$this->assertSame( '', $m->invoke( null, 'resources/list', array( 'cursor' => 3 ) ) );
		$this->assertSame( 'tools/list', $m->invoke( null, 'tools/list', array() ) );
		$this->assertSame( 'tools/list', $m->invoke( null, 'tools/list', array( 'cursor' => '' ) ) );
		$this->assertSame( 'ping', $m->invoke( null, 'ping', array( 'cursor' => 'x' ) ) );
	}

	public function test_other_methods_ignore_a_cursor_param(): void {
		$out = $this->dispatch( 'ping', array( 'cursor' => 'x' ) );
		$this->assertArrayHasKey( 'result', $out );
	}
}

