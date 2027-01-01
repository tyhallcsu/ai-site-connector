<?php
/**
 * Audit digest email (QAL-12): cadence and cron scheduling, recipient
 * parsing, the empty-window skip, the email itself and the admin-post
 * handlers. Mail never leaves the container: $phpmailer is swapped for a
 * capture double whose send() records the message (works on WP 5.6+,
 * which predates the pre_wp_mail filter).
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.Security.NonceVerification

/**
 * Stops an admin-post handler at its redirect, before exit().
 */
class ASC_IT_Digest_Redirect extends Exception {}

/**
 * Run $fn with digest options set and outgoing mail captured.
 *
 * $fn receives an ArrayObject of sent messages, each
 * array( to, subject, body, from ).
 *
 * @param array    $options Option name => value (null deletes).
 * @param callable $fn      Test body.
 */
function asc_it_with_digest( array $options, $fn ) {
	require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
	require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
	require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

	$names = array( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION, 'admin_email' );
	$prev  = array();
	foreach ( array_unique( array_merge( $names, array_keys( $options ) ) ) as $name ) {
		$prev[ $name ] = get_option( $name, null );
	}
	$defaults = array(
		AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => null,
		AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => null,
		AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION => null,
		'admin_email'                                     => 'admin@example.org',
	);
	foreach ( array_merge( $defaults, $options ) as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
	wp_clear_scheduled_hook( AI_Site_Connector_Audit_Digest::CRON_HOOK );

	$sent         = new ArrayObject();
	$prev_mailer  = isset( $GLOBALS['phpmailer'] ) ? $GLOBALS['phpmailer'] : null;
	$GLOBALS['phpmailer'] = new class( $sent ) extends PHPMailer\PHPMailer\PHPMailer {
		private $asc_sent;
		/** @var bool Set from phpmailer_init to refuse the current message. */
		public $asc_refuse = false;
		public function __construct( $sent ) {
			parent::__construct( true );
			$this->asc_sent = $sent;
		}
		public function send() {
			if ( $this->asc_refuse ) {
				$this->asc_refuse = false;
				throw new PHPMailer\PHPMailer\Exception( 'Refused for test.' );
			}
			$to = array();
			foreach ( $this->getToAddresses() as $address ) {
				$to[] = $address[0];
			}
			$this->asc_sent[] = array( implode( ',', $to ), $this->Subject, $this->Body, $this->From );
			return true;
		}
	};
	try {
		return $fn( $sent );
	} finally {
		$GLOBALS['phpmailer'] = $prev_mailer;
		foreach ( $prev as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		wp_clear_scheduled_hook( AI_Site_Connector_Audit_Digest::CRON_HOOK );
		AI_Site_Connector_Audit_Digest::maybe_schedule_cron();
	}
}

/**
 * Run a digest admin-post handler; returns the flash transient.
 *
 * @param callable $handler Handler.
 * @param array    $post    Unslashed form fields.
 * @return array|false
 */
function asc_it_digest_admin_post( $handler, array $post ) {
	// Each handler verifies its own admin-post action (SEC-25).
	$nonce_action = 'handle_send_test' === $handler[1] ? 'ai_site_connector_send_test_digest' : 'ai_site_connector_save_digest_settings';
	$post[ AI_Site_Connector_Admin_Page::NONCE_FIELD ] = wp_create_nonce( $nonce_action );
	$saved_post    = $_POST;
	$saved_request = $_REQUEST;
	$_POST         = wp_slash( $post );
	$_REQUEST      = $_POST;
	$flash_key     = AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id();
	delete_transient( $flash_key );
	$stop = static function () {
		throw new ASC_IT_Digest_Redirect();
	};
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		call_user_func( $handler );
		asc_assert( false, 'handler did not redirect' );
	} catch ( ASC_IT_Digest_Redirect $e ) {
		unset( $e );
	} finally {
		remove_filter( 'wp_redirect', $stop, 1 );
		$_POST    = $saved_post;
		$_REQUEST = $saved_request;
	}
	$flash = get_transient( $flash_key );
	delete_transient( $flash_key );
	return $flash;
}

/**
 * Hide every audit row so the digest window starts empty; returns a
 * restore callable. Rows are moved back in time, not deleted.
 */
function asc_it_digest_empty_window() {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	$moved = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at FROM {$table} WHERE created_at >= %s", gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s WHERE created_at >= %s", '2001-01-01 00:00:00', gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ) );
	return static function () use ( $wpdb, $table, $moved ) {
		foreach ( (array) $moved as $row ) {
			$wpdb->update( $table, array( 'created_at' => $row->created_at ), array( 'id' => (int) $row->id ) );
		}
	};
}

asc_it(
	'digest: cadence falls back to off and recipients drop invalid addresses (QAL-12)',
	function () {
		asc_it_with_digest(
			array(),
			function () {
				asc_assert_same( 'off', AI_Site_Connector_Audit_Digest::cadence(), 'default cadence' );
				update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'hourly' );
				asc_assert_same( 'off', AI_Site_Connector_Audit_Digest::cadence(), 'unknown cadence accepted' );
				update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'weekly' );
				asc_assert_same( 'weekly', AI_Site_Connector_Audit_Digest::cadence(), 'weekly cadence' );

				asc_assert_same( array( 'admin@example.org' ), AI_Site_Connector_Audit_Digest::recipients(), 'empty list falls back to admin email' );
				update_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, ' ops@example.org, not-an-email ,, sec@example.com ' );
				asc_assert_same( array( 'ops@example.org', 'sec@example.com' ), AI_Site_Connector_Audit_Digest::recipients(), 'parsed recipients' );
			}
		);
	}
);

asc_it(
	'digest: cron follows the cadence — daily, weekly, and off unschedules (QAL-12)',
	function () {
		asc_it_with_digest(
			array(),
			function () {
				AI_Site_Connector_Audit_Digest::maybe_schedule_cron();
				asc_assert_same( false, wp_next_scheduled( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'off schedules nothing' );

				update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'daily' );
				AI_Site_Connector_Audit_Digest::maybe_schedule_cron();
				AI_Site_Connector_Audit_Digest::maybe_schedule_cron(); // Idempotent.
				asc_assert( false !== wp_next_scheduled( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'daily not scheduled' );
				asc_assert_same( 'daily', wp_get_schedule( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'daily recurrence' );
				$count = 0;
				foreach ( (array) _get_cron_array() as $hooks ) {
					$count += isset( $hooks[ AI_Site_Connector_Audit_Digest::CRON_HOOK ] ) ? count( $hooks[ AI_Site_Connector_Audit_Digest::CRON_HOOK ] ) : 0;
				}
				asc_assert_same( 1, $count, 'exactly one digest event' );

				AI_Site_Connector_Audit_Digest::unschedule_cron();
				update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'weekly' );
				AI_Site_Connector_Audit_Digest::maybe_schedule_cron();
				asc_assert_same( 'weekly', wp_get_schedule( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'weekly recurrence' );

				update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'off' );
				AI_Site_Connector_Audit_Digest::maybe_schedule_cron();
				asc_assert_same( false, wp_next_scheduled( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'off did not unschedule' );
			}
		);
	}
);

asc_it(
	'digest: the scheduled run skips an empty window and is a no-op when off (QAL-12)',
	function () {
		asc_it_with_digest(
			array( AI_Site_Connector_Audit_Digest::CADENCE_OPTION => 'daily' ),
			function ( $sent ) {
				$restore = asc_it_digest_empty_window();
				try {
					AI_Site_Connector_Audit_Digest::run_digest();
					asc_assert_same( 0, count( $sent ), 'empty digest was mailed' );
				} finally {
					$restore();
				}

				AI_Site_Connector_Audit_Log::record( 'asc_it_digest_event', array( 'message' => 'Synthetic digest row.' ) );
				update_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION, 'off' );
				AI_Site_Connector_Audit_Digest::run_digest();
				asc_assert_same( 0, count( $sent ), 'cadence off still mailed' );
			}
		);
	}
);

asc_it(
	'digest: a scheduled run mails each recipient a grouped, escaped summary and records digest_sent (QAL-12)',
	function () {
		asc_it_with_digest(
			array(
				AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
				AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org, sec@example.com',
			),
			function ( $sent ) {
				global $wpdb;
				$table = AI_Site_Connector_Audit_Log::table_name();
				AI_Site_Connector_Audit_Log::record( 'application_password_rotated', array( 'message' => 'Rotated <b>x</b> & <script>alert(1)</script>' ) );
				AI_Site_Connector_Audit_Log::record( 'update_completed', array( 'message' => 'Synthetic update row.' ) );
				$before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );

				AI_Site_Connector_Audit_Digest::run_digest();

				asc_assert_same( 2, count( $sent ), 'one message per recipient' );
				asc_assert_same( array( 'ops@example.org', 'sec@example.com' ), array( $sent[0][0], $sent[1][0] ), 'recipients' );
				list( , $subject, $body, $from ) = $sent[0];
				asc_assert( false !== strpos( $subject, 'audit digest' ), 'subject' );
				asc_assert( 0 !== strpos( $subject, '[TEST]' ), 'scheduled digest marked as test' );
				// QAL-15: no forced From; wp_mail() picks the site's own sender.
				$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
				if ( 0 === strpos( $host, 'www.' ) ) {
					$host = substr( $host, 4 );
				}
				asc_assert_same( apply_filters( 'wp_mail_from', 'wordpress@' . $host ), $from, 'from address is the wp_mail default' );
				asc_assert( 'admin@example.org' !== $from, 'From still forced to admin_email' );
				asc_assert( false !== strpos( $body, 'Credentials (' ), 'credentials group missing' );
				asc_assert( false !== strpos( $body, 'Updates (' ), 'updates group missing' );
				asc_assert( false !== strpos( $body, 'application_password_rotated' ), 'event missing' );
				asc_assert( false === strpos( $body, '<script' ), 'row message not escaped' );

				$logged = $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$table} WHERE action = 'digest_sent' AND id > %d ORDER BY id DESC LIMIT 1", $before ) );
				asc_assert( is_string( $logged ) && false !== strpos( $logged, '2/2' ), 'digest_sent row missing: ' . var_export( $logged, true ) );
			}
		);
	}
);

asc_it(
	'digest: a minted pack link is listed under Credentials and a restored post under Other (R59UX-03)',
	function () {
		$restore = asc_it_digest_empty_window();
		try {
			asc_it_with_digest(
				array(
					AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
					AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org',
				),
				function ( $sent ) {
					AI_Site_Connector_Audit_Log::record( 'pack_download_token_minted', array( 'message' => 'Synthetic pack link.' ) );
					AI_Site_Connector_Audit_Log::record( 'content_restored', array( 'message' => 'Synthetic restore.' ) );

					AI_Site_Connector_Audit_Digest::run_digest();

					asc_assert_same( 1, count( $sent ), 'one message' );
					$body        = $sent[0][2];
					$credentials = strpos( $body, 'Credentials (1)' );
					$other       = strpos( $body, 'Other (1)' );
					asc_assert( false !== $credentials && false !== $other, 'groups missing: ' . $body );
					asc_assert( false === strpos( $body, 'REST (' ), 'restored post listed as a REST event' );
					$minted   = strpos( $body, 'pack_download_token_minted' );
					$restored = strpos( $body, 'content_restored' );
					asc_assert( false !== $minted && $credentials < $minted && $minted < $other, 'pack link not under Credentials' );
					asc_assert( false !== $restored && $other < $restored, 'restored post not under Other' );
				}
			);
		} finally {
			$restore();
		}
	}
);

asc_it(
	'digest: saving settings sanitizes recipients and reschedules; the test send mails even an empty window (QAL-12)',
	function () {
		asc_it_with_digest(
			array(),
			function ( $sent ) {
				$flash = asc_it_digest_admin_post(
					array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' ),
					array(
						'digest_cadence'    => 'weekly',
						'digest_recipients' => 'ops@example.org, <b>bad</b>, sec@example.com',
					)
				);
				// R5UX-12: the rejected entry is named in a warning, not hidden behind "saved".
				asc_assert_same( 'warning', $flash['type'], 'save flash with a rejected recipient' );
				asc_assert( false !== strpos( $flash['msg'], 'were not saved: bad' ), 'rejected recipient named in the flash' );
				asc_assert_same( 'weekly', get_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION ), 'cadence saved' );
				asc_assert_same( 'ops@example.org, sec@example.com', get_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ), 'recipients sanitized' );
				// R33UX-01: the typed list (rejected entry included) refills the field once.
				$kept = AI_Site_Connector_Audit_Digest::take_form_input();
				asc_assert_same( 'ops@example.org, bad, sec@example.com', is_array( $kept ) ? $kept['recipients'] : null, 'typed list kept' );

				$flash = asc_it_digest_admin_post(
					array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' ),
					array(
						'digest_cadence'    => 'weekly',
						'digest_recipients' => 'ops@example.org,',
					)
				);
				asc_assert_same( 'success', $flash['type'], 'all-valid save flash' );
				asc_assert_same( 'weekly', wp_get_schedule( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'rescheduled weekly' );

				asc_it_digest_admin_post( array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' ), array( 'digest_cadence' => 'bogus' ) );
				asc_assert_same( 'off', get_option( AI_Site_Connector_Audit_Digest::CADENCE_OPTION ), 'bogus cadence stored' );
				asc_assert_same( false, wp_next_scheduled( AI_Site_Connector_Audit_Digest::CRON_HOOK ), 'off left an event' );

				update_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, 'ops@example.org' );
				$restore = asc_it_digest_empty_window();
				try {
					$flash = asc_it_digest_admin_post( array( 'AI_Site_Connector_Audit_Digest', 'handle_send_test' ), array() );
				} finally {
					$restore();
				}
				asc_assert_same( 'success', $flash['type'], 'test send flash' );
				asc_assert_same( 1, count( $sent ), 'test digest not mailed' );
				asc_assert_same( 0, strpos( $sent[0][1], '[TEST] ' ), 'test subject prefix' );
				asc_assert( false !== strpos( $sent[0][2], 'All quiet' ), 'empty-window body' );
			}
		);
	}
);

asc_it(
	'digest: an all-invalid recipient list keeps the stored list, names who still gets the digest and keeps the typed list (R33UX-01)',
	function () {
		asc_it_with_digest(
			array( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org' ),
			function () {
				$flash = asc_it_digest_admin_post(
					array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' ),
					array(
						'digest_cadence'    => 'daily',
						'digest_recipients' => 'ops@exampleorg, secexample.com',
					)
				);
				asc_assert_same( 'warning', $flash['type'], 'all-invalid save flash' );
				asc_assert( false !== strpos( $flash['msg'], 'still goes to ops@example.org' ), 'flash names who still gets the digest' );
				asc_assert_same( 'ops@example.org', get_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ), 'stored list kept' );
				asc_assert_same( array( 'ops@example.org' ), AI_Site_Connector_Audit_Digest::recipients(), 'digest does not fall back to admin email' );
				$kept = AI_Site_Connector_Audit_Digest::take_form_input();
				asc_assert_same( 'ops@exampleorg, secexample.com', is_array( $kept ) ? $kept['recipients'] : null, 'typed list kept for the form' );

				delete_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION );
				$flash = asc_it_digest_admin_post(
					array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' ),
					array(
						'digest_cadence'    => 'daily',
						'digest_recipients' => 'bob@',
					)
				);
				asc_assert( false !== strpos( $flash['msg'], 'still goes to admin@example.org' ), 'admin-email fallback is named' );
				AI_Site_Connector_Audit_Digest::take_form_input();
			}
		);
	}
);

asc_it(
	'digest: a capped event list says how many older events it left out (QAL-15)',
	function () {
		asc_it_with_digest(
			array(
				AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
				AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org',
			),
			function ( $sent ) {
				$restore = asc_it_digest_empty_window();
				try {
					for ( $i = 0; $i < 5; $i++ ) {
						AI_Site_Connector_Audit_Log::record( 'asc_it_digest_cap', array( 'message' => 'Synthetic capped row ' . $i . '.' ) );
					}
					$cap = static function () {
						return 3;
					};
					asc_it_with_filter(
						'ai_site_connector_audit_digest_max_events',
						$cap,
						function () {
							AI_Site_Connector_Audit_Digest::run_digest();
						}
					);
				} finally {
					$restore();
				}
				asc_assert_same( 1, count( $sent ), 'digest not mailed' );
				$body = $sent[0][2];
				asc_assert( 1 === preg_match( '/(\d+) events from /', $body, $m ), 'event count line missing' );
				$total = (int) $m[1];
				asc_assert( $total >= 5, 'event count under-reports the window: ' . $total );
				asc_assert( false !== strpos( $body, 'Showing the most recent 3 of ' . $total . ' events' ), 'no truncation notice' );
				asc_assert( false !== strpos( $body, ( $total - 3 ) . ' older events are not listed' ), 'omitted count missing' );
			}
		);
	}
);

asc_it(
	'digest: an uncapped list shows no truncation notice (QAL-15)',
	function () {
		asc_it_with_digest(
			array( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org' ),
			function ( $sent ) {
				$restore = asc_it_digest_empty_window();
				try {
					AI_Site_Connector_Audit_Log::record( 'asc_it_digest_uncapped', array( 'message' => 'Synthetic uncapped row.' ) );
					asc_it_digest_admin_post( array( 'AI_Site_Connector_Audit_Digest', 'handle_send_test' ), array() );
				} finally {
					$restore();
				}
				asc_assert_same( 1, count( $sent ), 'test digest not mailed' );
				asc_assert( false === strpos( $sent[0][2], 'older events are not listed' ), 'notice shown without truncation' );
				asc_assert( false !== strpos( $sent[0][2], '1 event from ' ), 'single-event count line wrong' );
				// R62QA-01: a test send must not move the scheduled window.
				asc_assert_same( false, get_option( AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION ), 'test send stored a window end' );
			}
		);
	}
);

asc_it(
	'digest: saving with the same cadence keeps the next run; a new cadence reschedules (R58UX-02)',
	function () {
		asc_it_with_digest(
			array( AI_Site_Connector_Audit_Digest::CADENCE_OPTION => 'weekly' ),
			function () {
				$hook = AI_Site_Connector_Audit_Digest::CRON_HOOK;
				$next = time() + 5 * DAY_IN_SECONDS;
				wp_schedule_event( $next, 'weekly', $hook );
				$save = array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' );
				asc_it_digest_admin_post( $save, array( 'digest_cadence' => 'weekly', 'digest_recipients' => 'ops@example.org' ) );
				asc_assert_same( $next, wp_next_scheduled( $hook ), 'next run kept' );
				asc_it_digest_admin_post( $save, array( 'digest_cadence' => 'daily', 'digest_recipients' => 'ops@example.org' ) );
				asc_assert_same( 'daily', wp_get_schedule( $hook ), 'new cadence scheduled' );
				asc_assert( wp_next_scheduled( $hook ) < $next, 'old weekly event replaced' );
			}
		);
	}
);

asc_it(
	'digest: a test send that fails for one recipient warns and names it (R58UX-03)',
	function () {
		asc_it_with_digest(
			array( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org, sec@example.com' ),
			function ( $sent ) {
				$refuse = static function ( $phpmailer ) {
					foreach ( $phpmailer->getToAddresses() as $address ) {
						if ( 'sec@example.com' === $address[0] ) {
							$phpmailer->asc_refuse = true;
						}
					}
				};
				$flash = asc_it_with_filter(
					'phpmailer_init',
					$refuse,
					function () {
						return asc_it_digest_admin_post( array( 'AI_Site_Connector_Audit_Digest', 'handle_send_test' ), array() );
					}
				);
				asc_assert_same( 1, count( $sent ), 'one email accepted' );
				asc_assert_same( 'warning', $flash['type'], 'partial send flash type' );
				asc_assert( false !== strpos( $flash['msg'], 'failed for 1 of 2: sec@example.com.' ), 'failed address named: ' . $flash['msg'] );
			}
		);
	}
);

/**
 * Messages of digest_failed rows newer than $after_id, oldest first. Each
 * must carry the failure status.
 *
 * @param int $after_id Row id.
 * @return string[]
 */
function asc_it_digest_failed_rows( $after_id ) {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT status, message FROM {$table} WHERE action = 'digest_failed' AND id > %d ORDER BY id", $after_id ) );
	foreach ( $rows as $row ) {
		asc_assert_same( 'failure', $row->status, 'digest_failed status' );
	}
	return wp_list_pluck( $rows, 'message' );
}

/**
 * Set the age of every row of one action.
 *
 * @param string $action  Action slug.
 * @param int    $seconds Age in seconds.
 */
function asc_it_digest_age_rows( $action, $seconds ) {
	global $wpdb;
	$wpdb->update( AI_Site_Connector_Audit_Log::table_name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ), array( 'action' => $action ) );
}

asc_it(
	'digest: a late second run starts where the first one ended, and the digest rows alone send nothing (R62QA-01)',
	function () {
		$restore = asc_it_digest_empty_window();
		try {
			asc_it_with_digest(
				array(
					AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
					AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org',
				),
				function ( $sent ) {
					$option = AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION;
					// An empty first run keeps its window start for the next one.
					AI_Site_Connector_Audit_Digest::run_digest();
					$start = (int) get_option( $option );
					asc_assert( 0 === count( $sent ) && $start > 0 && $start <= time() - DAY_IN_SECONDS, 'empty first run did not keep its window start: ' . $start );

					AI_Site_Connector_Audit_Log::record( 'asc_it_digest_first', array( 'message' => 'First run row.' ) );
					$before = time();
					AI_Site_Connector_Audit_Digest::run_digest();
					asc_assert_same( 1, count( $sent ), 'first digest' );
					$end = (int) get_option( $option );
					asc_assert( $end >= $before && $end <= time(), 'window end stored: ' . $end );

					// Only the digest's own digest_sent row is new: no email, window end kept.
					asc_it_digest_age_rows( 'asc_it_digest_first', 40 * HOUR_IN_SECONDS );
					AI_Site_Connector_Audit_Digest::run_digest();
					asc_assert_same( 1, count( $sent ), 'digest_sent row caused another digest' );
					asc_assert_same( $end, (int) get_option( $option ), 'skipped run moved the window end' );

					// The first run was 29 hours ago; an event followed it two hours later.
					$end = time() - 29 * HOUR_IN_SECONDS;
					update_option( $option, $end, false );
					asc_it_digest_age_rows( 'digest_sent', 29 * HOUR_IN_SECONDS );
					AI_Site_Connector_Audit_Log::record( 'asc_it_digest_gap', array( 'message' => 'Row in the gap.' ) );
					asc_it_digest_age_rows( 'asc_it_digest_gap', 27 * HOUR_IN_SECONDS );
					AI_Site_Connector_Audit_Digest::run_digest();
					asc_assert_same( 2, count( $sent ), 'second digest' );
					asc_assert( false !== strpos( $sent[1][2], 'asc_it_digest_gap' ), 'event between the runs skipped' );
					asc_assert( false === strpos( $sent[1][2], 'asc_it_digest_first' ), 'event of the first digest repeated' );
					asc_assert( false !== strpos( $sent[1][2], esc_html( ' from ' . AI_Site_Connector_Admin_Page::format_local_time( $end ) . ' to ' ) ), 'real window not shown' );
					asc_assert( (int) get_option( $option ) > $end, 'window end not advanced' );
				}
			);
		} finally {
			$restore();
		}
	}
);

asc_it(
	'digest: turning the digest off forgets the last window (R62QA-01)',
	function () {
		asc_it_with_digest(
			array(
				AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
				AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION => 1767366000,
			),
			function () {
				$save = array( 'AI_Site_Connector_Audit_Digest', 'handle_save_settings' );
				asc_it_digest_admin_post( $save, array( 'digest_cadence' => 'weekly' ) );
				asc_assert_same( 1767366000, (int) get_option( AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION ), 'cadence change keeps the window end' );
				asc_it_digest_admin_post( $save, array( 'digest_cadence' => 'off' ) );
				asc_assert_same( false, get_option( AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION ), 'off keeps a stale window end' );
			}
		);
	}
);

asc_it(
	'digest: a scheduled run that fails for some or all recipients records digest_failed without addresses (R62QA-03)',
	function () {
		asc_it_with_digest(
			array(
				AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
				AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org, sec@example.com',
			),
			function ( $sent ) {
				global $wpdb;
				$table   = AI_Site_Connector_Audit_Log::table_name();
				$option  = AI_Site_Connector_Audit_Digest::WINDOW_END_OPTION;
				$run     = array( 'AI_Site_Connector_Audit_Digest', 'run_digest' );
				$refused = array( 'ops@example.org', 'sec@example.com' );
				$refuse  = static function ( $phpmailer ) use ( &$refused ) {
					foreach ( $phpmailer->getToAddresses() as $address ) {
						if ( in_array( $address[0], $refused, true ) ) {
							$phpmailer->asc_refuse = true;
						}
					}
				};
				AI_Site_Connector_Audit_Log::record( 'asc_it_digest_event', array( 'message' => 'Synthetic digest row.' ) );

				$last = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
				asc_it_with_filter( 'phpmailer_init', $refuse, $run );
				asc_assert_same( 0, count( $sent ), 'every email refused' );
				$rows = asc_it_digest_failed_rows( $last );
				asc_assert_same( 1, count( $rows ), 'one digest_failed row for a total failure' );
				asc_assert( false !== strpos( $rows[0], 'failed for 2 of 2 recipients' ), 'total failure counts: ' . $rows[0] );
				asc_assert( false === strpos( $rows[0], '@' ), 'address in the audit row' );
				// Even on the first run the start is kept, so a late retry still covers this window.
				$kept = (int) get_option( $option );
				asc_assert( $kept > 0 && $kept <= time() - DAY_IN_SECONDS, 'failed digest did not keep its window start: ' . $kept );

				$refused = array( 'sec@example.com' );
				$last    = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
				asc_it_with_filter( 'phpmailer_init', $refuse, $run );
				asc_assert_same( 1, count( $sent ), 'one email accepted' );
				$rows = asc_it_digest_failed_rows( $last );
				asc_assert_same( 1, count( $rows ), 'one digest_failed row for a partial failure' );
				asc_assert( false !== strpos( $rows[0], 'failed for 1 of 2 recipients' ), 'partial failure counts: ' . $rows[0] );
				asc_assert( false === strpos( $rows[0], '@' ), 'address in the audit row' );
				asc_assert( (int) get_option( $option ) > $kept, 'partly sent digest did not move the window' );

				AI_Site_Connector_Audit_Log::record( 'asc_it_digest_event', array( 'message' => 'Synthetic digest row.' ) );
				$last = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
				AI_Site_Connector_Audit_Digest::run_digest();
				asc_assert_same( array(), asc_it_digest_failed_rows( $last ), 'successful digest recorded a failure' );

				update_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, 'not-an-email' );
				AI_Site_Connector_Audit_Digest::run_digest();
				$rows = asc_it_digest_failed_rows( $last );
				asc_assert_same( 1, count( $rows ), 'one digest_failed row without recipients' );
				asc_assert( false !== strpos( $rows[0], 'no valid recipient' ), 'no-recipient message: ' . $rows[0] );
			}
		);
	}
);

asc_it(
	'digest: a capped list of digest rows alone sends nothing, but a real event behind it does (R62QA-01)',
	function () {
		$restore = asc_it_digest_empty_window();
		try {
			asc_it_with_digest(
				array(
					AI_Site_Connector_Audit_Digest::CADENCE_OPTION    => 'daily',
					AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION => 'ops@example.org',
				),
				function ( $sent ) {
					$run = static function () {
						asc_it_with_filter(
							'ai_site_connector_audit_digest_max_events',
							static function () {
								return 1;
							},
							array( 'AI_Site_Connector_Audit_Digest', 'run_digest' )
						);
					};
					AI_Site_Connector_Audit_Log::record( 'digest_sent', array( 'message' => 'Synthetic digest row.' ) );
					AI_Site_Connector_Audit_Log::record( 'digest_failed', array( 'message' => 'Synthetic digest row.' ) );
					$run();
					asc_assert_same( 0, count( $sent ), 'digest rows alone caused a digest' );

					AI_Site_Connector_Audit_Log::record( 'asc_it_digest_event', array( 'message' => 'Synthetic event.' ) );
					AI_Site_Connector_Audit_Log::record( 'digest_sent', array( 'message' => 'Synthetic digest row.' ) );
					$run();
					asc_assert_same( 1, count( $sent ), 'event behind the cap not reported' );
				}
			);
		} finally {
			$restore();
		}
	}
);
