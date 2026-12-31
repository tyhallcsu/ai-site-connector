<?php
/**
 * CLI duplicate scans must not retry a timed-out file indefinitely.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

class CliMediaTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( AI_Site_Connector_Test_CLI::class, 'WP_CLI' );
		class_alias( AI_Site_Connector_Test_Media_Service::class, 'AI_Site_Connector_Media_Audit' );
		class_alias( Permissions_Double::class, 'AI_Site_Connector_Permissions' );
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_json_encode', array( 'return' => static function ( $value, $flags ) {
			return json_encode( $value, $flags );
		} ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider stalled_scan_starts
	 */
	public function test_cli_stops_zero_progress_timeouts_and_keeps_resume_state( $resume ): void {
		$scan_id = '20990101000000-abcdefgh-u1';
		AI_Site_Connector_Test_Media_Service::$results = array(
			$this->result( 2, false ),
			$this->result( 2, true ),
			$this->result( 0, false ),
		);
		$assoc = array( 'format' => 'json' );
		if ( $resume ) {
			$assoc['scan_id'] = $scan_id;
			array_shift( AI_Site_Connector_Test_Media_Service::$results );
		}
		try {
			( new \AI_Site_Connector_CLI() )->media_duplicates( array(), $assoc );
			$this->fail( 'CLI retried a timed-out file without progress.' );
		} catch ( \RuntimeException $error ) {
			$this->assertStringContainsString( '--scan_id=' . $scan_id, $error->getMessage() );
			$this->assertCount( $resume ? 1 : 2, AI_Site_Connector_Test_Media_Service::$calls );
			$this->assertSame( array(), AI_Site_Connector_Test_Media_Service::$abandoned );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cli_resumes_scan_and_continues_while_timed_calls_make_progress(): void {
		$scan_id = '20990101000000-abcdefgh-u1';
		AI_Site_Connector_Test_Media_Service::$results = array(
			$this->result( 3, false ),
			$this->result( 1, true ),
			$this->result( 0, false ),
		);
		( new \AI_Site_Connector_CLI() )->media_duplicates( array(), array( 'format' => 'json', 'scan_id' => $scan_id ) );
		$this->assertCount( 3, AI_Site_Connector_Test_Media_Service::$calls );
		$this->assertSame( $scan_id, AI_Site_Connector_Test_Media_Service::$calls[0]['scan_id'] );
		$this->assertTrue( json_decode( AI_Site_Connector_Test_CLI::$output[0], true )['complete'] );
		$this->assertSame( array(), AI_Site_Connector_Test_Media_Service::$abandoned );
	}

	/**
	 * R58API-06: 1MB used to be read as 1 byte, and abc as 0 (check off).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider bad_audit_numbers
	 */
	public function test_media_audit_refuses_numbers_that_are_not_digits( $flag, $value ): void {
		try {
			( new \AI_Site_Connector_CLI() )->media_audit( array(), array( $flag => $value ) );
			$this->fail( 'The audit ran with a mistyped number.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( '--' . $flag . ' must be a whole number.', $error->getMessage() );
		}
		$this->assertSame( array(), AI_Site_Connector_Test_Media_Service::$calls );
	}

	public static function bad_audit_numbers(): array {
		return array(
			'max_bytes 1MB'     => array( 'max_bytes', '1MB' ),
			'max_dimension abc' => array( 'max_dimension', 'abc' ),
			'after_id abc'      => array( 'after_id', 'abc' ),
		);
	}

	public static function stalled_scan_starts(): array {
		return array( 'new scan' => array( false ), 'resumed scan' => array( true ) );
	}

	private function result( $pending, $timeout ): array {
		return array(
			'scan_id' => 0 === $pending ? '' : '20990101000000-abcdefgh-u1',
			'phase' => 0 === $pending ? 'done' : 'hash',
			'complete' => 0 === $pending,
			'unhashed_count' => $pending,
			'time_budget_exhausted' => $timeout,
		);
	}
}

/** CLI stand-in throws instead of exiting the PHPUnit process. */
class AI_Site_Connector_Test_CLI {
	public static $output = array();

	public static function error( $message ) {
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double catches the original CLI error text.
	}

	public static function line( $message ) {
		self::$output[] = $message;
	}
}

/** Deterministic service responses for automatic CLI pagination. */
class AI_Site_Connector_Test_Media_Service {
	const DUP_DEFAULT_SCAN = 5000;
	const DEFAULT_LIMIT    = 100;
	public static $results = array();
	public static $calls = array();
	public static $abandoned = array();

	public static function audit( $args ) {
		self::$calls[] = $args;
		throw new \RuntimeException( 'The audit service was called.' );
	}

	public static function duplicates( $args ) {
		self::$calls[] = $args;
		if ( ! self::$results ) {
			throw new \RuntimeException( 'CLI retried beyond the test responses.' );
		}
		return array_shift( self::$results );
	}

	public static function abandon_scan( $scan_id ) {
		self::$abandoned[] = $scan_id;
	}
}
