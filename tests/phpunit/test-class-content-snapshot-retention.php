<?php
/**
 * Snapshot retention and quota regressions (PERF-06).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ContentSnapshotRetentionTest extends TestCase {

	private $snapshots = array();
	private $deleted_indexes = array();
	private $previous_wpdb;
	private $prepared = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-content-update.php';
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = \Mockery::mock();
		$GLOBALS['wpdb']->options = 'wp_options';
		$GLOBALS['wpdb']->last_error = '';
		$this->prepared = array();
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andReturnUsing(
			function ( ...$args ) {
				$this->prepared[] = $args;
				return $args[0];
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'esc_like' )->andReturnUsing(
			static function ( $value ) { return addcslashes( $value, '_%\\' ); }
		);
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => function ( $key, $default = false ) {
			return $this->snapshots[ $key ] ?? $default;
		} ) );
		WP_Mock::userFunction( 'delete_post_meta', array( 'return' => function ( $post, $key, $id ) {
			$this->deleted_indexes[] = array( $post, $key, $id );
			return true;
		} ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

	private function seed( $number, $state, $days_old = 0 ) {
		$id = gmdate( 'YmdHis', time() - $days_old * DAY_IN_SECONDS ) . '-' . sprintf( '%06d', $number );
		$key = \AI_Site_Connector_Content_Update::OPTION_PREFIX . $id;
		$this->snapshots[ $key ] = array( 'post_id' => $number, 'state' => $state );
		return $key;
	}

	private function allow_cleanup( $deletion_succeeds = true ): void {
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( '1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT RELEASE_LOCK(%s)' )->once()->andReturn( '1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->with( \Mockery::on( static function ( $query ) {
			return false !== strpos( $query, 'SELECT option_name FROM' ) && false === strpos( $query, 'option_value' );
		} ) )->once()->andReturnUsing( function () {
			$names = array_keys( $this->snapshots );
			sort( $names );
			return $names;
		} );
		WP_Mock::userFunction( 'delete_option', array( 'return' => function ( $key ) use ( $deletion_succeeds ) {
			if ( $deletion_succeeds ) {
				unset( $this->snapshots[ $key ] );
			}
			return $deletion_succeeds;
		} ) );
	}

	public function test_expiry_preserves_recovery_snapshots_and_deletes_indexes(): void {
		$expired = $this->seed( 1, 'applied', 31 );
		$pending = $this->seed( 2, 'pending', 31 );
		$failed = $this->seed( 3, 'revert_incomplete', 31 );
		$recent = $this->seed( 4, 'applied' );
		$this->allow_cleanup();
		$this->assertTrue( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertArrayNotHasKey( $expired, $this->snapshots );
		foreach ( array( $pending, $failed, $recent ) as $key ) {
			$this->assertArrayHasKey( $key, $this->snapshots );
		}
		$this->assertSame( array( array( 1, \AI_Site_Connector_Content_Update::INDEX_META, substr( $expired, strlen( \AI_Site_Connector_Content_Update::OPTION_PREFIX ) ) ) ), $this->deleted_indexes );
	}

	public function test_global_quota_evicts_oldest_completed_snapshots(): void {
		$first = $this->seed( 1, 'applied' );
		for ( $i = 2; $i <= 101; ++$i ) {
			$this->seed( $i, 'applied' );
		}
		$this->allow_cleanup();
		$this->assertTrue( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertCount( 100, $this->snapshots );
		$this->assertArrayNotHasKey( $first, $this->snapshots );
	}

	public function test_recovery_backlog_is_preserved_even_when_legacy_storage_exceeds_quota(): void {
		for ( $i = 1; $i <= 101; ++$i ) {
			$this->seed( $i, 'pending', 31 );
		}
		$this->allow_cleanup();
		$this->assertFalse( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertCount( 101, $this->snapshots );
		$this->assertSame( array(), $this->deleted_indexes );
	}

	public function test_delete_failure_does_not_claim_capacity_or_remove_index(): void {
		$this->seed( 1, 'applied', 31 );
		$this->allow_cleanup( false );
		$this->assertFalse( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertCount( 1, $this->snapshots );
		$this->assertSame( array(), $this->deleted_indexes );
	}

	public function test_query_failure_releases_lock_and_fails_closed(): void {
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( '1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT RELEASE_LOCK(%s)' )->once()->andReturn( '1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->once()->andReturnUsing( function () {
			$GLOBALS['wpdb']->last_error = 'TEST_FAKE_DATABASE_FAILURE';
			return array();
		} );
		$this->assertFalse( \AI_Site_Connector_Content_Update::prune_snapshots() );
	}

	public function test_busy_lock_never_prunes_another_requests_snapshots(): void {
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( '0' );
		$GLOBALS['wpdb']->shouldNotReceive( 'get_col' );
		$this->assertFalse( \AI_Site_Connector_Content_Update::prune_snapshots() );
	}

	/**
	 * SEC2-11: GET_LOCK waits instead of failing at once (two agents updating
	 * different posts must not get a spurious 503).
	 */
	public function test_mysql_lock_waits_instead_of_failing_immediately(): void {
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( '0' );
		$this->assertFalse( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertSame( 'SELECT GET_LOCK(%s, %d)', $this->prepared[0][0] );
		$this->assertGreaterThan( 0, $this->prepared[0][2], 'GET_LOCK must wait, not fail at once' );
	}

	/**
	 * SEC2-11: without GET_LOCK (SQLite integration returns NULL) an option
	 * row is the lock, and only this request's row is released.
	 */
	public function test_sqlite_without_get_lock_falls_back_to_option_lock(): void {
		$queries = array();
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'TESTFAKETOKN' ) );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( null );
		$GLOBALS['wpdb']->shouldNotReceive( 'get_var' )->with( 'SELECT RELEASE_LOCK(%s)' );
		$GLOBALS['wpdb']->shouldReceive( 'query' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return 1;
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->once()->andReturn( array() );
		$this->assertTrue( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertCount( 2, $queries );
		$this->assertStringStartsWith( 'INSERT IGNORE INTO wp_options', $queries[0] );
		$this->assertStringStartsWith( 'DELETE FROM wp_options WHERE option_name = %s AND option_value = %s', $queries[1] );
	}

	/** SEC2-11: an abandoned option lock (past its expiry) is taken over. */
	public function test_expired_option_lock_is_taken_over(): void {
		$inserts = 0;
		$deleted = array();
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'TESTFAKETOKN' ) );
		WP_Mock::onFilter( 'ai_site_connector_snapshot_lock_wait' )->with( \AI_Site_Connector_Content_Update::LOCK_WAIT )->reply( 0 );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( null );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT option_value FROM wp_options WHERE option_name = %s' )->once()->andReturn( '1000:TESTFAKEOLD0' );
		$GLOBALS['wpdb']->shouldReceive( 'query' )->andReturnUsing(
			static function ( $query ) use ( &$inserts, &$deleted ) {
				if ( 0 === strpos( $query, 'INSERT IGNORE' ) ) {
					return 1 === ++$inserts ? 0 : 1;
				}
				$deleted[] = $query;
				return 1;
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->once()->andReturn( array() );
		$this->assertTrue( \AI_Site_Connector_Content_Update::prune_snapshots() );
		$this->assertSame( 2, $inserts );
		$this->assertCount( 2, $deleted, 'stale row removed, then own row released' );
	}

	/** SEC2-11: a live option lock held by another request is respected. */
	public function test_live_option_lock_is_respected(): void {
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'TESTFAKETOKN' ) );
		WP_Mock::onFilter( 'ai_site_connector_snapshot_lock_wait' )->with( \AI_Site_Connector_Content_Update::LOCK_WAIT )->reply( 0 );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->once()->andReturn( null );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT option_value FROM wp_options WHERE option_name = %s' )->andReturn( ( time() + 60 ) . ':TESTFAKEOTHR' );
		$GLOBALS['wpdb']->shouldReceive( 'query' )->with( \Mockery::pattern( '/^INSERT IGNORE/' ) )->andReturn( 0 );
		$GLOBALS['wpdb']->shouldNotReceive( 'query' )->with( \Mockery::pattern( '/^DELETE/' ) );
		$GLOBALS['wpdb']->shouldNotReceive( 'get_col' );
		$this->assertFalse( \AI_Site_Connector_Content_Update::prune_snapshots() );
	}

	private function seed_at( $number, $state, $created_gmt ) {
		$key = $this->seed( $number, $state );
		$this->snapshots[ $key ]['created_gmt'] = $created_gmt;
		return $key;
	}

	/**
	 * SEC2-19: revert_incomplete and long-interrupted pending records are
	 * stuck; a fresh pending one belongs to an update still running.
	 */
	public function test_is_stuck_classifies_recovery_records(): void {
		$now = 1900000000;
		$old = gmdate( 'Y-m-d H:i:s', $now - \AI_Site_Connector_Content_Update::PENDING_GRACE - 1 );
		$new = gmdate( 'Y-m-d H:i:s', $now - 10 );
		$this->assertTrue( \AI_Site_Connector_Content_Update::is_stuck( array( 'state' => 'revert_incomplete', 'created_gmt' => $new ), $now ) );
		$this->assertTrue( \AI_Site_Connector_Content_Update::is_stuck( array( 'state' => 'pending', 'created_gmt' => $old ), $now ) );
		$this->assertFalse( \AI_Site_Connector_Content_Update::is_stuck( array( 'state' => 'pending', 'created_gmt' => $new ), $now ) );
		$this->assertFalse( \AI_Site_Connector_Content_Update::is_stuck( array( 'state' => 'applied', 'created_gmt' => $old ), $now ) );
		$this->assertTrue( \AI_Site_Connector_Content_Update::is_stuck( array( 'state' => 'pending' ), $now ) );
	}

	private function expect_name_scan(): void {
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->once()->andReturnUsing( function () {
			$names = array_keys( $this->snapshots );
			sort( $names );
			return $names;
		} );
	}

	public function test_snapshot_usage_counts_slots_and_lists_stuck_records(): void {
		$old = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		for ( $i = 1; $i <= 80; ++$i ) {
			$this->seed_at( $i, 'applied', $old );
		}
		$stuck = $this->seed_at( 81, 'revert_incomplete', $old );
		$this->seed_at( 82, 'pending', gmdate( 'Y-m-d H:i:s' ) );
		$this->expect_name_scan();
		$usage = \AI_Site_Connector_Content_Update::snapshot_usage();
		$this->assertSame( 82, $usage['total'] );
		$this->assertSame( 100, $usage['limit'] );
		$this->assertSame( 82, $usage['percent'] );
		$this->assertCount( 1, $usage['stuck'] );
		$this->assertSame( substr( $stuck, strlen( \AI_Site_Connector_Content_Update::OPTION_PREFIX ) ), $usage['stuck'][0]['snapshot_id'] );
		$this->assertSame( 81, $usage['stuck'][0]['post_id'] );
		$this->assertArrayNotHasKey( 'fields', $usage['stuck'][0] );
	}

	/**
	 * SEC2-19: a stuck record can be discarded to free its quota slot; an
	 * applied snapshot or a fresh pending one cannot.
	 */
	public function test_discard_only_removes_stuck_records(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		$old     = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$stuck   = $this->seed_at( 1, 'revert_incomplete', $old );
		$applied = $this->seed_at( 2, 'applied', $old );
		$running = $this->seed_at( 3, 'pending', gmdate( 'Y-m-d H:i:s' ) );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT GET_LOCK(%s, %d)' )->times( 4 )->andReturn( '1' );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->with( 'SELECT RELEASE_LOCK(%s)' )->times( 4 )->andReturn( '1' );
		WP_Mock::userFunction( 'delete_option', array( 'return' => function ( $key ) {
			unset( $this->snapshots[ $key ] );
			return true;
		} ) );
		$id = static function ( $key ) {
			return substr( $key, strlen( \AI_Site_Connector_Content_Update::OPTION_PREFIX ) );
		};

		$result = \AI_Site_Connector_Content_Update::discard_stuck_snapshot( $id( $stuck ) );
		$this->assertSame( array( 'snapshot_id' => $id( $stuck ), 'post_id' => 1, 'state' => 'revert_incomplete' ), $result );
		$this->assertArrayNotHasKey( $stuck, $this->snapshots );
		$this->assertSame( array( array( 1, \AI_Site_Connector_Content_Update::INDEX_META, $id( $stuck ) ) ), $this->deleted_indexes );

		foreach ( array( $applied, $running ) as $key ) {
			$refused = \AI_Site_Connector_Content_Update::discard_stuck_snapshot( $id( $key ) );
			$this->assertInstanceOf( \WP_Error::class, $refused );
			$this->assertSame( 'asc_snapshot_not_stuck', $refused->get_error_code() );
			$this->assertArrayHasKey( $key, $this->snapshots );
		}
		$this->assertSame( 'asc_snapshot_not_found', \AI_Site_Connector_Content_Update::discard_stuck_snapshot( '../etc' )->get_error_code() );
	}
}

