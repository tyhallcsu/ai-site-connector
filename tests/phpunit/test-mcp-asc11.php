<?php
/**
 * MCP lane asc11: JSON-RPC id validation (R5API-28), audited
 * resources/read failures (R5API-23), deduplicated repeated tool-error
 * audit rows (R5API-21) and unencodable tool output. WordPress-backed
 * behaviour is covered in tests/integration/test-mcp-asc11.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc11Test extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL_AUDIT = 'ASC_Test_Real_Audit_Log_R5API21';

	/** @var mixed Previous $wpdb. */
	private $prev_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'rate-limiter' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$this->prev_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		WP_Mock::tearDown();
	}

	/**
	 * @param mixed $body Body (JSON-encoded unless a string).
	 * @return \WP_REST_Response
	 */
	private function send( $body ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( is_string( $body ) ? $body : json_encode( $body ) );
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	// --- R5API-28: id types ----------------------------------------------

	public function test_null_array_object_float_and_boolean_ids_are_invalid_requests(): void {
		$bodies = array(
			'null'   => '{"jsonrpc":"2.0","id":null,"method":"ping"}',
			'array'  => '{"jsonrpc":"2.0","id":[1],"method":"ping"}',
			'object' => '{"jsonrpc":"2.0","id":{"a":1},"method":"ping"}',
			'empty'  => '{"jsonrpc":"2.0","id":{},"method":"ping"}',
			'float'  => '{"jsonrpc":"2.0","id":1.5,"method":"ping"}',
			'whole'  => '{"jsonrpc":"2.0","id":2.0,"method":"ping"}',
			'bool'   => '{"jsonrpc":"2.0","id":true,"method":"ping"}',
		);
		foreach ( $bodies as $label => $body ) {
			$res  = $this->send( $body );
			$data = $res->get_data();
			$this->assertSame( 200, $res->get_status(), $label );
			$this->assertArrayNotHasKey( 'result', $data, $label );
			$this->assertSame( -32600, $data['error']['code'], $label );
			$this->assertNull( $data['id'], $label );
		}
	}

	public function test_invalid_id_is_never_echoed_even_on_other_errors(): void {
		$data = $this->send( '{"jsonrpc":"1.0","id":{"x":1},"method":"ping"}' )->get_data();
		$this->assertSame( -32600, $data['error']['code'] );
		$this->assertNull( $data['id'] );
	}

	public function test_string_and_integer_ids_and_notifications_still_work(): void {
		foreach ( array( 0, 7, -3, '', 'abc' ) as $id ) {
			$data = $this->send( array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => 'ping' ) )->get_data();
			$this->assertArrayHasKey( 'result', $data, var_export( $id, true ) );
			$this->assertSame( $id, $data['id'] );
		}
		$note = $this->send( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
		$this->assertSame( 202, $note->get_status() );
		$this->assertNull( $note->get_data() );
	}

	public function test_client_error_response_with_null_id_is_accepted(): void {
		$res = $this->send( '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}' );
		$this->assertSame( 202, $res->get_status() );
		$bad = $this->send( '{"jsonrpc":"2.0","id":[1],"result":{}}' )->get_data();
		$this->assertSame( -32600, $bad['error']['code'] );
		$this->assertNull( $bad['id'] );
	}

	public function test_invalid_ids_are_rejected_inside_batches(): void {
		$data = $this->send( '[{"jsonrpc":"2.0","id":null,"method":"ping"},{"jsonrpc":"2.0","id":1.5,"method":"ping"},{"jsonrpc":"2.0","id":{"a":1},"method":"initialize"},{"jsonrpc":"2.0","method":"notifications/initialized"},{"jsonrpc":"2.0","id":4,"method":"ping"}]' )->get_data();
		$this->assertCount( 4, $data );
		foreach ( array( 0, 1, 2 ) as $i ) {
			$this->assertSame( -32600, $data[ $i ]['error']['code'], (string) $i );
			$this->assertNull( $data[ $i ]['id'], (string) $i );
		}
		$this->assertSame( 4, $data[3]['id'] );
		$this->assertArrayHasKey( 'result', $data[3] );
	}

	// --- R5API-23: resources/read failures --------------------------------

	/**
	 * Read resources while the backing REST route fails.
	 *
	 * @param array $reads List of array( uri, HTTP status, error code ).
	 * @return array[] JSON-RPC replies.
	 */
	private function read_failing( array $reads ): array {
		$queue = $reads;
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function () use ( &$queue ) {
				$next = array_shift( $queue );
				return new \WP_REST_Response(
					array(
						'code'    => $next[2],
						'message' => 'Synthetic failure',
						'data'    => array( 'status' => $next[1] ),
					),
					$next[1]
				);
			}
		);
		$out = array();
		foreach ( $reads as $read ) {
			$out[] = $this->send( array( 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'resources/read', 'params' => array( 'uri' => $read[0] ) ) )->get_data();
		}
		return $out;
	}

	public function test_denied_resource_read_is_audited(): void {
		$data = $this->read_failing( array( array( 'wp://post/42', 403, 'rest_forbidden' ) ) )[0];
		// R17API-03: a refusal is not a JSON-RPC internal error.
		$this->assertSame( -32001, $data['error']['code'] );
		$rows = \AI_Site_Connector_Audit_Log::$recorded;
		$this->assertCount( 1, $rows );
		$this->assertSame( 'mcp_resource_denied', $rows[0][0] );
		$this->assertSame( \AI_Site_Connector_Audit_Log::STATUS_DENIED, $rows[0][1]['status'] );
		$this->assertSame( 'wp://post/42', $rows[0][1]['meta']['uri'] );
		$this->assertSame( 'rest_forbidden', $rows[0][1]['meta']['code'] );
		$this->assertSame( 403, $rows[0][1]['meta']['http'] );
		$this->assertSame( 42, $rows[0][1]['meta']['requested_id'] );
		$this->assertArrayNotHasKey( 'target_id', $rows[0][1] );
	}

	public function test_failed_and_missing_resource_reads_are_audited_as_errors(): void {
		$data = $this->read_failing(
			array(
				array( 'wp://site/manifest', 500, 'db_error' ),
				array( 'wp://post/987654321', 404, 'asc_post_not_found' ),
			)
		);
		$this->assertSame( -32603, $data[0]['error']['code'] );
		$this->assertSame( -32002, $data[1]['error']['code'] );
		$rows = \AI_Site_Connector_Audit_Log::$recorded;
		$this->assertSame( array( 'mcp_resource_error', 'mcp_resource_error' ), array_column( $rows, 0 ) );
		foreach ( $rows as $row ) {
			$this->assertSame( \AI_Site_Connector_Audit_Log::STATUS_FAILURE, $row[1]['status'] );
		}
		$this->assertSame( 0, $rows[0][1]['meta']['requested_id'] );
		$this->assertSame( 404, $rows[1][1]['meta']['http'] );
	}

	// --- tool_result: unencodable output ----------------------------------

	public function test_unencodable_tool_result_is_an_error_not_an_empty_text_block(): void {
		$res = \AI_Site_Connector_MCP_Server::tool_result( array( 'value' => INF ) );
		$this->assertTrue( $res['isError'] );
		$this->assertSame( 'ai_site_connector_result_not_encodable', $res['structuredContent']['code'] );
		$this->assertNotSame( '', $res['content'][0]['text'] );
		$this->assertSame( 500, json_decode( $res['content'][0]['text'], true )['status'] );
		$this->assertNotFalse( json_encode( $res ), 'the error result itself encodes' );

		$paged = \AI_Site_Connector_MCP_Server::tool_result( new \AI_Site_Connector_MCP_Paged_Result( array( array( 'n' => NAN ) ), array( 'total' => 1 ) ) );
		$this->assertTrue( $paged['isError'] );
		$this->assertStringContainsString( 'Inf and NaN', $paged['structuredContent']['reason'], 'item encoding error kept' );
		$this->assertNotFalse( json_encode( $paged ) );
	}

	public function test_unencodable_tool_call_is_audited_as_an_error_not_a_success(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'rest_do_request' )->andReturn( new \WP_REST_Response( array( 'value' => INF ), 200 ) );
		$data = $this->send( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => array( 'name' => 'wp_health', 'arguments' => (object) array() ) ) )->get_data();
		$this->assertTrue( $data['result']['isError'] );
		$this->assertSame( array( 'mcp_tool_error' ), array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ) );
	}

	// --- R5API-21: repeated tool errors -----------------------------------

	/**
	 * Load includes/class-audit-log.php under another class name, so the
	 * real record() runs beside the bootstrap stub.
	 */
	private static function load_real_audit_log(): void {
		if ( class_exists( self::REAL_AUDIT, false ) ) {
			return;
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL_AUDIT . ' ', $src, $count );
		self::assertSame( 1, $count, 'class declaration not found' );
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	/**
	 * Real record() against an in-memory $wpdb that counts inserted rows;
	 * the rate limiter's counters live in the same fake.
	 *
	 * @param int $dedupe_seconds Filtered dedupe window.
	 * @return object Fake $wpdb with ->inserted rows.
	 */
	private function real_audit_log( $dedupe_seconds = 60 ) {
		// Counters live in fixed one-minute buckets: keep a test's records
		// inside one of them.
		$left = 60 - ( time() % 60 );
		if ( $left < 3 ) {
			sleep( $left + 1 );
		}
		self::load_real_audit_log();
		require_once __DIR__ . '/fixtures/class-rate-limit-fake-wpdb.php';
		$GLOBALS['wpdb'] = new class() extends Rate_Limit_Fake_WPDB {
			public $prefix    = 'wp_';
			public $insert_id = 0;
			public $inserted  = array();
			public function insert( $table, $row ) {
				$this->inserted[] = $row;
				$this->insert_id  = count( $this->inserted );
				return 1;
			}
		};
		WP_Mock::userFunction( 'wp_using_ext_object_cache' )->andReturn( false );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'current_time' )->andReturn( '2026-01-01 00:00:00' );
		WP_Mock::userFunction( 'wp_kses_post' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::onFilter( 'ai_site_connector_audit_denial_limits' )
			->with(
				array(
					'dedupe_seconds'       => 60,
					'per_actor_per_minute' => 30,
				)
			)
			->reply(
				array(
					'dedupe_seconds'       => $dedupe_seconds,
					'per_actor_per_minute' => 30,
				)
			);
		return $GLOBALS['wpdb'];
	}

	/**
	 * The row audit_tool_error() writes for a repeated bad-arguments call.
	 *
	 * @param string $tool Tool name.
	 * @param string $code Error code.
	 * @return array
	 */
	private static function tool_error_args( $tool, $code ): array {
		return array(
			'message' => sprintf( 'MCP tool %1$s returned an error: %2$s (%3$d).', $tool, $code, 400 ),
			'summary' => 'Invalid arguments: id must be an integer',
			'tool'    => $tool,
			'status'  => 'failure',
			'meta'    => array(
				'code'         => $code,
				'http'         => 400,
				'arguments'    => array( 'id' ),
				'requested_id' => 0,
			),
		);
	}

	public function test_identical_repeated_tool_errors_are_recorded_once(): void {
		$wpdb = $this->real_audit_log();
		$real = self::REAL_AUDIT;
		for ( $i = 0; $i < 5; $i++ ) {
			$real::record( 'mcp_tool_error', self::tool_error_args( 'wp_get_post', 'asc_invalid_arguments' ) );
		}
		$this->assertCount( 1, $wpdb->inserted, 'the first occurrence is kept, repeats are dropped' );

		// A different tool or a different code is a new failure.
		$real::record( 'mcp_tool_error', self::tool_error_args( 'wp_list_posts', 'asc_invalid_arguments' ) );
		$real::record( 'mcp_tool_error', self::tool_error_args( 'wp_get_post', 'asc_invalid_param' ) );
		$real::record( 'mcp_resource_error', self::tool_error_args( 'wp_get_post', 'asc_invalid_arguments' ) );
		$this->assertCount( 4, $wpdb->inserted );
		$this->assertSame( array( 'mcp_tool_error', 'mcp_tool_error', 'mcp_tool_error', 'mcp_resource_error' ), array_column( $wpdb->inserted, 'action' ) );
	}

	public function test_other_failures_and_successes_are_never_deduplicated(): void {
		$wpdb = $this->real_audit_log();
		$real = self::REAL_AUDIT;
		$args = self::tool_error_args( 'wp_get_post', 'asc_invalid_arguments' );
		$real::record( 'update_failed', $args );
		$real::record( 'update_failed', $args );
		$args['status'] = 'success';
		$real::record( 'mcp_tool_error', $args );
		$real::record( 'mcp_tool_error', $args );
		$this->assertCount( 4, $wpdb->inserted );
	}

	public function test_dedupe_window_zero_keeps_every_tool_error(): void {
		$wpdb = $this->real_audit_log( 0 );
		$real = self::REAL_AUDIT;
		for ( $i = 0; $i < 3; $i++ ) {
			$real::record( 'mcp_tool_error', self::tool_error_args( 'wp_get_post', 'asc_invalid_arguments' ) );
		}
		$this->assertCount( 3, $wpdb->inserted );
	}
}
