<?php
/**
 * R32API-01: the WP-CLI read and diagnostic commands apply the same tool
 * permission gate (kill switch, read-only mode, WordPress capability,
 * Permissions toggle, ai_site_connector_can_execute_tool filter) as
 * their REST routes, and the admin-only ones need an administrator, so
 * WP-CLI is not a way around a tool switched off for REST and MCP.
 * tests/phpunit/test-cli-catalog-parity-r32api.php checks the same
 * against the real tools catalog.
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
class CliToolGatesTest extends TestCase {

	/** @var string[] Capabilities of the current CLI user. */
	public static $caps = array( 'manage_options', 'upload_files', 'edit_posts' );

	/** @var int Current CLI user id (0 = no --user). */
	public static $user_id = 1;

	protected function setUp(): void {
		WP_Mock::setUp();
		$aliases = array(
			Cli_Double::class                 => 'WP_CLI',
			Permissions_Double::class         => 'AI_Site_Connector_Permissions',
			Diagnostics_Double::class         => 'AI_Site_Connector_Diagnostics',
			Content_Update_Double::class      => 'AI_Site_Connector_Content_Update',
			Taxonomies_Double::class          => 'AI_Site_Connector_Taxonomies',
			Url_Resolver_Double::class        => 'AI_Site_Connector_URL_Resolver',
		);
		foreach ( $aliases as $double => $name ) {
			class_alias( $double, $name );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturnUsing(
			static function () {
				return CliToolGatesTest::$user_id;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) {
				return in_array( $cap, CliToolGatesTest::$caps, true );
			}
		);
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** Run a command and return the exit message, or null when it did not exit. */
	private static function run_cli( $method, array $args = array(), array $assoc = array() ) {
		try {
			( new \AI_Site_Connector_CLI() )->$method( $args, $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	private static function denied( $reason ) {
		return new \WP_Error( 'rest_forbidden_tool', 'Denied for test.', array( 'status' => 403, 'reason' => $reason ) );
	}

	/** Service calls other than the permission gate. */
	private static function service_calls() {
		return array_values( array_diff( array_column( Service_Calls::$calls, 0 ), array( 'Permissions::require_permission' ) ) );
	}

	/**
	 * Command => array( positional args, tool permission its REST route checks ).
	 * The services behind them are not loaded here: reaching one fails.
	 */
	public static function gated_commands(): array {
		return array(
			'mcp-self-test'     => array( 'mcp_self_test', array(), 'view_diagnostics' ),
			'routes'            => array( 'routes', array(), 'view_diagnostics' ),
			'page-builder'      => array( 'page_builder', array(), 'view_diagnostics' ),
			'redirects'         => array( 'redirects', array(), 'view_diagnostics' ),
			'audit-log'         => array( 'audit_log', array(), 'view_diagnostics' ),
			'taxonomies'        => array( 'taxonomies', array(), 'read_content' ),
			'terms'             => array( 'terms', array( 'category' ), 'read_content' ),
			'resolve-url'       => array( 'resolve_url', array( '/about/' ), 'read_content' ),
			'list-snapshots'    => array( 'list_snapshots', array( '42' ), 'read_content' ),
			'content-inventory' => array( 'content_inventory', array(), 'export_manifest' ),
			'media-audit'       => array( 'media_audit', array(), 'export_manifest' ),
			'media-duplicates'  => array( 'media_duplicates', array(), 'export_manifest' ),
			'broken-links'      => array( 'broken_links', array(), 'export_manifest' ),
			'export (manifest)' => array( 'export', array(), 'export_manifest' ),
			'export (diag)'     => array( 'export', array(), 'view_diagnostics' ),
		);
	}

	/**
	 * A tool switched off (or the kill switch, or the filter) refuses the
	 * command with the tool and reason, before the service runs.
	 *
	 * @dataProvider gated_commands
	 */
	public function test_command_is_refused_when_its_tool_is_denied( $method, array $args, $tool ): void {
		Permissions_Double::$deny[ $tool ] = self::denied( 'connector_disabled' );
		$message                           = (string) self::run_cli( $method, $args );
		$this->assertStringContainsString( 'tool: ' . $tool, $message );
		$this->assertStringContainsString( 'reason: connector_disabled', $message );
		$this->assertContains( array( 'Permissions::require_permission', array( $tool ) ), Service_Calls::$calls );
		$this->assertSame( array(), self::service_calls() );
	}

	/**
	 * --format=json refusals are the REST/MCP error document on stderr.
	 *
	 * @dataProvider gated_commands
	 */
	public function test_json_refusal_is_the_error_document( $method, array $args, $tool ): void {
		$stream                               = fopen( 'php://memory', 'w+' );
		\AI_Site_Connector_CLI::$error_stream = $stream;
		Permissions_Double::$deny[ $tool ]    = self::denied( 'whitelist_off' );
		$this->assertSame( 'halt', self::run_cli( $method, $args, array( 'format' => 'json' ) ) );
		rewind( $stream );
		$doc = json_decode( (string) stream_get_contents( $stream ), true );
		$this->assertSame( 'rest_forbidden_tool', $doc['code'] );
		$this->assertSame( 'whitelist_off', $doc['data']['reason'] );
		$this->assertSame( array(), self::service_calls() );
	}

	/**
	 * The diagnostics routes are admin-only on REST (auth_admin), and so
	 * is the export bundle; audit-log with no --user at all is refused too.
	 *
	 * @dataProvider admin_only_commands
	 */
	public function test_admin_only_commands_need_an_administrator( $method ): void {
		self::$caps = array( 'edit_posts', 'upload_files' );
		$this->assertStringContainsString( 'administrator', (string) self::run_cli( $method ) );
		self::$caps    = array();
		self::$user_id = 0;
		$this->assertStringContainsString( 'administrator', (string) self::run_cli( $method ) );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public static function admin_only_commands(): array {
		return array(
			'mcp-self-test' => array( 'mcp_self_test' ),
			'routes'        => array( 'routes' ),
			'page-builder'  => array( 'page_builder' ),
			'redirects'     => array( 'redirects' ),
			'audit-log'     => array( 'audit_log' ),
			'export'        => array( 'export' ),
		);
	}

	/** REST /media/audit and /media/duplicates also need upload_files (auth_upload). */
	public function test_media_scans_need_upload_files(): void {
		self::$caps = array( 'edit_posts' );
		foreach ( array( 'media_audit', 'media_duplicates' ) as $method ) {
			$this->assertStringContainsString( 'upload_files', (string) self::run_cli( $method ), $method );
		}
		$this->assertSame( array(), Service_Calls::$calls );
	}

	/** --format=json gets the upload_files refusal as an error document too. */
	public function test_media_upload_files_refusal_is_json_with_format_json(): void {
		$stream                               = fopen( 'php://memory', 'w+' );
		\AI_Site_Connector_CLI::$error_stream = $stream;
		self::$caps                           = array( 'edit_posts' );
		$this->assertSame( 'halt', self::run_cli( 'media_audit', array(), array( 'format' => 'json' ) ) );
		rewind( $stream );
		$doc = json_decode( (string) stream_get_contents( $stream ), true );
		$this->assertSame( 'rest_forbidden', $doc['code'] );
		$this->assertStringContainsString( 'upload_files', $doc['message'] );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	/**
	 * R33API-01: REST POST /media/metadata (and MCP wp_update_media_metadata)
	 * need upload_files, so update-media refuses a --user without it before
	 * it reads --items-file or reaches the media service, for the dry run
	 * (which shows the current metadata) and for --apply alike.
	 */
	public function test_update_media_needs_upload_files(): void {
		self::$caps = array( 'edit_posts' );
		$this->assertStringContainsString( 'upload_files', (string) self::run_cli( 'update_media', array( '7' ), array( 'alt' => 'New alt' ) ) );
		$this->assertStringContainsString( 'upload_files', (string) self::run_cli( 'update_media', array( '7' ), array( 'alt' => 'New alt', 'apply' => true ) ) );
		$this->assertStringContainsString( 'upload_files', (string) self::run_cli( 'update_media', array(), array( 'items-file' => '/nonexistent/asc-test-items.json', 'apply' => true ) ) );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	/** R33API-01: --format=json gets the update-media refusal as a 403 rest_forbidden document. */
	public function test_update_media_refusal_is_json_with_format_json(): void {
		$stream                               = fopen( 'php://memory', 'w+' );
		\AI_Site_Connector_CLI::$error_stream = $stream;
		self::$caps                           = array( 'edit_posts' );
		$this->assertSame( 'halt', self::run_cli( 'update_media', array( '7' ), array( 'alt' => 'New alt', 'format' => 'json' ) ) );
		rewind( $stream );
		$doc = json_decode( (string) stream_get_contents( $stream ), true );
		$this->assertSame( 'rest_forbidden', $doc['code'] );
		$this->assertSame( 403, $doc['data']['status'] );
		$this->assertStringContainsString( 'upload_files', $doc['message'] );
	}

	/** Allowed: the service runs after one gate check for the route's tool. */
	public function test_allowed_diagnostics_reach_the_service(): void {
		Service_Calls::$returns['Diagnostics::redirects'] = array(
			array(
				'plugin_detected' => 'none',
				'total'           => 0,
				'redirects'       => array(),
				'next_offset'     => null,
				'next_after_id'   => null,
			),
		);
		$this->assertNull( self::run_cli( 'redirects', array(), array( 'format' => 'json' ) ) );
		$this->assertSame(
			array(
				array( 'Permissions::require_permission', array( 'view_diagnostics' ) ),
				'Diagnostics::redirects',
			),
			array( Service_Calls::$calls[0], Service_Calls::$calls[1][0] )
		);
		Service_Calls::$calls                       = array();
		Service_Calls::$returns['URL_Resolver::resolve'] = array( array( 'found' => true, 'id' => 7 ) );
		$this->assertNull( self::run_cli( 'resolve_url', array( '/about/' ), array( 'format' => 'json' ) ) );
		$this->assertSame( array( 'Permissions::require_permission', array( 'read_content' ) ), Service_Calls::$calls[0] );
		$this->assertSame( array( 'URL_Resolver::resolve', array( '/about/' ) ), Service_Calls::$calls[1] );
	}
}
