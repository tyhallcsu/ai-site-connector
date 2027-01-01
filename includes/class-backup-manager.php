<?php
/**
 * Backup-before-update + one-click rollback for the self-updater.
 *
 * Before WordPress's Plugin_Upgrader replaces the plugin folder, copy the
 * current contents to wp-content/upgrade-backups/ai-site-connector/{version}/.
 * If a new version breaks something, the operator clicks "Rollback to X.Y.Z"
 * on the Updates card and the previous folder is swapped back in.
 *
 * Integrity (#114): a backup is built in a hidden staging directory, compared
 * file by file with its source, given a manifest and only then moved into
 * place, so an interrupted copy never looks like a backup. Rollback validates
 * its target, saves a verified copy of the installed version and stages the
 * replacement before the installed plugin is touched, then swaps directories
 * by rename and restores the original if the swap fails.
 *
 * Keeps the last 3 backups and at most 50 MB of them, prunes older (OPS-21).
 * Skips the backup when the disk lacks room for it and the update (OPS-21).
 * The backup directory is kept out of web reach (OPS-06).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Backup_Manager {

	const KEEP_BACKUPS = 3;

	/** Retention cap on the combined size of kept backups (OPS-21). */
	const MAX_BACKUP_BYTES = 52428800;

	/**
	 * Free space needed per byte backed up: the copy itself, then room for
	 * the update download and its unpacked files (OPS-21).
	 */
	const SPACE_FACTOR = 3;

	/** Written into each verified backup; lists every file's sha256. */
	const MANIFEST = '.asc-backup-manifest.json';

	/** Lock shared by "Update now" and Rollback (R61UX-02). */
	const LOCK = 'ai_site_connector_code_swap';

	/** Seconds after which the lock of a killed request is ignored. */
	const LOCK_TTL = 900;

	/** @var int When this request took the lock, 0 when it does not hold it. */
	private static $lock_since = 0;

	public static function register_hooks() {
		add_filter( 'upgrader_pre_install', array( __CLASS__, 'pre_install' ), 10, 2 );
		add_action( 'admin_post_ai_site_connector_rollback', array( __CLASS__, 'handle_rollback' ) );
	}

	public static function backup_base_dir() {
		return trailingslashit( WP_CONTENT_DIR ) . 'upgrade-backups/ai-site-connector';
	}

	/**
	 * Keep backups out of web reach (OPS-06): an index.php in the shared
	 * upgrade-backups directory and in ours, and an Apache deny-all rule for
	 * ours. Existing files are never overwritten. Nginx ignores .htaccess;
	 * docs/RECOVERY.md has the equivalent location block.
	 *
	 * @return bool True when every protection file exists afterwards.
	 */
	public static function protect_backup_dir() {
		$base   = self::backup_base_dir();
		$parent = dirname( $base );
		$files  = array(
			$parent . '/index.php' => "<?php\n// Silence is golden.\n",
			$base . '/index.php'   => "<?php\n// Silence is golden.\n",
			$base . '/.htaccess'   => "# AI Site Connector plugin backups: not web content.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
		);
		$ok = true;
		foreach ( $files as $file => $contents ) {
			if ( file_exists( $file ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Same direct filesystem access copy_dir() and file_hashes() rely on here.
			if ( ! is_dir( dirname( $file ) ) || false === @file_put_contents( $file, $contents ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Hooked on upgrader_pre_install. Snapshot the current plugin folder
	 * before WordPress overwrites it. Only acts on this plugin. A failed
	 * backup is logged and never blocks the upgrade.
	 *
	 * @param true|WP_Error $return     Default true (continue). Anything else aborts the upgrade.
	 * @param array         $hook_extra Upgrader context.
	 * @return true|WP_Error
	 */
	public static function pre_install( $return, $hook_extra ) {
		if ( is_wp_error( $return ) ) {
			return $return;
		}
		if ( ! is_array( $hook_extra ) || empty( $hook_extra['plugin'] ) ) {
			return $return;
		}
		if ( AI_SITE_CONNECTOR_BASENAME !== $hook_extra['plugin'] ) {
			return $return;
		}

		$src = trailingslashit( WP_PLUGIN_DIR ) . 'ai-site-connector';
		if ( ! is_dir( $src ) ) {
			AI_Site_Connector_Audit_Log::record(
				'update_backup_skipped',
				array( 'message' => sprintf(
					'Plugin source directory missing at %s; skipped pre-update backup.',
					self::display_path( $src )
				) )
			);
			return $return;
		}

		if ( true === self::create_backup( $src, AI_SITE_CONNECTOR_VERSION ) ) {
			self::prune_old_backups();
		}
		return $return;
	}

	/**
	 * Copy $src into a verified backup for $version.
	 *
	 * The copy goes to a hidden staging directory, is compared file by file
	 * with $src, gets a manifest, and only then replaces
	 * backup_base_dir()/$version. On any failure the staging directory is
	 * removed and an existing backup for $version is left untouched.
	 *
	 * @param string        $src     Directory to back up.
	 * @param string        $version Version label (backup directory name).
	 * @param callable|null $copier  Copy function ($from, $to) returning true|WP_Error; defaults to copy_dir(). Tests inject failures here.
	 * @return true|WP_Error
	 */
	public static function create_backup( $src, $version, $copier = null ) {
		$fs = self::filesystem();
		if ( ! $fs ) {
			return self::backup_failed( $version, __( 'WP_Filesystem unavailable.', 'ai-site-connector' ), 'WP_Filesystem unavailable.' );
		}
		$base = self::backup_base_dir();
		if ( ! $fs->exists( $base ) && ! wp_mkdir_p( $base ) ) {
			return self::backup_failed( $version, __( 'Could not create the backup directory.', 'ai-site-connector' ), 'Could not create the backup directory.' );
		}
		self::protect_backup_dir();

		$expected = self::file_hashes( $src );
		if ( empty( $expected ) ) {
			return self::backup_failed( $version, __( 'The source directory has no readable files.', 'ai-site-connector' ), 'The source directory has no readable files.' );
		}

		// OPS-21: on a quota-limited host a copy that runs out of space
		// wastes what the update itself needs next. Skip the backup instead.
		$bytes = self::dir_size( $src );
		$free  = function_exists( 'disk_free_space' ) ? @disk_free_space( $base ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts; false means unknown.
		/**
		 * Filters the free disk space (bytes) seen before a backup; false = unknown.
		 *
		 * @param float|false $free Free bytes on the backup volume.
		 * @param string      $base Backup directory.
		 */
		$free = apply_filters( 'ai_site_connector_backup_free_space', $free, $base );
		if ( ! self::has_room_for_backup( $bytes, $free ) ) {
			return self::backup_failed(
				$version,
				sprintf(
					/* translators: 1: free space, 2: space needed. */
					__( 'Not enough free disk space for a backup (%1$s free, %2$s needed for the backup and the update). The backup was skipped so the update itself has room.', 'ai-site-connector' ),
					size_format( (int) round( (float) $free ) ),
					size_format( $bytes * self::SPACE_FACTOR )
				),
				sprintf(
					'Not enough free disk space for a backup (%1$d bytes free, %2$d bytes needed for the backup and the update). The backup was skipped so the update itself has room.',
					(int) round( (float) $free ),
					(int) ( $bytes * self::SPACE_FACTOR )
				)
			);
		}

		$staging = trailingslashit( $base ) . '.partial-' . $version . '-' . wp_generate_password( 8, false );
		if ( ! $fs->mkdir( $staging, FS_CHMOD_DIR ) ) {
			return self::backup_failed( $version, __( 'Could not create a staging directory.', 'ai-site-connector' ), 'Could not create a staging directory.' );
		}

		$copy = call_user_func( $copier ? $copier : 'copy_dir', $src, $staging );
		if ( is_wp_error( $copy ) || self::file_hashes( $staging ) !== $expected ) {
			$fs->delete( $staging, true );
			return self::backup_failed(
				$version,
				is_wp_error( $copy ) ? $copy->get_error_message() : __( 'The copy does not match the installed files.', 'ai-site-connector' ),
				is_wp_error( $copy ) ? sprintf( 'Copy failed (%s).', $copy->get_error_code() ) : 'The copy does not match the installed files.'
			);
		}

		$manifest = array(
			'version'    => (string) $version,
			'created_at' => gmdate( 'c' ),
			'files'      => $expected,
		);
		if ( ! $fs->put_contents( trailingslashit( $staging ) . self::MANIFEST, wp_json_encode( $manifest ), FS_CHMOD_FILE ) ) {
			$fs->delete( $staging, true );
			return self::backup_failed( $version, __( 'Could not write the backup manifest.', 'ai-site-connector' ), 'Could not write the backup manifest.' );
		}

		$dest = trailingslashit( $base ) . $version;
		if ( $fs->exists( $dest ) ) {
			$fs->delete( $dest, true );
		}
		if ( ! $fs->move( $staging, $dest ) ) {
			$fs->delete( $staging, true );
			return self::backup_failed( $version, __( 'Could not move the verified backup into place.', 'ai-site-connector' ), 'Could not move the verified backup into place.' );
		}

		AI_Site_Connector_Audit_Log::record(
			'update_backup_created',
			array( 'message' => sprintf(
				'Pre-update backup created for v%1$s at %2$s',
				$version,
				self::display_path( $dest )
			) )
		);
		return true;
	}

	/**
	 * Whether $dir is a complete, usable copy of the plugin at $version.
	 *
	 * Backups with a manifest must match it file for file. Every backup, with
	 * or without one, must be bootable: the main file declares $version and
	 * every file it requires exists and is non-empty. Older releases wrote no
	 * manifest, so the bootable check alone covers their backups.
	 *
	 * @param string $dir     Backup directory.
	 * @param string $version Expected plugin version.
	 * @return true|WP_Error
	 */
	public static function validate_backup( $dir, $version ) {
		$dir = untrailingslashit( (string) $dir );
		if ( ! is_dir( $dir ) ) {
			return new WP_Error( 'backup_missing', __( 'The backup directory does not exist.', 'ai-site-connector' ) );
		}

		$manifest_file = $dir . '/' . self::MANIFEST;
		if ( file_exists( $manifest_file ) ) {
			$manifest = json_decode( (string) file_get_contents( $manifest_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local backup file.
			if ( ! is_array( $manifest ) || ! isset( $manifest['version'], $manifest['files'] ) || ! is_array( $manifest['files'] ) || (string) $manifest['version'] !== (string) $version ) {
				return new WP_Error( 'backup_manifest_invalid', __( 'The backup manifest is unreadable or for another version.', 'ai-site-connector' ) );
			}
			if ( self::file_hashes( $dir ) !== $manifest['files'] ) {
				return new WP_Error( 'backup_incomplete', __( 'The backup no longer matches its manifest (files missing or changed).', 'ai-site-connector' ) );
			}
		}

		$main = $dir . '/ai-site-connector.php';
		if ( ! is_readable( $main ) ) {
			return new WP_Error( 'backup_incomplete', __( 'The backup has no main plugin file.', 'ai-site-connector' ) );
		}
		$header = get_file_data( $main, array( 'Version' => 'Version' ) );
		if ( (string) $header['Version'] !== (string) $version ) {
			return new WP_Error( 'backup_version_mismatch', __( 'The backup main file declares a different version.', 'ai-site-connector' ) );
		}
		preg_match_all( "/require_once\s+AI_SITE_CONNECTOR_DIR\s*\.\s*'([^']+)'/", (string) file_get_contents( $main ), $requires ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local backup file.
		if ( empty( $requires[1] ) ) {
			return new WP_Error( 'backup_incomplete', __( 'The backup main file loads no plugin classes.', 'ai-site-connector' ) );
		}
		foreach ( $requires[1] as $relative ) {
			$file = $dir . '/' . ltrim( $relative, '/' );
			if ( ! is_file( $file ) || 0 === (int) filesize( $file ) ) {
				return new WP_Error(
					'backup_incomplete',
					sprintf(
						/* translators: %s: relative file path. */
						__( 'The backup is missing %s.', 'ai-site-connector' ),
						$relative
					)
				);
			}
		}
		return true;
	}

	/**
	 * sha256 of every file under $dir keyed by relative path (sorted), except
	 * a top-level backup manifest.
	 *
	 * @param string $dir Directory.
	 * @return array<string, string>
	 */
	public static function file_hashes( $dir ) {
		$dir = untrailingslashit( (string) $dir );
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$hashes = array();
		$files  = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);
		foreach ( $files as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
			if ( self::MANIFEST === $relative ) {
				continue;
			}
			$hashes[ $relative ] = (string) hash_file( 'sha256', $file->getPathname() );
		}
		ksort( $hashes, SORT_STRING );
		return $hashes;
	}

	/**
	 * Valid backup versions, most recent first. Incomplete backups and hidden
	 * staging directories are never offered (#114).
	 *
	 * @return array<int, array{version:string, path:string, modified:int}>
	 */
	public static function available_backups() {
		$out = array();
		foreach ( self::backup_dirs() as $entry ) {
			// Skip the currently-installed version — never a useful rollback target.
			if ( AI_SITE_CONNECTOR_VERSION === $entry['version'] ) {
				continue;
			}
			if ( true !== self::validate_backup( $entry['path'], $entry['version'] ) ) {
				continue;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Visible backup directories, newest first.
	 *
	 * @return array<int, array{version:string, path:string, modified:int}>
	 */
	private static function backup_dirs() {
		$base = self::backup_base_dir();
		if ( ! is_dir( $base ) ) {
			return array();
		}
		$out = array();
		$dh  = @opendir( $base );
		if ( ! $dh ) {
			return array();
		}
		while ( false !== ( $entry = readdir( $dh ) ) ) {
			// Hidden entries are staging directories or not ours.
			if ( '.' === substr( $entry, 0, 1 ) ) {
				continue;
			}
			$path = trailingslashit( $base ) . $entry;
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$out[] = array(
				'version'  => $entry,
				'path'     => $path,
				'modified' => (int) @filemtime( $path ),
			);
		}
		closedir( $dh );
		usort( $out, static function ( $a, $b ) {
			return $b['modified'] - $a['modified'];
		} );
		return $out;
	}

	private static function prune_old_backups() {
		$fs = self::filesystem();
		if ( ! $fs ) {
			return;
		}
		$entries = self::backup_dirs();
		foreach ( $entries as $i => $entry ) {
			$entries[ $i ]['bytes'] = self::dir_size( $entry['path'] );
		}
		foreach ( self::backups_to_prune( $entries, AI_SITE_CONNECTOR_VERSION, self::KEEP_BACKUPS, self::MAX_BACKUP_BYTES ) as $path ) {
			$fs->delete( $path, true );
		}
	}

	/**
	 * Which backups to delete (OPS-21). Newest first, a backup is kept while
	 * both the count and the combined size stay within the limits. The
	 * newest backup and the installed version's backup are always kept.
	 *
	 * @param array  $entries   backup_dirs() rows, newest first, each with 'bytes'.
	 * @param string $installed Installed version.
	 * @param int    $keep      Maximum number of backups.
	 * @param int    $max_bytes Maximum combined size.
	 * @return string[] Paths to delete.
	 */
	public static function backups_to_prune( array $entries, $installed, $keep, $max_bytes ) {
		$prune = array();
		$count = 0;
		$bytes = 0;
		foreach ( array_values( $entries ) as $i => $entry ) {
			$size   = isset( $entry['bytes'] ) ? (int) $entry['bytes'] : 0;
			$always = 0 === $i || (string) $installed === (string) $entry['version'];
			if ( $always || ( $count < $keep && $bytes + $size <= $max_bytes ) ) {
				++$count;
				$bytes += $size;
				continue;
			}
			$prune[] = $entry['path'];
		}
		return $prune;
	}

	/**
	 * Whether $free bytes leave room for backing up $bytes and then updating.
	 * Unknown free space (false) does not block the backup.
	 *
	 * @param int         $bytes Size of the plugin directory.
	 * @param mixed       $free  Free bytes, or false when unknown (filtered value).
	 * @return bool
	 */
	public static function has_room_for_backup( $bytes, $free ) {
		if ( false === $free || null === $free || ! is_numeric( $free ) ) {
			return true;
		}
		return (float) $free >= (float) $bytes * self::SPACE_FACTOR;
	}

	/**
	 * Total size in bytes of the files under $dir.
	 *
	 * @param string $dir Directory.
	 * @return int
	 */
	public static function dir_size( $dir ) {
		$dir = untrailingslashit( (string) $dir );
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$total = 0;
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);
		foreach ( $files as $file ) {
			if ( $file->isFile() ) {
				$total += (int) $file->getSize();
			}
		}
		return $total;
	}

	/**
	 * Take the lock that keeps updates and rollbacks of the plugin folder
	 * from overlapping (R61UX-02). Held until the request ends, also when it
	 * ends in exit or a fatal error.
	 *
	 * @return bool False when another request holds it.
	 */
	public static function acquire_lock() {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		$now    = time();
		$locked = self::on_main_site(
			static function () {
				return WP_Upgrader::create_lock( self::LOCK, self::LOCK_TTL );
			}
		);
		if ( ! $locked ) {
			return false;
		}
		self::$lock_since = $now;
		register_shutdown_function( array( __CLASS__, 'release_lock' ) );
		return true;
	}

	/**
	 * Release the lock if this request holds it. Past LOCK_TTL another
	 * request may have taken it over, so it is left to expire.
	 */
	public static function release_lock() {
		$since            = self::$lock_since;
		self::$lock_since = 0;
		if ( 0 === $since || time() - $since >= self::LOCK_TTL ) {
			return;
		}
		self::on_main_site(
			static function () {
				return WP_Upgrader::release_lock( self::LOCK );
			}
		);
	}

	/**
	 * Notice for a request that found the lock taken.
	 *
	 * @return string
	 */
	public static function busy_message() {
		return __( 'An update or rollback is already running. Wait a minute, then reload this page to see the result.', 'ai-site-connector' );
	}

	/**
	 * Run $callback on the main site of the main network: the lock is an
	 * option, and every site of every network shares the plugin folder.
	 *
	 * @param callable $callback Callback.
	 * @return mixed The callback's result.
	 */
	private static function on_main_site( callable $callback ) {
		if ( ! is_multisite() ) {
			return $callback();
		}
		switch_to_blog( get_main_site_id( get_main_network_id() ) );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	public static function handle_rollback() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions to rollback plugin.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_rollback' );

		$to_version = isset( $_POST['to_version'] ) ? sanitize_text_field( wp_unslash( $_POST['to_version'] ) ) : '';

		// R20UX-05: confirm on the server too, for browsers without admin.js.
		AI_Site_Connector_Admin_Confirm::require_confirmation(
			array(
				'title'        => __( 'Confirm rollback', 'ai-site-connector' ),
				/* translators: %s: version. */
				'question'     => sprintf( __( 'Rollback to v%s now? The plugin will be deactivated and reactivated.', 'ai-site-connector' ), $to_version ),
				/* translators: %s: version. */
				'button'       => sprintf( __( 'Rollback to v%s', 'ai-site-connector' ), $to_version ),
				'cancel_url'   => AI_Site_Connector_Admin_Page::tab_url( 'overview' ),
				'nonce_action' => 'ai_site_connector_rollback',
				'nonce_name'   => '_wpnonce',
				'fields'       => array(
					'action'     => 'ai_site_connector_rollback',
					'to_version' => $to_version,
				),
			)
		);

		if ( ! self::acquire_lock() ) {
			self::redirect_with_flash( self::busy_message(), 'info' );
		}

		$result = self::rollback_to( $to_version );
		if ( is_wp_error( $result ) ) {
			self::redirect_with_flash( $result->get_error_message(), 'error' );
		}
		$outcome = self::rollback_outcome( $result, is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) );
		self::redirect_with_flash( $outcome['msg'], $outcome['type'], $outcome['url'] );
	}

	/**
	 * Notice and landing page after the files were rolled back (R59UX-02).
	 * An inactive plugin has no Overview tab, so the admin goes to the
	 * inactive plugins list, like after a failed update.
	 *
	 * @param array $result rollback_to() result.
	 * @param bool  $active Whether the plugin is active now.
	 * @return array{msg:string, type:string, url:string}
	 */
	public static function rollback_outcome( array $result, $active ) {
		$error = isset( $result['reactivation_error'] ) && is_wp_error( $result['reactivation_error'] ) ? $result['reactivation_error'] : null;
		if ( ! $active ) {
			return array(
				'msg'  => trim(
					sprintf(
						/* translators: 1: previous version, 2: target version, 3: reason, or an empty string. */
						__( 'Rolled back from v%1$s to v%2$s, but the plugin could not be reactivated. Activate it on the Plugins screen. %3$s', 'ai-site-connector' ),
						$result['from'],
						$result['to'],
						$error ? $error->get_error_message() : ''
					)
				),
				'type' => 'error',
				'url'  => AI_Site_Connector_Updater::inactive_plugins_url( $result ),
			);
		}
		if ( $error ) {
			return array(
				'msg'  => sprintf(
					/* translators: 1: previous version, 2: target version, 3: message WordPress returned. */
					__( 'Rolled back from v%1$s to v%2$s. The plugin is active, but WordPress reported a problem while activating it: %3$s', 'ai-site-connector' ),
					$result['from'],
					$result['to'],
					$error->get_error_message()
				),
				'type' => 'warning',
				'url'  => AI_Site_Connector_Admin_Page::tab_url( 'overview' ),
			);
		}
		return array(
			'msg'  => sprintf(
				/* translators: 1: previous version, 2: target version. */
				__( 'Rolled back from v%1$s to v%2$s.', 'ai-site-connector' ),
				$result['from'],
				$result['to']
			),
			'type' => 'success',
			'url'  => AI_Site_Connector_Admin_Page::tab_url( 'overview' ),
		);
	}

	/**
	 * Replace the installed plugin with the backup for $to_version.
	 *
	 * Order: validate the target; save a verified copy of the installed
	 * version; stage and verify the replacement beside the installed plugin;
	 * swap the directories by rename, restoring the original on failure. The
	 * installed plugin is only touched in the swap step.
	 *
	 * @param string        $to_version Backup version to restore.
	 * @param callable|null $copier     Copy function ($from, $to) returning true|WP_Error; defaults to copy_dir(). Tests inject failures here.
	 * @param array         $options    {
	 *     @type string $installed    Version on disk when it differs from the
	 *                                running code (automatic rollback right
	 *                                after an update, OPS-03).
	 *     @type bool   $save_current Save a verified copy of the installed
	 *                                version first (default true). The
	 *                                automatic rollback skips it: a release
	 *                                that failed its health check is not a
	 *                                useful rollback target.
	 * }
	 * @return array{from:string, to:string, network:bool, reactivation_error?:WP_Error}|WP_Error
	 *         network is whether the plugin was network-active before the
	 *         swap (R61QA-02).
	 *         reactivation_error is set when the files were restored but
	 *         activate_plugin() returned an error (R59UX-02). The plugin can
	 *         be active all the same: check is_plugin_active().
	 */
	public static function rollback_to( $to_version, $copier = null, $options = array() ) {
		$to_version = (string) $to_version;
		// Tight whitelist — only chars semver tags use; never a hidden entry.
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9.\-_]*$/', $to_version ) ) {
			return new WP_Error( 'rollback_invalid_target', __( 'Invalid rollback target.', 'ai-site-connector' ) );
		}
		$copier = $copier ? $copier : 'copy_dir';
		$src    = trailingslashit( self::backup_base_dir() ) . $to_version;
		$dest   = trailingslashit( WP_PLUGIN_DIR ) . 'ai-site-connector';
		$from   = isset( $options['installed'] ) && '' !== (string) $options['installed'] ? (string) $options['installed'] : AI_SITE_CONNECTOR_VERSION;
		$save   = ! isset( $options['save_current'] ) || false !== $options['save_current'];

		if ( is_link( $dest ) ) {
			// Renaming and deleting would act on the link target (often a developer checkout).
			return self::rollback_failed(
				$to_version,
				__( 'The plugin directory is a symbolic link; rollback refused so the link target is never modified. Change versions with your deployment tool instead.', 'ai-site-connector' ),
				'The plugin directory is a symbolic link; rollback refused so the link target is never modified. Change versions with your deployment tool instead.'
			);
		}

		$valid = self::validate_backup( $src, $to_version );
		if ( is_wp_error( $valid ) ) {
			return self::rollback_failed(
				$to_version,
				sprintf(
					/* translators: 1: target version, 2: reason. */
					__( 'Rollback to v%1$s refused: %2$s The installed plugin was not changed.', 'ai-site-connector' ),
					$to_version,
					$valid->get_error_message()
				),
				sprintf(
					'Rollback to v%1$s refused (%2$s). The installed plugin was not changed.',
					$to_version,
					$valid->get_error_code()
				)
			);
		}

		AI_Site_Connector_Audit_Log::record(
			'update_rollback_started',
			array( 'message' => sprintf(
				'Rollback started: v%1$s → v%2$s.',
				$from,
				$to_version
			) )
		);

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$fs = self::filesystem();
		if ( ! $fs ) {
			return self::rollback_failed(
				$to_version,
				__( 'Filesystem unavailable; rollback aborted. The installed plugin was not changed.', 'ai-site-connector' ),
				'Filesystem unavailable; rollback aborted. The installed plugin was not changed.'
			);
		}

		// 1. A verified copy of the version we roll away from, so the operator can re-apply it.
		$rollaway = trailingslashit( self::backup_base_dir() ) . $from;
		if ( $save && true !== self::validate_backup( $rollaway, $from ) ) {
			$saved = self::create_backup( $dest, $from, $copier );
			if ( is_wp_error( $saved ) ) {
				return self::rollback_failed(
					$to_version,
					sprintf(
						/* translators: 1: current version, 2: reason. */
						__( 'Could not save a verified copy of v%1$s (%2$s); rollback aborted. The installed plugin was not changed.', 'ai-site-connector' ),
						$from,
						$saved->get_error_message()
					),
					sprintf(
						'Could not save a verified copy of v%1$s (%2$s); rollback aborted. The installed plugin was not changed.',
						$from,
						$saved->get_error_code()
					)
				);
			}
		}

		// 2. Stage the replacement beside the installed plugin and verify it.
		// Hidden names keep WordPress from listing the directories as plugins.
		$suffix   = wp_generate_password( 8, false );
		$staged   = trailingslashit( WP_PLUGIN_DIR ) . '.ai-site-connector-rollback-' . $suffix;
		$retired  = trailingslashit( WP_PLUGIN_DIR ) . '.ai-site-connector-replaced-' . $suffix;
		$expected = self::file_hashes( $src );
		$copy     = $fs->mkdir( $staged, FS_CHMOD_DIR ) ? call_user_func( $copier, $src, $staged ) : new WP_Error( 'mkdir_failed', __( 'Could not create a staging directory.', 'ai-site-connector' ) );
		if ( is_wp_error( $copy ) || self::file_hashes( $staged ) !== $expected ) {
			$fs->delete( $staged, true );
			$reason = is_wp_error( $copy ) ? $copy->get_error_code() : 'the staged copy does not match the backup';
			return self::rollback_failed(
				$to_version,
				sprintf(
					/* translators: 1: target version, 2: reason. */
					__( 'Could not stage v%1$s (%2$s); rollback aborted. The installed plugin was not changed.', 'ai-site-connector' ),
					$to_version,
					is_wp_error( $copy ) ? $copy->get_error_message() : __( 'the staged copy does not match the backup', 'ai-site-connector' )
				),
				sprintf(
					'Could not stage v%1$s (%2$s); rollback aborted. The installed plugin was not changed.',
					$to_version,
					$reason
				)
			);
		}
		$fs->delete( trailingslashit( $staged ) . self::MANIFEST );

		// 3. Swap by rename. Deactivate silently so no hooks of either version run mid-swap.
		// Record the scope so a network activation is restored as such (#130).
		$activation = AI_Site_Connector_Plugin::activation_state();
		$was_active = $activation['active'];
		if ( $was_active ) {
			deactivate_plugins( AI_SITE_CONNECTOR_BASENAME, true, $activation['network'] ? true : null );
		}
		$swapped  = false;
		$restored = true;
		if ( $fs->move( $dest, $retired ) ) {
			$swapped = $fs->move( $staged, $dest );
			if ( ! $swapped ) {
				$restored = $fs->move( $retired, $dest );
			}
			if ( $swapped || $restored ) {
				self::invalidate_opcache( $dest );
			}
		}
		if ( ! $swapped ) {
			$fs->delete( $staged, true );
			if ( ! $restored ) {
				/* translators: 1: path of the original plugin copy, 2: plugin directory. */
				$restore = __( 'Rollback aborted, and the original plugin could not be moved back automatically. Move %1$s to %2$s to restore it.', 'ai-site-connector' );
				// The admin sees absolute paths to recover by hand; the audit
				// row (forwarded to webhooks) gets content-relative ones (OPS-22)
				// in English (R15-02).
				return self::rollback_failed(
					$to_version,
					sprintf( $restore, $retired, $dest ),
					sprintf(
						'Rollback aborted, and the original plugin could not be moved back automatically. Move %1$s to %2$s to restore it.',
						self::display_path( $retired ),
						self::display_path( $dest )
					)
				);
			}
			AI_Site_Connector_Plugin::restore_activation( $activation, true );
			return self::rollback_failed(
				$to_version,
				sprintf(
					/* translators: %s: current version. */
					__( 'Could not swap the plugin directories; rollback aborted and v%s left in place.', 'ai-site-connector' ),
					$from
				),
				sprintf( 'Could not swap the plugin directories; rollback aborted and v%s left in place.', $from )
			);
		}
		$fs->delete( $retired, true );

		$activate = $was_active ? AI_Site_Connector_Plugin::restore_activation( $activation, true ) : null;
		$error    = is_wp_error( $activate ) ? $activate : null;
		self::record_rollback( $from, $to_version, $error, $error && is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) );

		// Clear the updater's cached release so the Updates card refreshes.
		delete_site_transient( 'ai_site_connector_remote_release' );
		delete_site_transient( 'update_plugins' );

		$result = array(
			'from'    => $from,
			'to'      => $to_version,
			'network' => (bool) $activation['network'],
		);
		if ( $error ) {
			$result['reactivation_error'] = $error;
		}
		return $result;
	}

	/**
	 * Drop the cached bytecode of every PHP file under $dir (R61QA-01).
	 * A rename leaves OPcache serving the files that were there before: for
	 * good with opcache.validate_timestamps=0, else until the next recheck.
	 *
	 * @param string $dir Plugin directory that was just moved into place.
	 */
	private static function invalidate_opcache( $dir ) {
		if ( ! function_exists( 'wp_opcache_invalidate' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( function_exists( 'wp_opcache_invalidate_directory' ) ) { // WordPress 6.2+.
			wp_opcache_invalidate_directory( $dir );
			return;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			// Ignores files that are not PHP.
			wp_opcache_invalidate( $file->getPathname(), true );
		}
	}

	/**
	 * One audit row for a rollback whose files were swapped (R59UX-02):
	 * failed when the plugin was left inactive by a failed reactivation,
	 * else completed. activate_plugin() returns unexpected_output after it
	 * activated the plugin, so an error alone is not a failure.
	 *
	 * @param string        $from       Version rolled away from.
	 * @param string        $to_version Restored version.
	 * @param WP_Error|null $error      Reactivation error, if any.
	 * @param bool          $active     Whether the plugin is active despite $error.
	 */
	private static function record_rollback( $from, $to_version, $error, $active ) {
		if ( $error && ! $active ) {
			AI_Site_Connector_Audit_Log::record(
				'update_rollback_failed',
				array( 'message' => sprintf(
					'Rollback to v%1$s copy OK but reactivation failed: %2$s',
					$to_version,
					$error->get_error_message()
				) )
			);
			return;
		}
		$message = sprintf( 'Rollback completed: v%1$s → v%2$s.', $from, $to_version );
		if ( $error ) {
			$message .= sprintf( ' Reactivation reported: %s', $error->get_error_code() );
		}
		AI_Site_Connector_Audit_Log::record( 'update_rollback_completed', array( 'message' => $message ) );
	}

	/**
	 * @return WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem ? $wp_filesystem : null;
	}

	/**
	 * @param string $version    Version being backed up.
	 * @param string $reason     Translated reason returned to the caller.
	 * @param string $log_reason English reason for the audit row (R15-02).
	 */
	private static function backup_failed( $version, $reason, $log_reason ) {
		AI_Site_Connector_Audit_Log::record(
			'update_backup_failed',
			array( 'message' => sprintf(
				'Pre-update backup failed for v%1$s: %2$s',
				$version,
				$log_reason
			) )
		);
		return new WP_Error( 'backup_failed', (string) $reason );
	}

	/**
	 * Audit rows store English (R14QA-02, R15-02): the caller passes the
	 * translated message for the admin and an English one, without absolute
	 * paths (OPS-22), for the log and webhooks.
	 *
	 * @param string $to_version  Target version.
	 * @param string $message     Translated message returned to the caller.
	 * @param string $log_message English audit-log message.
	 */
	private static function rollback_failed( $to_version, $message, $log_message ) {
		AI_Site_Connector_Audit_Log::record( 'update_rollback_failed', array( 'message' => (string) $log_message ) );
		return new WP_Error( 'rollback_failed', (string) $message );
	}

	/**
	 * A path for audit rows and webhooks without the server's filesystem
	 * layout (OPS-22): relative to the content directory, as
	 * "wp-content/...", or just the base name outside it.
	 *
	 * @param string      $path        Absolute path.
	 * @param string|null $content_dir Content directory; defaults to WP_CONTENT_DIR.
	 * @return string
	 */
	public static function display_path( $path, $content_dir = null ) {
		$path        = wp_normalize_path( (string) $path );
		$content_dir = untrailingslashit( wp_normalize_path( null === $content_dir ? WP_CONTENT_DIR : (string) $content_dir ) );
		if ( '' !== $content_dir && ( $path === $content_dir || 0 === strpos( $path, $content_dir . '/' ) ) ) {
			return 'wp-content' . substr( $path, strlen( $content_dir ) );
		}
		return basename( $path );
	}

	/**
	 * @param string $msg  Notice text.
	 * @param string $type Notice type.
	 * @param string $url  Where to go; the Overview tab by default.
	 */
	private static function redirect_with_flash( $msg, $type, $url = '' ) {
		AI_Site_Connector_Admin_Page::flash_public( (string) $msg, (string) $type );
		wp_safe_redirect( '' !== $url ? $url : AI_Site_Connector_Admin_Page::tab_url( 'overview' ) );
		exit;
	}
}
