<?php
/**
 * WP-CLI command tests (QA-17, API-23): each command passes its flags to
 * the same service as REST and MCP, applies the same user/admin context
 * and tool permission gates, validates --format, and exits non-zero on a
 * service error. Services are doubles; the real services have their own
 * tests and the integration suite checks REST/MCP/CLI parity.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliCommandsTest extends TestCase {

	/** @var string[] Capabilities of the current CLI user. */
	public static $caps = array( 'manage_options', 'upload_files', 'edit_posts' );

	/** @var int Current CLI user id (0 = no --user). */
	public static $user_id = 1;

	protected function setUp(): void {
		WP_Mock::setUp();
		$aliases = array(
			Cli_Double::class                 => 'WP_CLI',
			Permissions_Double::class         => 'AI_Site_Connector_Permissions',
			Cache_Double::class               => 'AI_Site_Connector_Cache',
			Media_Double::class               => 'AI_Site_Connector_Media',
			Export_Double::class              => 'AI_Site_Connector_Export',
			Diagnostics_Double::class         => 'AI_Site_Connector_Diagnostics',
			Content_Update_Double::class      => 'AI_Site_Connector_Content_Update',
			Content_Trash_Double::class       => 'AI_Site_Connector_Content_Trash',
			Search_Replace_Double::class      => 'AI_Site_Connector_Content_Search_Replace',
			Redirects_Double::class           => 'AI_Site_Connector_Redirects',
			Taxonomies_Double::class          => 'AI_Site_Connector_Taxonomies',
			Url_Resolver_Double::class        => 'AI_Site_Connector_URL_Resolver',
			Admin_App_Passwords_Double::class => 'AI_Site_Connector_Admin_App_Passwords',
		);
		foreach ( $aliases as $double => $name ) {
			class_alias( $double, $name );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturnUsing(
			static function () {
				return CliCommandsTest::$user_id;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) {
				return in_array( $cap, CliCommandsTest::$caps, true );
			}
		);
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function cli() {
		return new \AI_Site_Connector_CLI();
	}

	/** Run a command and return the exit message, or null when it did not exit. */
	private static function run_cli( $method, array $args = array(), array $assoc = array() ) {
		try {
			self::cli()->$method( $args, $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	private static function denied( $reason ) {
		return new \WP_Error( 'rest_forbidden_tool', 'Denied for test.', array( 'status' => 403, 'reason' => $reason ) );
	}

	private static function purge_report( $success = true ) {
		return array(
			'success'  => $success,
			'purged'   => array( 'object_cache', 'wp_rocket' ),
			'skipped'  => array( 'litespeed' ),
			'warnings' => $success ? array() : array( 'litespeed: purge failed; check the cache provider logs.' ),
		);
	}

	// --- cache-purge (API-23) ---------------------------------------------

	public function test_cache_purge_defaults_to_every_layer_without_global_object_flush(): void {
		Service_Calls::$returns['Cache::purge'] = array( self::purge_report() );
		$this->assertNull( self::run_cli( 'cache_purge', array(), array( 'format' => 'json' ) ) );
		$opts = Service_Calls::args_of( 'Cache::purge' )[0][0];
		foreach ( \AI_Site_Connector_CLI::CACHE_LAYERS as $layer ) {
			$this->assertTrue( $opts[ $layer ], $layer );
		}
		$this->assertFalse( $opts['object_global'] );
		$this->assertSame( array( array( 'Permissions::require_permission', array( 'purge_cache' ) ) ), array_slice( Service_Calls::$calls, 0, 1 ) );
		$this->assertSame( self::purge_report(), Cli_Double::$printed[0]['value'] );
	}

	public function test_cache_purge_only_and_skip_select_layers(): void {
		Service_Calls::$returns['Cache::purge'] = array( self::purge_report(), self::purge_report() );
		self::run_cli( 'cache_purge', array(), array( 'only' => 'rocket, cloudflare', 'object-global' => true ) );
		self::run_cli( 'cache_purge', array(), array( 'skip' => 'object,kinsta' ) );
		list( $only, $skip ) = array_column( Service_Calls::args_of( 'Cache::purge' ), 0 );
		$this->assertSame( array( 'rocket', 'cloudflare', 'object_global' ), array_keys( array_filter( $only ) ) );
		$this->assertFalse( $skip['object'] );
		$this->assertFalse( $skip['kinsta'] );
		$this->assertTrue( $skip['rocket'] );
		$this->assertFalse( $skip['object_global'] );
		$this->assertSame( array( 'layer', 'result' ), Cli_Double::$items[0]['fields'] );
	}

	public function test_cache_purge_refuses_bad_layer_lists_before_purging(): void {
		$this->assertStringContainsString( 'Unknown --only layer(s): varnish', self::run_cli( 'cache_purge', array(), array( 'only' => 'rocket,varnish' ) ) );
		$this->assertStringContainsString( 'either --only or --skip', self::run_cli( 'cache_purge', array(), array( 'only' => 'rocket', 'skip' => 'object' ) ) );
		$this->assertStringContainsString( 'Unknown --skip', self::run_cli( 'cache_purge', array(), array( 'skip' => ' , ' ) ) );
		$this->assertSame( array(), Service_Calls::args_of( 'Cache::purge' ) );
	}

	public function test_cache_purge_needs_an_administrator_and_the_tool_permission(): void {
		self::$caps = array( 'edit_posts' );
		$this->assertStringContainsString( 'administrator', self::run_cli( 'cache_purge' ) );
		self::$caps                                   = array( 'manage_options' );
		Permissions_Double::$deny['purge_cache'] = self::denied( 'whitelist_off' );
		$message                                      = self::run_cli( 'cache_purge' );
		$this->assertStringContainsString( 'reason: whitelist_off', $message );
		$this->assertStringContainsString( 'Enable "purge_cache"', $message );
		Permissions_Double::$deny['purge_cache'] = self::denied( 'read_only_mode' );
		$this->assertStringContainsString( 'reason: read_only_mode', self::run_cli( 'cache_purge' ) );
		$this->assertSame( array(), Service_Calls::args_of( 'Cache::purge' ) );
	}

	public function test_cache_purge_exits_non_zero_when_a_layer_failed(): void {
		Service_Calls::$returns['Cache::purge'] = array( self::purge_report( false ) );
		$this->assertStringContainsString( 'failed to purge', self::run_cli( 'cache_purge' ) );
		$this->assertSame( array( 'litespeed: purge failed; check the cache provider logs.' ), Cli_Double::$warnings );
	}

	// --- media-sideload (API-23) ------------------------------------------

	public function test_media_sideload_passes_every_flag_to_the_rest_service(): void {
		Service_Calls::$returns['Media::sideload'] = array( array( 'attachment_id' => 7, 'url' => 'https://example.com/wp-content/uploads/hero.jpg' ) );
		$this->assertNull(
			self::run_cli(
				'media_sideload',
				array( 'https://example.com/hero.jpg' ),
				array(
					'title'              => 'Hero',
					'alt'                => 'Team photo',
					'caption'            => 'Cap',
					'description'        => 'Desc',
					'post-id'            => '42',
					'set-featured-image' => true,
					'seo-social-image'   => true,
					'filename'           => 'hero-2.jpg',
				)
			)
		);
		$this->assertSame(
			array(
				'url'                => 'https://example.com/hero.jpg',
				'title'              => 'Hero',
				'alt_text'           => 'Team photo',
				'caption'            => 'Cap',
				'description'        => 'Desc',
				'post_id'            => 42,
				'set_featured_image' => true,
				'seo_social_image'   => true,
				'filename_override'  => 'hero-2.jpg',
			),
			Service_Calls::args_of( 'Media::sideload' )[0][0]
		);
		$this->assertSame( 7, Cli_Double::$printed[0]['value']['attachment_id'] );
		$this->assertSame( 'json', Cli_Double::$printed[0]['format'] );
		$this->assertContains( array( 'Permissions::require_permission', array( 'upload_media' ) ), Service_Calls::$calls );
	}

	public function test_media_sideload_failure_is_audited_and_exits_with_the_code(): void {
		Service_Calls::$returns['Media::sideload'] = array( new \WP_Error( 'asc_url_private', 'Refusing a private address.', array( 'status' => 400 ) ) );
		$message = self::run_cli( 'media_sideload', array( 'http://127.0.0.1/x.jpg' ) );
		$this->assertStringStartsWith( 'asc_url_private: Refusing a private address.', $message );
		$this->assertSame( 'media_upload_failed', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 'failure', \AI_Site_Connector_Audit_Log::$recorded[0][1]['status'] );
		$this->assertSame( '127.0.0.1', \AI_Site_Connector_Audit_Log::$recorded[0][1]['meta']['source_host'] );
	}

	public function test_media_sideload_needs_a_user_upload_files_and_the_tool_permission(): void {
		self::$user_id = 0;
		$this->assertStringContainsString( '--user', self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ) ) );
		self::$user_id = 1;
		self::$caps    = array( 'edit_posts' );
		$this->assertStringContainsString( 'upload_files', self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ) ) );
		self::$caps                                    = array( 'upload_files' );
		Permissions_Double::$deny['upload_media'] = self::denied( 'whitelist_off' );
		$this->assertStringContainsString( 'tool: upload_media', self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ) ) );
		$this->assertSame( array(), Service_Calls::args_of( 'Media::sideload' ) );
	}

	// --- recent-changes (API-23) ------------------------------------------

	private static function changes() {
		return array(
			'generated_at'      => '2099-01-01T00:00:00+00:00',
			'site_url'          => 'https://example.com',
			'since'             => '2099-01-01',
			'count'             => 1,
			'omitted_forbidden' => 2,
			'items'             => array(
				array( 'id' => 5, 'type' => 'page', 'status' => 'publish', 'title' => 'About', 'slug' => 'about', 'modified_gmt' => '2099-01-02 00:00:00', 'content_hash' => 'abc' ),
			),
		);
	}

	public function test_recent_changes_maps_flags_and_prints_json(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( self::changes() );
		$this->assertNull( self::run_cli( 'recent_changes', array(), array( 'since' => '2099-01-01', 'post_types' => 'page,post', 'limit' => '5', 'format' => 'json' ) ) );
		$this->assertSame(
			array( 'limit' => 5, 'since' => '2099-01-01', 'post_types' => array( 'page', 'post' ) ),
			Service_Calls::args_of( 'Export::recent_changes' )[0][0]
		);
		$this->assertSame( self::changes(), Cli_Double::last_json() );
		$this->assertContains( array( 'Permissions::require_permission', array( 'export_manifest' ) ), Service_Calls::$calls );
	}

	public function test_recent_changes_defaults_and_table_output(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( self::changes() );
		self::run_cli( 'recent_changes' );
		$this->assertSame( array( 'limit' => 50, 'since' => '', 'post_types' => array( 'post', 'page' ) ), Service_Calls::args_of( 'Export::recent_changes' )[0][0] );
		$this->assertSame( 'table', Cli_Double::$items[0]['format'] );
		$this->assertSame( array( 'id', 'type', 'status', 'slug', 'title', 'modified_gmt', 'content_hash' ), Cli_Double::$items[0]['fields'] );
		$this->assertSame( 'count=1 omitted_forbidden=2 since=2099-01-01', Cli_Double::$logs[0] );
	}

	public function test_recent_changes_passes_the_cursor_and_prints_how_to_continue(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'has_more' => true, 'next_cursor' => 'TEST_FAKE_CURSOR' ) ) );
		self::run_cli( 'recent_changes', array(), array( 'cursor' => 'TEST_PREV_CURSOR' ) );
		$this->assertSame( 'TEST_PREV_CURSOR', Service_Calls::args_of( 'Export::recent_changes' )[0][0]['cursor'] );
		$this->assertSame( 'count=1 omitted_forbidden=2 since=2099-01-01', Cli_Double::$logs[0] );
		$this->assertSame( 'has_more=1 next_cursor=TEST_FAKE_CURSOR (pass --cursor=TEST_FAKE_CURSOR for the next page)', Cli_Double::$logs[1] );
	}

	public function test_recent_changes_csv_warns_how_to_continue_r23api03(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'has_more' => true, 'next_cursor' => 'TEST_FAKE_CURSOR' ) ) );
		self::run_cli( 'recent_changes', array(), array( 'format' => 'csv' ) );
		$this->assertNotEmpty( Cli_Double::$lines, 'csv rows printed' );
		$this->assertStringNotContainsString( 'next_cursor', implode( "\n", Cli_Double::$lines ), 'stdout stays pure csv' );
		$this->assertSame( array(), Cli_Double::$logs );
		$this->assertSame( array( 'has_more=1 next_cursor=TEST_FAKE_CURSOR (pass --cursor=TEST_FAKE_CURSOR for the next page)' ), Cli_Double::$warnings );
	}

	public function test_recent_changes_csv_last_page_warns_nothing_r23api03(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'has_more' => false, 'next_cursor' => null ) ) );
		self::run_cli( 'recent_changes', array(), array( 'format' => 'csv' ) );
		$this->assertSame( array(), Cli_Double::$warnings );
	}

	public function test_recent_changes_last_page_prints_no_cursor_footer(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'has_more' => false, 'next_cursor' => null ) ) );
		self::run_cli( 'recent_changes' );
		$this->assertCount( 1, Cli_Double::$logs );
	}

	public function test_recent_changes_errors_exit_and_gates_apply(): void {
		Service_Calls::$returns['Export::recent_changes'] = array( new \WP_Error( 'rest_invalid_param', 'Unsupported post_types: wp_block.' ) );
		$this->assertSame( 'Unsupported post_types: wp_block.', self::run_cli( 'recent_changes', array(), array( 'post_types' => 'wp_block' ) ) );
		self::$caps = array();
		$this->assertStringContainsString( 'edit_posts', self::run_cli( 'recent_changes' ) );
		self::$caps = array( 'edit_posts' );
		Permissions_Double::$deny['export_manifest'] = self::denied( 'connector_disabled' );
		$this->assertStringContainsString( 'reason: connector_disabled', self::run_cli( 'recent_changes' ) );
		$this->assertCount( 1, Service_Calls::args_of( 'Export::recent_changes' ) );
	}

	// --- site-report (API-23) ---------------------------------------------

	public function test_site_report_prints_the_diagnostics_report_and_audits_it(): void {
		Service_Calls::$returns['Diagnostics::generate'] = array( array( 'generated_at' => 'now', 'plugin' => array( 'version' => '0.9.0' ) ) );
		$this->assertNull( self::run_cli( 'site_report' ) );
		$this->assertSame( array( 'generated_at' => 'now', 'plugin' => array( 'version' => '0.9.0' ) ), Cli_Double::last_json() );
		$this->assertSame( 'diagnostics_report', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 'view_diagnostics', \AI_Site_Connector_Audit_Log::$recorded[0][1]['tool'] );
		Service_Calls::$returns['Diagnostics::generate'] = array( array( 'a' => 1 ) );
		self::run_cli( 'site_report', array(), array( 'format' => 'yaml' ) );
		$this->assertSame( array( 'value' => array( 'a' => 1 ), 'format' => 'yaml' ), Cli_Double::$printed[0] );
	}

	public function test_site_report_needs_an_administrator_and_view_diagnostics(): void {
		self::$caps = array( 'edit_posts' );
		$this->assertStringContainsString( 'administrator', self::run_cli( 'site_report' ) );
		self::$caps                                        = array( 'manage_options' );
		Permissions_Double::$deny['view_diagnostics'] = self::denied( 'whitelist_off' );
		$this->assertStringContainsString( 'tool: view_diagnostics', self::run_cli( 'site_report' ) );
		$this->assertSame( array(), Service_Calls::args_of( 'Diagnostics::generate' ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	// --- shared rules (QA-17) ---------------------------------------------

	/**
	 * @dataProvider unsupported_formats
	 */
	public function test_unsupported_format_is_refused_before_the_service_runs( $method, $args, $format ): void {
		$message = self::run_cli( $method, $args, array( 'format' => $format, 'title' => 'x' ) );
		$this->assertStringStartsWith( 'Unsupported --format=' . $format, (string) $message );
		$this->assertSame( array(), array_diff( array_column( Service_Calls::$calls, 0 ), array( 'Permissions::require_permission' ) ) );
	}

	public static function unsupported_formats(): array {
		return array(
			'cache-purge csv'      => array( 'cache_purge', array(), 'csv' ),
			'media-sideload table' => array( 'media_sideload', array( 'https://example.com/a.jpg' ), 'table' ),
			'recent-changes yaml'  => array( 'recent_changes', array(), 'yaml' ),
			'site-report table'    => array( 'site_report', array(), 'table' ),
			'taxonomies yaml'      => array( 'taxonomies', array(), 'yaml' ),
			'terms yaml'           => array( 'terms', array( 'category' ), 'yaml' ),
			'resolve-url csv'      => array( 'resolve_url', array( '/about/' ), 'csv' ),
			'update-content table' => array( 'update_content', array( '42' ), 'table' ),
			'trash-content csv'    => array( 'trash_content', array( '42' ), 'csv' ),
			'search-replace table' => array( 'search_replace', array( 'aaa', 'bbb' ), 'table' ),
			'list-snapshots xml'   => array( 'list_snapshots', array( '42' ), 'xml' ),
			'redirect-create csv'  => array( 'redirect_create', array( '/a', '/b' ), 'csv' ),
		);
	}

	/**
	 * @dataProvider per_user_commands
	 */
	public function test_per_user_commands_refuse_to_run_as_nobody( $method, $args ): void {
		self::$user_id = 0;
		$this->assertStringContainsString( 'Run with --user=<login>', (string) self::run_cli( $method, $args, array( 'title' => 'x' ) ) );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public static function per_user_commands(): array {
		return array(
			'recent-changes'   => array( 'recent_changes', array() ),
			'media-sideload'   => array( 'media_sideload', array( 'https://example.com/a.jpg' ) ),
			'taxonomies'       => array( 'taxonomies', array() ),
			'terms'            => array( 'terms', array( 'category' ) ),
			'resolve-url'      => array( 'resolve_url', array( '/about/' ) ),
			'update-content'   => array( 'update_content', array( '42' ) ),
			'rollback-content' => array( 'rollback_content', array( '42', 'snap' ) ),
			'trash-content'    => array( 'trash_content', array( '42' ) ),
			'search-replace'   => array( 'search_replace', array( 'aaa', 'bbb' ) ),
			'list-snapshots'   => array( 'list_snapshots', array( '42' ) ),
		);
	}

	/**
	 * @dataProvider admin_commands
	 */
	public function test_site_wide_commands_need_an_administrator( $method, $args ): void {
		self::$caps = array( 'edit_posts', 'upload_files' );
		$this->assertStringContainsString( 'administrator', (string) self::run_cli( $method, $args ) );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public static function admin_commands(): array {
		return array(
			'cache-purge'     => array( 'cache_purge', array() ),
			'site-report'     => array( 'site_report', array() ),
			'redirect-create' => array( 'redirect_create', array( '/a', '/b' ) ),
			'redirect-delete' => array( 'redirect_delete', array( '3' ) ),
		);
	}

	// --- existing commands (QA-17) ----------------------------------------

	public function test_update_content_is_a_dry_run_unless_apply(): void {
		Service_Calls::$returns['Content_Update::update'] = array( array( 'reason' => 'dry_run' ), array( 'snapshot_id' => 's1' ) );
		self::run_cli( 'update_content', array( '42' ), array( 'title' => 'New', 'date-gmt' => '2099-01-01 00:00:00', 'featured-image' => '9', 'seo' => '{"title":"T"}' ) );
		self::run_cli( 'update_content', array( '42' ), array( 'status' => 'draft', 'apply' => true, 'expected-modified-gmt' => '2099-01-01 00:00:00', 'text-diff' => true ) );
		list( $dry, $real ) = Service_Calls::args_of( 'Content_Update::update' );
		$this->assertSame( array( 42, array( 'title' => 'New', 'date_gmt' => '2099-01-01 00:00:00', 'featured_image' => 9, 'seo' => array( 'title' => 'T' ) ), array( 'dry_run' => true, 'expected_modified_gmt' => '', 'text_diff' => false ) ), $dry );
		$this->assertSame( array( 'dry_run' => false, 'expected_modified_gmt' => '2099-01-01 00:00:00', 'text_diff' => true ), $real[2] );
		$this->assertSame( array( 'reason' => 'dry_run' ), Cli_Double::$printed[0]['value'] );
	}

	/**
	 * --apply=<value> spellings: WP-CLI passes the raw string, so --apply=false
	 * must stay a dry run (R15API-02).
	 */
	public static function apply_values(): array {
		return array(
			'false string' => array( 'false', true ),
			'FALSE upper'  => array( 'FALSE', true ),
			'no'           => array( 'no', true ),
			'0'            => array( '0', true ),
			'off'          => array( 'off', true ),
			'empty'        => array( '', true ),
			'bool false'   => array( false, true ),
			'bare flag'    => array( true, false ),
			'true string'  => array( 'true', false ),
			'yes'          => array( 'yes', false ),
			'1'            => array( '1', false ),
		);
	}

	/**
	 * @dataProvider apply_values
	 */
	public function test_write_commands_read_apply_false_as_a_dry_run( $apply, bool $dry_run ): void {
		$assoc = array( 'apply' => $apply );
		self::run_cli( 'update_content', array( '42' ), $assoc + array( 'title' => 'New' ) );
		self::run_cli( 'redirect_create', array( '/old', '/new' ), $assoc );
		self::run_cli( 'redirect_delete', array( '12' ), $assoc );
		self::run_cli( 'update_media', array(), $assoc + array( 'items-file' => __DIR__ . '/fixtures/cli-batch-items.json' ) );
		self::run_cli( 'rollback_content', array( '42', 'snap' ), $assoc );
		self::run_cli( 'trash_content', array( '42' ), $assoc );
		self::run_cli( 'search_replace', array( 'a', 'b' ), $assoc );

		$this->assertSame( $dry_run, Service_Calls::args_of( 'Content_Update::update' )[0][2]['dry_run'], 'update-content' );
		$this->assertSame( $dry_run, Service_Calls::args_of( 'Redirects::create' )[0][0]['dry_run'], 'redirect-create' );
		$this->assertSame( $dry_run, Service_Calls::args_of( 'Redirects::delete' )[0][0]['dry_run'], 'redirect-delete' );
		$this->assertSame( $dry_run, Service_Calls::args_of( 'Media::update_metadata' )[0][0]['dry_run'], 'update-media' );
		$this->assertSame( $dry_run, Service_Calls::args_of( 'Content_Update::rollback' )[0][2], 'rollback-content' );
		$this->assertSame( $dry_run, Service_Calls::args_of( 'Content_Trash::run' )[0][2], 'trash-content' );
		$this->assertSame( $dry_run, Service_Calls::args_of( 'Search_Replace::run' )[0][0]['dry_run'], 'search-replace' );
	}

	/**
	 * Every other boolean flag uses the same parser as --apply: --flag=false
	 * (or 0/no/off) is off, --flag/=true/=yes/=1 is on (R16API-03, R16QA-01).
	 */
	public static function flag_values(): array {
		return array(
			'false string' => array( 'false', false ),
			'FALSE upper'  => array( 'FALSE', false ),
			'no'           => array( 'no', false ),
			'0'            => array( '0', false ),
			'off'          => array( 'off', false ),
			'bool false'   => array( false, false ),
			'bare flag'    => array( true, true ),
			'true string'  => array( 'true', true ),
			'yes'          => array( 'yes', true ),
			'1'            => array( '1', true ),
		);
	}

	/**
	 * @dataProvider flag_values
	 */
	public function test_boolean_flags_read_false_spellings_as_off( $value, bool $on ): void {
		Service_Calls::$returns['Taxonomies::list_terms'] = array( array( 'taxonomy' => 'category', 'total' => 0, 'next_offset' => null, 'items' => array() ) );
		self::run_cli( 'trash_content', array( '42' ), array( 'restore' => $value, 'apply' => true ) );
		self::run_cli( 'search_replace', array( 'a', 'b' ), array( 'case-insensitive' => $value, 'text-diff' => $value ) );
		self::run_cli( 'update_content', array( '42' ), array( 'title' => 'New', 'text-diff' => $value ) );
		self::run_cli( 'terms', array( 'category' ), array( 'hide_empty' => $value ) );
		self::run_cli( 'refresh_mcp_preset', array(), array( 'dry-run' => $value ) );
		self::run_cli( 'cache_purge', array(), array( 'object-global' => $value, 'format' => 'json' ) );
		self::run_cli( 'media_sideload', array( 'https://example.com/hero.jpg' ), array( 'set-featured-image' => $value, 'seo-social-image' => $value ) );

		$this->assertSame( array( 42, $on ? 'restore' : 'trash', false ), Service_Calls::args_of( 'Content_Trash::run' )[0], 'trash-content --restore' );
		$sr = Service_Calls::args_of( 'Search_Replace::run' )[0][0];
		$this->assertSame( ! $on, $sr['case_sensitive'], 'search-replace --case-insensitive' );
		$this->assertSame( $on, $sr['text_diff'], 'search-replace --text-diff' );
		$this->assertSame( $on, Service_Calls::args_of( 'Content_Update::update' )[0][2]['text_diff'], 'update-content --text-diff' );
		$this->assertSame( $on, Service_Calls::args_of( 'Taxonomies::list_terms' )[0][0]['hide_empty'], 'terms --hide_empty' );
		$this->assertSame( array( $on ), Service_Calls::args_of( 'Admin_App_Passwords::refresh_stale_mcp_preset_passwords' )[0], 'refresh-mcp-preset --dry-run' );
		$this->assertSame( $on, Service_Calls::args_of( 'Cache::purge' )[0][0]['object_global'], 'cache-purge --object-global' );
		$sideload = Service_Calls::args_of( 'Media::sideload' )[0][0];
		$this->assertSame( $on, $sideload['set_featured_image'], 'media-sideload --set-featured-image' );
		$this->assertSame( $on, $sideload['seo_social_image'], 'media-sideload --seo-social-image' );
	}

	/**
	 * --discard-all=false --yes must not discard every stuck snapshot: those
	 * updates could then never be rolled back (R16API-03, R16QA-01).
	 *
	 * @dataProvider flag_values
	 */
	public function test_stuck_snapshots_discard_all_false_discards_nothing( $value, bool $on ): void {
		WP_Mock::userFunction( 'wp_list_pluck' )->andReturnUsing(
			static function ( $list, $field ) {
				return array_column( $list, $field );
			}
		);
		$stuck = array(
			array( 'snapshot_id' => 's1', 'post_id' => 4, 'state' => 'applying', 'created_gmt' => 'x' ),
			array( 'snapshot_id' => 's2', 'post_id' => 5, 'state' => 'applying', 'created_gmt' => 'x' ),
		);
		Service_Calls::$returns['Content_Update::snapshot_usage']         = array( array( 'total' => 2, 'limit' => 50, 'percent' => 4, 'stuck' => $stuck ) );
		Service_Calls::$returns['Content_Update::discard_stuck_snapshot'] = array(
			array( 'state' => 'applying', 'snapshot_id' => 's1', 'post_id' => 4 ),
			array( 'state' => 'applying', 'snapshot_id' => 's2', 'post_id' => 5 ),
		);
		self::run_cli( 'stuck_snapshots', array(), array( 'discard-all' => $value, 'yes' => true ) );

		$discarded = Service_Calls::args_of( 'Content_Update::discard_stuck_snapshot' );
		if ( $on ) {
			$this->assertSame( array( array( 's1' ), array( 's2' ) ), $discarded );
			$this->assertCount( 1, Cli_Double::$confirms );
		} else {
			$this->assertSame( array(), $discarded );
			$this->assertSame( array(), Cli_Double::$confirms );
			$this->assertSame( '2 of 50 snapshot slots used (4%); 2 stuck.', Cli_Double::$logs[0] );
		}
	}

	public function test_update_content_input_errors(): void {
		$this->assertStringContainsString( 'Nothing to change', self::run_cli( 'update_content', array( '42' ) ) );
		$this->assertSame( '--terms must be a JSON object.', self::run_cli( 'update_content', array( '42' ), array( 'terms' => 'category=news' ) ) );
		$this->assertStringContainsString( 'not both', self::run_cli( 'update_content', array( '42' ), array( 'content' => 'a', 'content-file' => 'b.html' ) ) );
		$this->assertStringContainsString( 'Cannot read --content-file', self::run_cli( 'update_content', array( '42' ), array( 'content-file' => __DIR__ . '/fixtures/does-not-exist.html' ) ) );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public function test_content_errors_carry_code_and_detail(): void {
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $value ) {
				return json_encode( $value );
			}
		);
		Service_Calls::$returns['Content_Update::rollback'] = array( new \WP_Error( 'asc_conflict', 'Changed since.', array( 'status' => 409, 'fields' => array( 'title' ) ) ) );
		$this->assertSame( 'asc_conflict: Changed since. {"fields":["title"]}', self::run_cli( 'rollback_content', array( '42', 'snap' ), array( 'apply' => true ) ) );
		$this->assertSame( array( 42, 'snap', false ), Service_Calls::args_of( 'Content_Update::rollback' )[0] );
	}

	public function test_trash_content_and_search_replace_map_flags(): void {
		self::run_cli( 'trash_content', array( '42' ) );
		self::run_cli( 'trash_content', array( '42' ), array( 'restore' => true, 'apply' => true ) );
		$this->assertSame( array( array( 42, 'trash', true ), array( 42, 'restore', false ) ), Service_Calls::args_of( 'Content_Trash::run' ) );

		self::run_cli( 'search_replace', array( 'http://old.example.com', 'https://example.com' ), array( 'fields' => 'content', 'case-insensitive' => true, 'after-id' => '10', 'plan-token' => 'TEST_FAKE_TOKEN', 'apply' => true ) );
		$sr = Service_Calls::args_of( 'Search_Replace::run' )[0][0];
		$this->assertSame( 'http://old.example.com', $sr['search'] );
		$this->assertFalse( $sr['case_sensitive'] );
		$this->assertSame( 10, $sr['after_id'] );
		$this->assertSame( 20, $sr['limit'] );
		$this->assertSame( 'TEST_FAKE_TOKEN', $sr['plan_token'] );
		$this->assertFalse( $sr['dry_run'] );
	}

	public function test_redirect_commands_are_dry_runs_unless_apply(): void {
		self::run_cli( 'redirect_create', array( '/old', '/new' ), array( 'status-code' => '302' ) );
		self::run_cli( 'redirect_delete', array( '12' ), array( 'plugin' => 'rankmath', 'apply' => true ) );
		$this->assertSame( array( 'source' => '/old', 'target' => '/new', 'status_code' => 302, 'plugin' => '', 'dry_run' => true ), Service_Calls::args_of( 'Redirects::create' )[0][0] );
		$this->assertSame( array( 'id' => 12, 'plugin' => 'rankmath', 'dry_run' => false ), Service_Calls::args_of( 'Redirects::delete' )[0][0] );
	}

	public function test_terms_and_list_snapshots_tables(): void {
		Service_Calls::$returns['Taxonomies::list_terms'] = array( array( 'taxonomy' => 'category', 'total' => 1, 'next_offset' => null, 'items' => array( array( 'id' => 3, 'name' => 'News', 'slug' => 'news', 'parent' => 0, 'count' => 4 ) ) ) );
		self::run_cli( 'terms', array( 'category' ), array( 'search' => 'ne', 'hide_empty' => true ) );
		$args = Service_Calls::args_of( 'Taxonomies::list_terms' )[0][0];
		$this->assertSame( 'category', $args['taxonomy'] );
		$this->assertTrue( $args['hide_empty'] );
		$this->assertSame( -1, $args['parent'] );
		$this->assertSame( 100, $args['limit'] );
		$this->assertSame( 'taxonomy=category total=1 next_offset=-', Cli_Double::$logs[0] );

		Service_Calls::$returns['Content_Update::snapshots'] = array(
			array( 'post_id' => 42, 'snapshots' => array() ),
			array( 'post_id' => 42, 'snapshots' => array( array( 'snapshot_id' => 's1', 'created_gmt' => 'x', 'user_id' => 1, 'state' => 'available', 'fields' => array( 'title', 'content' ) ) ) ),
		);
		self::run_cli( 'list_snapshots', array( '42' ) );
		$this->assertSame( 'No snapshots for post 42.', Cli_Double::$logs[1] );
		self::run_cli( 'list_snapshots', array( '42' ), array( 'format' => 'csv' ) );
		$this->assertSame( '"s1","x","1","available","title,content"', end( Cli_Double::$lines ) );
	}

	/** R63API-03: log() prints to stdout, so CSV gets notes on stderr or not at all. */
	public function test_snapshot_lists_keep_csv_stdout_pure_r63api03(): void {
		Service_Calls::$returns['Content_Update::snapshots'] = array( array( 'post_id' => 42, 'snapshots' => array() ) );
		$this->assertNull( self::run_cli( 'list_snapshots', array( '42' ), array( 'format' => 'csv' ) ) );
		$this->assertSame( array( '"snapshot_id","created_gmt","user_id","state","fields"' ), Cli_Double::$lines );

		$stuck = array( array( 'snapshot_id' => 's1', 'post_id' => 4, 'state' => 'pending', 'created_gmt' => 'x' ) );
		Service_Calls::$returns['Content_Update::snapshot_usage'] = array(
			array( 'total' => 2, 'limit' => 50, 'percent' => 4, 'stuck' => $stuck ),
			array( 'total' => 1, 'limit' => 50, 'percent' => 2, 'stuck' => array() ),
		);
		Cli_Double::$lines = array();
		$this->assertNull( self::run_cli( 'stuck_snapshots', array(), array( 'format' => 'csv' ) ) );
		$this->assertSame( array( '"snapshot_id","post_id","state","created_gmt"', '"s1","4","pending","x"' ), Cli_Double::$lines );
		Cli_Double::$lines = array();
		$this->assertNull( self::run_cli( 'stuck_snapshots', array(), array( 'format' => 'csv' ) ) );
		$this->assertSame( array( '"snapshot_id","post_id","state","created_gmt"' ), Cli_Double::$lines );

		$this->assertSame( array(), Cli_Double::$logs );
		$this->assertSame( array( '2 of 50 snapshot slots used (4%); 1 stuck.', '1 of 50 snapshot slots used (2%); 0 stuck.' ), Cli_Double::$warnings );
	}

	public function test_resolve_url_exits_1_when_nothing_matches(): void {
		WP_Mock::userFunction( 'wp_list_pluck' )->andReturn( array() );
		Service_Calls::$returns['URL_Resolver::resolve'] = array( array( 'found' => false, 'reason' => 'not_found' ) );
		$this->assertSame( 'halt', self::run_cli( 'resolve_url', array( '/missing/' ) ) );
		$this->assertSame( array( 'field' => 'found', 'value' => 'no' ), Cli_Double::$items[0]['items'][0] );
	}

	public function test_redirects_export_maps_paging(): void {
		Service_Calls::$returns['Diagnostics::redirects'] = array( array( 'plugin_detected' => 'none', 'total' => null, 'next_after_id' => null, 'redirects' => array() ) );
		self::run_cli( 'redirects', array(), array( 'after_id' => '0', 'limit' => '10' ) );
		$this->assertSame( array( 'limit' => 10, 'offset' => 0, 'after_id' => 0 ), Service_Calls::args_of( 'Diagnostics::redirects' )[0][0] );
		$this->assertSame( 'plugin_detected=none total=not counted next_after_id=none', Cli_Double::$logs[0] );
	}

	// --- R19SEC-01: --format=csv cells are formula-neutralised ---------------

	/** The CSV printed by the last command, parsed the way a spreadsheet does (RFC 4180, no backslash escape). */
	private static function printed_csv(): array {
		return array_map(
			static function ( $line ) {
				return str_getcsv( $line, ',', '"', '' );
			},
			Cli_Double::$lines
		);
	}

	public function test_csv_output_neutralises_formula_cells(): void {
		$evil = array( 'id' => 5, 'type' => 'page', 'status' => 'publish', 'title' => '=HYPERLINK("https://evil.example/?"&A1,"x")', 'slug' => 'about', 'modified_gmt' => '2099-01-02 00:00:00', 'content_hash' => 'abc' );
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'items' => array( $evil ) ) ) );
		self::run_cli( 'recent_changes', array(), array( 'format' => 'csv' ) );
		$this->assertSame( array(), Cli_Double::$items, 'csv is not written by WP-CLI format_items()' );
		$this->assertSame(
			array(
				array( 'id', 'type', 'status', 'slug', 'title', 'modified_gmt', 'content_hash' ),
				array( '5', 'page', 'publish', 'about', "'" . $evil['title'], '2099-01-02 00:00:00', 'abc' ),
			),
			self::printed_csv()
		);

		Cli_Double::$lines = array();
		Service_Calls::$returns['Taxonomies::list_terms'] = array( array( 'taxonomy' => 'category', 'total' => 1, 'next_offset' => null, 'items' => array( array( 'id' => 3, 'name' => ' @SUM(1+1)', 'slug' => 'news', 'parent' => 0, 'count' => 4 ) ) ) );
		self::run_cli( 'terms', array( 'category' ), array( 'format' => 'csv' ) );
		$this->assertSame( array( '3', "' @SUM(1+1)", 'news', '0', '4' ), self::printed_csv()[1] );

		Cli_Double::$lines = array();
		Service_Calls::$returns['Diagnostics::redirects'] = array( array( 'plugin_detected' => 'redirection', 'total' => 1, 'next_after_id' => null, 'redirects' => array( array( 'id' => 1, 'source' => '+cmd', 'target' => "-2+3\t", 'status_code' => 301, 'match_type' => 'url', 'enabled' => true, 'plugin' => 'redirection' ) ) ) );
		self::run_cli( 'redirects', array(), array( 'format' => 'csv' ) );
		$this->assertSame( array( '1', "'+cmd", "'-2+3\t", '301', 'url', '1', 'redirection' ), self::printed_csv()[1] );
	}

	public function test_csv_backslash_quote_cannot_break_out_of_its_cell(): void {
		// fputcsv()'s default backslash escape would leave this quote undoubled,
		// so a spreadsheet would end the cell there and run =1+1 as a new cell.
		$title = 'x\",=1+1,\"x';
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'items' => array( array( 'id' => 5, 'type' => 'page', 'status' => 'publish', 'title' => $title, 'slug' => 'about', 'modified_gmt' => 'x', 'content_hash' => 'abc' ) ) ) ) );
		self::run_cli( 'recent_changes', array(), array( 'format' => 'csv' ) );
		$row = self::printed_csv()[1];
		$this->assertCount( 7, $row );
		$this->assertSame( $title, $row[4] );
	}

	public function test_table_output_is_not_rewritten(): void {
		$evil = array( 'id' => 5, 'type' => 'page', 'status' => 'publish', 'title' => '=1+1', 'slug' => 'about', 'modified_gmt' => '2099-01-02 00:00:00', 'content_hash' => 'abc' );
		Service_Calls::$returns['Export::recent_changes'] = array( array_merge( self::changes(), array( 'items' => array( $evil ) ) ) );
		self::run_cli( 'recent_changes' );
		$this->assertSame( '=1+1', Cli_Double::$items[0]['items'][0]['title'] );
	}

	public function test_csv_rows_given_as_objects_and_nested_values(): void {
		Service_Calls::$returns['Diagnostics::redirects'] = array( array( 'plugin_detected' => 'redirection', 'total' => 1, 'next_after_id' => null, 'redirects' => array( (object) array( 'id' => 9, 'source' => '=cmd|"/c calc"!A1', 'target' => array( 'a', 'b' ), 'status_code' => 301, 'match_type' => 'url', 'enabled' => false ) ) ) );
		self::run_cli( 'redirects', array(), array( 'format' => 'csv' ) );
		$this->assertSame( array( '9', "'=cmd|\"/c calc\"!A1", '["a","b"]', '301', 'url', '', '' ), self::printed_csv()[1] );
	}

	/**
	 * @dataProvider csv_cells
	 */
	public function test_shared_csv_cell_neutraliser( $in, string $out ): void {
		$this->assertSame( $out, \AI_Site_Connector_Content_Inventory::csv_safe_cell( $in ) );
	}

	public function csv_cells(): array {
		return array(
			'equals'          => array( '=1+1', "'=1+1" ),
			'plus'            => array( '+1', "'+1" ),
			'minus'           => array( '-1', "'-1" ),
			'at'              => array( '@SUM(A1)', "'@SUM(A1)" ),
			'leading space'   => array( '  =1+1', "'  =1+1" ),
			'leading tab'     => array( "\tplain", "'\tplain" ),
			'leading newline' => array( "\nplain", "'\nplain" ),
			'plain'           => array( 'Hello = world', 'Hello = world' ),
			'empty'           => array( '', '' ),
			'integer'         => array( 42, '42' ),
		);
	}

	/**
	 * R57API-03: self-test checks the anonymous /health payload, so it
	 * dispatches as user 0 even with --user, and restores the user after.
	 */
	public function test_self_test_checks_health_as_an_anonymous_caller_r57api03(): void {
		$this->mock_self_test_environment();
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function () {
				$payload = array( 'plugin' => 'ai-site-connector' );
				if ( CliCommandsTest::$user_id > 0 ) {
					$payload['user']       = array( 'id' => CliCommandsTest::$user_id );
					$payload['wp_version'] = '6.9';
				}
				return new \WP_REST_Response( $payload );
			}
		);

		self::run_cli( 'self_test', array(), array( 'format' => 'json' ) );
		$checks = array_column( Cli_Double::last_json()['checks'], null, 'name' );
		$this->assertTrue( $checks['health_endpoint']['ok'], $checks['health_endpoint']['detail'] );
		$this->assertSame( 1, self::$user_id, 'the --user context is restored' );
	}

	public function test_self_test_restores_the_user_when_the_health_dispatch_throws_r57api03(): void {
		$this->mock_self_test_environment();
		$seen = null;
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function () use ( &$seen ) {
				$seen = CliCommandsTest::$user_id;
				throw new \LogicException( 'dispatch failed' );
			}
		);
		try {
			self::cli()->self_test( array(), array( 'format' => 'json' ) );
			$this->fail( 'the dispatch error was swallowed' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'dispatch failed', $e->getMessage() );
		}
		$this->assertSame( 0, $seen );
		$this->assertSame( 1, self::$user_id );
	}

	private function mock_self_test_environment(): void {
		self::$user_id = 1;
		WP_Mock::userFunction( 'get_role' )->andReturn( null );
		WP_Mock::userFunction( 'wp_set_current_user' )->andReturnUsing(
			static function ( $id ) {
				CliCommandsTest::$user_id = (int) $id;
			}
		);
		$GLOBALS['wpdb'] = new class() {
			public function prepare( $sql ) {
				return $sql;
			}
			public function get_var( $sql ) {
				return 'wp_ai_site_connector_log';
			}
		};
	}

	/**
	 * R58API-06: a mistyped number exits instead of being cast to 0 or 1.
	 *
	 * @dataProvider bad_integer_flags
	 */
	public function test_integer_flags_refuse_anything_but_digits( $method, array $args, $flag, $value ): void {
		$this->assertSame( '--' . $flag . ' must be a whole number.', self::run_cli( $method, $args, array( $flag => $value ) ) );
		$this->assertSame( array(), array_diff( array_column( Service_Calls::$calls, 0 ), array( 'Permissions::require_permission' ) ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$tool_queries );
	}

	public static function bad_integer_flags(): array {
		return array(
			'redirects after_id'      => array( 'redirects', array(), 'after_id', 'abc' ),
			'redirects offset'        => array( 'redirects', array(), 'offset', '1e3' ),
			'redirects limit'         => array( 'redirects', array(), 'limit', '-5' ),
			'terms parent'            => array( 'terms', array( 'category' ), 'parent', 'abc' ),
			'terms parent below -1'   => array( 'terms', array( 'category' ), 'parent', '-2' ),
			'terms offset empty'      => array( 'terms', array( 'category' ), 'offset', '' ),
			'search-replace after-id' => array( 'search_replace', array( 'aaa', 'bbb' ), 'after-id', '12abc' ),
			'recent-changes limit'    => array( 'recent_changes', array(), 'limit', '5.5' ),
			'redirect status-code'    => array( 'redirect_create', array( '/a', '/b' ), 'status-code', '301x' ),
			'audit-log limit'         => array( 'audit_log', array(), 'limit', 'abc' ),
			'audit-log limit empty'   => array( 'audit_log', array(), 'limit', '' ),
			'audit-log offset'        => array( 'audit_log', array(), 'offset', 'abc' ),
			'audit-log offset below'  => array( 'audit_log', array(), 'offset', '-1' ),
			'bare flag'               => array( 'redirects', array(), 'after_id', true ),
		);
	}

	public function test_integer_flags_pass_digits_and_keep_their_defaults(): void {
		Service_Calls::$returns['Taxonomies::list_terms'] = array_fill( 0, 3, new \WP_Error( 'stop', 'stop' ) );
		self::run_cli( 'terms', array( 'category' ), array( 'parent' => '7', 'offset' => 20 ) );
		self::run_cli( 'terms', array( 'category' ), array( 'parent' => '-1' ) );
		self::run_cli( 'terms', array( 'category' ) );
		$calls = array_column( Service_Calls::args_of( 'Taxonomies::list_terms' ), 0 );
		$this->assertSame( array( 7, -1, -1 ), array_column( $calls, 'parent' ) );
		$this->assertSame( array( 20, 0, 0 ), array_column( $calls, 'offset' ) );
		$this->assertSame( array( 100, 100, 100 ), array_column( $calls, 'limit' ) );
	}

	/** R59API-03: a --limit outside the documented 1-200 exits instead of being clamped. */
	public function test_audit_log_refuses_a_limit_out_of_range_r59api03(): void {
		foreach ( array( '0', '201', '1000' ) as $limit ) {
			$this->assertSame( 'limit must be between 1 and 200.', self::run_cli( 'audit_log', array(), array( 'limit' => $limit ) ), $limit );
		}
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$tool_queries );
	}

	public function test_audit_log_passes_whole_numbers_and_keeps_its_defaults_r59api03(): void {
		$this->assertNull( self::run_cli( 'audit_log', array(), array( 'tool' => 'content_update', 'limit' => '200', 'offset' => '50' ) ) );
		$this->assertNull( self::run_cli( 'audit_log', array(), array( 'limit' => '1' ) ) );
		$this->assertNull( self::run_cli( 'audit_log' ) );
		$this->assertSame(
			array(
				array( 'tool' => 'content_update', 'limit' => 200, 'offset' => 50 ),
				array( 'limit' => 1, 'offset' => 0 ),
				array( 'limit' => 50, 'offset' => 0 ),
			),
			\AI_Site_Connector_Audit_Log::$tool_queries
		);
	}

	/** Commands whose services have no double here go through the same helper. */
	public function test_no_command_casts_a_flag_to_int_unchecked(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php' );
		$this->assertStringNotContainsString( '(int) $assoc[', $src );
	}
}
