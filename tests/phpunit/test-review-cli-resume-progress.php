<?php
/**
 * Review proof (PR #189, D1): a resumed CLI duplicate scan whose calls keep
 * hitting the hash time limit while still hashing files must be driven to
 * completion, not aborted after the first call.
 *
 * Reuses the CLI/service doubles defined in test-class-wp-cli-media.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/test-class-wp-cli-media.php';

class ReviewCliResumeProgressTest extends TestCase {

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
	 */
	public function test_resumed_scan_with_progress_under_time_limit_completes(): void {
		$scan_id = '20990101000000-abcdefgh-u1';
		// Slow storage: every hash call hits the 20 s deadline but still hashes
		// files (5 pending at pause -> 3 -> 1 -> done).
		AI_Site_Connector_Test_Media_Service::$results = array(
			array( 'scan_id' => $scan_id, 'phase' => 'hash', 'complete' => false, 'unhashed_count' => 3, 'hashed_files' => 2, 'time_budget_exhausted' => true ),
			array( 'scan_id' => $scan_id, 'phase' => 'hash', 'complete' => false, 'unhashed_count' => 1, 'hashed_files' => 4, 'time_budget_exhausted' => true ),
			array( 'scan_id' => '', 'phase' => 'done', 'complete' => true, 'unhashed_count' => 0, 'hashed_files' => 5, 'time_budget_exhausted' => false ),
		);
		try {
			( new \AI_Site_Connector_CLI() )->media_duplicates( array(), array( 'format' => 'json', 'scan_id' => $scan_id ) );
		} catch ( \RuntimeException $error ) {
			$this->fail( 'Resumed scan aborted after ' . count( AI_Site_Connector_Test_Media_Service::$calls ) . ' call(s) although it was making progress: ' . $error->getMessage() );
		}
		$this->assertCount( 3, AI_Site_Connector_Test_Media_Service::$calls );
		$this->assertTrue( json_decode( AI_Site_Connector_Test_CLI::$output[0], true )['complete'] );
	}
}
