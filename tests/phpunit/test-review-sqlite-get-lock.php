<?php
/**
 * Review proof (PR #201, D1): the SQLite snapshot-lock fallback never runs
 * on the real SQLite Database Integration plugin.
 *
 * That plugin (used by WordPress Playground) does not return NULL for
 * GET_LOCK(): it registers a dummy UDF that returns the string '1=1'
 * (WP_SQLite_PDO_User_Defined_Functions::get_lock(), v3.1.3). The PR only falls
 * back to the option-row lock when GET_LOCK yields NULL, so '1=1' is read
 * as "lock busy" and every real update / rollback on SQLite fails with
 * asc_snapshot_busy. This is the case SEC2-11 and the README say is fixed.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewSqliteGetLockTest extends TestCase {

	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-content-update.php';
		$this->previous_wpdb          = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']              = \Mockery::mock();
		$GLOBALS['wpdb']->options     = 'wp_options';
		$GLOBALS['wpdb']->last_error  = '';
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( ...$args ) {
				return $args[0];
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'esc_like' )->andReturnUsing(
			static function ( $value ) {
				return addcslashes( $value, '_%\\' );
			}
		);
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'TESTFAKETOKN' ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

	public function test_sqlite_integration_dummy_get_lock_falls_back_to_option_lock(): void {
		$queries = array();
		// Exactly what the SQLite Database Integration returns for GET_LOCK / RELEASE_LOCK.
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->andReturn( '1=1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT RELEASE_LOCK(%s)' )->andReturn( '1=1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->andReturn( null );
		$GLOBALS['wpdb']->shouldReceive( 'query' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return 1;
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->andReturn( array() );

		$this->assertTrue(
			\AI_Site_Connector_Content_Update::prune_snapshots(),
			"GET_LOCK returned the SQLite integration's dummy '1=1': the lock is treated as busy, so every real update/rollback on SQLite/Playground fails with asc_snapshot_busy."
		);
	}
}
