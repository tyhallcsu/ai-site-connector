<?php
/**
 * R24QA-01, R59API-02 (finish R23API-03): every paged CLI command with
 * --format=csv says on stderr when the export is cut off, with the
 * next_offset/next_after_id to continue from. stdout stays pure CSV.
 * Covers redirects, media-audit, content-inventory, broken-links,
 * audit-log and terms.
 * content-inventory pages come from the content_inventory_page() seam
 * (fixtures/cli-r24qa01-inventory-double.php); csv rows use the real
 * AI_Site_Connector_Content_Inventory::to_csv().
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/** Media audit double. */
class Media_Audit_Double_R24 {
	const DEFAULT_LIMIT = 100;

	public static function audit( $args = array() ) {
		return Service_Calls::call( 'Media_Audit::audit', array( $args ) );
	}
}

/** Link scanner double. */
class Link_Scanner_Double_R24 {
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
class CliCsvContinuationTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		$aliases = array(
			Cli_Double::class                   => 'WP_CLI',
			Diagnostics_Double::class           => 'AI_Site_Connector_Diagnostics',
			Media_Audit_Double_R24::class       => 'AI_Site_Connector_Media_Audit',
			Link_Scanner_Double_R24::class      => 'AI_Site_Connector_Link_Scanner',
			Permissions_Double::class           => 'AI_Site_Connector_Permissions',
			Taxonomies_Double::class            => 'AI_Site_Connector_Taxonomies',
		);
		foreach ( $aliases as $double => $name ) {
			class_alias( $double, $name );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		require_once __DIR__ . '/fixtures/cli-r24qa01-inventory-double.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function run_cli( $method, array $assoc, array $args = array() ) {
		( new Cli_Inventory_Pages_R24() )->$method( $args, $assoc );
	}

	private function assert_stdout_pure_csv(): void {
		$this->assertNotEmpty( Cli_Double::$lines, 'csv rows printed' );
		$out = implode( "\n", Cli_Double::$lines );
		$this->assertStringNotContainsString( 'next_after_id', $out, 'stdout stays pure csv' );
		$this->assertStringNotContainsString( 'cut off', $out, 'stdout stays pure csv' );
		$this->assertSame( array(), Cli_Double::$logs );
	}

	// --- redirects -----------------------------------------------------------

	private static function redirects_page( $next_offset, $next_after_id ) {
		return array(
			'plugin_detected' => 'redirection',
			'total'           => 900,
			'limit'           => 500,
			'offset'          => 0,
			'next_offset'     => $next_offset,
			'after_id'        => null,
			'next_after_id'   => $next_after_id,
			'redirects'       => array(
				array( 'id' => 1, 'source' => '/a', 'target' => '/b', 'status_code' => 301, 'match_type' => 'url', 'enabled' => true, 'plugin' => 'redirection' ),
			),
		);
	}

	public function test_redirects_csv_warns_how_to_continue(): void {
		Service_Calls::$returns['Diagnostics::redirects'] = array( self::redirects_page( 500, 612 ) );
		self::run_cli( 'redirects', array( 'format' => 'csv' ) );
		$this->assert_stdout_pure_csv();
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=500 next_after_id=612 (pass --after_id=612 for the next page)' ), Cli_Double::$warnings );
	}

	public function test_redirects_csv_last_page_warns_nothing(): void {
		Service_Calls::$returns['Diagnostics::redirects'] = array( self::redirects_page( null, null ) );
		self::run_cli( 'redirects', array( 'format' => 'csv' ) );
		$this->assertNotEmpty( Cli_Double::$lines );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	public function test_redirects_table_does_not_warn(): void {
		Service_Calls::$returns['Diagnostics::redirects'] = array( self::redirects_page( 500, 612 ) );
		self::run_cli( 'redirects', array() );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	// --- media-audit ---------------------------------------------------------

	private static function media_page( $next_offset, $next_after_id ) {
		return array(
			'total'         => 250,
			'scanned'       => 100,
			'clean'         => 99,
			'next_offset'   => $next_offset,
			'next_after_id' => $next_after_id,
			'items'         => array(
				array( 'attachment_id' => 7, 'filename' => 'a.jpg', 'mime_type' => 'image/jpeg', 'width' => 10, 'height' => 10, 'file_size' => 100, 'issues' => array( 'missing_alt' ) ),
			),
		);
	}

	public function test_media_audit_csv_warns_how_to_continue(): void {
		Service_Calls::$returns['Media_Audit::audit'] = array( self::media_page( 100, 140 ) );
		self::run_cli( 'media_audit', array( 'format' => 'csv' ) );
		$this->assert_stdout_pure_csv();
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=100 next_after_id=140 (pass --after_id=140 for the next page)' ), Cli_Double::$warnings );
	}

	public function test_media_audit_csv_last_page_warns_nothing(): void {
		Service_Calls::$returns['Media_Audit::audit'] = array( self::media_page( null, null ) );
		self::run_cli( 'media_audit', array( 'format' => 'csv' ) );
		$this->assertNotEmpty( Cli_Double::$lines );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	// --- content-inventory ---------------------------------------------------

	private static function inventory_page( $id, $next_offset, $next_after_id ) {
		return array(
			'total'             => 150,
			'omitted_forbidden' => 0,
			'seo_plugin'        => '',
			'offset'            => 0,
			'next_offset'       => $next_offset,
			'after_id'          => 0,
			'next_after_id'     => $next_after_id,
			'items'             => array(
				array(
					'id'             => $id,
					'post_type'      => 'post',
					'title'          => 'Post ' . $id,
					'slug'           => 'post-' . $id,
					'status'         => 'publish',
					'author_id'      => 1,
					'created_gmt'    => '2099-01-01 00:00:00',
					'modified_gmt'   => '2099-01-02 00:00:00',
					'permalink'      => 'https://example.com/post-' . $id . '/',
					'excerpt'        => '',
					'featured_image' => array( 'id' => 0, 'url' => '' ),
					'parent_id'      => 0,
					'menu_order'     => 0,
				),
			),
		);
	}

	public function test_content_inventory_csv_without_all_warns_how_to_continue(): void {
		Service_Calls::$returns['Content_Inventory::query'] = array( self::inventory_page( 5, 100, 205 ) );
		self::run_cli( 'content_inventory', array( 'format' => 'csv' ) );
		$this->assert_stdout_pure_csv();
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=100 next_after_id=205 (pass --after_id=205 for the next page, or --all for every page)' ), Cli_Double::$warnings );
	}

	public function test_content_inventory_csv_offset_only_hint_uses_offset(): void {
		Service_Calls::$returns['Content_Inventory::query'] = array( self::inventory_page( 5, 100, null ) );
		self::run_cli( 'content_inventory', array( 'format' => 'csv' ) );
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=100 next_after_id=none (pass --offset=100 for the next page, or --all for every page)' ), Cli_Double::$warnings );
	}

	public function test_content_inventory_csv_all_walks_every_page_and_warns_nothing(): void {
		Service_Calls::$returns['Content_Inventory::query'] = array(
			self::inventory_page( 5, 100, 205 ),
			self::inventory_page( 300, null, null ),
		);
		self::run_cli( 'content_inventory', array( 'format' => 'csv', 'all' => true ) );
		$this->assertCount( 2, Service_Calls::args_of( 'Content_Inventory::query' ) );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	// --- broken-links --------------------------------------------------------

	private static function links_page( $next_offset, $next_after_id ) {
		return array(
			'total_posts'       => 120,
			'posts_scanned'     => 50,
			'omitted_forbidden' => 0,
			'links_examined'    => 3,
			'external_ignored'  => 0,
			'non_http_ignored'  => 0,
			'truncated'         => false,
			'partial_posts'     => array(),
			'offset'            => 0,
			'next_offset'       => $next_offset,
			'after_id'          => 0,
			'next_after_id'     => $next_after_id,
			'summary'           => array( 'ok' => 0, 'broken' => 1, 'invalid' => 0, 'skipped' => 0 ),
			'items'             => array(
				array( 'source_post_id' => 3, 'source_post_type' => 'post', 'url' => '/missing/', 'link_text' => 'x', 'status' => 'broken', 'reason' => 'not_found', 'target_post_id' => null ),
			),
		);
	}

	public function test_broken_links_csv_without_all_warns_how_to_continue(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::links_page( 50, 60 ) );
		self::run_cli( 'broken_links', array( 'format' => 'csv' ) );
		$this->assert_stdout_pure_csv();
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=50 next_after_id=60 (pass --after_id=60 for the next page, or --all for every page)' ), Cli_Double::$warnings );
	}

	public function test_broken_links_csv_all_warns_nothing(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array(
			self::links_page( 50, 60 ),
			self::links_page( null, null ),
		);
		self::run_cli( 'broken_links', array( 'format' => 'csv', 'all' => true ) );
		$this->assertCount( 2, Service_Calls::args_of( 'Link_Scanner::scan' ) );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	public function test_broken_links_csv_last_page_warns_nothing(): void {
		Service_Calls::$returns['Link_Scanner::scan'] = array( self::links_page( null, null ) );
		self::run_cli( 'broken_links', array( 'format' => 'csv' ) );
		$this->assertNotEmpty( Cli_Double::$lines );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	// --- audit-log (R59API-02) -----------------------------------------------

	private static function audit_page( $next_offset ) {
		return array(
			'total'       => 120,
			'count'       => 1,
			'next_offset' => $next_offset,
			'rows'        => array(
				array( 'id' => 9, 'created_at' => '2099-01-01 00:00:00', 'action' => 'content_update', 'tool' => 'content_update', 'status' => 'success', 'actor_login' => 'editor', 'target_type' => 'post', 'target_id' => 3, 'message' => 'Updated' ),
			),
		);
	}

	public function test_audit_log_csv_warns_how_to_continue(): void {
		\AI_Site_Connector_Audit_Log::$tool_result = self::audit_page( 50 );
		self::run_cli( 'audit_log', array( 'format' => 'csv' ) );
		$this->assert_stdout_pure_csv();
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=50 next_after_id=none (pass --offset=50 for the next page)' ), Cli_Double::$warnings );
	}

	public function test_audit_log_csv_last_page_and_table_warn_nothing(): void {
		\AI_Site_Connector_Audit_Log::$tool_result = self::audit_page( null );
		self::run_cli( 'audit_log', array( 'format' => 'csv' ) );
		$this->assert_stdout_pure_csv();
		\AI_Site_Connector_Audit_Log::$tool_result = self::audit_page( 50 );
		self::run_cli( 'audit_log', array() );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	// --- terms (R59API-02) ---------------------------------------------------

	private static function terms_page( $next_offset ) {
		return array(
			'taxonomy'    => 'category',
			'total'       => 250,
			'next_offset' => $next_offset,
			'items'       => array(
				array( 'id' => 4, 'name' => 'News', 'slug' => 'news', 'parent' => 0, 'count' => 2 ),
			),
		);
	}

	public function test_terms_csv_warns_how_to_continue(): void {
		Service_Calls::$returns['Taxonomies::list_terms'] = array( self::terms_page( 100 ) );
		self::run_cli( 'terms', array( 'format' => 'csv' ), array( 'category' ) );
		$this->assert_stdout_pure_csv();
		$this->assertSame( array( 'Output cut off: more rows remain. next_offset=100 next_after_id=none (pass --offset=100 for the next page)' ), Cli_Double::$warnings );
	}

	public function test_terms_csv_last_page_and_table_warn_nothing(): void {
		Service_Calls::$returns['Taxonomies::list_terms'] = array( self::terms_page( null ), self::terms_page( 100 ) );
		self::run_cli( 'terms', array( 'format' => 'csv' ), array( 'category' ) );
		$this->assert_stdout_pure_csv();
		self::run_cli( 'terms', array(), array( 'category' ) );
		$this->assertSame( array(), Cli_Double::$warnings );
	}
}
