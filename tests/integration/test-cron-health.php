<?php
/**
 * Plugin scheduler diagnostics use actual WordPress events (OPS-12).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'cron health: overdue, missing, optional and future plugin events (OPS-12)',
	function () {
		$cron = get_option( 'cron' );
		$options = array(
			AI_Site_Connector_Audit_Digest::CADENCE_OPTION => get_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION ),
			AI_Site_Connector_Audit_Webhook::URL_OPTION => get_option( AI_Site_Connector_Audit_Webhook::URL_OPTION ),
			AI_Site_Connector_Audit_Webhook::QUEUE_OPTION => get_option( AI_Site_Connector_Audit_Webhook::QUEUE_OPTION ),
		);
		try {
			$hooks = array_keys( AI_Site_Connector_Diagnostics::cron_health()['events'] );
			foreach ( $hooks as $hook ) {
				wp_clear_scheduled_hook( $hook );
			}
			update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'off' );
			update_option( AI_Site_Connector_Audit_Webhook::URL_OPTION, '' );
			update_option( AI_Site_Connector_Audit_Webhook::QUEUE_OPTION, array() );
			$report = AI_Site_Connector_Diagnostics::cron_health();
			asc_assert_same( false, $report['next_audit_prune'], 'legacy field retained' );
			asc_assert_same( 'missing', $report['events'][ AI_Site_Connector_App_Password_Meta::CRON_HOOK ]['status'], 'missing expiry sweep' );
			asc_assert_same( 'not_required', $report['events'][ AI_Site_Connector_Audit_Webhook::DRAIN_HOOK ]['status'], 'idle webhook is not broken' );
			asc_assert_same( 'not_required', $report['events'][ AI_Site_Connector_Audit_Digest::CRON_HOOK ]['status'], 'disabled digest is not broken' );
			if ( class_exists( 'AI_Site_Connector_Updater' ) ) {
				asc_assert_same( AI_Site_Connector_Updater::is_disabled() ? 'not_required' : 'missing', $report['events'][ AI_Site_Connector_Updater::CRON_HOOK ]['status'], 'updater kill switch respected' );
			}
			update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'daily' );
			update_option( AI_Site_Connector_Audit_Webhook::URL_OPTION, 'https://example.org/test-webhook' );
			update_option( AI_Site_Connector_Audit_Webhook::QUEUE_OPTION, array( array( 'id' => 1, 'attempts' => 0, 'next' => time() - 900 ) ) );
			$report = AI_Site_Connector_Diagnostics::cron_health();
			asc_assert( in_array( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK, $report['missing_events'], true ), 'queued webhook needs drain' );
			asc_assert( in_array( AI_Site_Connector_Audit_Digest::CRON_HOOK, $report['missing_events'], true ), 'enabled digest needs event' );
			foreach ( $hooks as $hook ) {
				wp_schedule_single_event( time() - 900, $hook );
			}
			$report = AI_Site_Connector_Diagnostics::cron_health();
			asc_assert_same( $hooks, $report['overdue_events'], 'all overdue plugin hooks listed' );
			asc_assert_same( array(), $report['missing_events'], 'scheduled hooks are present' );
			foreach ( $report['events'] as $event ) {
				asc_assert( $event['overdue_seconds'] >= 900, 'lateness in seconds' );
			}
			foreach ( $hooks as $hook ) {
				wp_clear_scheduled_hook( $hook );
				wp_schedule_single_event( time() + 3600, $hook );
			}
			$report = AI_Site_Connector_Diagnostics::cron_health();
			asc_assert_same( array(), $report['overdue_events'], 'future events healthy' );
			asc_assert_same( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, $report['disabled'], 'external scheduler setting is informational' );
			wp_clear_scheduled_hook( AI_Site_Connector_Audit_Log::CRON_HOOK );
			wp_schedule_single_event( time() - 30, AI_Site_Connector_Audit_Log::CRON_HOOK );
			asc_assert_same( array(), AI_Site_Connector_Diagnostics::cron_health()['overdue_events'], 'short scheduling delay is within grace' );
		} finally {
			update_option( 'cron', $cron );
			foreach ( $options as $key => $value ) {
				if ( false === $value ) {
					delete_option( $key );
				} else {
					update_option( $key, $value );
				}
			}
		}
	}
);
