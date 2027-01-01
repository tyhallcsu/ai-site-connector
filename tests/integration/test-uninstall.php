<?php
/**
 * Destructive multisite uninstall coverage (COMPAT-07).
 *
 * Run LAST in the disposable multisite CI install, with
 * ASC_IT_FILTER='uninstall multisite:' and the integration runner.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( ! is_multisite() ) {
	return;
}

asc_it(
	'uninstall multisite: preserve by default, honor site opt-in, and wipe the network with the constant',
	function () {
		global $wpdb;
		$original_blog = get_current_blog_id();
		$sites         = array();
		$posts         = array();
		$user_id       = asc_it_user( 'subscriber' );
		$credential    = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'TEST_FAKE_UNINSTALL' ) );
		asc_assert( ! is_wp_error( $credential ), 'could not create synthetic Application Password' );
		$passwords = WP_Application_Passwords::get_user_application_passwords( $user_id );

		$check = static function ( $site_id, $post_id, $wiped, $phase ) use ( $wpdb, $user_id ) {
			switch_to_blog( $site_id );
			try {
				$table = $wpdb->prefix . 'ai_site_connector_log';
				$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				asc_assert_same( ! $wiped, $exists, 'audit table scope for site ' . $site_id );
				asc_assert_same( ! $wiped, null !== get_role( 'ai_site_operator' ), 'operator role scope for site ' . $site_id );
				asc_assert_same( $wiped ? false : 'TEST_FAKE_KEY', get_option( 'ai_site_connector_webhook_secret' ), 'settings scope for site ' . $site_id );
				asc_assert_same( $wiped, false === get_option( 'ai_site_connector_digest_window_end' ), 'digest window scope for site ' . $site_id );
				asc_assert_same( $wiped ? false : 'TEST_FAKE_FLASH', get_transient( 'ai_site_connector_flash_' . $user_id ), 'flash transient scope for site ' . $site_id );
				asc_assert_same( ! $wiped, false !== wp_next_scheduled( 'ai_site_connector_audit_log_prune' ), 'cron scope for site ' . $site_id );
				foreach ( array(
					'ai_site_connector_snapshot_TEST_FAKE_KEY',
					'ai_site_connector_dupscan_TEST_FAKE_KEY',
					'_transient_ai_site_connector_pack_token_TEST_FAKE_KEY',
					'_transient_timeout_ai_site_connector_pack_token_TEST_FAKE_KEY',
					'_transient_ai_site_connector_idem_TEST_FAKE_KEY',
					'_transient_timeout_ai_site_connector_idem_TEST_FAKE_KEY',
					'_transient_asc_rl_TEST_FAKE_KEY',
					'_transient_timeout_asc_rl_TEST_FAKE_KEY',
					'_transient_asc_mcp_tools_seen_TEST_FAKE_KEY',
					'_transient_timeout_asc_mcp_tools_seen_TEST_FAKE_KEY',
					'_transient_ai_site_connector_purge_cooldown',
					'_transient_timeout_ai_site_connector_purge_cooldown',
				) as $option_name ) {
					$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
					asc_assert_same( $wiped ? 0 : 1, $rows, $phase . ': row ' . $option_name . ' for site ' . $site_id );
				}
				$meta = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post_id, '_ai_site_connector_snapshot' ) );
				asc_assert_same( $wiped ? 0 : 1, $meta, 'snapshot index cleanup for site ' . $site_id );
				asc_assert_same( 'TEST_FAKE_UNRELATED', get_option( 'asc_it_unrelated' ), 'unrelated setting preserved' );
				asc_assert( null !== get_post( $post_id ), 'content must survive uninstall' );
			} finally {
				restore_current_blog();
			}
		};

		try {
			asc_assert_same( false, wp_installing(), 'uninstall fixtures require normal runtime context' );
			asc_assert_same( false, (bool) wp_using_ext_object_cache(), 'database transient assertions require the CI core object cache' );
			for ( $i = 0; $i < 2; ++$i ) {
				$was_installing = wp_installing();
				try {
					$site_id = wpmu_create_blog( 'example.org', '/asc-uninstall-' . wp_generate_password( 8, false ) . '/', 'TEST_FAKE_UNINSTALL', $user_id );
				} finally {
					// wpmu_create_blog leaves installation mode enabled. Restore it
					// so set_transient writes database rows, as on an installed site.
					wp_installing( $was_installing );
				}
				asc_assert( ! is_wp_error( $site_id ), 'could not create site fixture' );
				$sites[] = (int) $site_id;
				switch_to_blog( $site_id );
				try {
					AI_Site_Connector_Roles::ensure_role();
					AI_Site_Connector_Audit_Log::install_table();
					delete_option( 'ai_site_connector_wipe_on_uninstall' );
					asc_assert_same( true, update_option( 'ai_site_connector_webhook_secret', 'TEST_FAKE_KEY' ), 'seed webhook setting' );
					asc_assert_same( true, update_option( 'ai_site_connector_digest_window_end', time(), false ), 'seed digest window end' );
					asc_assert_same( true, update_option( 'asc_it_unrelated', 'TEST_FAKE_UNRELATED' ), 'seed unrelated setting' );
					asc_assert_same( true, add_option( 'ai_site_connector_snapshot_TEST_FAKE_KEY', array( 'content' => 'TEST_FAKE_CONTENT' ), '', false ), 'seed snapshot row' );
					asc_assert_same( true, add_option( 'ai_site_connector_dupscan_TEST_FAKE_KEY', array( 123 ), '', false ), 'seed scan row' );
					asc_assert_same( true, set_transient( 'ai_site_connector_pack_token_TEST_FAKE_KEY', 'TEST_FAKE_TOKEN', HOUR_IN_SECONDS ), 'seed token transient' );
					asc_assert_same( true, set_transient( 'ai_site_connector_idem_TEST_FAKE_KEY', array( 'result' => array( 'id' => 1 ) ), HOUR_IN_SECONDS ), 'seed idempotency transient' );
					asc_assert_same( true, set_transient( 'ai_site_connector_flash_' . $user_id, 'TEST_FAKE_FLASH', HOUR_IN_SECONDS ), 'seed flash transient' );
					// R5SEC-20: rate-limit counter, tools/list fingerprint, purge cooldown.
					asc_assert_same( true, set_transient( 'asc_rl_TEST_FAKE_KEY', 3, HOUR_IN_SECONDS ), 'seed rate-limit counter' );
					asc_assert_same( true, set_transient( 'asc_mcp_tools_seen_TEST_FAKE_KEY', 'TEST_FAKE_HASH', HOUR_IN_SECONDS ), 'seed tools/list fingerprint' );
					asc_assert_same( true, set_transient( 'ai_site_connector_purge_cooldown', time() + 60, HOUR_IN_SECONDS ), 'seed purge cooldown' );
					// Network activation already schedules the daily prune on every
					// site (COMPAT-06); replace it so the seed is not a rejected duplicate.
					wp_clear_scheduled_hook( 'ai_site_connector_audit_log_prune' );
					asc_assert_same( true, wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'ai_site_connector_audit_log_prune' ), 'seed prune event' );
					$posts[ $site_id ] = asc_it_post();
					asc_assert( false !== add_post_meta( $posts[ $site_id ], '_ai_site_connector_snapshot', 'TEST_FAKE_KEY' ), 'seed snapshot index' );
				} finally {
					restore_current_blog();
				}
			}
			foreach ( $sites as $site_id ) {
				$check( $site_id, $posts[ $site_id ], false, 'fixture seed' );
			}
			asc_assert_same( true, set_site_transient( 'ai_site_connector_remote_release', 'TEST_FAKE_RELEASE', HOUR_IN_SECONDS ), 'seed network transient' );
			asc_assert_same( true, set_site_transient( 'ai_site_connector_health_token', 'TEST_FAKE_TOKEN', HOUR_IN_SECONDS ), 'seed health token' );
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', AI_SITE_CONNECTOR_BASENAME );
			}

			// With no opt-in, even the network's cached release is preserved.
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			foreach ( $sites as $site_id ) {
				$check( $site_id, $posts[ $site_id ], false, 'default preservation' );
			}

			// An opted-in subsite is found even while uninstall starts on main.
			update_blog_option( $sites[1], 'ai_site_connector_wipe_on_uninstall', true );
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			$check( $sites[0], $posts[ $sites[0] ], false, 'site opt-in' );
			$check( $sites[1], $posts[ $sites[1] ], true, 'site opt-in' );
			asc_assert_same( 'TEST_FAKE_RELEASE', get_site_transient( 'ai_site_connector_remote_release' ), 'site toggle must preserve shared network cache' );
			asc_assert_same( 'TEST_FAKE_TOKEN', get_site_transient( 'ai_site_connector_health_token' ), 'site toggle must preserve the network health token' );
			asc_assert_same( $original_blog, get_current_blog_id(), 'blog context restored after site opt-in' );

			// The explicit configuration constant authorizes every site.
			define( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL', true );
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			foreach ( $sites as $site_id ) {
				$check( $site_id, $posts[ $site_id ], true, 'global opt-in' );
			}
			asc_assert_same( false, get_site_transient( 'ai_site_connector_remote_release' ), 'network cache removed with global opt-in' );
			asc_assert_same( false, get_site_transient( 'ai_site_connector_health_token' ), 'health token removed with global opt-in' );
			asc_assert_same( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", '%' . $wpdb->esc_like( 'ai_site_connector_health_token' ) ) ), 'no health-token rows left in sitemeta' );
			asc_assert_same( $original_blog, get_current_blog_id(), 'blog context restored after global opt-in' );
			asc_assert( (bool) get_userdata( $user_id ), 'user must survive uninstall' );
			asc_assert_same( $passwords, WP_Application_Passwords::get_user_application_passwords( $user_id ), 'Application Passwords must survive uninstall' );
		} finally {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			foreach ( $sites as $site_id ) {
				wpmu_delete_blog( $site_id, true );
			}
			wpmu_delete_user( $user_id );
			delete_site_transient( 'ai_site_connector_remote_release' );
			delete_site_transient( 'ai_site_connector_health_token' );
		}
	}
);
