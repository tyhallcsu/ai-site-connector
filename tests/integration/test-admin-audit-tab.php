<?php
/**
 * Audit tab layout and per-row details (R5UX-19, R5UX-23). Renders the tab
 * in-process as the admin user through asc_it_render_admin_tab() from
 * test-admin-ui.php (every test file loads before any case runs).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Render the Audit tab filtered to one action.
 *
 * @param string $action Audit action to filter on.
 * @return string
 */
function asc_it_render_audit_for_action( $action ) {
	$previous                = isset( $_GET['filter_action'] ) ? $_GET['filter_action'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Test helper saves and restores the raw value.
	$_GET['filter_action'] = $action;
	try {
		return asc_it_render_admin_tab( 'audit' );
	} finally {
		if ( null === $previous ) {
			unset( $_GET['filter_action'] );
		} else {
			$_GET['filter_action'] = $previous;
		}
	}
}

asc_it(
	'audit tab: filter and log render before the settings cards (R5UX-19)',
	function () {
		$html = asc_it_render_admin_tab( 'audit' );
		$log  = strpos( $html, 'class="asc-filter-form"' );
		$tbl  = strpos( $html, 'Recent audit events' );
		$jump = strpos( $html, 'href="#asc-audit-settings"' );
		$sect = strpos( $html, 'id="asc-audit-settings"' );
		asc_assert( false !== $log && false !== $tbl && false !== $jump && false !== $sect, 'filter form, log, jump link and settings section all render' );
		asc_assert( $jump < $log && $log < $tbl && $tbl < $sect, 'order is jump link, filter, log, settings' );
		foreach ( array( 'Email digest', 'Webhook forwarder', 'Retention', 'Plugin removal' ) as $card ) {
			$pos = strpos( $html, '<h2>' . $card . '</h2>' );
			asc_assert( false !== $pos, $card . ' card renders' );
			asc_assert( $pos > $sect, $card . ' card sits in the Audit settings section, after the log' );
		}
		// Every settings form still posts its own action.
		foreach ( array( 'ai_site_connector_save_digest_settings', 'ai_site_connector_send_test_digest', 'ai_site_connector_save_webhook', 'ai_site_connector_save_retention', 'ai_site_connector_prune_log', 'ai_site_connector_save_uninstall_pref', 'ai_site_connector_export_audit_csv' ) as $action ) {
			asc_assert( false !== strpos( $html, 'name="action" value="' . $action . '"' ), $action . ' form still present' );
		}
		foreach ( array( 'name="digest_cadence"', 'name="digest_recipients"', 'name="webhook_url"', 'name="retention_days"', 'name="ai_wipe_on_uninstall"' ) as $field ) {
			asc_assert( false !== strpos( $html, $field ), $field . ' field still present' );
		}
	}
);

asc_it(
	'audit tab: each row has a details view with CSV columns and redacted meta (R5UX-23)',
	function () {
		global $wpdb;
		$action   = 'asc_it_audit_details';
		$table    = AI_Site_Connector_Audit_Log::table_name();
		$prev_ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved and restored verbatim.
		$prev_ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved and restored verbatim.
		$_SERVER['HTTP_USER_AGENT'] = 'AscItAgent/1.0 (details)';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.50';
		try {
			AI_Site_Connector_Audit_Log::record(
				$action,
				array(
					'message'           => 'Details fixture message',
					'summary'           => 'Details fixture summary',
					'status'            => 'failure',
					'app_password_uuid' => '00000000-0000-4000-8000-000000000abc',
					'meta'              => array(
						'code'     => 'asc_it_code',
						'password' => 'TEST_FAKE_PASSWORD',
						'headers'  => array( 'Authorization' => 'Bearer TEST_FAKE_KEY' ),
					),
				)
			);
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 1", $action ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			asc_assert( is_object( $row ) && '' !== (string) $row->ip_hash, 'fixture row has an ip_hash' );

			$html = asc_it_render_audit_for_action( $action );
			asc_assert( false !== strpos( $html, '<th>Details</th>' ), 'Details column header' );
			asc_assert_same( 1, substr_count( $html, '<details class="asc-audit-details">' ), 'one details element for the one matching row' );
			$start   = strpos( $html, '<details class="asc-audit-details">' );
			$details = substr( $html, $start, strpos( $html, '</details>', $start ) - $start );
			asc_assert( false !== strpos( $details, '<summary>' ), 'native summary toggle' );
			asc_assert( false !== strpos( $details, 'for event ' . (int) $row->id ), 'screen-reader label names the event' );
			asc_assert( false !== strpos( $details, (string) $row->ip_hash ), 'ip_hash shown' );
			asc_assert( false !== strpos( $details, 'AscItAgent/1.0 (details)' ), 'user agent shown' );
			asc_assert( false !== strpos( $details, '00000000-0000-4000-8000-000000000abc' ), 'credential UUID shown' );
			asc_assert( false !== strpos( $details, 'Revoked or rotated Application Password' ), 'missing credential labelled' );
			asc_assert( false !== strpos( $details, 'Details fixture message' ), 'full message shown' );
			asc_assert( false !== strpos( $details, '&quot;code&quot;: &quot;asc_it_code&quot;' ), 'meta pretty-printed and escaped' );
			asc_assert( false === strpos( $details, 'TEST_FAKE_PASSWORD' ), 'password redacted' );
			asc_assert( false === strpos( $details, 'TEST_FAKE_KEY' ), 'authorization redacted' );
			asc_assert( false === strpos( $details, '203.0.113.50' ), 'raw IP never shown' );
		} finally {
			$wpdb->delete( $table, array( 'action' => $action ) );
			if ( null === $prev_ua ) {
				unset( $_SERVER['HTTP_USER_AGENT'] );
			} else {
				$_SERVER['HTTP_USER_AGENT'] = $prev_ua;
			}
			if ( null === $prev_ip ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $prev_ip;
			}
		}
	}
);
