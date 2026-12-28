<?php
/**
 * Audit-log webhook forwarder.
 *
 * Optional outbound delivery of every audit_log row to a configured
 * webhook URL (Slack / Discord / Datadog / generic JSON POST). Delivery
 * is always non-blocking — row ids are queued in a non-autoloaded option
 * and drained in batches by one WP-Cron event, with retry and backoff for
 * transient failures. A misconfigured receiver never blocks audit writes
 * or REST traffic.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Audit_Webhook {

	const URL_OPTION    = 'ai_site_connector_webhook_url';
	const SECRET_OPTION = 'ai_site_connector_webhook_secret';
	const FORMAT_OPTION = 'ai_site_connector_webhook_format';
	const FILTER_OPTION = 'ai_site_connector_webhook_event_filter';
	// '1' = stop sending the replayable v1 X-AISC-Signature header (R5SEC-12).
	const V2_ONLY_OPTION = 'ai_site_connector_webhook_v2_only';
	// Admin_Form_State key for a refused save's input (R16UX-01).
	const FORM_KEY = 'webhook';
	// Element id of the Audit tab's webhook card; refused saves land on it (R31UX-02).
	const CARD_ID = 'asc-audit-webhook';
	const DELIVERY_HOOK = 'ai_site_connector_webhook_deliver'; // Legacy per-row event (pre-queue).
	const DRAIN_HOOK    = 'ai_site_connector_webhook_drain';
	const QUEUE_OPTION  = 'ai_site_connector_webhook_queue';
	const BATCH_SIZE    = 20;
	const MAX_ATTEMPTS  = 4;
	const RETRY_BASE    = 60;
	const QUEUE_MAX     = 500;
	const SECRET_MAX_LENGTH = 1024;
	// R5SEC-13: shortest secret the settings form accepts, in bytes. A short
	// HMAC key can be brute-forced offline from one signed delivery.
	const SECRET_MIN_LENGTH = 32;
	const TEST_ACTION   = 'webhook_test_event';
	const QUEUE_LOCK_WAIT = 5;
	// Receivers answer with a status code; the body is never read, so cap
	// what a hostile receiver can stream into PHP memory (SEC2-13).
	const RESPONSE_MAX_BYTES = 65536;
	// Default replay window a receiver should allow for X-AISC-Timestamp (SEC-27).
	const SIGNATURE_TOLERANCE = 300;
	// Last delivery outcome for the admin card (R5UX-09). Not autoloaded.
	const HEALTH_OPTION = 'ai_site_connector_webhook_health';
	// Longest failure detail (bytes) kept in HEALTH_OPTION.
	const HEALTH_MESSAGE_MAX = 200;
	// Queue overflow bookkeeping (R5SEC-14). Not autoloaded.
	const OVERFLOW_OPTION = 'ai_site_connector_webhook_overflow';
	const OVERFLOW_ACTION = 'webhook_queue_overflow';
	// At most one webhook_queue_overflow audit row per this many seconds.
	const OVERFLOW_LOG_INTERVAL = 3600;

	/**
	 * Default event filter — "critical" events forwarded out of the box.
	 * Admins can override on the Audit tab.
	 */
	private static $default_filter = array(
		'connection_pack_generated',
		'connection_pack_downloaded',
		'pack_download_token_minted',
		'application_password_revoked',
		'application_password_rotated',
		'application_password_expired',
		'application_password_management_refused',
		'application_password_rotation_refused',
		'ai_user_admin_refused',
		'update_started',
		'update_completed',
		'update_failed',
		'route_scope_denied',
		'ip_allowlist_denied',
		'application_password_expired_use',
	);

	/**
	 * Content-change events (FEAT-22). Not forwarded by default: an admin
	 * ticks them on the Audit tab so Slack, CI deploys or repo sync can
	 * react to AI edits.
	 *
	 * @var string[]
	 */
	private static $content_events = array(
		'content_published',
		'content_updated',
		'content_rolled_back',
		'content_trashed',
		'content_restored',
		'content_search_replace',
	);

	public static function register_hooks() {
		add_action( 'ai_site_connector_audit_recorded', array( __CLASS__, 'maybe_enqueue' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_post_status' ), 10, 3 );
		add_action( self::DELIVERY_HOOK, array( __CLASS__, 'deliver' ), 10, 1 );
		add_action( self::DRAIN_HOOK, array( __CLASS__, 'drain_queue' ) );
		add_action( 'admin_post_ai_site_connector_save_webhook', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_ai_site_connector_test_webhook', array( __CLASS__, 'handle_test' ) );
	}

	public static function configured_url() {
		return (string) get_option( self::URL_OPTION, '' );
	}
	public static function configured_format() {
		$f = (string) get_option( self::FORMAT_OPTION, 'auto' );
		return in_array( $f, array( 'auto', 'generic', 'slack', 'discord', 'datadog' ), true ) ? $f : 'auto';
	}
	/**
	 * The webhook HMAC secret. Constant wins over option so operators can keep
	 * the secret out of the database (preferred for shared-host backups, audit
	 * dumps, and SQLi blast-radius reduction).
	 *
	 * Define `AI_SITE_CONNECTOR_WEBHOOK_SECRET` in wp-config.php to use the
	 * constant path.
	 */
	public static function configured_secret() {
		$constant = self::constant_secret();
		if ( '' !== $constant ) {
			return $constant;
		}
		return (string) get_option( self::SECRET_OPTION, '' );
	}

	/**
	 * Whether deliveries omit the legacy v1 X-AISC-Signature header and
	 * carry only the replay-resistant v2 signature (R5SEC-12). The
	 * AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY constant, when defined, wins over
	 * the Audit tab setting. Default false (both headers are sent).
	 *
	 * @return bool
	 */
	public static function v2_only() {
		if ( defined( 'AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY' ) ) {
			return (bool) AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY;
		}
		return '1' === (string) get_option( self::V2_ONLY_OPTION, '0' );
	}

	/**
	 * Whether the v2-only setting is locked by the wp-config.php constant.
	 *
	 * @return bool
	 */
	public static function v2_only_locked() {
		return defined( 'AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY' );
	}

	/**
	 * The wp-config.php secret, or '' when the constant is absent or empty.
	 *
	 * @return string
	 */
	private static function constant_secret() {
		if ( defined( 'AI_SITE_CONNECTOR_WEBHOOK_SECRET' ) && '' !== (string) AI_SITE_CONNECTOR_WEBHOOK_SECRET ) {
			return (string) AI_SITE_CONNECTOR_WEBHOOK_SECRET;
		}
		return '';
	}

	/**
	 * What the admin form may show about the secret. Never contains the
	 * secret itself: the field is write-only and the value never reaches
	 * HTML or page source.
	 *
	 * 'weak' is true when the active secret (option or constant) is shorter
	 * than SECRET_MIN_LENGTH bytes. Such secrets keep signing deliveries,
	 * but the admin is told to replace them (R5SEC-13).
	 *
	 * @return array{source:string,has_secret:bool,editable:bool,weak:bool}
	 */
	public static function secret_field_state() {
		$source = self::secret_source();
		return array(
			'source'     => $source,
			'has_secret' => 'none' !== $source,
			'editable'   => 'constant' !== $source,
			'weak'       => self::is_weak_secret( self::configured_secret() ),
		);
	}

	/**
	 * Whether a non-empty secret is shorter than SECRET_MIN_LENGTH bytes.
	 *
	 * @param string $secret Secret to check.
	 * @return bool
	 */
	public static function is_weak_secret( $secret ) {
		$secret = (string) $secret;
		return '' !== $secret && strlen( $secret ) < self::SECRET_MIN_LENGTH;
	}

	/**
	 * Apply the secret field from the settings form.
	 *
	 * - Constant defined: the database copy is never written. A stored copy
	 *   identical to the constant (left behind by older versions that echoed
	 *   the constant into the form) is deleted.
	 * - $clear: delete the stored secret.
	 * - Non-empty $posted: store it (not autoloaded).
	 * - Empty $posted: keep the stored secret (the field is write-only).
	 *
	 * @param string $posted Sanitized submitted value.
	 * @param bool   $clear  Whether "remove stored secret" was ticked.
	 * @return string 'constant' | 'cleared' | 'updated' | 'kept'
	 */
	public static function apply_posted_secret( $posted, $clear ) {
		$constant = self::constant_secret();
		if ( '' !== $constant ) {
			if ( hash_equals( $constant, (string) get_option( self::SECRET_OPTION, '' ) ) ) {
				delete_option( self::SECRET_OPTION );
			}
			return 'constant';
		}
		if ( $clear ) {
			delete_option( self::SECRET_OPTION );
			return 'cleared';
		}
		$posted = (string) $posted;
		if ( '' !== $posted ) {
			update_option( self::SECRET_OPTION, $posted, false );
			return 'updated';
		}
		return 'kept';
	}

	/**
	 * Validate a submitted webhook secret (already unslashed) without
	 * altering it. The HMAC key must reach the database byte-for-byte, so
	 * nothing is trimmed or stripped: values with control characters,
	 * shorter than SECRET_MIN_LENGTH bytes or longer than SECRET_MAX_LENGTH
	 * bytes are rejected instead. An empty value means "keep the stored
	 * secret" and passes through.
	 *
	 * @param mixed $raw Unslashed POST value.
	 * @return string|WP_Error The secret, or an error to show the admin.
	 */
	public static function normalize_posted_secret( $raw ) {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			return new WP_Error( 'asc_webhook_secret_invalid', __( 'Webhook settings not saved: the secret contains control characters (tabs, line breaks or similar). Paste the secret on a single line.', 'ai-site-connector' ) );
		}
		if ( '' !== $raw && strlen( $raw ) < self::SECRET_MIN_LENGTH ) {
			return new WP_Error(
				'asc_webhook_secret_invalid',
				sprintf(
					/* translators: %d: minimum length in bytes. */
					__( 'Webhook settings not saved: the secret must be at least %d characters long. Use "Generate secret" to create a strong one. The previous secret was kept.', 'ai-site-connector' ),
					self::SECRET_MIN_LENGTH
				)
			);
		}
		if ( strlen( $raw ) > self::SECRET_MAX_LENGTH ) {
			return new WP_Error(
				'asc_webhook_secret_invalid',
				sprintf(
					/* translators: %d: maximum length in bytes. */
					__( 'Webhook settings not saved: the secret is longer than %d bytes.', 'ai-site-connector' ),
					self::SECRET_MAX_LENGTH
				)
			);
		}
		return $raw;
	}

	/**
	 * Where is the active webhook secret coming from? Used by the admin UI to
	 * tell the operator whether they're storing the secret in the database or
	 * in wp-config.php.
	 *
	 * @return string 'constant' | 'option' | 'none'
	 */
	public static function secret_source() {
		if ( defined( 'AI_SITE_CONNECTOR_WEBHOOK_SECRET' ) && '' !== (string) AI_SITE_CONNECTOR_WEBHOOK_SECRET ) {
			return 'constant';
		}
		$stored = (string) get_option( self::SECRET_OPTION, '' );
		return '' === $stored ? 'none' : 'option';
	}
	/**
	 * Audit actions forwarded to the webhook. Never saved: the default
	 * list. A saved empty list means "forward nothing" (R57UX-01), which is
	 * what the Audit tab shows when every box is unticked.
	 *
	 * @return string[]
	 */
	public static function configured_filter() {
		$raw = get_option( self::FILTER_OPTION, null );
		if ( null === $raw ) {
			return self::$default_filter;
		}
		if ( is_array( $raw ) ) {
			return array_filter( array_map( 'sanitize_key', $raw ) );
		}
		return self::$default_filter;
	}
	public static function default_filter_list() {
		return self::$default_filter;
	}

	/**
	 * Opt-in content-change events offered on the Audit tab (FEAT-22).
	 *
	 * @return string[]
	 */
	public static function content_event_list() {
		return self::$content_events;
	}

	/**
	 * Post meta set on a post an AI credential scheduled (R20SEC-03), so
	 * the content_published row is still written when WP-Cron publishes it
	 * later without an Application Password.
	 */
	const AI_SCHEDULED_META = '_ai_site_connector_ai_scheduled';

	/**
	 * transition_post_status callback: audit a post an AI credential
	 * published (FEAT-22). The row reaches the webhook like any other audit
	 * row when content_published is ticked. Updates, rollbacks and trash
	 * through the plugin's own content tools already write their own rows.
	 *
	 * R20SEC-03: an AI credential that makes a post private, or schedules
	 * it ('future'), also gets a content_published row (meta.post_status
	 * says which). A scheduled post is tagged with AI_SCHEDULED_META, and
	 * when it goes live (WP-Cron, no AI request) a second row records the
	 * publication. An AI edit of a post someone else scheduled tags it the
	 * same way. Unscheduling the post (draft, trash, ...) drops the tag.
	 *
	 * @param string       $new_status New status.
	 * @param string       $old_status Old status.
	 * @param object|null  $post       Post (WP_Post; any object with ID, post_type, post_title).
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ) {
		// future -> future is an edit of a scheduled post: an AI credential
		// editing (or rescheduling) a post a person scheduled is tagged too.
		if ( ( $new_status === $old_status && 'future' !== $new_status ) || ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}
		$id = (int) $post->ID;
		if ( ! in_array( $new_status, array( 'publish', 'future', 'private' ), true ) ) {
			if ( 'future' === $old_status ) {
				delete_post_meta( $id, self::AI_SCHEDULED_META );
			}
			return;
		}
		$type = isset( $post->post_type ) ? (string) $post->post_type : '';
		if ( in_array( $type, array( 'revision', 'nav_menu_item', 'customize_changeset', 'wp_global_styles' ), true ) ) {
			return;
		}
		$was_scheduled = 'future' === $old_status;
		if ( ! self::is_ai_request() ) {
			// WP-Cron (or a person) publishing a post an AI credential scheduled.
			if ( $was_scheduled && 'future' !== $new_status && get_post_meta( $id, self::AI_SCHEDULED_META, true ) ) {
				delete_post_meta( $id, self::AI_SCHEDULED_META );
				self::record_published( $post, $new_status, sprintf( 'Post %1$d (%2$s) went live as %3$s; an AI credential scheduled it.', $id, $type, $new_status ), array( 'scheduled_by_ai' => true ) );
			}
			return;
		}
		if ( 'future' === $new_status ) {
			if ( $was_scheduled && get_post_meta( $id, self::AI_SCHEDULED_META, true ) ) {
				return; // Already recorded and tagged: one row per scheduling, not per edit.
			}
			update_post_meta( $id, self::AI_SCHEDULED_META, 1 );
			$when = isset( $post->post_date_gmt ) ? (string) $post->post_date_gmt : '';
			self::record_published( $post, $new_status, sprintf( 'Post %1$d (%2$s) scheduled by an AI credential to publish at %3$s UTC (was %4$s).', $id, $type, $when, (string) $old_status ), array( 'scheduled_for' => $when ) );
			return;
		}
		if ( $was_scheduled ) {
			delete_post_meta( $id, self::AI_SCHEDULED_META );
		}
		if ( 'private' === $new_status ) {
			if ( 'publish' === $old_status ) {
				return; // Hiding a public post is not a publication.
			}
			self::record_published( $post, $new_status, sprintf( 'Post %1$d (%2$s) published privately by an AI credential (was %3$s).', $id, $type, (string) $old_status ) );
			return;
		}
		if ( 'publish' === $old_status ) {
			return;
		}
		self::record_published( $post, null, sprintf( 'Post %d (%s) published by an AI credential (was %s).', $id, $type, (string) $old_status ) );
	}

	/**
	 * Write a content_published row for a post.
	 *
	 * @param object      $post    Post.
	 * @param string|null $status  Status to note in meta.post_status, or null for none (a plain publish).
	 * @param string      $message Row message.
	 * @param array       $meta    Extra meta.
	 */
	private static function record_published( $post, $status, $message, array $meta = array() ) {
		$title = isset( $post->post_title ) ? wp_strip_all_tags( (string) $post->post_title ) : '';
		$row   = array(
			'tool'        => 'content',
			'status'      => 'success',
			'target_type' => 'post',
			'target_id'   => (int) $post->ID,
			'message'     => $message,
			'summary'     => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 120 ) : substr( $title, 0, 120 ),
		);
		if ( null !== $status ) {
			$row['meta'] = array_merge( array( 'post_status' => $status ), $meta );
		}
		AI_Site_Connector_Audit_Log::record( 'content_published', $row );
	}

	/**
	 * Is this request an AI client: an AI credential's Application Password
	 * (minted by this plugin or owned by an AI Site Operator), or an OAuth
	 * Bearer AI client (R22SEC-02)? Delegates to the shared predicate the
	 * kill switch and rate limiter use, so every AI auth path is audited.
	 *
	 * @return bool
	 */
	private static function is_ai_request() {
		return class_exists( 'AI_Site_Connector_Permissions' ) && AI_Site_Connector_Permissions::is_ai_request();
	}

	public static function maybe_enqueue( $row_id, $action ) {
		$row_id = (int) $row_id;
		if ( $row_id <= 0 || '' === self::configured_url() ) {
			return;
		}
		// Never forward our own delivery failures, even when a saved filter
		// names them: a dead receiver would feed itself forever.
		if ( 'webhook_delivery_failed' === $action ) {
			return;
		}
		// The admin's "Send test webhook" button must always deliver, or a
		// filtered-out test reads as a broken (or working) receiver.
		// An empty filter forwards nothing else (R57UX-01).
		if ( self::TEST_ACTION !== $action && ! in_array( $action, self::configured_filter(), true ) ) {
			return;
		}
		// Queue the row id and make sure exactly one drain event exists.
		// Delivery runs out-of-band from the originating request, and a
		// burst of audit rows costs one cron entry instead of one each
		// (every cron entry rewrites the autoloaded 'cron' option, and with
		// DISABLE_WP_CRON per-row events pile up between system-cron runs).
		self::queue_push( $row_id, self::is_alert_action( $action ) ? 1 : 0 );
		self::schedule_drain( time() );
	}

	/**
	 * Whether a queued row is an alert that queue overflow evicts last
	 * (R5SEC-14): the default "critical" events plus any failure, denial or
	 * other security-relevant action. Everything else (success / info rows,
	 * content events, the admin test event) is routine and evicted first.
	 *
	 * @param string $action Action slug.
	 * @return bool
	 */
	public static function is_alert_action( $action ) {
		$action = (string) $action;
		// The admin test event and our own overflow notice are routine: a
		// notice about dropped rows must never displace a queued alert.
		if ( self::TEST_ACTION === $action || self::OVERFLOW_ACTION === $action ) {
			return false;
		}
		if ( in_array( $action, self::$default_filter, true ) ) {
			return true;
		}
		return 1 === preg_match( '/(denied|failed|failure|refused|revoked|expired|blocked|error|rate_limited|rollback)/', $action );
	}

	/**
	 * Cron callback: deliver due queued rows in one batch.
	 *
	 * Transient failures (network errors, 408/425/429, 5xx) are retried with
	 * exponential backoff up to MAX_ATTEMPTS; the first transient failure in
	 * a batch defers the rest of the batch so a dead receiver costs one
	 * timeout per run, not one per row. Permanent failures (url guard, 3xx,
	 * other 4xx) are logged and dropped.
	 */
	public static function drain_queue() {
		// One drain at a time: a second concurrent run (duplicate cron
		// event, overlapping system cron) would send the same rows twice.
		$drain_lock = self::lock( self::lock_name( 'drain' ), 0 );
		if ( false === $drain_lock ) {
			return; // The running drain reschedules when it finishes.
		}
		try {
			self::drain_queue_locked();
		} finally {
			self::unlock( $drain_lock );
		}
	}

	/**
	 * Body of drain_queue(), run while holding the drain lock.
	 */
	private static function drain_queue_locked() {
		$url = self::configured_url();
		if ( '' === $url ) {
			self::with_queue_lock(
				static function () {
					delete_option( self::QUEUE_OPTION );
				}
			);
			wp_clear_scheduled_hook( self::DRAIN_HOOK );
			return;
		}
		$queue = self::fresh_queue();
		if ( empty( $queue ) ) {
			wp_clear_scheduled_hook( self::DRAIN_HOOK );
			return;
		}
		$now = time();
		$due = array();
		foreach ( $queue as $entry ) {
			if ( $entry['next'] <= $now ) {
				$due[] = $entry;
				if ( count( $due ) >= self::BATCH_SIZE ) {
					break;
				}
			}
		}

		$outcomes = array();
		if ( ! empty( $due ) ) {
			// Re-check the URL at delivery time, not just at save time (DNS
			// rebinding defence). One check (one DNS lookup) covers the whole
			// batch; every request in it is pinned to the IP approved here.
			$guard = AI_Site_Connector_Url_Guard::inspect( $url, 'webhook_delivery' );
			if ( is_wp_error( $guard ) ) {
				self::log_delivery_failure( $url, 'url_guard_' . $guard->get_error_code(), $guard->get_error_message() );
				foreach ( $due as $entry ) {
					$outcomes[ $entry['id'] ] = 'drop';
				}
			} else {
				$deferring = false;
				foreach ( $due as $entry ) {
					if ( $deferring ) {
						$outcomes[ $entry['id'] ] = 'defer';
						continue;
					}
					$result = self::send_row( $url, $entry['id'], $guard );
					if ( 'ok' === $result['result'] ) {
						self::record_health_success( $url );
					}
					if ( 'fail' === $result['result'] ) {
						self::log_delivery_failure( $url, $result['code'], $result['detail'] );
					}
					if ( 'retry' === $result['result'] ) {
						// No audit row until retries run out, but the card
						// shows the receiver is failing right away.
						self::record_health_failure( $url, $result['code'], $result['detail'] );
						$deferring = true;
					}
					$outcomes[ $entry['id'] ] = $result;
				}
			}
		}

		// Merge into a fresh read, under the queue lock, so rows queued by
		// other requests while we were sending survive. The lock is not held
		// across the HTTP calls above.
		self::with_queue_lock(
			static function () use ( $outcomes, $now, $url ) {
				self::merge_outcomes( $outcomes, $now, $url );
			}
		);
		self::reschedule_drain();
	}

	/**
	 * Apply delivery outcomes to the current queue. Caller holds the queue lock.
	 *
	 * @param array  $outcomes Row id => 'defer' | 'drop' | send_row() result.
	 * @param int    $now      Drain start time.
	 * @param string $url      Receiver URL (for failure rows).
	 */
	private static function merge_outcomes( array $outcomes, $now, $url ) {
		$keep = array();
		foreach ( self::fresh_queue() as $entry ) {
			$id = $entry['id'];
			if ( ! isset( $outcomes[ $id ] ) ) {
				$keep[] = $entry;
				continue;
			}
			$outcome = $outcomes[ $id ];
			if ( 'defer' === $outcome ) {
				$entry['next'] = $now + self::retry_delay( max( 1, $entry['attempts'] ) );
				$keep[]        = $entry;
				continue;
			}
			if ( ! is_array( $outcome ) || 'retry' !== $outcome['result'] ) {
				continue; // Delivered, dropped, or permanently failed.
			}
			$attempts = $entry['attempts'] + 1;
			if ( $attempts >= self::MAX_ATTEMPTS ) {
				self::log_delivery_failure( $url, $outcome['code'], trim( $outcome['detail'] . ' (gave up after ' . $attempts . ' attempts)' ) );
				continue;
			}
			$keep[] = array(
				'id'       => $id,
				'attempts' => $attempts,
				'next'     => $now + self::retry_delay( $attempts ),
				'p'        => $entry['p'],
			);
		}
		self::save_queue( $keep );
	}

	/**
	 * Replace every pending drain event with one at the earliest due entry,
	 * or none when the queue is empty.
	 *
	 * WP-Cron unschedules an event before running it, but a drain can also
	 * run outside cron (direct call, or a duplicate event left by a race).
	 * A leftover event due earlier than the backoff time would otherwise
	 * make schedule_drain() keep it and retry before the backoff expires.
	 * The queue is re-read after clearing so a row enqueued concurrently
	 * (whose drain event the clear just removed) is still covered.
	 */
	private static function reschedule_drain() {
		wp_clear_scheduled_hook( self::DRAIN_HOOK );
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$queue = self::get_queue();
		if ( empty( $queue ) ) {
			return;
		}
		wp_schedule_single_event( max( time(), min( array_column( $queue, 'next' ) ) ), self::DRAIN_HOOK );
	}

	/**
	 * Legacy single-row delivery. Kept so per-row events scheduled by
	 * versions before the batched queue still deliver after an upgrade.
	 *
	 * @param int $row_id Audit row id.
	 */
	public static function deliver( $row_id ) {
		$url = self::configured_url();
		if ( '' === $url ) {
			return;
		}
		// Re-check the URL at delivery time, not just at save time. DNS can
		// change between when the operator typed it and when WP-Cron fires —
		// re-resolving on every send is the standard defense-in-depth pattern
		// against DNS rebinding for SSRF.
		$guard = AI_Site_Connector_Url_Guard::inspect( $url, 'webhook_delivery' );
		if ( is_wp_error( $guard ) ) {
			self::log_delivery_failure( $url, 'url_guard_' . $guard->get_error_code(), $guard->get_error_message() );
			return;
		}
		$result = self::send_row( $url, (int) $row_id, $guard );
		if ( 'ok' === $result['result'] ) {
			self::record_health_success( $url );
		}
		if ( 'fail' === $result['result'] || 'retry' === $result['result'] ) {
			self::log_delivery_failure( $url, $result['code'], $result['detail'] );
		}
	}

	/**
	 * POST one audit row. The caller has already run the URL guard.
	 *
	 * @param string              $url    Guarded receiver URL.
	 * @param int                 $row_id Audit row id.
	 * @param array<string,mixed> $guard  Url_Guard::inspect() result for $url.
	 * @return array{result:string,code:string,detail:string} result is
	 *         'ok' | 'skip' (row gone) | 'retry' (transient) | 'fail' (permanent).
	 */
	private static function send_row( $url, $row_id, $guard ) {
		$row = AI_Site_Connector_Audit_Log::get_row( (int) $row_id );
		if ( ! $row ) {
			return array( 'result' => 'skip', 'code' => '', 'detail' => '' );
		}
		$format  = self::configured_format();
		$payload = self::format_payload( $row, self::resolve_format( $format, $url ) );
		$body    = wp_json_encode( $payload );
		$secret  = self::configured_secret();

		$headers = array( 'Content-Type' => 'application/json' );
		if ( '' !== $secret && is_string( $body ) ) {
			$headers = array_merge( $headers, self::signature_headers( $body, $secret, null, '', ! self::v2_only() ) );
		}

		// Guarded request: re-checks the URL, pins the connection to the
		// approved IP (DNS rebinding) and never follows redirects
		// (redirection is forced to 0): a 30x Location could point at an
		// internal or metadata IP the guard never saw. Receivers that move
		// must be re-saved by an admin, which re-runs the guard.
		$response = AI_Site_Connector_Url_Guard::request_checked(
			'POST',
			$url,
			$guard,
			array(
				'timeout'             => 5,
				'headers'             => $headers,
				'body'                => $body,
				'limit_response_size' => self::RESPONSE_MAX_BYTES,
			),
			'webhook_delivery'
		);

		if ( is_wp_error( $response ) ) {
			return array( 'result' => 'retry', 'code' => 'wp_error', 'detail' => (string) $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$code   = 'http_' . $status;
		if ( $status >= 200 && $status < 300 ) {
			// Success — no audit row (would create a row per forwarded event).
			return array( 'result' => 'ok', 'code' => $code, 'detail' => '' );
		}
		if ( $status >= 300 && $status < 400 ) {
			return array( 'result' => 'fail', 'code' => $code, 'detail' => 'redirect not followed' );
		}
		if ( in_array( $status, array( 408, 425, 429 ), true ) || $status >= 500 || 0 === $status ) {
			return array( 'result' => 'retry', 'code' => $code, 'detail' => '' );
		}
		return array( 'result' => 'fail', 'code' => $code, 'detail' => '' );
	}

	/**
	 * Signature headers for one delivery (SEC-27).
	 *
	 * X-AISC-Signature (sha256 HMAC of the body alone) is kept for existing
	 * receivers. X-AISC-Signature-V2 signs "timestamp.nonce.body", so a
	 * receiver that checks it, rejects timestamps older than
	 * SIGNATURE_TOLERANCE seconds and remembers nonces inside that window
	 * cannot be fed a captured payload again. Every attempt (including
	 * retries) gets a fresh timestamp and nonce. With $include_v1 false
	 * (the v2-only setting, R5SEC-12) the legacy header is left out.
	 *
	 * @param string   $body       Exact request body.
	 * @param string   $secret     Shared secret.
	 * @param int|null $now        Unix time (tests).
	 * @param string   $nonce      Nonce (tests); random when ''.
	 * @param bool     $include_v1 Whether to send the legacy X-AISC-Signature.
	 * @return array<string,string>
	 */
	public static function signature_headers( $body, $secret, $now = null, $nonce = '', $include_v1 = true ) {
		$timestamp = (string) ( null === $now ? time() : (int) $now );
		$nonce     = '' === (string) $nonce ? bin2hex( random_bytes( 16 ) ) : (string) $nonce;
		$headers   = array();
		if ( $include_v1 ) {
			$headers['X-AISC-Signature'] = 'sha256=' . hash_hmac( 'sha256', (string) $body, (string) $secret );
		}
		$headers['X-AISC-Timestamp']    = $timestamp;
		$headers['X-AISC-Nonce']        = $nonce;
		$headers['X-AISC-Signature-V2'] = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $nonce . '.' . (string) $body, (string) $secret );
		return $headers;
	}

	/**
	 * Reference receiver check for X-AISC-Signature-V2 (SEC-27). PHP
	 * receivers can copy it; docs/WEBHOOKS.md describes it for others.
	 * Nonce replay inside the window must be tracked by the receiver.
	 *
	 * @param string   $body      Raw request body.
	 * @param string   $timestamp X-AISC-Timestamp header.
	 * @param string   $nonce     X-AISC-Nonce header.
	 * @param string   $signature X-AISC-Signature-V2 header.
	 * @param string   $secret    Shared secret.
	 * @param int      $tolerance Allowed clock skew / age in seconds.
	 * @param int|null $now       Unix time (tests).
	 * @return bool
	 */
	public static function verify_signature( $body, $timestamp, $nonce, $signature, $secret, $tolerance = self::SIGNATURE_TOLERANCE, $now = null ) {
		$timestamp = (string) $timestamp;
		$nonce     = (string) $nonce;
		if ( '' === (string) $secret || '' === $nonce || ! ctype_digit( $timestamp ) ) {
			return false;
		}
		$now = null === $now ? time() : (int) $now;
		if ( abs( $now - (int) $timestamp ) > (int) $tolerance ) {
			return false;
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $nonce . '.' . (string) $body, (string) $secret );
		return hash_equals( $expected, (string) $signature );
	}

	/**
	 * Seconds to wait before the given retry attempt (1-based): 60, 120, 240 …
	 * capped at one hour.
	 *
	 * @param int $attempts Failed attempts so far.
	 * @return int
	 */
	public static function retry_delay( $attempts ) {
		$attempts = max( 1, (int) $attempts );
		return (int) min( 3600, self::RETRY_BASE * pow( 2, $attempts - 1 ) );
	}

	/**
	 * Pending deliveries: list of array( id, attempts, next, p ). p is 1
	 * for alert rows and 0 for routine rows (see is_alert_action()); entries
	 * queued by older versions have no p and count as alerts.
	 *
	 * @return array[]
	 */
	public static function get_queue() {
		$raw = get_option( self::QUEUE_OPTION, array() );
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['id'] ) || (int) $entry['id'] <= 0 ) {
				continue;
			}
			$out[] = array(
				'id'       => (int) $entry['id'],
				'attempts' => isset( $entry['attempts'] ) ? max( 0, (int) $entry['attempts'] ) : 0,
				'next'     => isset( $entry['next'] ) ? (int) $entry['next'] : 0,
				'p'        => isset( $entry['p'] ) && 0 === (int) $entry['p'] ? 0 : 1,
			);
		}
		return $out;
	}

	/**
	 * Delivery health for the admin webhook card (R5UX-09): pending queue
	 * depth plus the time of the last successful delivery and the time and
	 * message of the last failed attempt. Times are Unix timestamps, 0 when
	 * never. last_outcome is 'success', 'failure' or '' (never).
	 *
	 * Outcomes recorded for a different receiver URL (an in-flight drain
	 * that finished after the URL was changed) are ignored.
	 *
	 * @return array{queue_depth:int,last_success:int,last_failure:int,last_failure_message:string,last_outcome:string}
	 */
	public static function delivery_health() {
		$raw = self::health_raw();
		if ( ! isset( $raw['receiver'] ) || self::receiver_key( self::configured_url() ) !== $raw['receiver'] ) {
			$raw = array();
		}
		$failure = isset( $raw['last_failure'] ) ? max( 0, (int) $raw['last_failure'] ) : 0;
		$message = '';
		if ( $failure > 0 && isset( $raw['failure_code'] ) && is_scalar( $raw['failure_code'] ) ) {
			$message = sprintf(
				/* translators: 1: webhook receiver host, 2: result code such as http_503 or wp_error. */
				__( 'Delivery to %1$s failed (%2$s).', 'ai-site-connector' ),
				isset( $raw['failure_host'] ) && is_scalar( $raw['failure_host'] ) && '' !== (string) $raw['failure_host'] ? (string) $raw['failure_host'] : '?',
				(string) $raw['failure_code']
			);
			$detail = isset( $raw['failure_detail'] ) && is_scalar( $raw['failure_detail'] ) ? trim( (string) $raw['failure_detail'] ) : '';
			if ( '' !== $detail ) {
				$message .= ' ' . $detail;
			}
		}
		$outcome = isset( $raw['last_outcome'] ) && in_array( $raw['last_outcome'], array( 'success', 'failure' ), true ) ? $raw['last_outcome'] : '';
		return array(
			'queue_depth'          => count( self::get_queue() ),
			'last_success'         => isset( $raw['last_success'] ) ? max( 0, (int) $raw['last_success'] ) : 0,
			'last_failure'         => $failure,
			'last_failure_message' => $message,
			'last_outcome'         => $outcome,
		);
	}

	/**
	 * Stored HEALTH_OPTION value, or an empty array.
	 *
	 * @return array<string,mixed>
	 */
	private static function health_raw() {
		$raw = get_option( self::HEALTH_OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Opaque key tying stored health to one receiver URL (the URL itself is
	 * not copied into the health option).
	 *
	 * @param string $url Receiver URL.
	 * @return string
	 */
	private static function receiver_key( $url ) {
		return md5( (string) $url );
	}

	/**
	 * Stored health for $url, starting fresh when it belongs to another URL.
	 *
	 * @param string $url Receiver URL.
	 * @return array<string,mixed>
	 */
	private static function health_for( $url ) {
		$raw = self::health_raw();
		$key = self::receiver_key( $url );
		if ( ! isset( $raw['receiver'] ) || $key !== $raw['receiver'] ) {
			$raw = array( 'receiver' => $key );
		}
		return $raw;
	}

	/**
	 * @param string $url Receiver URL the delivery went to.
	 */
	private static function record_health_success( $url ) {
		$raw                 = self::health_for( $url );
		$raw['last_success'] = time();
		$raw['last_outcome'] = 'success';
		update_option( self::HEALTH_OPTION, $raw, false );
	}

	/**
	 * @param string $url    Receiver URL the delivery went to.
	 * @param string $code   Result code (http_503, wp_error, url_guard_...).
	 * @param string $detail Optional detail.
	 */
	private static function record_health_failure( $url, $code, $detail ) {
		$host                  = wp_parse_url( $url, PHP_URL_HOST );
		$raw                   = self::health_for( $url );
		$raw['last_failure']   = time();
		$raw['last_outcome']   = 'failure';
		$raw['failure_host']   = is_string( $host ) ? $host : '';
		$raw['failure_code']   = self::utf8_cut( (string) $code, 64 );
		$raw['failure_detail'] = self::utf8_cut( (string) $detail, self::HEALTH_MESSAGE_MAX );
		update_option( self::HEALTH_OPTION, $raw, false );
	}

	/**
	 * Cut $text to at most $max bytes without splitting a UTF-8 character.
	 *
	 * @param string $text Text.
	 * @param int    $max  Byte limit.
	 * @return string
	 */
	public static function utf8_cut( $text, $max ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = substr( $text, 0, $max );
		// Drop at most three trailing bytes of a split multibyte sequence.
		for ( $i = 0; $i < 3 && '' !== $cut && 1 !== preg_match( '//u', $cut ); $i++ ) {
			$cut = substr( $cut, 0, -1 );
		}
		return $cut;
	}

	private static function save_queue( array $queue ) {
		if ( empty( $queue ) ) {
			delete_option( self::QUEUE_OPTION );
			return;
		}
		// Not autoloaded: the queue is only read by the drain event.
		update_option( self::QUEUE_OPTION, array_values( $queue ), false );
	}

	/**
	 * The queue as stored in the database right now, bypassing this
	 * request's (possibly stale) option cache.
	 *
	 * @return array[]
	 */
	private static function fresh_queue() {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		return self::get_queue();
	}

	/**
	 * MySQL named-lock name, scoped to this database and table prefix
	 * (named locks are server-wide; max 64 characters).
	 *
	 * @param string $which 'queue' or 'drain'.
	 * @return string
	 */
	public static function lock_name( $which ) {
		global $wpdb;
		$prefix = isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return 'asc_webhook_' . $which . '_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $prefix );
	}

	/**
	 * Take a MySQL named lock.
	 *
	 * @param string $name Lock name.
	 * @param int    $wait Seconds to wait.
	 * @return string|false|null Lock name when held; false when another
	 *                           connection holds it; null when named locks
	 *                           are unavailable (non-MySQL drop-ins).
	 */
	private static function lock( $name, $wait ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, (int) $wait ) );
		if ( '1' === (string) $got ) {
			return $name;
		}
		return '0' === (string) $got ? false : null;
	}

	/**
	 * Release a lock taken by lock(). No-op for false/null.
	 *
	 * @param string|false|null $name Lock name.
	 */
	private static function unlock( $name ) {
		global $wpdb;
		if ( ! is_string( $name ) || '' === $name ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * Run a queue read-modify-write under the queue lock so concurrent
	 * requests cannot overwrite each other's entries. If the lock cannot be
	 * had within QUEUE_LOCK_WAIT seconds the write still happens (losing a
	 * race is better than dropping the alert outright).
	 *
	 * @param callable $fn Work to do.
	 */
	private static function with_queue_lock( $fn ) {
		$lock = self::lock( self::lock_name( 'queue' ), self::QUEUE_LOCK_WAIT );
		try {
			$fn();
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Queue a row id under the queue lock, then record any overflow notice
	 * after the lock is released (recording an audit row re-enters
	 * maybe_enqueue()).
	 *
	 * @param int $row_id   Audit row id.
	 * @param int $priority 1 alert, 0 routine.
	 */
	private static function queue_push( $row_id, $priority ) {
		$notice = null;
		self::with_queue_lock(
			static function () use ( $row_id, $priority, &$notice ) {
				$notice = self::queue_push_locked( $row_id, $priority );
			}
		);
		if ( null !== $notice ) {
			self::record_overflow( $notice['rows'], $notice['alerts'] );
		}
	}

	/**
	 * Body of queue_push(), run while holding the queue lock.
	 *
	 * @param int $row_id   Audit row id.
	 * @param int $priority 1 alert, 0 routine.
	 * @return array{rows:int,alerts:int}|null Evictions to report in a
	 *                                         webhook_queue_overflow row, or null.
	 */
	private static function queue_push_locked( $row_id, $priority ) {
		$queue = self::fresh_queue();
		foreach ( $queue as $entry ) {
			if ( $entry['id'] === $row_id ) {
				return null;
			}
		}
		$queue[] = array( 'id' => $row_id, 'attempts' => 0, 'next' => 0, 'p' => $priority ? 1 : 0 );
		// Bounded: a long receiver outage evicts rows rather than growing
		// the option without limit (the rows stay in the audit log itself).
		// Routine rows go first, oldest first, so a flood of low-value rows
		// cannot push queued security alerts out before delivery (R5SEC-14).
		$rows   = 0;
		$alerts = 0;
		while ( count( $queue ) > self::QUEUE_MAX ) {
			$victim = 0;
			foreach ( $queue as $i => $entry ) {
				if ( 0 === $entry['p'] ) {
					$victim = $i;
					break;
				}
			}
			if ( 1 === $queue[ $victim ]['p'] ) {
				++$alerts;
			}
			++$rows;
			array_splice( $queue, $victim, 1 );
		}
		self::save_queue( $queue );
		return $rows > 0 ? self::overflow_notice_locked( $rows, $alerts ) : null;
	}

	/**
	 * Count evictions and decide whether to report them, at most once per
	 * OVERFLOW_LOG_INTERVAL. Caller holds the queue lock, so concurrent
	 * requests neither lose counts nor emit duplicate notices. Evictions
	 * inside the interval (including any caused by the notice's own
	 * enqueue) are carried into the next notice.
	 *
	 * @param int $rows   Entries just evicted.
	 * @param int $alerts How many of them were alerts.
	 * @return array{rows:int,alerts:int}|null Totals to report now, or null.
	 */
	private static function overflow_notice_locked( $rows, $alerts ) {
		wp_cache_delete( self::OVERFLOW_OPTION, 'options' );
		$state   = get_option( self::OVERFLOW_OPTION, array() );
		$state   = is_array( $state ) ? $state : array();
		$last    = isset( $state['last'] ) ? (int) $state['last'] : 0;
		$rows   += isset( $state['rows'] ) ? max( 0, (int) $state['rows'] ) : 0;
		$alerts += isset( $state['alerts'] ) ? max( 0, (int) $state['alerts'] ) : 0;
		$now     = time();
		if ( $last > 0 && $now >= $last && $now - $last < self::OVERFLOW_LOG_INTERVAL ) {
			update_option( self::OVERFLOW_OPTION, array( 'last' => $last, 'rows' => $rows, 'alerts' => $alerts ), false );
			return null;
		}
		// Stamp the interval before the row is recorded: its own enqueue
		// then lands inside the interval and cannot trigger another notice.
		update_option( self::OVERFLOW_OPTION, array( 'last' => $now, 'rows' => 0, 'alerts' => 0 ), false );
		return array( 'rows' => $rows, 'alerts' => $alerts );
	}

	/**
	 * Record the webhook_queue_overflow audit row. Not under the queue lock.
	 *
	 * @param int $rows   Entries dropped.
	 * @param int $alerts How many of them were alerts.
	 */
	private static function record_overflow( $rows, $alerts ) {
		AI_Site_Connector_Audit_Log::record(
			self::OVERFLOW_ACTION,
			array(
				'tool'    => 'webhook',
				'status'  => 'failure',
				'message' => sprintf( 'Webhook queue full (%d rows): %d undelivered rows dropped, %d of them alerts. The rows remain in the audit log.', self::QUEUE_MAX, $rows, $alerts ),
				'meta'    => array( 'queue_max' => self::QUEUE_MAX, 'dropped' => $rows, 'dropped_alerts' => $alerts ),
			)
		);
	}

	/**
	 * Ensure one drain event exists at or before $timestamp.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function schedule_drain( $timestamp ) {
		$next = wp_next_scheduled( self::DRAIN_HOOK );
		if ( false !== $next && (int) $next <= $timestamp ) {
			return;
		}
		if ( false !== $next ) {
			wp_unschedule_event( $next, self::DRAIN_HOOK );
		}
		wp_schedule_single_event( $timestamp, self::DRAIN_HOOK );
	}

	private static function log_delivery_failure( $url, $code, $detail ) {
		self::record_health_failure( $url, $code, $detail );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		AI_Site_Connector_Audit_Log::record(
			'webhook_delivery_failed',
			array(
				'tool'    => 'webhook',
				'status'  => 'failure',
				'message' => sprintf( 'Webhook delivery to %s failed (%s).', $host ? $host : '?', $code ),
				'meta'    => array( 'host' => $host, 'code' => $code, 'detail' => substr( (string) $detail, 0, 200 ) ),
			)
		);
	}

	private static function resolve_format( $format, $url ) {
		if ( 'auto' !== $format ) {
			return $format;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( false !== strpos( $host, 'slack.com' ) || false !== strpos( $host, 'hooks.slack.com' ) ) {
			return 'slack';
		}
		if ( false !== strpos( $host, 'discord.com' ) || false !== strpos( $host, 'discordapp.com' ) ) {
			return 'discord';
		}
		if ( false !== strpos( $host, 'datadoghq.com' ) ) {
			return 'datadog';
		}
		return 'generic';
	}

	private static function format_payload( $row, $format ) {
		$base = array(
			'site_url'   => home_url(),
			'site_name'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'plugin'     => 'ai-site-connector',
			'version'    => defined( 'AI_SITE_CONNECTOR_VERSION' ) ? AI_SITE_CONNECTOR_VERSION : '',
			'row'        => array(
				'id'            => (int) $row->id,
				'created_at'    => (string) $row->created_at,
				'action'        => (string) $row->action,
				'tool'          => (string) $row->tool,
				'status'        => (string) $row->status,
				'actor_user_id' => (int) $row->actor_user_id,
				'app_password_uuid' => isset( $row->app_password_uuid ) ? (string) $row->app_password_uuid : '',
				'message'       => (string) $row->message,
				'summary'       => (string) $row->summary,
				'target_type'   => isset( $row->target_type ) ? (string) $row->target_type : '',
				'target_id'     => isset( $row->target_id ) ? (int) $row->target_id : 0,
			),
		);
		$post = self::payload_post( $row );
		if ( null !== $post ) {
			$base['post'] = $post;
		}
		$text = sprintf(
			'[%s] %s — %s: %s',
			$base['site_name'],
			$row->action,
			$row->status ? $row->status : 'info',
			$row->summary ? $row->summary : $row->message
		);
		// Audit rows carry caller-controlled text (e.g. the route a scoped
		// credential was denied on). Chat receivers parse control syntax in
		// that text: Slack turns <!channel> into a broadcast and <url|label>
		// into a disguised link; Discord pings @everyone and renders
		// [label](url) as a masked link. Escape it so it arrives inert.
		switch ( $format ) {
			case 'slack':
				$text = self::slack_escape( $text );
				$fields = array(
					array( 'title' => 'Action',  'value' => self::slack_escape( $row->action ),  'short' => true ),
					array( 'title' => 'Status',  'value' => self::slack_escape( $row->status ),  'short' => true ),
					array( 'title' => 'Tool',    'value' => self::slack_escape( $row->tool ),    'short' => true ),
					array( 'title' => 'Site',    'value' => self::slack_escape( home_url() ),    'short' => true ),
					array( 'title' => 'Message', 'value' => self::slack_escape( $row->message ) ),
				);
				if ( ! empty( $base['post']['url'] ) ) {
					$fields[] = array( 'title' => 'Post', 'value' => self::slack_escape( $base['post']['url'] ) );
				}
				return array( 'text' => $text, 'attachments' => array( array( 'fallback' => $text, 'fields' => $fields ) ) );
			case 'discord':
				return array(
					'content'          => self::discord_escape( $text ),
					// Never ping anyone, whatever the content says.
					'allowed_mentions' => array( 'parse' => array() ),
				);
			case 'datadog':
				return array(
					'ddsource'  => 'ai-site-connector',
					'ddtags'    => 'env:wordpress,action:' . $row->action . ',status:' . $row->status,
					'hostname'  => wp_parse_url( home_url(), PHP_URL_HOST ),
					'service'   => 'ai-site-connector',
					'message'   => $row->message,
					'meta'      => $base,
				);
			case 'generic':
			default:
				return $base;
		}
	}

	/**
	 * Post details for content-change rows (FEAT-22), or null.
	 *
	 * Only content_* rows get them (R5SEC-10): those are written after the
	 * change went through, so the post is one the caller could act on.
	 * Other rows (a refused MCP call, a tool error) may carry a target id
	 * the caller chose, and resolving it would push a private post's title
	 * and permalink to the receiver.
	 *
	 * @param object $row Audit row.
	 * @return array<string,mixed>|null
	 */
	private static function payload_post( $row ) {
		if ( ! isset( $row->action ) || 0 !== strpos( (string) $row->action, 'content_' ) ) {
			return null;
		}
		if ( ! isset( $row->target_type, $row->target_id ) || 'post' !== (string) $row->target_type || (int) $row->target_id <= 0 ) {
			return null;
		}
		$post = get_post( (int) $row->target_id );
		if ( ! is_object( $post ) ) {
			return array( 'id' => (int) $row->target_id );
		}
		$link = (string) get_permalink( $post );
		return array(
			'id'     => (int) $post->ID,
			'type'   => (string) $post->post_type,
			'status' => (string) $post->post_status,
			'title'  => wp_specialchars_decode( (string) $post->post_title, ENT_QUOTES ),
			'url'    => $link,
		);
	}

	/**
	 * Escape text for a Slack message: Slack's only control characters are
	 * &, < and >, and escaping them disables <!channel>, <@user> and
	 * <url|label> sequences.
	 *
	 * @param mixed $text Untrusted text.
	 * @return string
	 */
	public static function slack_escape( $text ) {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $text );
	}

	/**
	 * Escape text for a Discord message: backslash-escape Markdown so
	 * [label](url) masked links, code spans and spoilers render literally.
	 * Mentions are disabled separately with allowed_mentions.
	 *
	 * @param mixed $text Untrusted text.
	 * @return string
	 */
	public static function discord_escape( $text ) {
		return (string) preg_replace( '/([\\\\*_~`|\[\]()<>#@:])/', '\\\\$1', (string) $text );
	}

	/**
	 * Keep the non-secret input of a refused save for the next render of
	 * the form (R16UX-01). The secret itself is never stored here: only a
	 * flag that the admin typed one which was not saved.
	 *
	 * @param string   $url            URL as typed, without control characters.
	 * @param string   $format         Sanitized format key.
	 * @param string[] $events         Sanitized event keys.
	 * @param bool     $v2only         Whether "V2 only" was ticked.
	 * @param bool     $clear          Whether "remove stored secret" was ticked.
	 * @param bool     $secret_dropped Whether a typed secret was not saved.
	 * @param string   $error_field    Field the refusal is about (R31UX-02): 'url', 'secret' or ''.
	 * @param string   $error_message  Refusal text shown inline under that field.
	 */
	private static function remember_refused_input( $url, $format, array $events, $v2only, $clear, $secret_dropped, $error_field = '', $error_message = '' ) {
		AI_Site_Connector_Admin_Form_State::remember(
			self::FORM_KEY,
			array(
				'url'            => (string) $url,
				'format'         => (string) $format,
				'events'         => array_values( array_map( 'strval', $events ) ),
				'v2_only'        => (bool) $v2only,
				'clear'          => (bool) $clear,
				'secret_dropped' => (bool) $secret_dropped,
				'error_field'    => (string) $error_field,
				'error_message'  => (string) $error_message,
			)
		);
	}

	/**
	 * Audit tab URL a refused webhook save returns to (R31UX-02): the
	 * webhook card, not the top of the tab above the 50-row log table.
	 *
	 * @return string
	 */
	public static function refused_save_url() {
		return AI_Site_Connector_Admin_Page::tab_url( 'audit' ) . '#' . self::CARD_ID;
	}

	/**
	 * Read (once) the input of a refused webhook save, so the form shows
	 * what the admin submitted instead of the saved settings.
	 *
	 * @return array{url: string, format: string, events: string[], v2_only: bool, clear: bool, secret_dropped: bool, error_field: string, error_message: string}|null
	 */
	public static function take_form_input() {
		$state = AI_Site_Connector_Admin_Form_State::take( self::FORM_KEY );
		if ( ! $state ) {
			return null;
		}
		$events = array();
		if ( isset( $state['events'] ) && is_array( $state['events'] ) ) {
			foreach ( $state['events'] as $event ) {
				if ( is_string( $event ) && '' !== sanitize_key( $event ) ) {
					$events[] = sanitize_key( $event );
				}
			}
		}
		return array(
			'url'            => isset( $state['url'] ) && is_string( $state['url'] ) ? $state['url'] : '',
			'format'         => isset( $state['format'] ) && is_string( $state['format'] ) ? sanitize_key( $state['format'] ) : 'auto',
			'events'         => array_values( array_unique( $events ) ),
			'v2_only'        => ! empty( $state['v2_only'] ),
			'clear'          => ! empty( $state['clear'] ),
			'secret_dropped' => ! empty( $state['secret_dropped'] ),
			'error_field'    => isset( $state['error_field'] ) && in_array( $state['error_field'], array( 'url', 'secret' ), true ) ? $state['error_field'] : '',
			'error_message'  => isset( $state['error_message'] ) && is_string( $state['error_message'] ) ? $state['error_message'] : '',
		);
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_webhook', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// Kept as typed so a refused save can show it again: esc_url_raw()
		// returns '' for a scheme it does not allow (R57UX-02). Only the
		// esc_url_raw() result is ever saved.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Control characters removed here; the saved value goes through esc_url_raw() below.
		$typed_url = isset( $_POST['webhook_url'] ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_unslash( (string) $_POST['webhook_url'] ) ) ) : '';
		$url       = esc_url_raw( $typed_url );
		// Not sanitize_text_field(): it strips %XX octets, <...> runs and
		// inner whitespace, silently changing random secrets so receiver
		// signatures never match. Only control characters are refused.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by normalize_posted_secret(); stored verbatim on purpose.
		$secret = isset( $_POST['webhook_secret'] ) ? self::normalize_posted_secret( wp_unslash( $_POST['webhook_secret'] ) ) : '';
		$clear  = ! empty( $_POST['webhook_secret_clear'] );
		$v2only = ! empty( $_POST['webhook_v2_only'] );
		$format = isset( $_POST['webhook_format'] ) ? sanitize_key( wp_unslash( (string) $_POST['webhook_format'] ) ) : 'auto';
		$events = isset( $_POST['webhook_events'] ) && is_array( $_POST['webhook_events'] )
			? array_filter( array_map( 'sanitize_key', wp_unslash( $_POST['webhook_events'] ) ) )
			: array();

		if ( is_wp_error( $secret ) ) {
			// R16UX-01: nothing is saved, so keep the rest of the form.
			self::remember_refused_input( $typed_url, $format, $events, $v2only, $clear, true, 'secret', $secret->get_error_message() );
			AI_Site_Connector_Admin_Page::flash_public( $secret->get_error_message(), 'error' );
			wp_safe_redirect( self::refused_save_url() );
			exit;
		}

		// R21UX-02: a new secret and "Remove the stored secret" together are
		// ambiguous. Saving used to drop the new secret silently, so the
		// receiver (given the new secret) rejected every unsigned delivery.
		// Refuse instead, and re-show the form with Remove unticked.
		if ( $clear && '' !== $secret && '' === self::constant_secret() ) {
			$message = __( 'Webhook settings not saved: you entered a new secret and also ticked "Remove the stored secret". Enter the secret again to save it, or leave the field empty and tick Remove to delete the stored one.', 'ai-site-connector' );
			self::remember_refused_input( $typed_url, $format, $events, $v2only, false, true, 'secret', $message );
			AI_Site_Connector_Admin_Page::flash_public( $message, 'error' );
			wp_safe_redirect( self::refused_save_url() );
			exit;
		}

		// SSRF guard at save time gives operators a clear inline error instead
		// of a silent delivery failure later. Empty URL is fine (disables the
		// webhook) — only check when there's something to validate. A typed URL
		// that sanitizes to '' (such as htps://) is refused, not saved as
		// blank, so a typo never wipes a working webhook (R57UX-02).
		if ( '' !== $typed_url ) {
			$guard = '' === $url
				? new WP_Error( 'asc_url_bad_scheme', __( 'URL scheme must be http or https.', 'ai-site-connector' ) )
				: AI_Site_Connector_Url_Guard::check_outbound_safe( $url, 'webhook_save' );
			if ( is_wp_error( $guard ) ) {
				$secret_dropped = '' !== $secret && ! $clear;
				$message        = sprintf(
					/* translators: %s: guard error message. */
					__( 'Webhook settings not saved: the URL was rejected: %s', 'ai-site-connector' ),
					$guard->get_error_message()
				);
				self::remember_refused_input( $typed_url, $format, $events, $v2only, $clear, $secret_dropped, 'url', $message );
				if ( $secret_dropped ) {
					$message .= ' ' . __( 'The secret you entered was not saved either; enter it again.', 'ai-site-connector' );
				}
				AI_Site_Connector_Admin_Page::flash_public( $message, 'error' );
				wp_safe_redirect( self::refused_save_url() );
				exit;
			}
		}

		if ( $url !== self::configured_url() ) {
			// Health from the old receiver says nothing about the new one.
			delete_option( self::HEALTH_OPTION );
		}
		update_option( self::URL_OPTION, $url, false );
		self::apply_posted_secret( $secret, $clear );
		update_option( self::FORMAT_OPTION, $format );
		update_option( self::FILTER_OPTION, $events );
		if ( ! self::v2_only_locked() ) {
			update_option( self::V2_ONLY_OPTION, $v2only ? '1' : '0' );
		}

		AI_Site_Connector_Audit_Log::record(
			'webhook_settings_saved',
			array(
				'tool'    => 'webhook',
				'message' => sprintf( 'Webhook settings saved. URL set: %s, format: %s, %d events.', ( '' !== $url ? 'yes' : 'no' ), $format, count( $events ) ),
				'meta'    => array( 'has_url' => '' !== $url, 'format' => $format, 'events_count' => count( $events ), 'v2_only' => self::v2_only() ),
			)
		);

		$message = __( 'Webhook settings saved.', 'ai-site-connector' );
		if ( '' !== $url && empty( $events ) ) {
			$message .= ' ' . __( 'No events are selected, so only test events are forwarded.', 'ai-site-connector' );
		}
		AI_Site_Connector_Admin_Page::flash_public( $message, 'success' );
		wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) );
		exit;
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_test_webhook', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		AI_Site_Connector_Audit_Log::record(
			self::TEST_ACTION,
			array(
				'tool'    => 'webhook',
				'status'  => 'info',
				'message' => sprintf( 'Webhook test fired by user id %d.', get_current_user_id() ),
				'summary' => 'Test payload',
				'meta'    => array( 'test' => true ),
			)
		);

		AI_Site_Connector_Admin_Page::flash_public( __( 'Test event recorded. The webhook is delivered asynchronously by WP-Cron — check your receiver in 30–60 seconds.', 'ai-site-connector' ), 'success' );
		wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) );
		exit;
	}
}
