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

/**
 * The opening tag in $html that contains $marker, or '' when absent.
 *
 * @param string $html   Rendered HTML.
 * @param string $marker Unique attribute run of the control.
 * @return string
 */
function asc_it_audit_tag( $html, $marker ) {
	$pos = strpos( $html, $marker );
	if ( false === $pos ) {
		return '';
	}
	$start = strrpos( substr( $html, 0, $pos + 1 ), '<' );
	return substr( $html, (int) $start, strpos( $html, '>', $pos ) - (int) $start + 1 );
}

asc_it(
	'audit tab: V2-only and wipe-on-uninstall checkboxes reference their notes (R38UX-02)',
	function () {
		$html = asc_it_render_admin_tab( 'audit' );
		$v2   = asc_it_audit_tag( $html, 'name="webhook_v2_only"' );
		asc_assert( false !== strpos( $v2, 'aria-describedby="webhook_v2_only_desc"' ), 'V2-only checkbox references its note' );
		asc_assert_same( 1, substr_count( $html, 'id="webhook_v2_only_desc"' ), 'one V2-only note renders with the id' );
		$wipe = asc_it_audit_tag( $html, 'name="ai_wipe_on_uninstall"' );
		asc_assert( false !== strpos( $wipe, 'aria-describedby="ai_wipe_on_uninstall_desc"' ), 'wipe checkbox references its note' );
		$start = strpos( $html, 'id="ai_wipe_on_uninstall_desc"' );
		asc_assert( false !== $start, 'wipe note has the id' );
		asc_assert( false !== strpos( substr( $html, (int) $start, 600 ), 'NOT deleted automatically' ), 'the referenced note is the credentials warning' );
		// Unlocked retention: no reason, so no dangling reference.
		asc_assert( false === strpos( $html, 'retention_days_locked' ), 'unlocked retention has no locked reason or reference' );
	}
);

asc_it(
	'audit tab: filter-locked retention input and Save button reference the reason (R38UX-02)',
	function () {
		$lock = static function () {
			return 7;
		};
		$prev = get_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, null );
		update_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, 90 );
		add_filter( 'ai_site_connector_log_retention_days', $lock );
		try {
			$html = asc_it_render_admin_tab( 'audit' );
		} finally {
			remove_filter( 'ai_site_connector_log_retention_days', $lock );
			if ( null === $prev ) {
				delete_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION );
			} else {
				update_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, $prev );
			}
		}
		$input = asc_it_audit_tag( $html, 'name="retention_days"' );
		asc_assert( false !== strpos( $input, 'disabled' ), 'retention input is disabled' );
		asc_assert( false !== strpos( $input, 'aria-describedby="retention_days_locked"' ), 'retention input references the reason' );
		$form   = substr( $html, (int) strpos( $html, 'class="asc-retention-form"' ) );
		$button = asc_it_audit_tag( $form, '<button type="submit"' );
		asc_assert( false !== strpos( $button, 'aria-describedby="retention_days_locked"' ), 'Save retention button references the reason' );
		asc_assert_same( 1, substr_count( $html, '<span class="description" id="retention_days_locked">' ), 'reason span carries the id' );
	}
);

asc_it(
	'audit tab: Action filter is a select of recorded action names (R45UX-01)',
	function () {
		$action = 'asc_it_r45ux01_' . strtolower( wp_generate_password( 6, false ) );
		AI_Site_Connector_Audit_Log::record( $action, array( 'message' => 'R45UX-01 fixture' ) );
		$html = asc_it_render_admin_tab( 'audit' );
		asc_assert( false === strpos( $html, '<input type="text" name="filter_action"' ), 'Action filter is still a free-text box' );
		asc_assert( false !== strpos( $html, '<select name="filter_action">' ), 'Action filter select missing' );
		asc_assert( false !== strpos( $html, '<option value="' . $action . '" >' . $action . '</option>' ), 'recorded action is not offered as a choice' );

		// An applied action that was never logged stays selected (kill-switch link).
		$missing = 'asc_it_r45ux01_never_logged';
		$html    = asc_it_render_audit_for_action( $missing );
		asc_assert( 1 === preg_match( '#<option value="' . $missing . '"\s+selected=\'selected\'>#', $html ), 'applied action missing from the log is not kept selected' );
	}
);

asc_it(
	'audit tab: Since later than Until is flagged on both date fields (R45UX-02)',
	function () {
		$_GET['filter_since'] = '2026-12-20';
		$_GET['filter_until'] = '2026-12-10';
		try {
			$html = asc_it_render_admin_tab( 'audit' );
		} finally {
			unset( $_GET['filter_since'], $_GET['filter_until'] );
		}
		asc_assert( false !== strpos( $html, 'name="filter_since" value="2026-12-20" aria-invalid="true" aria-describedby="asc-audit-range-error"' ), 'Since field not flagged' );
		asc_assert( false !== strpos( $html, 'name="filter_until" value="2026-12-10" aria-invalid="true" aria-describedby="asc-audit-range-error"' ), 'Until field not flagged' );
		asc_assert( false !== strpos( $html, 'id="asc-audit-range-error"' ), 'reversed-range notice missing' );
		asc_assert( false !== strpos( $html, 'No events match: Since is later than Until.' ), 'empty table does not name the reversed range' );

		$_GET['filter_since'] = '2026-12-10';
		$_GET['filter_until'] = '2026-12-10';
		try {
			$html = asc_it_render_admin_tab( 'audit' );
		} finally {
			unset( $_GET['filter_since'], $_GET['filter_until'] );
		}
		asc_assert( false === strpos( $html, 'asc-audit-range-error' ), 'a one-day range is flagged as reversed' );
	}
);

asc_it(
	'audit tab: Previous and Next keep a search with &, #, + and a space (R62UX-01)',
	function () {
		global $wpdb;
		// The log stores & as &amp;, so only a trailing & matches the rows.
		$term   = '#1 a+b &';
		$action = 'asc_it_r62ux01';
		$saved  = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture.
		try {
			for ( $i = 0; $i < 101; $i++ ) {
				AI_Site_Connector_Audit_Log::record( $action, array( 'message' => $term ) );
			}
			$_GET['filter_action'] = $action;
			$_GET['filter_search'] = $term;
			$_GET['paged']         = '2';
			$html                  = asc_it_render_admin_tab( 'audit' );
			foreach ( array( '« Previous' => '1', 'Next »' => '3' ) as $label => $page ) {
				asc_assert( 1 === preg_match( '#<a href="([^"]+)" class="button">' . $label . '</a>#u', $html, $m ), $label . ' link missing' );
				$url = html_entity_decode( $m[1], ENT_QUOTES );
				asc_assert_same( null, wp_parse_url( $url, PHP_URL_FRAGMENT ), $label . ': the term became a fragment' );
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				asc_assert_same( $term, $query['filter_search'], $label . ': search term' );
				asc_assert_same( $page, $query['paged'], $label . ': page number' );
				asc_assert_same( array( 'ai-site-connector', 'audit' ), array( $query['page'], $query['tab'] ), $label . ': leaves the Audit tab' );
			}
		} finally {
			$_GET = $saved;
			$wpdb->delete( AI_Site_Connector_Audit_Log::table_name(), array( 'action' => $action ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture cleanup.
		}
	}
);

asc_it(
	'audit tab: a deleted user is named by ID, unlike a row without an actor (R63UX-01)',
	function () {
		global $wpdb;
		$action   = 'asc_it_r63ux01';
		$table    = AI_Site_Connector_Audit_Log::table_name();
		$previous = get_current_user_id();
		$user_id  = wp_insert_user(
			array(
				'user_login' => 'asc-it-r63ux01',
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'editor',
			)
		);
		asc_assert( is_int( $user_id ), 'fixture user created' );
		try {
			wp_set_current_user( $user_id );
			AI_Site_Connector_Audit_Log::record( $action, array( 'message' => 'By the deleted user' ) );
			wp_set_current_user( $previous );
			$html = asc_it_render_audit_for_action( $action );
			asc_assert( false !== strpos( $html, '<td>asc-it-r63ux01</td>' ), 'login shown while the account exists' );

			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';
				wpmu_delete_user( $user_id );
			} else {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $user_id );
			}
			$html = asc_it_render_audit_for_action( $action );
			asc_assert( false !== strpos( $html, '<td>Deleted user (ID ' . $user_id . ')</td>' ), 'deleted actor named by ID' );
			asc_assert( false !== strpos( $html, '<dd>User ID ' . $user_id . '</dd>' ), 'details view has the actor ID' );

			$wpdb->update( $table, array( 'actor_user_id' => 0 ), array( 'action' => $action ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture.
			$html = asc_it_render_audit_for_action( $action );
			asc_assert( false === strpos( $html, 'Deleted user' ), 'a row without an actor is not a deleted user' );
		} finally {
			wp_set_current_user( $previous );
			$wpdb->delete( $table, array( 'action' => $action ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture cleanup.
		}
	}
);
