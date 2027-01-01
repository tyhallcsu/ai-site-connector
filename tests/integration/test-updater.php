<?php
/**
 * Self-updater against real WordPress HTTP: GitHub responses are faked with
 * pre_http_request, so these cases cover the release check, its caching,
 * the requirements WordPress is told about, what is sent to GitHub and the
 * SHA-256 check on the package download (download_url()).
 *
 * The in-plugin "Update now" flow (handle_run_update, #44 reactivation) is
 * exercised end to end by tests/zip-upgrade-smoke.sh, because it replaces
 * the installed plugin and exits.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Run $fn with GitHub faked: $routes maps URL => array( code, body, headers ).
 * A streamed request (download_url) gets the body written to its file.
 * Unrouted URLs fail like an unreachable host. Returns array( result, requests ).
 */
function asc_it_with_fake_github( array $routes, $fn ) {
	$requests = array();
	$fake     = static function ( $preempt, $args, $url ) use ( $routes, &$requests ) {
		$requests[] = array(
			'url'        => $url,
			'user-agent' => isset( $args['user-agent'] ) ? $args['user-agent'] : '',
		);
		if ( ! isset( $routes[ $url ] ) ) {
			return new WP_Error( 'http_request_failed', 'unrouted test URL' );
		}
		list( $code, $body, $headers ) = array_pad( $routes[ $url ], 3, array() );
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body );
		}
		return array(
			'headers'  => $headers,
			'body'     => ! empty( $args['stream'] ) ? '' : $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => ! empty( $args['stream'] ) ? $args['filename'] : null,
		);
	};
	$key  = AI_Site_Connector_Updater::TRANSIENT_KEY;
	$prev = get_site_transient( $key );
	delete_site_transient( $key );
	add_filter( 'pre_http_request', $fake, 10, 3 );
	try {
		$result = $fn();
	} finally {
		remove_filter( 'pre_http_request', $fake, 10 );
		if ( false === $prev ) {
			delete_site_transient( $key );
		} else {
			set_site_transient( $key, $prev, HOUR_IN_SECONDS );
		}
	}
	return array( $result, $requests );
}

function asc_it_fake_release( $version, $assets = null ) {
	$dl = AI_Site_Connector_Updater::DOWNLOAD_BASE . 'v' . $version . '/';
	if ( null === $assets ) {
		$assets = array(
			array(
				'name'                 => 'ai-site-connector-v' . $version . '.zip',
				'browser_download_url' => $dl . 'ai-site-connector-v' . $version . '.zip',
			),
			array(
				'name'                 => 'ai-site-connector-v' . $version . '.zip.sha256',
				'browser_download_url' => $dl . 'ai-site-connector-v' . $version . '.zip.sha256',
			),
		);
	}
	return wp_json_encode(
		array(
			'tag_name'     => 'v' . $version,
			'body'         => 'Fake release for the integration suite.',
			'published_at' => '2026-12-01T00:00:00Z',
			'prerelease'   => false,
			'html_url'     => 'https://github.com/tyhallcsu/ai-site-connector/releases/tag/v' . $version,
			'zipball_url'  => AI_Site_Connector_Updater::API_BASE . 'zipball/v' . $version,
			'assets'       => $assets,
		)
	);
}

asc_it(
	'updater: a newer release is offered with its own readme requirements and no site URL is sent (QA-03, QA-05, COMPAT-11)',
	function () {
		$routes = array(
			AI_Site_Connector_Updater::RELEASES_URL => array( 200, '[' . asc_it_fake_release( '99.0.0' ) . ']' ),
			AI_Site_Connector_Updater::RAW_BASE . 'v99.0.0/readme.txt' => array( 200, "=== AI Site Connector ===\nRequires at least: 6.1\nTested up to: 7.9\nRequires PHP: 8.4\nStable tag: 99.0.0\n\n== Description ==\nx\n" ),
		);
		list( $result, $requests ) = asc_it_with_fake_github(
			$routes,
			function () {
				$remote = AI_Site_Connector_Updater::ensure_check();
				$offer  = AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
				return array( $remote, $offer );
			}
		);
		list( $remote, $offer ) = $result;
		asc_assert( is_array( $remote ) && '99.0.0' === $remote['version'], 'release not parsed: ' . wp_json_encode( $remote ) );
		$item = $offer->response[ AI_SITE_CONNECTOR_BASENAME ];
		asc_assert_same( '8.4', $item->requires_php, 'requires_php offered to WordPress' );
		asc_assert_same( '6.1', $item->requires, 'requires offered to WordPress' );
		asc_assert_same( '7.9', $item->tested, 'tested offered to WordPress' );
		asc_assert_same( AI_Site_Connector_Updater::DOWNLOAD_BASE . 'v99.0.0/ai-site-connector-v99.0.0.zip', $item->package, 'package is the release ZIP' );
		asc_assert_same( 2, count( $requests ), 'requests made' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( $requests as $r ) {
			asc_assert_same( 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION, $r['user-agent'], 'User-Agent for ' . $r['url'] );
			asc_assert( '' === $host || false === strpos( $r['user-agent'], $host ), 'site host sent to GitHub' );
		}
	}
);

asc_it(
	'updater: failed checks are cached for ERROR_TTL with their reason and not retried (QA-02, QA-05)',
	function () {
		$latest = AI_Site_Connector_Updater::RELEASES_URL;
		$cases  = array(
			'rate_limited'   => array( 403, '{"message":"API rate limit exceeded"}', array( 'x-ratelimit-remaining' => '0' ) ),
			'http_500'       => array( 500, '' ),
			'no_release_zip' => array( 200, '[' . asc_it_fake_release( '99.0.0', array() ) . ']' ),
		);
		foreach ( $cases as $code => $route ) {
			list( $result, $requests ) = asc_it_with_fake_github(
				array( $latest => $route ),
				function () {
					$first   = AI_Site_Connector_Updater::ensure_check();
					$error   = AI_Site_Connector_Updater::cached_error();
					$timeout = (int) get_site_option( '_site_transient_timeout_' . AI_Site_Connector_Updater::TRANSIENT_KEY );
					$second  = AI_Site_Connector_Updater::ensure_check();
					return array( $first, $error, $timeout, $second );
				}
			);
			list( $first, $error, $timeout, $second ) = $result;
			asc_assert( null === $first && null === $second, $code . ': a failed check returned a release' );
			asc_assert_same( $code, is_array( $error ) ? $error['error'] : null, $code . ': cached error code' );
			// R19UX-03: when the cached failure expires is kept for the admin screens.
			asc_assert( is_array( $error ) && isset( $error['retry_at'] ) && $error['retry_at'] > time(), $code . ': cached error has no retry time' );
			if ( $timeout > 0 ) {
				asc_assert( $timeout <= time() + AI_Site_Connector_Updater::ERROR_TTL + 5, $code . ': error cached longer than ERROR_TTL' );
			}
			asc_assert_same( 1, count( $requests ), $code . ': the cached error did not stop a second request' );
		}
	}
);

asc_it(
	'updater: the package download is checked against the published SHA-256 (QA-01)',
	function () {
		$zip    = AI_Site_Connector_Updater::DOWNLOAD_BASE . 'v99.0.0/ai-site-connector-v99.0.0.zip';
		$good   = 'PK integration fake package';
		$routes = array(
			$zip             => array( 200, $good ),
			$zip . '.sha256' => array( 200, hash( 'sha256', $good ) . "  ai-site-connector-v99.0.0.zip\n" ),
		);
		list( $file ) = asc_it_with_fake_github(
			$routes,
			function () use ( $zip ) {
				return AI_Site_Connector_Updater::verify_package( false, $zip );
			}
		);
		asc_assert( is_string( $file ) && file_exists( $file ), 'verified package not returned: ' . ( is_wp_error( $file ) ? $file->get_error_code() : wp_json_encode( $file ) ) );
		asc_assert_same( $good, file_get_contents( $file ), 'package contents' );
		wp_delete_file( $file );

		$routes[ $zip ] = array( 200, 'PK tampered package' );
		list( $bad, $requests ) = asc_it_with_fake_github(
			$routes,
			function () use ( $zip ) {
				return AI_Site_Connector_Updater::verify_package( false, $zip );
			}
		);
		asc_assert( is_wp_error( $bad ) && 'ai_site_connector_checksum_mismatch' === $bad->get_error_code(), 'tampered package accepted' );
		foreach ( $requests as $r ) {
			asc_assert_same( 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION, $r['user-agent'], 'download User-Agent for ' . $r['url'] );
		}

		unset( $routes[ $zip . '.sha256' ] );
		list( $missing, $requests ) = asc_it_with_fake_github(
			$routes,
			function () use ( $zip ) {
				return AI_Site_Connector_Updater::verify_package( false, $zip );
			}
		);
		asc_assert( is_wp_error( $missing ) && 'ai_site_connector_checksum_unavailable' === $missing->get_error_code(), 'package without a checksum accepted' );
		asc_assert_same( array( $zip . '.sha256' ), wp_list_pluck( $requests, 'url' ), 'package downloaded although its checksum was unavailable' );

		asc_assert_same( false, AI_Site_Connector_Updater::verify_package( false, 'https://downloads.wordpress.org/plugin/hello-dolly.zip' ), 'another plugin package was intercepted' );
	}
);

asc_it(
	'updater: source_selection renames a package that extracts to another folder (QA-32)',
	function () {
		global $wp_filesystem;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		asc_assert( is_object( $wp_filesystem ), 'WP_Filesystem unavailable' );

		$root = trailingslashit( get_temp_dir() ) . 'asc-it-source-' . wp_generate_password( 8, false );
		$hook = array( 'plugin' => AI_SITE_CONNECTOR_BASENAME );
		wp_mkdir_p( $root . '/ai-site-connector-main' );
		file_put_contents( $root . '/ai-site-connector-main/ai-site-connector.php', '<?php // new' );
		// A leftover folder with the target name is replaced, not merged.
		wp_mkdir_p( $root . '/ai-site-connector' );
		file_put_contents( $root . '/ai-site-connector/stale.txt', 'stale' );
		try {
			$result = AI_Site_Connector_Updater::source_selection( $root . '/ai-site-connector-main/', $root, null, $hook );
			asc_assert_same( trailingslashit( $root . '/ai-site-connector' ), $result, 'renamed source' );
			asc_assert( file_exists( $root . '/ai-site-connector/ai-site-connector.php' ), 'plugin file not moved' );
			asc_assert( ! file_exists( $root . '/ai-site-connector/stale.txt' ), 'leftover folder merged into the new source' );
			asc_assert( ! file_exists( $root . '/ai-site-connector-main' ), 'old folder left behind' );

			// Correctly named source, and other plugins' packages, are untouched.
			asc_assert_same( $result, AI_Site_Connector_Updater::source_selection( $result, $root, null, $hook ), 'correct name changed' );
			asc_assert_same( $root . '/other/', AI_Site_Connector_Updater::source_selection( $root . '/other/', $root, null, array( 'plugin' => 'hello-dolly/hello.php' ) ), 'another plugin renamed' );
			asc_assert_same( $root . '/other/', AI_Site_Connector_Updater::source_selection( $root . '/other/', $root, null, array() ), 'install without a plugin renamed' );
		} finally {
			$wp_filesystem->delete( $root, true );
		}
		asc_assert( ! file_exists( $root ), 'fixture not cleaned up' );
	}
);

asc_it(
	'updater: orphaned update-check event and release cache are cleared without the updater (OPS-18)',
	function () {
		$hook = AI_Site_Connector_Plugin::UPDATER_CRON_HOOK;
		$key  = AI_Site_Connector_Plugin::UPDATER_TRANSIENT;
		asc_assert_same( AI_Site_Connector_Updater::CRON_HOOK, $hook, 'cron hook name' );
		asc_assert_same( AI_Site_Connector_Updater::TRANSIENT_KEY, $key, 'transient name' );

		$had_event = wp_next_scheduled( $hook );
		$prev      = get_site_transient( $key );
		try {
			wp_clear_scheduled_hook( $hook );
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
			set_site_transient( $key, array( 'error' => 'asc_it_marker', 'cached_at' => time() ), HOUR_IN_SECONDS );

			AI_Site_Connector_Plugin::clear_orphaned_updater_state();
			asc_assert( false === wp_next_scheduled( $hook ), 'update-check event still scheduled' );
			asc_assert( false === get_site_transient( $key ), 'cached release left behind' );

			// No event: the cache is left alone (nothing to clean up).
			set_site_transient( $key, array( 'error' => 'asc_it_marker', 'cached_at' => time() ), HOUR_IN_SECONDS );
			AI_Site_Connector_Plugin::clear_orphaned_updater_state();
			$kept = get_site_transient( $key );
			asc_assert( is_array( $kept ) && 'asc_it_marker' === $kept['error'], 'cache cleared without an orphaned event' );
		} finally {
			wp_clear_scheduled_hook( $hook );
			delete_site_transient( $key );
			if ( $had_event ) {
				wp_schedule_event( $had_event, 'daily', $hook );
			}
			if ( false !== $prev ) {
				set_site_transient( $key, $prev, HOUR_IN_SECONDS );
			}
		}
	}
);

asc_it(
	'updater: an incomplete update reports the reason the real upgrader skin collected (R5UX-08)',
	function () {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$reason = new ReflectionMethod( 'AI_Site_Connector_Updater', 'incomplete_update_reason' );
		if ( PHP_VERSION_ID < 80100 ) {
			$reason->setAccessible( true );
		}

		$skin = new WP_Ajax_Upgrader_Skin();
		$skin->error( new WP_Error( 'folder_exists', 'Destination folder already exists.' ) );
		asc_assert_same( 'Destination folder already exists.', $reason->invoke( null, $skin ), 'Ajax skin error' );

		$skin = new Automatic_Upgrader_Skin();
		$skin->feedback( 'Could not create directory.' );
		asc_assert_same( 'Could not create directory.', $reason->invoke( null, $skin ), 'Automatic skin message' );

		asc_assert_same( 'Update reported no result; check error log.', $reason->invoke( null, new Automatic_Upgrader_Skin() ), 'fallback' );

		$url = AI_Site_Connector_Updater::update_audit_url();
		asc_assert( false !== strpos( $url, 'tab=audit' ) && false !== strpos( $url, 'filter_action=update_failed' ), 'audit link filters to update_failed' );
	}
);

/**
 * Run the private auto_rollback() up to its redirect.
 *
 * @return array{location:string, rows:string[]} Redirect target and the
 *         update_* audit actions it recorded.
 */
function asc_it_auto_rollback( $from_version, $to_version, array $activation ) {
	global $wpdb;
	$table    = AI_Site_Connector_Audit_Log::table_name();
	$location = '';
	$stop     = static function ( $url ) use ( &$location ) {
		$location = (string) $url;
		throw new RuntimeException( 'asc_r60qa01_redirect' );
	};
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$last = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
	$run  = new ReflectionMethod( 'AI_Site_Connector_Updater', 'auto_rollback' );
	if ( PHP_VERSION_ID < 80100 ) {
		$run->setAccessible( true );
	}
	add_filter( 'wp_redirect', $stop, PHP_INT_MIN );
	try {
		$run->invoke( null, $from_version, $to_version, 'asc_it_reason', $activation );
	} catch ( RuntimeException $e ) {
		if ( 'asc_r60qa01_redirect' !== $e->getMessage() ) {
			throw $e;
		}
	} finally {
		remove_filter( 'wp_redirect', $stop, PHP_INT_MIN );
	}
	return array(
		'location' => $location,
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		'rows'     => $wpdb->get_col( $wpdb->prepare( "SELECT action FROM {$table} WHERE id > %d AND action LIKE %s ORDER BY id ASC", $last, 'update\_%' ) ),
	);
}

asc_it(
	'updater: an automatic rollback is reported as restored only when the plugin is active (R60QA-01)',
	function () {
		$version  = AI_SITE_CONNECTOR_VERSION;
		$base     = AI_Site_Connector_Backup_Manager::backup_base_dir();
		$plugin   = asc_it_plugin_dir();
		$current  = $base . '/' . $version;
		$had_curr = file_exists( $current );
		$before   = AI_Site_Connector_Backup_Manager::file_hashes( $plugin );
		$target   = $base . '/0.0.13';
		$state    = AI_Site_Connector_Plugin::activation_state();
		$print    = static function () {
			echo 'asc_it activation output';
		};
		$hook     = 'activate_' . AI_SITE_CONNECTOR_BASENAME;
		try {
			if ( true !== AI_Site_Connector_Backup_Manager::validate_backup( $current, $version ) ) {
				asc_assert_same( true, AI_Site_Connector_Backup_Manager::create_backup( $plugin, $version ), 'backup of the running version' );
			}
			// activate_plugin() refuses a plugin that needs a newer PHP.
			asc_it_copy_plugin_as( $target, '0.0.13' );
			$main = $target . '/ai-site-connector.php';
			file_put_contents( $main, preg_replace( '/^(\s*\*\s*Requires PHP:\s*)\S+/m', '${1}99.0', (string) file_get_contents( $main ), 1 ) );

			$run = asc_it_auto_rollback( '0.0.13', $version, $state );
			asc_assert( ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'fixture was reactivated' );
			asc_assert( ! in_array( 'update_auto_rollback', $run['rows'], true ), 'inactive plugin logged as restored' );
			asc_assert_same( 'update_rollback_failed', end( $run['rows'] ), 'last audit row' );
			asc_assert( false !== strpos( $run['location'], 'plugins.php?plugin_status=inactive' ), 'lands on ' . $run['location'] );

			// The plugin is inactive now, as after a failed re-activation. The
			// good version comes back active although activation prints text.
			wp_cache_delete( 'plugins', 'plugins' );
			add_action( $hook, $print );
			$run = asc_it_auto_rollback( $version, '0.0.13', $state );
			asc_assert( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ), 'plugin inactive after the rollback' );
			asc_assert_same( 'update_auto_rollback', end( $run['rows'] ), 'last audit row of the working rollback' );
			asc_assert( false !== strpos( $run['location'], 'asc_update_check=1' ), 'lands on ' . $run['location'] );
		} finally {
			remove_action( $hook, $print );
			// Put the original files and activation back.
			if ( AI_Site_Connector_Backup_Manager::file_hashes( $plugin ) !== $before && true === AI_Site_Connector_Backup_Manager::validate_backup( $current, $version ) ) {
				AI_Site_Connector_Backup_Manager::rollback_to( $version, null, array( 'save_current' => false ) );
			}
			wp_cache_delete( 'plugins', 'plugins' );
			if ( ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) ) {
				AI_Site_Connector_Plugin::restore_activation( $state, true );
			}
			AI_Site_Connector_Admin_Page::consume_flash_public();
			asc_it_rmtree( $target );
			if ( ! $had_curr ) {
				asc_it_rmtree( $current );
			}
		}
		asc_assert_same( $before, AI_Site_Connector_Backup_Manager::file_hashes( $plugin ), 'restored files differ from the original' );
	}
);
