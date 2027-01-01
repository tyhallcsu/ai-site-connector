<?php
/**
 * Audit-log digest email — optional periodic summary of recent events.
 *
 * Lighter-weight alternative to a real-time webhook forwarder. Bundles
 * audit events since the last digest (24 hours or 7 days on the first run)
 * into a single email at a configurable cadence (off / daily / weekly),
 * grouped by event type.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Audit_Digest {

	const CRON_HOOK         = 'ai_site_connector_audit_digest';
	const CADENCE_OPTION    = 'ai_site_connector_digest_cadence';
	const RECIPIENTS_OPTION = 'ai_site_connector_digest_recipients';
	/**
	 * Unix time up to which scheduled digests have covered the log
	 * (R62QA-01): the end of the last one sent, or the start of the first
	 * window while none was. The next scheduled digest starts there, so
	 * events are not skipped when WP-Cron runs late.
	 */
	const WINDOW_END_OPTION = 'ai_site_connector_digest_window_end';
	/** Audit actions the digest itself writes; they never justify an email on their own. */
	const OWN_ACTIONS = array( 'digest_sent', 'digest_failed' );
	// Admin_Form_State key for a save with rejected recipients (R33UX-01).
	const FORM_KEY = 'digest';
	// Element id of the Audit tab's digest card; a save with rejected recipients lands on it (R33UX-01).
	const CARD_ID = 'asc-audit-digest';

	/**
	 * Most events listed in one digest (QAL-15). Older events in the window
	 * are counted and reported as "N more", never silently dropped.
	 * Filter: ai_site_connector_audit_digest_max_events (1..5000).
	 */
	const MAX_EVENTS = 1000;

	public static function register_hooks() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_schedule_cron' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_digest' ) );
		add_action( 'admin_post_ai_site_connector_save_digest_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_ai_site_connector_send_test_digest', array( __CLASS__, 'handle_send_test' ) );
	}

	public static function cadence() {
		$c = (string) get_option( self::CADENCE_OPTION, 'off' );
		return in_array( $c, array( 'off', 'daily', 'weekly' ), true ) ? $c : 'off';
	}

	/**
	 * Comma-separated list of recipient emails. Defaults to admin email.
	 *
	 * @return array<int, string>
	 */
	public static function recipients() {
		$raw = (string) get_option( self::RECIPIENTS_OPTION, '' );
		if ( '' === trim( $raw ) ) {
			$admin = get_option( 'admin_email' );
			return $admin ? array( $admin ) : array();
		}
		$out = array();
		foreach ( explode( ',', $raw ) as $email ) {
			$email = trim( $email );
			if ( '' !== $email && is_email( $email ) ) {
				$out[] = $email;
			}
		}
		return $out;
	}

	public static function maybe_schedule_cron() {
		$cadence = self::cadence();
		if ( 'off' === $cadence ) {
			self::unschedule_cron();
			return;
		}
		// WordPress 5.4+ ships the "weekly" interval; the plugin needs 5.6.
		$recurrence = 'weekly' === $cadence ? 'weekly' : 'daily';
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, $recurrence, self::CRON_HOOK );
		}
	}

	/**
	 * Match the scheduled event to the saved cadence. An event that already
	 * runs at that cadence keeps its next-run time, so saving only the
	 * recipients does not send an extra digest (R58UX-02).
	 */
	public static function apply_cadence() {
		// The cadence names are also the WP-Cron recurrence names.
		if ( wp_get_schedule( self::CRON_HOOK ) !== self::cadence() ) {
			self::unschedule_cron();
		}
		if ( 'off' === self::cadence() ) {
			// Turning the digest on again later starts with a normal window, not the whole pause.
			delete_option( self::WINDOW_END_OPTION );
		}
		self::maybe_schedule_cron();
	}

	public static function unschedule_cron() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public static function run_digest() {
		$cadence = self::cadence();
		if ( 'off' === $cadence ) {
			return;
		}
		$window = 'weekly' === $cadence ? 7 * DAY_IN_SECONDS : DAY_IN_SECONDS;
		// Taken before the events are read: a row written while the mail goes out belongs to the next digest.
		$now    = time();
		$start  = self::scheduled_window_start( $now, $window, (int) get_option( self::WINDOW_END_OPTION, 0 ), AI_Site_Connector_Audit_Log::retention_days() );
		$result = self::send_digest( $start, $now, false );
		// Not sent (empty window, failed mail): keep the start, also on the first run, so the next digest covers it.
		update_option( self::WINDOW_END_OPTION, $result['sent'] ? $now : $start, false );
		self::record_scheduled_failure( $result );
	}

	/**
	 * Start of a scheduled digest's window (R62QA-01): where the last sent
	 * digest ended, so a late WP-Cron run, a skipped empty window or a failed
	 * send leaves no gap. Reaches back no further than the log retention (or
	 * one cadence window, if longer). Without a usable previous end it is one
	 * cadence window.
	 *
	 * @param int $now            Current Unix time, the end of the window.
	 * @param int $window         Cadence window in seconds.
	 * @param int $last_end       Stored end of the last sent window, 0 when there is none.
	 * @param int $retention_days Audit log retention in days.
	 * @return int Unix time.
	 */
	public static function scheduled_window_start( $now, $window, $last_end, $retention_days ) {
		if ( $last_end <= 0 || $last_end > $now ) {
			return $now - $window;
		}
		return max( $last_end, $now - max( $window, $retention_days * DAY_IN_SECONDS ) );
	}

	/**
	 * Leave an audit row when a scheduled digest did not reach every
	 * recipient (R62QA-03). Holds counts only, never addresses.
	 *
	 * @param array $result Result of send_digest().
	 */
	private static function record_scheduled_failure( array $result ) {
		// Audit rows are stored in English, untranslated (R5UX-27).
		if ( isset( $result['skipped'] ) ) {
			if ( 'no_recipients' !== $result['skipped'] ) {
				return;
			}
			$message = 'Scheduled digest not sent: no valid recipient is configured.';
		} elseif ( ! empty( $result['failed'] ) ) {
			$message = sprintf(
				'Scheduled digest email failed for %1$d of %2$d recipients (%3$d events). Check the server mail config.',
				count( $result['failed'] ),
				(int) $result['total'],
				(int) $result['events']
			);
			if ( ! $result['sent'] ) {
				$message .= ' The next digest covers these events again.';
			}
		} else {
			return;
		}
		AI_Site_Connector_Audit_Log::record(
			'digest_failed',
			array(
				'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
				'message' => $message,
			)
		);
	}

	/**
	 * Split a comma-separated recipient list into valid addresses and the
	 * entries that are not (R5UX-12), so the save handler can name the
	 * rejected ones instead of dropping them silently. Blank entries
	 * (a trailing comma) are ignored, not rejected.
	 *
	 * @param string $raw Comma-separated list, already text-sanitized.
	 * @return array{valid: string[], rejected: string[]}
	 */
	public static function parse_recipients( $raw ) {
		$valid    = array();
		$rejected = array();
		foreach ( explode( ',', (string) $raw ) as $entry ) {
			$entry = trim( $entry );
			if ( '' === $entry ) {
				continue;
			}
			$email = sanitize_email( $entry );
			if ( '' !== $email && is_email( $email ) ) {
				$valid[] = $email;
			} else {
				$rejected[] = $entry;
			}
		}
		return array(
			'valid'    => $valid,
			'rejected' => $rejected,
		);
	}

	/**
	 * Whether a save keeps the stored recipient list (R33UX-01): every
	 * typed entry was rejected. Storing '' there would quietly switch the
	 * digest to the site admin email. A blank field still means "use the
	 * admin email" and is stored.
	 *
	 * @param array{valid: string[], rejected: string[]} $parsed Result of parse_recipients().
	 * @return bool
	 */
	public static function keeps_previous_recipients( array $parsed ) {
		return empty( $parsed['valid'] ) && ! empty( $parsed['rejected'] );
	}

	/**
	 * Warning flash for a save with rejected recipients. When every entry
	 * was rejected the list is left as it was, and the flash names who the
	 * digest still goes to (R33UX-01).
	 *
	 * @param string[] $rejected      Rejected entries.
	 * @param bool     $kept_previous Whether the stored list was kept.
	 * @param string[] $current       Recipients the digest goes to after the save.
	 * @return string
	 */
	public static function rejected_recipients_message( array $rejected, $kept_previous, array $current ) {
		$list = implode( ', ', $rejected );
		if ( ! $kept_previous ) {
			return sprintf(
				/* translators: %s: comma-separated list of rejected recipient entries. */
				__( 'Audit digest settings saved, but these recipients are not valid email addresses and were not saved: %s', 'ai-site-connector' ),
				$list
			);
		}
		if ( ! $current ) {
			return sprintf(
				/* translators: %s: comma-separated list of rejected recipient entries. */
				__( 'Audit digest settings saved, but none of the recipients is a valid email address, so the recipient list was not changed and the digest has no recipient. Not valid: %s', 'ai-site-connector' ),
				$list
			);
		}
		return sprintf(
			/* translators: 1: comma-separated list of rejected recipient entries, 2: comma-separated list of the email addresses the digest still goes to. */
			__( 'Audit digest settings saved, but none of the recipients is a valid email address, so the recipient list was not changed. The digest still goes to %2$s. Not valid: %1$s', 'ai-site-connector' ),
			$list,
			implode( ', ', $current )
		);
	}

	/**
	 * Inline error under the Recipients field for rejected entries (R33UX-01).
	 *
	 * @param string[] $rejected Rejected entries.
	 * @return string
	 */
	public static function rejected_recipients_field_error( array $rejected ) {
		return sprintf(
			/* translators: %s: comma-separated list of rejected recipient entries. */
			__( 'Not valid email addresses: %s', 'ai-site-connector' ),
			implode( ', ', $rejected )
		);
	}

	/**
	 * Read (once) the input of a save that rejected recipients, so the
	 * field shows what the admin typed instead of the saved list (R33UX-01).
	 *
	 * @return array{recipients: string, error: string}|null
	 */
	public static function take_form_input() {
		$state = AI_Site_Connector_Admin_Form_State::take( self::FORM_KEY );
		if ( ! $state || ! isset( $state['recipients'] ) || ! is_string( $state['recipients'] ) ) {
			return null;
		}
		return array(
			'recipients' => $state['recipients'],
			'error'      => isset( $state['error'] ) && is_string( $state['error'] ) ? $state['error'] : '',
		);
	}

	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_digest_settings', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$cadence_raw = isset( $_POST['digest_cadence'] ) ? sanitize_key( wp_unslash( $_POST['digest_cadence'] ) ) : 'off';
		$cadence     = in_array( $cadence_raw, array( 'off', 'daily', 'weekly' ), true ) ? $cadence_raw : 'off';
		update_option( self::CADENCE_OPTION, $cadence );

		$recipients_raw = isset( $_POST['digest_recipients'] ) ? sanitize_text_field( wp_unslash( $_POST['digest_recipients'] ) ) : '';
		$parsed         = self::parse_recipients( $recipients_raw );
		$keep_previous  = self::keeps_previous_recipients( $parsed );
		if ( ! $keep_previous ) {
			update_option( self::RECIPIENTS_OPTION, implode( ', ', $parsed['valid'] ) );
		}
		$effective = self::recipients();

		self::apply_cadence();

		AI_Site_Connector_Audit_Log::record(
			'digest_settings_saved',
			array(
				'message' => sprintf(
					// Audit rows are stored in English, untranslated (R5UX-27).
					'Audit digest settings saved. Cadence: %1$s, recipients: %2$d.',
					$cadence,
					count( $effective )
				),
			)
		);

		if ( $parsed['rejected'] ) {
			// R5UX-12: a typo must not leave the operator believing the digest goes out.
			AI_Site_Connector_Admin_Page::flash_public( self::rejected_recipients_message( $parsed['rejected'], $keep_previous, $effective ), 'warning' );
			// R33UX-01: refill the field with what was typed, so one typo is fixed in place.
			AI_Site_Connector_Admin_Form_State::remember(
				self::FORM_KEY,
				array(
					'recipients' => $recipients_raw,
					'error'      => self::rejected_recipients_field_error( $parsed['rejected'] ),
				)
			);
			wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) . '#' . self::CARD_ID );
			exit;
		}
		// A clean save drops input kept from an earlier refused one, so it never resurfaces.
		AI_Site_Connector_Admin_Form_State::take( self::FORM_KEY );
		AI_Site_Connector_Admin_Page::flash_public( __( 'Audit digest settings saved.', 'ai-site-connector' ), 'success' );
		wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) );
		exit;
	}

	public static function handle_send_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_send_test_digest', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$now    = time();
		$result = self::send_digest( $now - 7 * DAY_IN_SECONDS, $now, true );
		$notice = self::test_send_notice( $result );
		AI_Site_Connector_Admin_Page::flash_public( $notice['msg'], $notice['type'] );
		wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) );
		exit;
	}

	/**
	 * Notice for a test send. When only some emails were sent it is a
	 * warning that names the other recipients (R58UX-03).
	 *
	 * @param array $result Result of send_digest().
	 * @return array{msg: string, type: string}
	 */
	public static function test_send_notice( array $result ) {
		if ( ! $result['sent'] ) {
			return array(
				'msg'  => isset( $result['skipped'] ) && 'no_recipients' === $result['skipped']
					? __( 'No recipients configured.', 'ai-site-connector' )
					: __( 'Test digest could not be sent. Check the server mail config.', 'ai-site-connector' ),
				'type' => 'error',
			);
		}
		$msg = sprintf(
			/* translators: 1: number of recipients (e.g. "2 recipients"), 2: number of events (e.g. "5 events"). */
			__( 'Test digest sent to %1$s covering %2$s.', 'ai-site-connector' ),
			sprintf(
				/* translators: %d: number of recipients. */
				_n( '%d recipient', '%d recipients', (int) $result['recipients'], 'ai-site-connector' ),
				(int) $result['recipients']
			),
			sprintf(
				/* translators: %d: number of events. */
				_n( '%d event', '%d events', (int) $result['events'], 'ai-site-connector' ),
				(int) $result['events']
			)
		);
		if ( empty( $result['failed'] ) ) {
			return array(
				'msg'  => $msg,
				'type' => 'success',
			);
		}
		return array(
			'msg'  => $msg . ' ' . sprintf(
				/* translators: 1: number of recipients whose email failed, 2: number of all recipients, 3: comma-separated email addresses. */
				__( 'Sending failed for %1$d of %2$d: %3$s. Check these addresses and the server mail config.', 'ai-site-connector' ),
				count( $result['failed'] ),
				(int) $result['total'],
				implode( ', ', $result['failed'] )
			),
			'type' => 'warning',
		);
	}

	/**
	 * Gather + format + send. Returns a small status array: recipients is
	 * how many emails were sent, total how many were tried and failed the
	 * addresses wp_mail() refused.
	 *
	 * @param int  $start   Start of the window, Unix time.
	 * @param int  $end     End of the window (now), Unix time.
	 * @param bool $is_test True when called from "Send test digest now".
	 * @return array{sent:bool, recipients:int, events:int, total?:int, failed?:string[], skipped?:string}
	 */
	private static function send_digest( $start, $end, $is_test ) {
		$recipients = self::recipients();
		if ( empty( $recipients ) ) {
			return array( 'sent' => false, 'recipients' => 0, 'events' => 0, 'skipped' => 'no_recipients' );
		}

		$max    = max( 1, min( 5000, (int) apply_filters( 'ai_site_connector_audit_digest_max_events', self::MAX_EVENTS ) ) );
		$events = (array) AI_Site_Connector_Audit_Log::since( $start, $max );
		// A full page may hide older rows: count the whole window so the
		// email says how many it left out instead of under-reporting.
		$total = count( $events );
		if ( $total >= $max ) {
			$total = max( $total, AI_Site_Connector_Audit_Log::count( array( 'since' => gmdate( 'Y-m-d H:i:s', $start ) ) ) );
		}

		// Skip empty digests on auto-runs (still send on tests for verification).
		// The digest's own rows do not count, or each digest would cause the next one.
		if ( ! $is_test && ! self::has_reportable_events( $events, $total, $start ) ) {
			return array( 'sent' => false, 'recipients' => count( $recipients ), 'events' => 0, 'skipped' => 'empty_window' );
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: date. */
			__( 'AI Site Connector audit digest — %1$s (%2$s)', 'ai-site-connector' ),
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			// Site timezone, like the times in the body (R48QA-01, R48UX-01).
			wp_date( 'Y-m-d' )
		);
		if ( $is_test ) {
			$subject = sprintf(
				/* translators: %s: the digest email subject. Prefix marking a test send. */
				__( '[TEST] %s', 'ai-site-connector' ),
				$subject
			);
		}

		list( $html, $plain ) = self::compose_email( $events, $start, $end, $is_test, $total );

		// No From header: wp_mail() and the wp_mail_from filter (or an SMTP
		// plugin) choose a sender the site's domain may send as. Forcing
		// admin_email fails SPF/DMARC when it is on another domain (QAL-15).
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
		);

		$sent_count = 0;
		$failed     = array();
		foreach ( $recipients as $to ) {
			$ok = wp_mail( $to, $subject, $html, $headers );
			if ( $ok ) {
				$sent_count++;
			} else {
				$failed[] = $to;
			}
		}

		if ( $sent_count > 0 ) {
			AI_Site_Connector_Audit_Log::record(
				'digest_sent',
				array(
					'message' => sprintf(
						// Audit rows are stored in English, untranslated (R5UX-27).
						'Digest sent to %1$d/%2$d recipients (%3$d events, test=%4$s).',
						$sent_count,
						count( $recipients ),
						$total,
						$is_test ? 'true' : 'false'
					),
				)
			);
		}

		unset( $plain ); // Reserved for a future multipart implementation.

		return array(
			'sent'       => $sent_count > 0,
			'recipients' => $sent_count,
			'events'     => $total,
			'total'      => count( $recipients ),
			'failed'     => $failed,
		);
	}

	/**
	 * Whether any row in the window was written by something other than the
	 * digest itself.
	 *
	 * @param array $events Rows from AI_Site_Connector_Audit_Log::since().
	 * @param int   $total  Events in the whole window; more than count( $events ) when the list was capped.
	 * @param int   $start  Start of the window, Unix time.
	 * @return bool
	 */
	private static function has_reportable_events( array $events, $total, $start ) {
		foreach ( $events as $row ) {
			$row = (array) $row;
			if ( ! in_array( isset( $row['action'] ) ? $row['action'] : '', self::OWN_ACTIONS, true ) ) {
				return true;
			}
		}
		if ( count( $events ) >= $total ) {
			return false;
		}
		// Capped list: the rows left out may be real events.
		$own = 0;
		foreach ( self::OWN_ACTIONS as $action ) {
			$own += AI_Site_Connector_Audit_Log::count(
				array(
					'action' => $action,
					'since'  => gmdate( 'Y-m-d H:i:s', $start ),
				)
			);
		}
		return $own < $total;
	}

	/**
	 * Compose HTML + plain-text bodies for the digest.
	 *
	 * @param array $events  Rows from AI_Site_Connector_Audit_Log::since().
	 * @param int   $start   Start of the window, Unix time.
	 * @param int   $end     End of the window, Unix time.
	 * @param bool  $is_test Whether this is a test send.
	 * @param int   $total   Events in the whole window; more than count( $events ) when the list was capped.
	 * @return array{0:string,1:string} [html, plain]
	 */
	private static function compose_email( $events, $start, $end, $is_test, $total ) {
		$total   = max( (int) $total, count( $events ) );
		$omitted = $total - count( $events );
		$grouped = self::group_events( $events );
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		$heading = sprintf(
			/* translators: %s: site name. */
			__( '%s — AI Site Connector digest', 'ai-site-connector' ),
			$site
		);
		// The real window, which is longer than the cadence after a late run (R62QA-01).
		$count_line = sprintf(
			/* translators: 1: number of events (e.g. "5 events"), 2: start date and time, 3: end date and time. */
			__( '%1$s from %2$s to %3$s.', 'ai-site-connector' ),
			sprintf(
				/* translators: %d: number of events. */
				_n( '%d event', '%d events', $total, 'ai-site-connector' ),
				$total
			),
			AI_Site_Connector_Admin_Page::format_local_time( $start ),
			AI_Site_Connector_Admin_Page::format_local_time( $end )
		);
		// Rows are stored in UTC; show them in the site timezone like the Audit tab (R47UX-03).
		$tz_line = sprintf(
			/* translators: %s: site timezone, e.g. America/Denver. */
			__( 'Times are in the site timezone (%s).', 'ai-site-connector' ),
			AI_Site_Connector_Admin_Page::site_timezone_label()
		);

		$html  = '<div style="font-family: -apple-system, BlinkMacSystemFont, Segoe UI, sans-serif; max-width: 640px; color: #1d2327;">';
		$html .= '<h2 style="margin: 0 0 12px;">' . esc_html( $heading ) . '</h2>';
		if ( $is_test ) {
			$html .= '<p style="background: #fef7e0; padding: 8px 12px; border-radius: 4px; margin: 0 0 16px; font-size: 13px;">' . esc_html__( 'Test send — content reflects the last 7 days of audit events. The scheduled digest covers the events since the last one sent.', 'ai-site-connector' ) . '</p>';
		}
		$html .= '<p style="color: #50575e; font-size: 13px; margin: 0 0 16px;">';
		$html .= esc_html( $count_line . ' ' . $tz_line );
		$html .= '</p>';
		$notice = '';
		if ( $omitted > 0 ) {
			// Plural keyed on the omitted count; counts localised (R48UX-02).
			$notice = sprintf(
				/* translators: 1: events listed, 2: events in the window, 3: older events not listed. */
				_n(
					'Showing the most recent %1$s of %2$s events; %3$s older event is not listed. See the full audit log.',
					'Showing the most recent %1$s of %2$s events; %3$s older events are not listed. See the full audit log.',
					$omitted,
					'ai-site-connector'
				),
				number_format_i18n( count( $events ) ),
				number_format_i18n( $total ),
				number_format_i18n( $omitted )
			);
			$html .= '<p style="background: #fcf0f1; padding: 8px 12px; border-radius: 4px; margin: 0 0 16px; font-size: 13px;">' . esc_html( $notice ) . '</p>';
		}

		$plain  = $heading . "\n";
		$plain .= str_repeat( '=', 60 ) . "\n\n";
		$plain .= $count_line . ' ' . $tz_line . "\n\n";
		if ( '' !== $notice ) {
			$plain .= $notice . "\n\n";
		}

		if ( empty( $events ) ) {
			$quiet  = __( 'No audit events in this window. All quiet.', 'ai-site-connector' );
			$html  .= '<p>' . esc_html( $quiet ) . '</p>';
			$plain .= $quiet . "\n";
		} else {
			foreach ( $grouped as $group_key => $group ) {
				$group_label = self::group_label( $group_key );
				$html       .= '<h3 style="border-top: 1px solid #ddd; padding-top: 12px; margin: 16px 0 8px;">' . esc_html( $group_label ) . ' (' . count( $group ) . ')</h3>';
				$plain      .= "\n## " . $group_label . ' (' . count( $group ) . ")\n";
				foreach ( array_slice( $group, 0, 20 ) as $row ) {
					$row     = (array) $row;
					$when    = isset( $row['created_at'] ) ? AI_Site_Connector_Admin_Page::format_local_mysql( (string) $row['created_at'] ) : '';
					$action  = isset( $row['action'] ) ? (string) $row['action'] : '';
					$summary = isset( $row['summary'] ) ? trim( (string) $row['summary'] ) : '';
					// Many rows record only a summary; fall back like the Audit tab and webhook (R47UX-01).
					$msg    = wp_strip_all_tags( '' !== $summary ? $summary : ( isset( $row['message'] ) ? (string) $row['message'] : '' ) );
					$html  .= '<div style="font-size: 13px; margin: 6px 0; color: #1d2327;"><code style="color: #50575e;">' . esc_html( $when ) . '</code> <strong>' . esc_html( $action ) . '</strong> — ' . esc_html( $msg ) . '</div>';
					$plain .= sprintf( "- [%s] %s — %s\n", $when, $action, $msg );
				}
				if ( count( $group ) > 20 ) {
					$extra = count( $group ) - 20;
					$more  = sprintf(
						/* translators: %s: number of further events in this group that are not listed. */
						_n( '… +%s more', '… +%s more', $extra, 'ai-site-connector' ),
						number_format_i18n( $extra )
					);
					$html  .= '<p style="font-size: 12px; color: #757575;">' . esc_html( $more ) . '</p>';
					$plain .= '  ' . $more . "\n";
				}
			}
		}

		$html .= '<p style="font-size: 12px; color: #757575; margin-top: 24px;">' . esc_html__( 'View full log:', 'ai-site-connector' ) . ' ' . esc_url( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) ) . '</p>';
		$html .= '</div>';

		return array( $html, $plain );
	}

	private static function group_events( $events ) {
		// Internal keys; group_label() turns them into translated headings.
		$buckets = array(
			'credentials' => array(),
			'updates'     => array(),
			'rest'        => array(),
			'other'       => array(),
		);
		foreach ( $events as $row ) {
			$row    = (array) $row;
			$action = isset( $row['action'] ) ? (string) $row['action'] : '';
			if ( false !== strpos( $action, 'password' ) || false !== strpos( $action, 'connection_pack' ) || false !== strpos( $action, 'pack_download' ) || false !== strpos( $action, 'pre_flight' ) ) {
				$buckets['credentials'][] = $row;
			} elseif ( 0 === strpos( $action, 'update_' ) ) {
				$buckets['updates'][] = $row;
			} elseif ( in_array( 'rest', explode( '_', $action ), true ) || false !== strpos( $action, 'scope' ) ) {
				// 'rest' must be a whole word: 'content_restored' is not a REST event (R59UX-03).
				$buckets['rest'][] = $row;
			} else {
				$buckets['other'][] = $row;
			}
		}
		// Drop empty groups.
		return array_filter( $buckets, static function ( $g ) { return ! empty( $g ); } );
	}

	/**
	 * Translated heading for a group_events() bucket key.
	 *
	 * @param string $key Bucket key.
	 * @return string
	 */
	private static function group_label( $key ) {
		switch ( $key ) {
			case 'credentials':
				return __( 'Credentials', 'ai-site-connector' );
			case 'updates':
				return __( 'Updates', 'ai-site-connector' );
			case 'rest':
				/* translators: Digest group heading for REST API and scope events. */
				return __( 'REST', 'ai-site-connector' );
			default:
				return __( 'Other', 'ai-site-connector' );
		}
	}
}
