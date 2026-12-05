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
}
