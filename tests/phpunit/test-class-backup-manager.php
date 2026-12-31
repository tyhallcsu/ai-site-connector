<?php
/**
 * Backup manager retention and free-space rules (OPS-21).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-backup-manager.php';

class BackupManagerTest extends TestCase {

	private static function entry( $version, $bytes ) {
		return array(
			'version'  => $version,
			'path'     => '/backups/' . $version,
			'modified' => 0,
			'bytes'    => $bytes,
		);
	}

	public function test_retention_keeps_three_backups_by_default_size(): void {
		$entries = array( self::entry( '0.15.0', 1000 ), self::entry( '0.14.0', 1000 ), self::entry( '0.13.0', 1000 ), self::entry( '0.12.0', 1000 ), self::entry( '0.11.0', 1000 ) );
		$this->assertSame(
			array( '/backups/0.12.0', '/backups/0.11.0' ),
			\AI_Site_Connector_Backup_Manager::backups_to_prune( $entries, '0.16.0', 3, 50 * 1048576 )
		);
	}

	public function test_retention_drops_older_backups_once_the_size_cap_is_reached(): void {
		$mb      = 1048576;
		$entries = array( self::entry( '0.15.0', 30 * $mb ), self::entry( '0.14.0', 15 * $mb ), self::entry( '0.13.0', 10 * $mb ), self::entry( '0.12.0', 1 * $mb ) );
		$this->assertSame(
			array( '/backups/0.13.0' ),
			\AI_Site_Connector_Backup_Manager::backups_to_prune( $entries, '0.16.0', 3, 50 * $mb ),
			'a backup that would pass the 50 MB cap was kept, or a small one that fits was dropped'
		);
	}

	public function test_retention_always_keeps_the_newest_and_the_installed_version(): void {
		$mb      = 1048576;
		$entries = array( self::entry( '0.15.0', 80 * $mb ), self::entry( '0.14.0', 5 * $mb ), self::entry( '0.13.0', 5 * $mb ) );
		$this->assertSame(
			array( '/backups/0.14.0' ),
			\AI_Site_Connector_Backup_Manager::backups_to_prune( $entries, '0.13.0', 3, 50 * $mb )
		);
	}

	public function test_backup_needs_room_for_itself_and_the_update(): void {
		$this->assertTrue( \AI_Site_Connector_Backup_Manager::has_room_for_backup( 1000, 3000 ) );
		$this->assertFalse( \AI_Site_Connector_Backup_Manager::has_room_for_backup( 1000, 2999 ) );
		$this->assertFalse( \AI_Site_Connector_Backup_Manager::has_room_for_backup( 1000, 0 ) );
		// disk_free_space() disabled or failing: do not block the backup.
		$this->assertTrue( \AI_Site_Connector_Backup_Manager::has_room_for_backup( 1000, false ) );
	}

	public function test_dir_size_sums_nested_files(): void {
		$dir = sys_get_temp_dir() . '/asc-ut-size-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/includes', 0777, true );
		file_put_contents( $dir . '/a.php', str_repeat( 'x', 10 ) );
		file_put_contents( $dir . '/includes/b.php', str_repeat( 'y', 32 ) );
		try {
			$this->assertSame( 42, \AI_Site_Connector_Backup_Manager::dir_size( $dir ) );
			$this->assertSame( 0, \AI_Site_Connector_Backup_Manager::dir_size( $dir . '/missing' ) );
		} finally {
			unlink( $dir . '/includes/b.php' );
			unlink( $dir . '/a.php' );
			rmdir( $dir . '/includes' );
			rmdir( $dir );
		}
	}
	/**
	 * OPS-22: audit rows and webhooks never carry the absolute server path.
	 */
	public function test_display_path_hides_the_filesystem_layout(): void {
		\WP_Mock::setUp();
		try {
			\WP_Mock::userFunction( 'wp_normalize_path', array( 'return_arg' => 0 ) );
			\WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $p ) { return rtrim( $p, '/\\' ); } ) );
			$content = '/srv/www/TEST_FAKE_HOME/public/wp-content';
			$this->assertSame( 'wp-content/upgrade-backups/ai-site-connector/1.2.3', \AI_Site_Connector_Backup_Manager::display_path( $content . '/upgrade-backups/ai-site-connector/1.2.3', $content . '/' ) );
			$this->assertSame( 'wp-content/plugins/.ai-site-connector-replaced-abc', \AI_Site_Connector_Backup_Manager::display_path( $content . '/plugins/.ai-site-connector-replaced-abc', $content ) );
			$this->assertSame( 'ai-site-connector', \AI_Site_Connector_Backup_Manager::display_path( '/opt/plugins/ai-site-connector', $content ) );
			$this->assertSame( 'wp-content-old', \AI_Site_Connector_Backup_Manager::display_path( $content . '-old', $content ) );
		} finally {
			\WP_Mock::tearDown();
		}
	}

	/**
	 * R15-02: a refused rollback returns the translated message to the
	 * admin but stores English in the audit row (and so in webhooks).
	 */
	public function test_refused_rollback_stores_an_english_audit_message(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/asc-r15-02-no-such-plugins-dir' );
		}
		\WP_Mock::setUp();
		\AI_Site_Connector_Audit_Log::$recorded = array();
		try {
			\WP_Mock::userFunction( '__', array( 'return' => static function ( $s ) { return '[fr] ' . $s; } ) );
			\WP_Mock::userFunction( 'trailingslashit', array( 'return' => static function ( $p ) { return rtrim( $p, '/\\' ) . '/'; } ) );
			\WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $p ) { return rtrim( $p, '/\\' ); } ) );

			// No backup exists for this version, so validate_backup() refuses it.
			$result = \AI_Site_Connector_Backup_Manager::rollback_to( '0.0.0-r15-02-missing' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertStringStartsWith( '[fr] Rollback to v0.0.0-r15-02-missing refused: [fr] The backup directory does not exist.', $result->get_error_message() );
			$rows = array_values( array_filter( \AI_Site_Connector_Audit_Log::$recorded, static function ( $r ) { return 'update_rollback_failed' === $r[0]; } ) );
			$this->assertCount( 1, $rows );
			$this->assertSame( 'Rollback to v0.0.0-r15-02-missing refused (backup_missing). The installed plugin was not changed.', $rows[0][1]['message'] );
		} finally {
			\AI_Site_Connector_Audit_Log::$recorded = array();
			\WP_Mock::tearDown();
		}
	}

	/** @return array<string, array{0: bool, 1: bool, 2: string, 3: string}> */
	public static function rollback_outcomes(): array {
		return array(
			'reactivated'            => array( false, true, 'success', 'tab' ),
			'active despite output'  => array( true, true, 'warning', 'tab' ),
			'inactive after failure' => array( true, false, 'error', 'plugins.php?plugin_status=inactive&s=ai-site-connector' ),
		);
	}

	/**
	 * R59UX-02: an inactive plugin has no Overview tab to land on.
	 *
	 * @dataProvider rollback_outcomes
	 */
	public function test_rollback_outcome_lands_on_a_page_that_exists( bool $failed, bool $active, string $type, string $url ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		\WP_Mock::setUp();
		try {
			\WP_Mock::userFunction( 'admin_url' )->andReturnArg( 0 );
			\WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'tab' );
			$result = array( 'from' => '2.0.0', 'to' => '1.0.0' );
			if ( $failed ) {
				$result['reactivation_error'] = new \WP_Error( 'test_error', 'TEST_FAKE_REASON' );
			}
			$outcome = \AI_Site_Connector_Backup_Manager::rollback_outcome( $result, $active );
			$this->assertSame( $type, $outcome['type'] );
			$this->assertSame( $url, $outcome['url'] );
			$this->assertStringContainsString( 'Rolled back from v2.0.0 to v1.0.0', $outcome['msg'] );
			$this->assertSame( $failed, false !== strpos( $outcome['msg'], 'TEST_FAKE_REASON' ) );
		} finally {
			\WP_Mock::tearDown();
		}
	}

	/**
	 * R59UX-02: one rollback leaves one audit row, failed or completed.
	 *
	 * @dataProvider rollback_outcomes
	 */
	public function test_rollback_records_one_audit_row( bool $failed, bool $active ): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$record                                 = new \ReflectionMethod( \AI_Site_Connector_Backup_Manager::class, 'record_rollback' );
		if ( PHP_VERSION_ID < 80100 ) {
			$record->setAccessible( true );
		}
		$record->invoke( null, '2.0.0', '1.0.0', $failed ? new \WP_Error( 'test_error', 'TEST_FAKE_REASON' ) : null, $active );
		$rows                                   = \AI_Site_Connector_Audit_Log::$recorded;
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$this->assertSame( array( $active ? 'update_rollback_completed' : 'update_rollback_failed' ), array_column( $rows, 0 ) );
		$this->assertSame( $failed && $active, false !== strpos( $rows[0][1]['message'], 'Reactivation reported: test_error' ) );
	}
}
