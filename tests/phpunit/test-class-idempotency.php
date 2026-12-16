<?php
/**
 * Idempotency keys for write tools (FEAT-23): replay, key reuse, in-flight
 * retries and failures. WordPress storage and the MySQL named lock are faked.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Minimal $wpdb: GET_LOCK answers $lock, RELEASE_LOCK is recorded.
 */
class Idempotency_Fake_WPDB {
	public $prefix   = 'wp_';
	public $lock     = '1';
	public $released = 0;
	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args );
	}
	public function get_var( $sql ) {
		if ( 0 === strpos( $sql, 'SELECT RELEASE_LOCK' ) ) {
			++$this->released;
			return '1';
		}
		return $this->lock;
	}
}

class IdempotencyTest extends TestCase {

	/** @var array Fake transient store. */
	private $store = array();

	/** @var array Envelopes passed to the replay callable. */
	private $replays = array();

	/** @var mixed Previous $wpdb. */
	private $prev_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-idempotency.php';
		$this->store     = array();
		$this->replays   = array();
		$this->prev_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wpdb'] = new Idempotency_Fake_WPDB();
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			function ( $name ) {
				return isset( $this->store[ $name ] ) ? $this->store[ $name ] : false;
			}
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		WP_Mock::tearDown();
	}

	private function counter( &$calls, $result = null ) {
		return function () use ( &$calls, $result ) {
			++$calls;
			return null === $result ? array( 'id' => 100 + $calls ) : $result;
		};
	}

	/**
	 * Replay callable that records the envelope it was given.
	 */
	private function replayer( $answer = null ) {
		return function ( array $envelope ) use ( $answer ) {
			$this->replays[] = $envelope;
			return null === $answer ? array( 'refetched' => $envelope['id'] ) : $answer;
		};
	}

	public function test_same_key_and_arguments_replay_the_first_result(): void {
		$calls = 0;
		$first = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-1', array( 'title' => 'A', 'content' => 'B' ), $this->counter( $calls ), $this->replayer() );
		$this->assertFalse( \AI_Site_Connector_Idempotency::last_replayed() );
		$this->assertSame( array( 'id' => 101 ), $first );
		$this->assertSame( array(), $this->replays, 'the first run is not a replay' );
		// Argument order does not matter.
		$again = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-1', array( 'content' => 'B', 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( 1, $calls, 'the write ran twice' );
		// The replay re-reads the object from its id (R5SEC-17).
		$this->assertSame( array( 'refetched' => 101 ), $again );
		$this->assertSame( array( array( 'id' => 101, 'status' => '', 'type' => '', 'code' => 200 ) ), $this->replays );
		$this->assertTrue( \AI_Site_Connector_Idempotency::last_replayed() );
		$this->assertSame( 1, $GLOBALS['wpdb']->released, 'lock not released' );
	}

	public function test_no_key_always_runs(): void {
		$calls = 0;
		\AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', '', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		\AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', '', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( 2, $calls );
		$this->assertSame( array(), $this->store );
	}

	public function test_reused_key_with_other_arguments_is_refused(): void {
		$calls = 0;
		\AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-2', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$res = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-2', array( 'title' => 'Other' ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( 1, $calls );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_idempotency_key_reused', $res->code );
		$this->assertSame( 422, $res->data['status'] );
	}

	public function test_keys_are_scoped_to_the_operation(): void {
		$calls = 0;
		\AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-3', array( 'x' => 1 ), $this->counter( $calls ), $this->replayer() );
		\AI_Site_Connector_Idempotency::run( 'rest:media_sideload', 'key-3', array( 'x' => 1 ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( 2, $calls );
	}

	public function test_retry_while_the_first_run_is_in_flight_gets_409(): void {
		$GLOBALS['wpdb']->lock = '0';
		$calls                 = 0;
		$res                   = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-4', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( 0, $calls, 'the write ran while another run held the key' );
		$this->assertSame( 'asc_idempotency_in_progress', $res->code );
		$this->assertSame( 409, $res->data['status'] );
		$this->assertSame( 0, $GLOBALS['wpdb']->released, 'released a lock it did not hold' );
	}

	public function test_failures_are_not_stored_and_release_the_lock(): void {
		$calls = 0;
		$error = new \WP_Error( 'rest_download_failed', 'Bad gateway', array( 'status' => 502 ) );
		$this->assertSame( $error, \AI_Site_Connector_Idempotency::run( 'rest:media_sideload', 'key-5', array( 'url' => 'x' ), $this->counter( $calls, $error ), $this->replayer() ) );
		$this->assertSame( array(), $this->store );
		try {
			\AI_Site_Connector_Idempotency::run(
				'rest:media_sideload',
				'key-5',
				array( 'url' => 'x' ),
				function () {
					throw new \RuntimeException( 'boom' );
				},
				$this->replayer()
			);
			$this->fail( 'exception swallowed' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertSame( 2, $GLOBALS['wpdb']->released, 'lock leaked after a failure' );
		// The retry runs again and succeeds.
		$ok = \AI_Site_Connector_Idempotency::run( 'rest:media_sideload', 'key-5', array( 'url' => 'x' ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( array( 'id' => 102 ), $ok );
		$this->assertSame( array(), $this->replays );
	}

	public function test_invalid_keys_are_refused_before_running(): void {
		$calls = 0;
		foreach ( array( 'has space', str_repeat( 'k', 256 ), "tab\tkey", 'ü' ) as $key ) {
			$res = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', $key, array(), $this->counter( $calls ), $this->replayer() );
			$this->assertSame( 'asc_invalid_idempotency_key', $res->code, var_export( $key, true ) );
			$this->assertSame( 400, $res->data['status'] );
		}
		$this->assertSame( 0, $calls );
		$this->assertTrue( \AI_Site_Connector_Idempotency::validate_key( '3f2b1c9e-7d4a-4e5f-9a8b-0c1d2e3f4a5b' ) );
	}
	/**
	 * R5SEC-17: the stored option holds the envelope only, never the
	 * created post's title, content or other fields.
	 */
	public function test_stored_entry_holds_no_raw_content(): void {
		$result = array(
			'id'      => 55,
			'status'  => 'draft',
			'type'    => 'post',
			'title'   => array( 'raw' => 'TEST_FAKE_SECRET_TITLE' ),
			'content' => array( 'raw' => 'TEST_FAKE_SECRET_DRAFT_BODY' ),
			'link'    => 'https://example.test/?p=55',
		);
		\AI_Site_Connector_Idempotency::run(
			'mcp:wp_create_post',
			'key-raw',
			array( 'title' => 'TEST_FAKE_SECRET_TITLE' ),
			function () use ( $result ) {
				return $result;
			},
			$this->replayer()
		);
		$this->assertCount( 1, $this->store );
		$entry = reset( $this->store );
		$this->assertSame( array( 'fingerprint', 'envelope' ), array_keys( $entry ) );
		$this->assertSame( array( 'id' => 55, 'status' => 'draft', 'type' => 'post', 'code' => 200 ), $entry['envelope'] );
		$blob = serialize( $this->store );
		$this->assertStringNotContainsString( 'TEST_FAKE_SECRET_DRAFT_BODY', $blob );
		$this->assertStringNotContainsString( 'TEST_FAKE_SECRET_TITLE', $blob );
		$this->assertStringNotContainsString( 'example.test', $blob );
	}

	/**
	 * R5SEC-17: a caller who lost access to the object gets the replay
	 * callable's 403, not the stored result.
	 */
	public function test_replay_after_access_loss_returns_the_replay_error(): void {
		$calls = 0;
		\AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-lost', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$forbidden = \AI_Site_Connector_Idempotency::replay_forbidden();
		$res       = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-lost', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer( $forbidden ) );
		$this->assertSame( 1, $calls );
		$this->assertSame( $forbidden, $res );
		$this->assertSame( 'asc_idempotency_replay_forbidden', $res->code );
		$this->assertSame( 403, $res->data['status'] );
	}

	/**
	 * Entries written by 0.20.0 hold the full result: the replay still only
	 * sees its envelope and never returns the stored copy.
	 */
	public function test_legacy_entry_with_full_result_is_replayed_by_id(): void {
		$calls = 0;
		\AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-old', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$name                 = key( $this->store );
		$this->store[ $name ] = array(
			'fingerprint' => $this->store[ $name ]['fingerprint'],
			'result'      => array(
				'id'      => 77,
				'status'  => 'draft',
				'content' => array( 'raw' => 'TEST_FAKE_STALE_BODY' ),
			),
		);
		$res = \AI_Site_Connector_Idempotency::run( 'mcp:wp_create_post', 'key-old', array( 'title' => 'A' ), $this->counter( $calls ), $this->replayer() );
		$this->assertSame( 1, $calls );
		$this->assertSame( array( 'refetched' => 77 ), $res );
		$this->assertSame( array( array( 'id' => 77, 'status' => 'draft', 'type' => '', 'code' => 200 ) ), $this->replays );
	}

	public function test_envelope_reads_response_objects_and_drops_non_slug_values(): void {
		$env = \AI_Site_Connector_Idempotency::envelope( new \WP_REST_Response( array( 'attachment_id' => '9', 'status' => 'Not A Slug', 'type' => 'attachment' ), 201 ) );
		$this->assertSame( array( 'id' => 9, 'status' => '', 'type' => 'attachment', 'code' => 201 ), $env );
		$this->assertSame( array( 'id' => 0, 'status' => '', 'type' => '', 'code' => 200 ), \AI_Site_Connector_Idempotency::envelope( 'text' ) );
	}
}
