<?php
/**
 * Deactivation unschedules the webhook drain (QAL-25, SEC2-21).
 *
 * Runs the real AI_Site_Connector_Plugin::deactivate(). The cron array and
 * the webhook options are restored afterwards, so later cases still see the
 * plugin's scheduled events.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'lifecycle: deactivation clears the webhook drain, including one scheduled by the deactivation record (QAL-25)',
	function () {
		$cron    = _get_cron_array();
		$options = array(
			AI_Site_Connector_Audit_Webhook::URL_OPTION    => 'https://webhook.example.org/hook',
			AI_Site_Connector_Audit_Webhook::SECRET_OPTION => 'TEST_FAKE_SECRET',
			AI_Site_Connector_Audit_Webhook::FORMAT_OPTION => 'generic',
			AI_Site_Connector_Audit_Webhook::FILTER_OPTION => array( 'plugin_deactivated' ),
			AI_Site_Connector_Audit_Webhook::QUEUE_OPTION  => null,
		);
		$prev = array();
		foreach ( $options as $name => $value ) {
			$prev[ $name ] = get_option( $name, null );
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value, false );
			}
		}
		$block = static function () {
			return new WP_Error( 'asc_it_blocked', 'TEST_FAKE: no network in this case' );
		};
		$allow = static function ( $allowed, $host ) {
			return 'webhook.example.org' === $host ? true : $allowed;
		};
		add_filter( 'pre_http_request', $block );
		add_filter( 'ai_site_connector_url_guard_allow_host', $allow, 10, 2 );
		$scheduled = array();
		$recorded  = static function ( $row_id, $action ) use ( &$scheduled ) {
			if ( 'plugin_deactivated' === $action ) {
				$scheduled[] = wp_next_scheduled( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK );
			}
		};
		add_action( 'ai_site_connector_audit_recorded', $recorded, 1000, 2 );
		try {
			wp_schedule_single_event( time() + 600, AI_Site_Connector_Audit_Webhook::DRAIN_HOOK );
			wp_schedule_single_event( time() + 600, AI_Site_Connector_Audit_Webhook::DELIVERY_HOOK, array( 1 ) );
			asc_assert( false !== wp_next_scheduled( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK ), 'fixture drain event scheduled' );

			AI_Site_Connector_Plugin::deactivate();

			asc_assert_same( false, wp_next_scheduled( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK ), 'drain event left scheduled after deactivation' );
			asc_assert_same( false, wp_next_scheduled( AI_Site_Connector_Audit_Webhook::DELIVERY_HOOK, array( 1 ) ), 'legacy delivery event left scheduled after deactivation' );
			asc_assert_same( 1, count( $scheduled ), 'plugin_deactivated recorded once' );
			asc_assert( false !== $scheduled[0], 'the deactivation record schedules a drain, so the clear must come after it' );
		} finally {
			remove_action( 'ai_site_connector_audit_recorded', $recorded, 1000 );
			remove_filter( 'pre_http_request', $block );
			remove_filter( 'ai_site_connector_url_guard_allow_host', $allow, 10 );
			foreach ( $prev as $name => $value ) {
				if ( null === $value ) {
					delete_option( $name );
				} else {
					update_option( $name, $value, false );
				}
			}
			_set_cron_array( $cron );
		}
	}
);
