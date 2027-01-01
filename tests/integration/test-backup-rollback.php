<?php
/**
 * Backup integrity and safe rollback (#114). Fixture backups use 0.0.x
 * versions and are removed by the case that creates them. The round-trip
 * case swaps the installed plugin for a byte-identical copy and back.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

/** Installed plugin directory. */
function asc_it_plugin_dir() {
	return trailingslashit( WP_PLUGIN_DIR ) . 'ai-site-connector';
}

/**
 * Copy the installed plugin to $dest and set its header version to $version.
 *
 * @param string $dest    Target directory (created).
 * @param string $version Header version to write.
 */
function asc_it_copy_plugin_as( $dest, $version ) {
	$src   = asc_it_plugin_dir();
	$files = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	wp_mkdir_p( $dest );
	foreach ( $files as $file ) {
		$target = $dest . '/' . substr( $file->getPathname(), strlen( $src ) + 1 );
		if ( $file->isDir() ) {
			wp_mkdir_p( $target );
		} else {
			copy( $file->getPathname(), $target );
		}
	}
	$main = $dest . '/ai-site-connector.php';
	$code = (string) file_get_contents( $main );
	file_put_contents( $main, preg_replace( '/^(\s*\*\s*Version:\s*)\S+/m', '${1}' . $version, $code, 1 ) );
}

/** Remove a fixture directory tree. */
function asc_it_rmtree( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}
	rmdir( $dir );
}

/** Hidden staging or retired directories left in a directory. */
function asc_it_leftovers( $dir, $prefix ) {
	return glob( trailingslashit( $dir ) . $prefix . '*', GLOB_ONLYDIR ) ?: array();
}

/** Backup versions offered for rollback that belong to these fixtures. */
function asc_it_fixture_backups() {
	$versions = wp_list_pluck( AI_Site_Connector_Backup_Manager::available_backups(), 'version' );
	$versions = array_values( array_filter( $versions, static function ( $v ) {
		return 0 === strpos( $v, '0.0.' );
	} ) );
	sort( $versions );
	return $versions;
}

asc_it(
	'backup: only complete backups are offered for rollback (#114)',
	function () {
		$base = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$dirs = array( $base . '/0.0.1', $base . '/0.0.2', $base . '/.partial-0.0.3-asc', $base . '/0.0.4' );
		try {
			wp_mkdir_p( $dirs[0] );                       // Empty: a copy that never started.
			asc_it_copy_plugin_as( $dirs[1], '0.0.2' );   // Partial: main file only.
			foreach ( glob( $dirs[1] . '/includes/*.php' ) as $f ) {
				unlink( $f );
			}
			asc_it_copy_plugin_as( $dirs[2], '0.0.3' );   // Complete but still staging.
			asc_it_copy_plugin_as( $dirs[3], '0.0.4' );   // Complete legacy backup (no manifest).
			asc_assert_same( array( '0.0.4' ), asc_it_fixture_backups(), 'offered backups' );
			asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::validate_backup( $dirs[0], '0.0.1' ) ), 'empty backup validates' );
			asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::validate_backup( $dirs[1], '0.0.2' ) ), 'partial backup validates' );
			asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::validate_backup( $dirs[3], '9.9.9' ) ), 'version mismatch validates' );
		} finally {
			array_map( 'asc_it_rmtree', $dirs );
		}
	}
);

asc_it(
	'backup: create_backup verifies the copy, writes a manifest and leaves nothing behind on failure (#114)',
	function () {
		$base = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$src  = trailingslashit( get_temp_dir() ) . 'asc-it-src-' . wp_generate_password( 6, false );
		$dest = $base . '/0.0.5';
		try {
			asc_it_copy_plugin_as( $src, '0.0.5' );
			$partial_copier = static function ( $from, $to ) {
				copy( $from . '/ai-site-connector.php', $to . '/ai-site-connector.php' );
				return true; // Reports success but copied one file.
			};
			$failing_copier = static function ( $from, $to ) {
				copy( $from . '/ai-site-connector.php', $to . '/ai-site-connector.php' );
				return new WP_Error( 'copy_failed', 'injected copy failure' );
			};
			foreach ( array( $partial_copier, $failing_copier ) as $copier ) {
				$result = AI_Site_Connector_Backup_Manager::create_backup( $src, '0.0.5', $copier );
				asc_assert( is_wp_error( $result ), 'failed copy reported success' );
				asc_assert( ! file_exists( $dest ), 'failed copy left a backup directory' );
				asc_assert_same( array(), asc_it_leftovers( $base, '.partial-0.0.5' ), 'failed copy left staging' );
			}

			asc_assert_same( true, AI_Site_Connector_Backup_Manager::create_backup( $src, '0.0.5' ), 'real backup' );
			// OPS-22: the audit row (forwarded to webhooks) has no absolute path.
			global $wpdb;
			$table   = AI_Site_Connector_Audit_Log::table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$message = (string) $wpdb->get_var( "SELECT message FROM {$table} WHERE action = 'update_backup_created' ORDER BY id DESC LIMIT 1" );
			asc_assert( false !== strpos( $message, 'wp-content/upgrade-backups/ai-site-connector/0.0.5' ), 'backup row lacks the relative path: ' . $message );
			asc_assert( false === strpos( $message, wp_normalize_path( WP_CONTENT_DIR ) ), 'backup row exposes the absolute path' );
			asc_assert( file_exists( $dest . '/' . AI_Site_Connector_Backup_Manager::MANIFEST ), 'manifest written' );
			asc_assert_same( true, AI_Site_Connector_Backup_Manager::validate_backup( $dest, '0.0.5' ), 'fresh backup validates' );
			asc_assert_same( array( '0.0.5' ), asc_it_fixture_backups(), 'fresh backup offered' );

			file_put_contents( $dest . '/readme.txt', "\nchanged", FILE_APPEND );
			asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::validate_backup( $dest, '0.0.5' ) ), 'changed file still validates' );
			asc_assert_same( array(), asc_it_fixture_backups(), 'changed backup still offered' );
		} finally {
			asc_it_rmtree( $src );
			asc_it_rmtree( $dest );
		}
	}
);

asc_it(
	'rollback: incomplete targets and copy failures leave the installed plugin untouched (#114)',
	function () {
		$base     = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$plugin   = asc_it_plugin_dir();
		$rollaway = $base . '/' . AI_SITE_CONNECTOR_VERSION;
		$had_away = file_exists( $rollaway );
		$before   = AI_Site_Connector_Backup_Manager::file_hashes( $plugin );
		$dirs     = array( $base . '/0.0.6', $base . '/0.0.7', $base . '/0.0.8' );
		try {
			wp_mkdir_p( $dirs[0] );
			asc_it_copy_plugin_as( $dirs[1], '0.0.7' );
			unlink( $dirs[1] . '/includes/class-plugin.php' );
			asc_it_copy_plugin_as( $dirs[2], '0.0.8' );

			foreach ( array( '0.0.6', '0.0.7', '../0.0.8', '.partial-x', '' ) as $target ) {
				asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::rollback_to( $target ) ), "rollback to '{$target}' was not refused" );
			}

			// Roll-away snapshot fails: nothing may change.
			if ( ! $had_away ) {
				$fail_rollaway = static function ( $from, $to ) use ( $plugin ) {
					return untrailingslashit( $from ) === $plugin ? new WP_Error( 'copy_failed', 'injected roll-away failure' ) : copy_dir( $from, $to );
				};
				asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::rollback_to( '0.0.8', $fail_rollaway ) ), 'roll-away failure not reported' );
			}
			// Staging the replacement fails: nothing may change.
			$fail_staging = static function ( $from, $to ) use ( $dirs ) {
				return untrailingslashit( $from ) === $dirs[2] ? new WP_Error( 'copy_failed', 'injected staging failure' ) : copy_dir( $from, $to );
			};
			asc_assert( is_wp_error( AI_Site_Connector_Backup_Manager::rollback_to( '0.0.8', $fail_staging ) ), 'staging failure not reported' );

			asc_assert_same( $before, AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'installed plugin changed' );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin left inactive' );
			asc_assert_same( array(), asc_it_leftovers( WP_PLUGIN_DIR, '.ai-site-connector-' ), 'staging left in plugins dir' );
		} finally {
			array_map( 'asc_it_rmtree', $dirs );
			if ( ! $had_away ) {
				asc_it_rmtree( $rollaway );
			}
		}
	}
);

asc_it(
	'rollback: a valid backup swaps in and the roll-away copy restores the original byte for byte (#114)',
	function () {
		$base     = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$plugin   = asc_it_plugin_dir();
		$rollaway = $base . '/' . AI_SITE_CONNECTOR_VERSION;
		$had_away = file_exists( $rollaway );
		$before   = AI_Site_Connector_Backup_Manager::file_hashes( $plugin );
		$target   = $base . '/0.0.9';
		try {
			asc_it_copy_plugin_as( $target, '0.0.9' );
			$result = AI_Site_Connector_Backup_Manager::rollback_to( '0.0.9' );
			asc_assert( ! is_wp_error( $result ), 'rollback failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
			asc_assert_same( array( 'from' => AI_SITE_CONNECTOR_VERSION, 'to' => '0.0.9', 'network' => false ), $result, 'rollback result' );
			asc_assert_same( AI_Site_Connector_Backup_Manager::file_hashes( $target ), AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'installed files are the backup' );
			asc_assert_same( true, AI_Site_Connector_Backup_Manager::validate_backup( $rollaway, AI_SITE_CONNECTOR_VERSION ), 'roll-away copy is a verified backup' );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin inactive after rollback' );

			$back = AI_Site_Connector_Backup_Manager::rollback_to( AI_SITE_CONNECTOR_VERSION );
			asc_assert( ! is_wp_error( $back ), 'restore failed: ' . ( is_wp_error( $back ) ? $back->get_error_message() : '' ) );
			asc_assert_same( $before, AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'restored files differ from the original' );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin inactive after restore' );
			asc_assert_same( array(), asc_it_leftovers( WP_PLUGIN_DIR, '.ai-site-connector-' ), 'staging left in plugins dir' );
		} finally {
			// Never leave the test site on the fixture copy.
			if ( AI_Site_Connector_Backup_Manager::file_hashes( $plugin ) !== $before && true === AI_Site_Connector_Backup_Manager::validate_backup( $rollaway, AI_SITE_CONNECTOR_VERSION ) ) {
				AI_Site_Connector_Backup_Manager::rollback_to( AI_SITE_CONNECTOR_VERSION );
			}
			asc_it_rmtree( $target );
			asc_it_rmtree( $base . '/0.0.9' );
			if ( ! $had_away ) {
				asc_it_rmtree( $rollaway );
			}
		}
	}
);

asc_it(
	'rollback: a restored version that cannot be reactivated is reported and logged once (R59UX-02)',
	function () {
		$base     = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$plugin   = asc_it_plugin_dir();
		$rollaway = $base . '/' . AI_SITE_CONNECTOR_VERSION;
		$had_away = file_exists( $rollaway );
		$before   = AI_Site_Connector_Backup_Manager::file_hashes( $plugin );
		$target   = $base . '/0.0.12';
		$state    = AI_Site_Connector_Plugin::activation_state();
		$rows     = static function () {
			global $wpdb;
			$table = AI_Site_Connector_Audit_Log::table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $wpdb->get_col( "SELECT action FROM {$table} WHERE action IN ('update_rollback_completed','update_rollback_failed') ORDER BY id ASC" );
		};
		try {
			asc_it_copy_plugin_as( $target, '0.0.12' );
			// activate_plugin() refuses a plugin that needs a newer PHP.
			$main = $target . '/ai-site-connector.php';
			file_put_contents( $main, preg_replace( '/^(\s*\*\s*Requires PHP:\s*)\S+/m', '${1}99.0', (string) file_get_contents( $main ), 1 ) );
			$logged = count( $rows() );
			$result = AI_Site_Connector_Backup_Manager::rollback_to( '0.0.12' );
			asc_assert( ! is_wp_error( $result ), 'the files were not restored' );
			asc_assert( isset( $result['reactivation_error'] ) && is_wp_error( $result['reactivation_error'] ), 'reactivation error not returned' );
			asc_assert( ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'fixture was reactivated' );
			asc_assert_same( array( 'update_rollback_failed' ), array_slice( $rows(), $logged ), 'audit rows of the rollback' );
			$outcome = AI_Site_Connector_Backup_Manager::rollback_outcome( $result, false );
			asc_assert_same( 'error', $outcome['type'], 'notice type' );
			asc_assert( false !== strpos( $outcome['url'], 'plugins.php?plugin_status=inactive' ), 'lands on ' . $outcome['url'] );
		} finally {
			// Put the original files and activation back.
			if ( AI_Site_Connector_Backup_Manager::file_hashes( $plugin ) !== $before && true === AI_Site_Connector_Backup_Manager::validate_backup( $rollaway, AI_SITE_CONNECTOR_VERSION ) ) {
				AI_Site_Connector_Backup_Manager::rollback_to( AI_SITE_CONNECTOR_VERSION );
			}
			wp_cache_delete( 'plugins', 'plugins' );
			if ( ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) ) {
				AI_Site_Connector_Plugin::restore_activation( $state, true );
			}
			asc_it_rmtree( $target );
			if ( ! $had_away ) {
				asc_it_rmtree( $rollaway );
			}
		}
		asc_assert_same( $before, AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'restored files differ from the original' );
		asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin inactive after restore' );
	}
);

asc_it(
	'rollback: the automatic post-update rollback names the failed version and keeps no copy of it (OPS-03)',
	function () {
		$base     = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$plugin   = asc_it_plugin_dir();
		$current  = $base . '/' . AI_SITE_CONNECTOR_VERSION;
		$had_curr = file_exists( $current );
		$before   = AI_Site_Connector_Backup_Manager::file_hashes( $plugin );
		try {
			// The pre_install backup of the running version, as an update leaves it.
			if ( ! $had_curr ) {
				asc_assert_same( true, AI_Site_Connector_Backup_Manager::create_backup( $plugin, AI_SITE_CONNECTOR_VERSION ), 'backup of the running version' );
			}
			$result = AI_Site_Connector_Backup_Manager::rollback_to(
				AI_SITE_CONNECTOR_VERSION,
				null,
				array(
					'installed'    => '0.0.10',
					'save_current' => false,
				)
			);
			asc_assert( ! is_wp_error( $result ), 'automatic rollback failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
			asc_assert_same( array( 'from' => '0.0.10', 'to' => AI_SITE_CONNECTOR_VERSION, 'network' => false ), $result, 'rollback result names the failed version' );
			asc_assert( ! file_exists( $base . '/0.0.10' ), 'a copy of the failed version was kept as a rollback target' );
			asc_assert_same( $before, AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'installed files are the backup' );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin inactive after automatic rollback' );
			asc_assert_same( array(), asc_it_leftovers( WP_PLUGIN_DIR, '.ai-site-connector-' ), 'staging left in plugins dir' );
		} finally {
			asc_it_rmtree( $base . '/0.0.10' );
			if ( ! $had_curr ) {
				asc_it_rmtree( $current );
			}
		}
	}
);

asc_it(
	'backup: the backup directory is kept out of web reach and a low disk skips the backup (OPS-06, OPS-21)',
	function () {
		$base = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$src  = trailingslashit( get_temp_dir() ) . 'asc-it-src-' . wp_generate_password( 6, false );
		$dest = $base . '/0.0.11';
		$low  = static function () {
			return 1024;
		};
		try {
			asc_it_copy_plugin_as( $src, '0.0.11' );

			add_filter( 'ai_site_connector_backup_free_space', $low );
			$result = AI_Site_Connector_Backup_Manager::create_backup( $src, '0.0.11' );
			remove_filter( 'ai_site_connector_backup_free_space', $low );
			asc_assert( is_wp_error( $result ), 'backup ran on a full disk' );
			asc_assert( false !== strpos( $result->get_error_message(), 'disk space' ), 'reason names the disk space: ' . $result->get_error_message() );
			asc_assert( ! file_exists( $dest ), 'a skipped backup left a directory' );
			asc_assert_same( array(), asc_it_leftovers( $base, '.partial-0.0.11' ), 'a skipped backup left staging' );

			asc_assert_same( true, AI_Site_Connector_Backup_Manager::create_backup( $src, '0.0.11' ), 'backup with room' );
			asc_assert( file_exists( $base . '/index.php' ), 'no index.php in the backup directory' );
			asc_assert( file_exists( dirname( $base ) . '/index.php' ), 'no index.php in upgrade-backups' );
			asc_assert( false !== strpos( (string) file_get_contents( $base . '/.htaccess' ), 'Require all denied' ), 'no deny rule in the backup directory' );
			asc_assert_same( array( '0.0.11' ), asc_it_fixture_backups(), 'protection files listed as backups' );
		} finally {
			asc_it_rmtree( $src );
			asc_it_rmtree( $dest );
		}
	}
);

asc_it(
	'rollback: OPcache is invalidated for the live files after a swap and after a move back (R61QA-01)',
	function () {
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return; // Without the extension WordPress skips its wp_opcache_invalidate_file filter.
		}
		global $wp_filesystem;
		$base     = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$plugin   = asc_it_plugin_dir();
		$current  = $base . '/' . AI_SITE_CONNECTOR_VERSION;
		$had_curr = file_exists( $current );
		$before   = AI_Site_Connector_Backup_Manager::file_hashes( $plugin );
		$seen     = array();
		$spy      = static function ( $will, $file ) use ( &$seen ) {
			$seen[] = wp_normalize_path( $file );
			return $will;
		};
		$live     = array_map( 'wp_normalize_path', array( $plugin . '/ai-site-connector.php', $plugin . '/includes/class-plugin.php' ) );
		$options  = array( 'save_current' => false );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		$original = $wp_filesystem;
		try {
			if ( ! $had_curr ) {
				asc_assert_same( true, AI_Site_Connector_Backup_Manager::create_backup( $plugin, AI_SITE_CONNECTOR_VERSION ), 'backup of the running version' );
			}
			asc_it_with_filter(
				'wp_opcache_invalidate_file',
				$spy,
				function () use ( &$seen, $live, $options, $original ) {
					global $wp_filesystem;
					$result = AI_Site_Connector_Backup_Manager::rollback_to( AI_SITE_CONNECTOR_VERSION, null, $options );
					asc_assert( ! is_wp_error( $result ), 'rollback failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
					asc_assert_same( array(), array_values( array_diff( $live, $seen ) ), 'live files not invalidated after the swap' );

					// The staged copy cannot be moved in, so the original is moved back.
					$seen          = array();
					$wp_filesystem = new class( null ) extends WP_Filesystem_Direct {
						public function move( $source, $destination, $overwrite = false ) {
							return false === strpos( $source, '.ai-site-connector-rollback-' ) && parent::move( $source, $destination, $overwrite );
						}
					};
					$result        = AI_Site_Connector_Backup_Manager::rollback_to( AI_SITE_CONNECTOR_VERSION, null, $options );
					$wp_filesystem = $original;
					asc_assert( is_wp_error( $result ), 'the failed swap was not reported' );
					asc_assert_same( array(), array_values( array_diff( $live, $seen ) ), 'live files not invalidated after the move back' );
				},
				10,
				2
			);
			asc_assert_same( $before, AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'installed files changed' );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin left inactive' );
			asc_assert_same( array(), asc_it_leftovers( WP_PLUGIN_DIR, '.ai-site-connector-' ), 'staging left in plugins dir' );
		} finally {
			$wp_filesystem = $original;
			if ( ! $had_curr ) {
				asc_it_rmtree( $current );
			}
		}
	}
);

asc_it(
	'rollback: one request at a time may swap the plugin folder (R61UX-02)',
	function () {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$lock = AI_Site_Connector_Backup_Manager::LOCK;
		try {
			asc_assert_same( true, WP_Upgrader::create_lock( $lock, 60 ), 'fixture: another request takes the lock' );
			asc_assert_same( false, AI_Site_Connector_Backup_Manager::acquire_lock(), 'second swap refused' );
			AI_Site_Connector_Backup_Manager::release_lock();
			asc_assert_same( false, AI_Site_Connector_Backup_Manager::acquire_lock(), 'the lock of another request was released' );
			WP_Upgrader::release_lock( $lock );
			asc_assert_same( true, AI_Site_Connector_Backup_Manager::acquire_lock(), 'lock free again' );
			AI_Site_Connector_Backup_Manager::release_lock();
			asc_assert_same( false, get_option( $lock . '.lock' ), 'lock row left behind' );
		} finally {
			WP_Upgrader::release_lock( $lock );
		}
	}
);
