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
	const DELIVERY_HOOK = 'ai_site_connector_webhook_deliver'; // Legacy per-row event (pre-queue).
	const DRAIN_HOOK    = 'ai_site_connector_webhook_drain';
	const QUEUE_OPTION  = 'ai_site_connector_webhook_queue';
	const BATCH_SIZE    = 20;
	const MAX_ATTEMPTS  = 4;
	const RETRY_BASE    = 60;
	const QUEUE_MAX     = 500;
	const SECRET_MAX_LENGTH = 1024;
	const TEST_ACTION   = 'webhook_test_event';
	const QUEUE_LOCK_WAIT = 5;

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
		'ai_user_admin_refused',
		'update_started',
		'update_completed',
		'update_failed',
		'route_scope_denied',
		'ip_allowlist_denied',
		'application_password_expired_use',
	);

	public static function register_hooks() {
		add_action( 'ai_site_connector_audit_recorded', array( __CLASS__, 'maybe_enqueue' ), 10, 2 );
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
	 * @return array{source:string,has_secret:bool,editable:bool}
	 */
	public static function secret_field_state() {
		$source = self::secret_source();
		return array(
			'source'     => $source,
			'has_secret' => 'none' !== $source,
			'editable'   => 'constant' !== $source,
		);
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
	 * nothing is trimmed or stripped: values with control characters (or
	 * longer than SECRET_MAX_LENGTH bytes) are rejected instead.
	 *
	 * @param mixed $raw Unslashed POST value.
	 * @return string|WP_Error The secret, or an error to show the admin.
	 */
	public static function normalize_posted_secret( $raw ) {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			return new WP_Error( 'asc_webhook_secret_invalid', __( 'Webhook secret not saved: it contains control characters (tabs, line breaks or similar). Paste the secret on a single line.', 'ai-site-connector' ) );
		}
		if ( strlen( $raw ) > self::SECRET_MAX_LENGTH ) {
			return new WP_Error(
				'asc_webhook_secret_invalid',
				sprintf(
					/* translators: %d: maximum length in bytes. */
					__( 'Webhook secret not saved: it is longer than %d bytes.', 'ai-site-connector' ),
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

	public static function maybe_enqueue( $row_id, $action ) {
		$row_id = (int) $row_id;
		if ( $row_id <= 0 || '' === self::configured_url() ) {
			return;
		}
		// Never forward our own delivery failures: with an empty filter
		// ("all events") a dead receiver would feed itself forever.
		if ( 'webhook_delivery_failed' === $action ) {
			return;
		}
		// The admin's "Send test webhook" button must always deliver, or a
		// filtered-out test reads as a broken (or working) receiver.
		$filter = self::configured_filter();
		if ( self::TEST_ACTION !== $action && ! empty( $filter ) && ! in_array( $action, $filter, true ) ) {
			return;
		}
		// Queue the row id and make sure exactly one drain event exists.
		// Delivery runs out-of-band from the originating request, and a
		// burst of audit rows costs one cron entry instead of one each
		// (every cron entry rewrites the autoloaded 'cron' option, and with
		// DISABLE_WP_CRON per-row events pile up between system-cron runs).
		self::queue_push( $row_id );
		self::schedule_drain( time() );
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
			// rebinding defence). One check covers the whole batch.
			$guard = AI_Site_Connector_Url_Guard::check_outbound_safe( $url, 'webhook_delivery' );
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
					$result = self::send_row( $url, $entry['id'] );
					if ( 'fail' === $result['result'] ) {
						self::log_delivery_failure( $url, $result['code'], $result['detail'] );
					}
					if ( 'retry' === $result['result'] ) {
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
		$guard = AI_Site_Connector_Url_Guard::check_outbound_safe( $url, 'webhook_delivery' );
		if ( is_wp_error( $guard ) ) {
			self::log_delivery_failure( $url, 'url_guard_' . $guard->get_error_code(), $guard->get_error_message() );
			return;
		}
		$result = self::send_row( $url, (int) $row_id );
		if ( 'fail' === $result['result'] || 'retry' === $result['result'] ) {
			self::log_delivery_failure( $url, $result['code'], $result['detail'] );
		}
	}

	/**
	 * POST one audit row. The caller has already run the URL guard.
	 *
	 * @param string $url    Guarded receiver URL.
	 * @param int    $row_id Audit row id.
	 * @return array{result:string,code:string,detail:string} result is
	 *         'ok' | 'skip' (row gone) | 'retry' (transient) | 'fail' (permanent).
	 */
	private static function send_row( $url, $row_id ) {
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
			$headers['X-AISC-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}

		// Guarded request: re-checks the URL, pins the connection to the
		// approved IP (DNS rebinding) and never follows redirects
		// (redirection is forced to 0): a 30x Location could point at an
		// internal or metadata IP the guard never saw. Receivers that move
		// must be re-saved by an admin, which re-runs the guard.
		$response = AI_Site_Connector_Url_Guard::request(
			'POST',
			$url,
			array(
				'timeout' => 5,
				'headers' => $headers,
				'body'    => $body,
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
	 * Pending deliveries: list of array( id, attempts, next ).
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
			);
		}
		return $out;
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

	private static function queue_push( $row_id ) {
		self::with_queue_lock(
			static function () use ( $row_id ) {
				self::queue_push_locked( $row_id );
			}
		);
	}

	private static function queue_push_locked( $row_id ) {
		$queue = self::fresh_queue();
		foreach ( $queue as $entry ) {
			if ( $entry['id'] === $row_id ) {
				return;
			}
		}
		$queue[] = array( 'id' => $row_id, 'attempts' => 0, 'next' => 0 );
		if ( count( $queue ) > self::QUEUE_MAX ) {
			// Bounded: a long receiver outage drops the oldest rows rather
			// than growing the option without limit. The rows stay in the
			// audit log itself.
			$queue = array_slice( $queue, -self::QUEUE_MAX );
		}
		self::save_queue( $queue );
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
			),
		);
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
				return array( 'text' => $text, 'attachments' => array( array( 'fallback' => $text, 'fields' => array(
					array( 'title' => 'Action',  'value' => self::slack_escape( $row->action ),  'short' => true ),
					array( 'title' => 'Status',  'value' => self::slack_escape( $row->status ),  'short' => true ),
					array( 'title' => 'Tool',    'value' => self::slack_escape( $row->tool ),    'short' => true ),
					array( 'title' => 'Site',    'value' => self::slack_escape( home_url() ),    'short' => true ),
					array( 'title' => 'Message', 'value' => self::slack_escape( $row->message ) ),
				) ) ) );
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

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( AI_Site_Connector_Admin_Page::NONCE_ACTION, AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$url    = isset( $_POST['webhook_url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['webhook_url'] ) ) : '';
		// Not sanitize_text_field(): it strips %XX octets, <...> runs and
		// inner whitespace, silently changing random secrets so receiver
		// signatures never match. Only control characters are refused.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by normalize_posted_secret(); stored verbatim on purpose.
		$secret = isset( $_POST['webhook_secret'] ) ? self::normalize_posted_secret( wp_unslash( $_POST['webhook_secret'] ) ) : '';
		$clear  = ! empty( $_POST['webhook_secret_clear'] );
		$format = isset( $_POST['webhook_format'] ) ? sanitize_key( wp_unslash( (string) $_POST['webhook_format'] ) ) : 'auto';
		$events = isset( $_POST['webhook_events'] ) && is_array( $_POST['webhook_events'] )
			? array_filter( array_map( 'sanitize_key', wp_unslash( $_POST['webhook_events'] ) ) )
			: array();

		if ( is_wp_error( $secret ) ) {
			set_transient(
				AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id(),
				array(
					'msg'   => $secret->get_error_message(),
					'type'  => 'error',
					'extra' => array(),
				),
				60
			);
			wp_safe_redirect( add_query_arg( array( 'page' => AI_Site_Connector_Admin_Page::PAGE_SLUG, 'tab' => 'audit' ), admin_url( 'tools.php' ) ) );
			exit;
		}

		// SSRF guard at save time gives operators a clear inline error instead
		// of a silent delivery failure later. Empty URL is fine (disables the
		// webhook) — only check when there's something to validate.
		if ( '' !== $url ) {
			$guard = AI_Site_Connector_Url_Guard::check_outbound_safe( $url, 'webhook_save' );
			if ( is_wp_error( $guard ) ) {
				set_transient(
					AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id(),
					array(
						'msg'   => sprintf(
							/* translators: %s: guard error message. */
							__( 'Webhook URL rejected: %s', 'ai-site-connector' ),
							$guard->get_error_message()
						),
						'type'  => 'error',
						'extra' => array(),
					),
					60
				);
				wp_safe_redirect( add_query_arg( array( 'page' => AI_Site_Connector_Admin_Page::PAGE_SLUG, 'tab' => 'audit' ), admin_url( 'tools.php' ) ) );
				exit;
			}
		}

		update_option( self::URL_OPTION, $url, false );
		self::apply_posted_secret( $secret, $clear );
		update_option( self::FORMAT_OPTION, $format );
		update_option( self::FILTER_OPTION, $events );

		AI_Site_Connector_Audit_Log::record(
			'webhook_settings_saved',
			array(
				'tool'    => 'webhook',
				'message' => sprintf( 'Webhook settings saved. URL set: %s, format: %s, %d events.', ( '' !== $url ? 'yes' : 'no' ), $format, count( $events ) ),
				'meta'    => array( 'has_url' => '' !== $url, 'format' => $format, 'events_count' => count( $events ) ),
			)
		);

		set_transient(
			AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id(),
			array( 'msg' => __( 'Webhook settings saved.', 'ai-site-connector' ), 'type' => 'success', 'extra' => array() ),
			60
		);
		wp_safe_redirect( add_query_arg( array( 'page' => AI_Site_Connector_Admin_Page::PAGE_SLUG, 'tab' => 'audit' ), admin_url( 'tools.php' ) ) );
		exit;
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( AI_Site_Connector_Admin_Page::NONCE_ACTION, AI_Site_Connector_Admin_Page::NONCE_FIELD );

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

		set_transient(
			AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id(),
			array(
				'msg'   => __( 'Test event recorded. The webhook is delivered asynchronously by WP-Cron — check your receiver in 30–60 seconds.', 'ai-site-connector' ),
				'type'  => 'success',
				'extra' => array(),
			),
			60
		);
		wp_safe_redirect( add_query_arg( array( 'page' => AI_Site_Connector_Admin_Page::PAGE_SLUG, 'tab' => 'audit' ), admin_url( 'tools.php' ) ) );
		exit;
	}
}
