<?php
/**
 * R5API-12: with --format=json, WP-CLI service errors are one JSON
 * document on stderr ({code, canonical_code, message, data}) and exit 1,
 * so scripts can branch on them like REST and MCP clients. Without
 * --format=json the plain-text WP_CLI::error() message is unchanged.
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
class CliJsonErrorsTest extends TestCase {

	/** @var resource */
	private $stream;

	protected function setUp(): void {
		WP_Mock::setUp();
		$aliases = array(
			Cli_Double::class            => 'WP_CLI',
			Permissions_Double::class    => 'AI_Site_Connector_Permissions',
			Cache_Double::class          => 'AI_Site_Connector_Cache',
			Content_Update_Double::class => 'AI_Site_Connector_Content_Update',
			Taxonomies_Double::class     => 'AI_Site_Connector_Taxonomies',
			Url_Resolver_Double::class   => 'AI_Site_Connector_URL_Resolver',
		);
		foreach ( $aliases as $double => $name ) {
			class_alias( $double, $name );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		$this->stream                          = fopen( 'php://memory', 'w+' );
		\AI_Site_Connector_CLI::$error_stream = $this->stream;
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** Run a command; return array( exit message, exit code ). */
	private static function run_cli( $method, array $args = array(), array $assoc = array() ) {
		try {
			( new \AI_Site_Connector_CLI() )->$method( $args, $assoc );
		} catch ( Cli_Exit $exit ) {
			return array( $exit->getMessage(), isset( $exit->exit_code ) ? $exit->exit_code : null );
		}
		return array( null, null );
	}

	private function stderr() {
		rewind( $this->stream );
		return (string) stream_get_contents( $this->stream );
	}

	private static function conflict() {
		return new \WP_Error( 'asc_conflict', 'Post changed since the dry run.', array( 'status' => 409, 'param' => 'expected_modified_gmt' ) );
	}

	public function test_json_format_writes_error_document_to_stderr_and_exits_1(): void {
		Service_Calls::$returns['Taxonomies::list_taxonomies'] = array( self::conflict() );
		list( $message, $code ) = self::run_cli( 'taxonomies', array(), array( 'format' => 'json' ) );
		$this->assertSame( 'halt', $message );
		$this->assertSame( 1, $code );
		$doc = json_decode( trim( $this->stderr() ), true );
		$this->assertSame( 'asc_conflict', $doc['code'] );
		$this->assertSame( 'ai_site_connector_conflict', $doc['canonical_code'] );
		$this->assertSame( 'Post changed since the dry run.', $doc['message'] );
		$this->assertSame( 'expected_modified_gmt', $doc['data']['param'] );
		$this->assertSame( 409, $doc['data']['status'] );
		$this->assertSame( 'ai_site_connector_conflict', $doc['data']['canonical_code'] );
		$this->assertSame( array(), Cli_Double::$lines, 'Nothing on stdout.' );
	}

	public function test_other_formats_keep_the_plain_text_error(): void {
		Service_Calls::$returns['URL_Resolver::resolve'] = array( self::conflict(), self::conflict() );
		$this->assertSame( 'Post changed since the dry run.', self::run_cli( 'resolve_url', array( '/x/' ) )[0] );
		$this->assertSame( 'Post changed since the dry run.', self::run_cli( 'resolve_url', array( '/x/' ), array( 'format' => 'table' ) )[0] );
		$this->assertSame( '', $this->stderr() );
	}

	public function test_content_result_errors_follow_the_output_format(): void {
		Service_Calls::$returns['Content_Update::update'] = array( self::conflict(), self::conflict(), self::conflict() );
		list( , $code ) = self::run_cli( 'update_content', array( '42' ), array( 'title' => 'TEST_FAKE_TITLE', 'format' => 'json' ) );
		$this->assertSame( 1, $code );
		$this->assertSame( 'ai_site_connector_conflict', json_decode( trim( $this->stderr() ), true )['canonical_code'] );
		list( $message ) = self::run_cli( 'update_content', array( '42' ), array( 'title' => 'TEST_FAKE_TITLE', 'format' => 'yaml' ) );
		$this->assertStringStartsWith( 'asc_conflict: Post changed since the dry run.', $message );
		list( $message ) = self::run_cli( 'update_content', array( '42' ), array( 'title' => 'TEST_FAKE_TITLE' ) );
		$this->assertStringStartsWith( 'asc_conflict: Post changed since the dry run.', $message, 'Default json output keeps the plain-text error.' );
		$this->assertSame( 1, substr_count( $this->stderr(), "\n" ) );
	}

	public function test_tool_gate_refusal_is_json_with_the_reason(): void {
		Permissions_Double::$deny['purge_cache'] = new \WP_Error( 'rest_forbidden_tool', 'Denied for test.', array( 'status' => 403, 'reason' => 'whitelist_off' ) );
		list( , $code ) = self::run_cli( 'cache_purge', array(), array( 'format' => 'json' ) );
		$this->assertSame( 1, $code );
		$doc = json_decode( trim( $this->stderr() ), true );
		$this->assertSame( 'rest_forbidden_tool', $doc['code'] );
		$this->assertSame( 'whitelist_off', $doc['data']['reason'] );
		$this->assertSame( 'Denied for test.', $doc['message'] );
		$this->assertSame( 'ai_site_connector_forbidden_tool', $doc['canonical_code'] );
	}

	public function test_error_without_data_gets_an_object_with_the_canonical_code(): void {
		Service_Calls::$returns['URL_Resolver::resolve'] = array( new \WP_Error( 'third_party_code', 'Boom.' ) );
		self::run_cli( 'resolve_url', array( '/x/' ), array( 'format' => 'json' ) );
		$doc = json_decode( trim( $this->stderr() ), true );
		$this->assertSame( array( 'canonical_code' => 'third_party_code' ), $doc['data'] );
		$this->assertSame( 'third_party_code', $doc['canonical_code'] );
		$this->assertSame( 'Boom.', $doc['message'] );
	}
}
