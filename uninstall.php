<?php
/**
 * AI Site Connector — uninstall hook.
 *
 * Runs ONLY when the plugin is deleted via WP admin or `wp plugin uninstall`.
 * Does NOT run on simple deactivation. Default behavior: PRESERVE all plugin
 * state — audit log table, AI Site Operator role, options, AI user, and any
 * Application Passwords minted while the plugin was active. Operators who
 * want a true clean removal must opt in via either:
 *
 *   1. The "Wipe data on uninstall" toggle on Tools → AI Site Connector → Audit, OR
 *   2. A wp-config.php constant:
 *        define( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL', true );
 *
 * On multisite, the toggle applies only to the site where it is saved. The
 * wp-config.php constant opts in every site. Sites without opt-in retain data.
 *
 * A wipe also removes the pre-update plugin backups under
 * wp-content/upgrade-backups/ai-site-connector (network-wide, so only with the
 * constant on multisite).
 *
 * Even when opted in, this script intentionally does NOT delete:
 *   - The dedicated AI user (may own content; deletion is the operator's call)
 *   - Application Passwords (managed by WP core; revoke via `wp user
 *     application-password delete` or the user's profile screen)
 *
 * @package AI_Site_Connector
 */

// WP core defines this constant before requiring uninstall.php — bail on
// direct access and on any other entry path.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$ai_site_connector_wipe_all = defined( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL' ) && AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL;

// Evaluate the saved toggle in each site's context: a site administrator's
// opt-in must not erase another site's records during network removal.
$ai_site_connector_wipe_site = static function () use ( $ai_site_connector_wipe_all ) {
	if ( ! $ai_site_connector_wipe_all && ! get_option( 'ai_site_connector_wipe_on_uninstall', false ) ) {
		return false;
	}

	global $wpdb;

	// 1. Drop the audit log table. After this, any record() calls that somehow
	// fire will silently no-op against a missing table — which is fine, we're
	// uninstalling.
	$ai_site_connector_table = $wpdb->prefix . 'ai_site_connector_log';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall path.
	$wpdb->query( "DROP TABLE IF EXISTS `{$ai_site_connector_table}`" );

	// 2. Remove the custom role. Capabilities revert to whatever WP core defines
	// for the slug (which is nothing for our slug — the role just disappears).
	remove_role( 'ai_site_operator' );

	// 3. Delete every option we own.
	delete_option( 'ai_site_connector_db_version' );
	delete_option( 'ai_site_connector_log_retention_days' );
	delete_option( 'ai_site_connector_wipe_on_uninstall' );
	delete_option( 'ai_site_connector_disabled' );
	// Settings and policy (#116): a wipe must reinstall to the conservative
	// defaults, not the old tool permissions or delivery targets. Per-password
	// restriction meta stays with the preserved Application Passwords.
	foreach ( array(
		'ai_site_connector_tool_permissions',
		'ai_site_connector_read_only_mode',
		'ai_site_connector_switches_cover_core',
		'ai_site_connector_webhook_url',
		'ai_site_connector_webhook_secret',
		'ai_site_connector_webhook_format',
		'ai_site_connector_webhook_event_filter',
		'ai_site_connector_webhook_queue',
		'ai_site_connector_digest_cadence',
		'ai_site_connector_digest_recipients',
		'ai_site_connector_onboarding_completed',
		'ai_site_connector_last_request_at',
		'ai_site_connector_operator_caps_hash',
		'ai_site_connector_cloudflare_api_token',
		'ai_site_connector_cloudflare_zone_id',
		'ai_site_connector_snaplock',
	) as $ai_site_connector_option ) {
		delete_option( $ai_site_connector_option );
	}
	delete_transient( 'ai_site_connector_openapi_cache' );
	// Unused one-time connection-pack download tokens (each holds a plaintext
	// Application Password). They are site transients: options on single site,
	// sitemeta on multisite (SEC-10). Legacy per-site rows live in this site's
	// options. The network rows are credentials, not shared cache, and cannot
	// be redeemed once the plugin is removed, so any opt-in clears them.
	require_once __DIR__ . '/includes/class-connection-pack-token.php';
	AI_Site_Connector_Connection_Pack_Token::purge_all();
	// Content-update rollback snapshots (copies of post content) and their index rows.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ai_site_connector_snapshot_' ) . '%' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_ai_site_connector_snapshot' ) );
	// Unfinished duplicate-scan states (attachment IDs and filenames).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ai_site_connector_dupscan_' ) . '%' ) );
	// Stored idempotency-key results (FEAT-23): copies of tool results.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_ai_site_connector_idem_' ) . '%', $wpdb->esc_like( '_transient_timeout_ai_site_connector_idem_' ) . '%' ) );

	// 4. Unschedule the daily prune (deactivation already did this, but if
	// uninstall is called without prior deactivation — possible via wp-cli's
	// `wp plugin uninstall --deactivate` order in some setups — clear it now).
	$ai_site_connector_next = wp_next_scheduled( 'ai_site_connector_audit_log_prune' );
	if ( $ai_site_connector_next ) {
		wp_unschedule_event( $ai_site_connector_next, 'ai_site_connector_audit_log_prune' );
	}
	wp_clear_scheduled_hook( 'ai_site_connector_audit_log_prune' );
	foreach ( array( 'ai_site_connector_audit_digest', 'ai_site_connector_update_check', 'ai_site_connector_app_password_sweep', 'ai_site_connector_webhook_deliver', 'ai_site_connector_webhook_drain' ) as $ai_site_connector_hook ) {
		wp_clear_scheduled_hook( $ai_site_connector_hook );
	}

	// 5. Clear any flash transients we may have left behind.
	foreach ( get_users( array( 'fields' => array( 'ID' ) ) ) as $ai_site_connector_user ) {
		delete_transient( 'ai_site_connector_flash_' . (int) $ai_site_connector_user->ID );
	}

	return true;
};

if ( is_multisite() ) {
	// Fetch IDs in bounded batches; never load the entire network into memory.
	$ai_site_connector_offset = 0;
	do {
		$ai_site_connector_sites = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $ai_site_connector_offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);
		foreach ( $ai_site_connector_sites as $ai_site_connector_site_id ) {
			switch_to_blog( (int) $ai_site_connector_site_id );
			try {
				$ai_site_connector_wipe_site();
			} finally {
				restore_current_blog();
			}
		}
		$ai_site_connector_offset += 100;
	} while ( 100 === count( $ai_site_connector_sites ) );
} else {
	$ai_site_connector_wipe_all = $ai_site_connector_wipe_site();
}

// Shared caches belong to the network. Clear them only for a global wipe
// (or the opted-in single site), never because one subsite opted in.
if ( $ai_site_connector_wipe_all ) {
	delete_site_transient( 'ai_site_connector_openapi_cache' ); // Network-wide copy written before 0.12.5.
	delete_site_transient( 'ai_site_connector_remote_release' );

	// Pre-update plugin backups (OPS-06): old copies of the plugin code. They
	// belong to the network, so only a global wipe (or the opted-in single
	// site) removes them. Symbolic links are unlinked, never followed.
	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$ai_site_connector_backups = rtrim( WP_CONTENT_DIR, '/\\' ) . '/upgrade-backups/ai-site-connector';
		if ( is_link( $ai_site_connector_backups ) ) {
			unlink( $ai_site_connector_backups ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		} elseif ( is_dir( $ai_site_connector_backups ) ) {
			$ai_site_connector_items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $ai_site_connector_backups, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $ai_site_connector_items as $ai_site_connector_item ) {
				$ai_site_connector_path = $ai_site_connector_item->getPathname();
				if ( $ai_site_connector_item->isDir() && ! $ai_site_connector_item->isLink() ) {
					@rmdir( $ai_site_connector_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				} else {
					@unlink( $ai_site_connector_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
			@rmdir( $ai_site_connector_backups ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		// Remove the shared parent only when nothing but our index.php is left.
		$ai_site_connector_parent = dirname( $ai_site_connector_backups );
		$ai_site_connector_left   = is_dir( $ai_site_connector_parent ) ? array_diff( (array) scandir( $ai_site_connector_parent ), array( '.', '..', 'index.php' ) ) : array( 'x' );
		if ( array() === $ai_site_connector_left ) {
			@unlink( $ai_site_connector_parent . '/index.php' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			@rmdir( $ai_site_connector_parent ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}

unset(
	$ai_site_connector_wipe_all,
	$ai_site_connector_wipe_site,
	$ai_site_connector_offset,
	$ai_site_connector_sites,
	$ai_site_connector_site_id,
	$ai_site_connector_backups,
	$ai_site_connector_items,
	$ai_site_connector_item,
	$ai_site_connector_path,
	$ai_site_connector_parent,
	$ai_site_connector_left
);
