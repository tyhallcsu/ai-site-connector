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

		$check = static function ( $site_id, $post_id, $wiped ) use ( $wpdb, $user_id ) {
			switch_to_blog( $site_id );
			try {
				$table = $wpdb->prefix . 'ai_site_connector_log';
				$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				asc_assert_same( ! $wiped, $exists, 'audit table scope for site ' . $site_id );
				asc_assert_same( ! $wiped, null !== get_role( 'ai_site_operator' ), 'operator role scope for site ' . $site_id );
				asc_assert_same( $wiped ? false : 'TEST_FAKE_KEY', get_option( 'ai_site_connector_webhook_secret' ), 'settings scope for site ' . $site_id );
				asc_assert_same( $wiped ? false : 'TEST_FAKE_FLASH', get_transient( 'ai_site_connector_flash_' . $user_id ), 'flash transient scope for site ' . $site_id );
				asc_assert_same( ! $wiped, false !== wp_next_scheduled( 'ai_site_connector_audit_log_prune' ), 'cron scope for site ' . $site_id );
				$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s)", 'ai_site_connector_snapshot_TEST_FAKE_KEY', 'ai_site_connector_dupscan_TEST_FAKE_KEY', '_transient_ai_site_connector_pack_token_TEST_FAKE_KEY' ) );
				asc_assert_same( $wiped ? 0 : 3, $rows, 'snapshot/scan/token cleanup for site ' . $site_id );
				$meta = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post_id, '_ai_site_connector_snapshot' ) );
				asc_assert_same( $wiped ? 0 : 1, $meta, 'snapshot index cleanup for site ' . $site_id );
				asc_assert_same( 'TEST_FAKE_UNRELATED', get_option( 'asc_it_unrelated' ), 'unrelated setting preserved' );
				asc_assert( null !== get_post( $post_id ), 'content must survive uninstall' );
			} finally {
				restore_current_blog();
			}
		};

		try {
			for ( $i = 0; $i < 2; ++$i ) {
				$site_id = wpmu_create_blog( 'example.org', '/asc-uninstall-' . wp_generate_password( 8, false ) . '/', 'TEST_FAKE_UNINSTALL', $user_id );
				asc_assert( ! is_wp_error( $site_id ), 'could not create site fixture' );
				$sites[] = (int) $site_id;
				switch_to_blog( $site_id );
				try {
					AI_Site_Connector_Roles::ensure_role();
					AI_Site_Connector_Audit_Log::install_table();
					delete_option( 'ai_site_connector_wipe_on_uninstall' );
					update_option( 'ai_site_connector_webhook_secret', 'TEST_FAKE_KEY' );
					update_option( 'asc_it_unrelated', 'TEST_FAKE_UNRELATED' );
					add_option( 'ai_site_connector_snapshot_TEST_FAKE_KEY', array( 'content' => 'TEST_FAKE_CONTENT' ), '', false );
					add_option( 'ai_site_connector_dupscan_TEST_FAKE_KEY', array( 123 ), '', false );
					set_transient( 'ai_site_connector_pack_token_TEST_FAKE_KEY', 'TEST_FAKE_TOKEN', HOUR_IN_SECONDS );
					set_transient( 'ai_site_connector_flash_' . $user_id, 'TEST_FAKE_FLASH', HOUR_IN_SECONDS );
					wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'ai_site_connector_audit_log_prune' );
					$posts[ $site_id ] = asc_it_post();
					add_post_meta( $posts[ $site_id ], '_ai_site_connector_snapshot', 'TEST_FAKE_KEY' );
				} finally {
					restore_current_blog();
				}
			}
			set_site_transient( 'ai_site_connector_remote_release', 'TEST_FAKE_RELEASE', HOUR_IN_SECONDS );
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', AI_SITE_CONNECTOR_BASENAME );
			}

			// With no opt-in, even the network's cached release is preserved.
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			foreach ( $sites as $site_id ) {
				$check( $site_id, $posts[ $site_id ], false );
			}

			// An opted-in subsite is found even while uninstall starts on main.
			update_blog_option( $sites[1], 'ai_site_connector_wipe_on_uninstall', true );
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			$check( $sites[0], $posts[ $sites[0] ], false );
			$check( $sites[1], $posts[ $sites[1] ], true );
			asc_assert_same( 'TEST_FAKE_RELEASE', get_site_transient( 'ai_site_connector_remote_release' ), 'site toggle must preserve shared network cache' );
			asc_assert_same( $original_blog, get_current_blog_id(), 'blog context restored after site opt-in' );

			// The explicit configuration constant authorizes every site.
			define( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL', true );
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			foreach ( $sites as $site_id ) {
				$check( $site_id, $posts[ $site_id ], true );
			}
			asc_assert_same( false, get_site_transient( 'ai_site_connector_remote_release' ), 'network cache removed with global opt-in' );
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
		}
	}
);
