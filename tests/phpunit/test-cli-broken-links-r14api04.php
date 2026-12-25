<?php
/**
 * R14API-04: wp ai-connector broken-links pages like REST/MCP. --offset and
 * --after_id reach the scanner, the table summary prints next_offset and
 * next_after_id so a large scan can resume, and --all still walks every
 * page by ID from the start.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/** Link scanner double: records scan() args, returns queued pages. */
class Link_Scanner_Double_R14 {
	const DEFAULT_LIMIT = 50;
	const STATUSES      = array( 'ok', 'broken', 'invalid', 'skipped' );

	public static function scan( $args = array() ) {
		return Service_Calls::call( 'Link_Scanner::scan', array( $args ) );
	}
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliBrokenLinksPagingTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		class_alias( Link_Scanner_Double_R14::class, 'AI_Site_Connector_Link_Scanner' );
		class_alias( Permissions_Double::class, 'AI_Site_Connector_Permissions' );
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** One scanner page with a single broken link. */
	private static function page( $offset, $after_id, $next_offset, $next_after_id ) {
		return array(
			'total_posts'       => 120,
			'posts_scanned'     => 50,
			'omitted_forbidden' => 0,
			'links_examined'    => 3,
			'external_ignored'  => 0,
			'non_http_ignored'  => 0,
			'truncated'         => false,
			'partial_posts'     => array(),
			'limit'             => 50,
			'offset'            => $offset,
			'next_offset'       => $next_offset,
			'after_id'          => $after_id,
			'next_after_id'     => $next_after_id,
			'summary'           => array( 'ok' => 0, 'broken' => 1, 'invalid' => 0, 'skipped' => 0 ),
			'items'             => array(
				array(
					'source_post_id'   => $next_after_id ? $next_after_id : 1,
					'source_post_type' => 'post',
					'url'              => '/missing/',
					'link_text'        => 'x',
					'status'           => 'broken',
					'reason'           => 'not_found',
					'target_post_id'   => null,
				),
			),
		);
	}

	private static function scan_args() {
		return array_map(
			static function ( $call ) {
				return $call[0];
			},
			Service_Calls::args_of( 'Link_Scanner::scan' )
		);
	}

	public function test_after_id_reaches_scanner_and_table_prints_next_cursor(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::page( 0, 77, null, 140 ) );
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'after_id' => '77' ) );
		$calls = self::scan_args();
		$this->assertCount( 1, $calls, 'without --all only one page is scanned' );
		$this->assertSame( 77, $calls[0]['after_id'] );
		$this->assertSame( 0, $calls[0]['offset'] );
		$this->assertSame( 'ok=0 broken=1 invalid=0 skipped=0 next_offset=none next_after_id=140', Cli_Double::$logs[0] );
	}

	public function test_offset_reaches_scanner_and_table_prints_next_offset(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::page( 50, 0, 100, 99 ) );
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'offset' => '50', 'limit' => '50' ) );
		$calls = self::scan_args();
		$this->assertSame( 50, $calls[0]['offset'] );
		$this->assertSame( 0, $calls[0]['after_id'] );
		$this->assertSame( 'ok=0 broken=1 invalid=0 skipped=0 next_offset=100 next_after_id=99', Cli_Double::$logs[0] );
	}

	public function test_last_page_prints_none(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::page( 0, 140, null, null ) );
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'after_id' => '140' ) );
		$this->assertSame( 'ok=0 broken=1 invalid=0 skipped=0 next_offset=none next_after_id=none', Cli_Double::$logs[0] );
	}

	public function test_all_ignores_offset_and_after_id_and_walks_by_id(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array(
			self::page( 0, 0, 50, 60 ),
			self::page( 0, 60, null, null ),
		);
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'all' => true, 'offset' => '30', 'after_id' => '9' ) );
		$calls = self::scan_args();
		$this->assertCount( 2, $calls );
		$this->assertSame( array( 0, 0 ), array( $calls[0]['offset'], $calls[0]['after_id'] ), '--all starts at the beginning' );
		$this->assertSame( array( 0, 60 ), array( $calls[1]['offset'], $calls[1]['after_id'] ), 'then walks by ID' );
		$this->assertSame( 'ok=0 broken=2 invalid=0 skipped=0 next_offset=none next_after_id=none', Cli_Double::$logs[0] );
	}

	public function test_all_json_merges_pages_and_reports_no_cursor(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array(
			self::page( 0, 0, 50, 60 ),
			self::page( 0, 60, null, null ),
		);
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'all' => true, 'format' => 'json' ) );
		$json = Cli_Double::last_json();
		$this->assertNull( $json['next_after_id'] );
		$this->assertCount( 2, $json['items'] );
	}

	/** R32API-02: --max_links reaches the scanner; posts it cut short are named on stderr. */
	public function test_max_links_reaches_scanner_and_partial_posts_warn(): void {
		$page                  = self::page( 0, 0, null, null );
		$page['partial_posts'] = array( 12, 14 );
		$page['truncated']     = true;
		foreach ( array( 'table', 'csv' ) as $format ) {
			Service_Calls::$returns['Link_Scanner::scan'] = array( $page );
			Cli_Double::$warnings                         = array();
			( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'max_links' => '1', 'all' => true, 'format' => $format ) );
			$this->assertStringContainsString( 'post(s) 12,14 were checked', implode( "\n", Cli_Double::$warnings ), $format );
		}
		$this->assertSame( 1, self::scan_args()[0]['max_links'] );
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::page( 0, 0, null, null ) );
		Cli_Double::$warnings                         = array();
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'all' => true, 'format' => 'csv' ) );
		$this->assertSame( array(), Cli_Double::$warnings );
		$this->assertArrayNotHasKey( 'max_links', self::scan_args()[2] );
	}

	public function test_json_single_page_keeps_scanner_cursor(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::page( 0, 77, null, 140 ) );
		( new \AI_Site_Connector_CLI() )->broken_links( array(), array( 'after_id' => '77', 'format' => 'json' ) );
		$json = Cli_Double::last_json();
		$this->assertSame( 77, $json['after_id'] );
		$this->assertSame( 140, $json['next_after_id'] );
	}
}
