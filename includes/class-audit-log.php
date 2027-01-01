<?php
/**
 * Audit log: custom DB table for plugin events.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Audit_Log {

	const DB_VERSION_OPTION    = 'ai_site_connector_db_version';
	const DB_VERSION           = '4';
	const RETENTION_OPTION     = 'ai_site_connector_log_retention_days';
	const DEFAULT_RETENTION    = 90;
	const MIN_KEEP_ROWS        = 100;
	const CRON_HOOK            = 'ai_site_connector_audit_log_prune';
	const TOOL_DEFAULT_LIMIT   = 50;
	const TOOL_MAX_LIMIT       = 200;
	const EXPORT_BATCH         = 500;

	const STATUS_SUCCESS = 'success';
	const STATUS_FAILURE = 'failure';
	const STATUS_DENIED  = 'denied';
	const STATUS_INFO    = 'info';

	/**
	 * Where the plugin's audit messages write a user login (R31SEC-01):
	 * sprintf() patterns for the escaped login, each with two groups kept
	 * around the masked login. 'user "%s"' / 'username "%s"' (ai_user_created,
	 * app password generated, ai_user_admin_refused), 'user %s (id=%d)'
	 * (health_accessed_authenticated) and 'for %s: ' / 'for %s (' (live
	 * sign-in check).
	 */
	const LOGIN_SLOTS = array(
		'/(\buser(?:name)? ")%s(")/i',
		'/(\buser )%s( \(id=)/i',
		'/(\bfor )%s(: | \()/i',
	);

	public static function register_hooks() {
		// Priority 20: the plugin boots from plugins_loaded at 10, and WordPress
		// does not run a callback added to the priority that is executing, so
		// at 10 the schema upgrade never ran after an in-place plugin update.
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'prune' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_schedule_cron' ) );
	}

	/**
	 * Effective retention window in days. Filterable. A filter return of 0 or
	 * less falls back to the 90-day default; otherwise hard floor of 1 day,
	 * hard ceiling of 3650 days (~10 years) so a hostile filter can't disable
	 * the pruner by returning an absurd value.
	 */
	public static function retention_days() {
		$days = (int) get_option( self::RETENTION_OPTION, self::DEFAULT_RETENTION );
		if ( $days <= 0 ) {
			$days = self::DEFAULT_RETENTION;
		}

		/**
		 * Filter the audit-log retention window in days.
		 *
		 * Returning <=0 falls back to the default (90). Values are clamped to [1, 3650].
		 *
		 * @param int $days Retention in days.
		 */
		return self::clamp_retention( apply_filters( 'ai_site_connector_log_retention_days', $days ) );
	}

	/**
	 * Validate a value returned by the ai_site_connector_log_retention_days
	 * filter (R50QA-01). Anything that casts to 0 or less (0, a negative
	 * number, null, false, a non-numeric string) means the default window,
	 * as the filter docblock promises, not the 1-day floor: a callback that
	 * returns nothing on some path must not cut the audit trail to a day.
	 * The result is clamped to [1, 3650].
	 *
	 * @param mixed $days Filtered retention in days.
	 * @return int
	 */
	public static function clamp_retention( $days ) {
		$days = is_scalar( $days ) ? (int) $days : 0;
		if ( $days <= 0 ) {
			$days = self::DEFAULT_RETENTION;
		}
		return max( 1, min( 3650, $days ) );
	}

	/**
	 * Daily cron registration. Idempotent — re-runs on every load are cheap.
	 */
	public static function maybe_schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule_cron() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** @var string Database error from the last failed prune(). */
	private static $last_prune_error = '';

	/**
	 * Database error from the last failed prune(), '' when it succeeded.
	 *
	 * @return string
	 */
	public static function last_prune_error() {
		return self::$last_prune_error;
	}

	/**
	 * Keep and log why a prune batch failed (R5UX-07). The admin flash tells
	 * the operator to check the server error log, so there must be an entry.
	 *
	 * @param string $db_error $wpdb->last_error after the failed DELETE.
	 * @param int    $deleted  Rows already removed by earlier batches.
	 */
	private static function note_prune_failure( $db_error, $deleted ) {
		$db_error = trim( $db_error );
		if ( '' === $db_error ) {
			$db_error = 'unknown database error';
		}
		self::$last_prune_error = $db_error;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator-facing failure record; the admin notice points here.
		error_log( sprintf( 'AI Site Connector: audit log prune failed after deleting %d row(s): %s', (int) $deleted, $db_error ) );
	}

	/**
	 * Whether pruning is turned off in code (R49UX-01). prune() returns 0
	 * without touching the table when this is true, so the admin screen
	 * uses it to say why instead of claiming rows are being deleted.
	 *
	 * @return bool
	 */
	public static function prune_skipped() {
		/**
		 * Filter to disable the pruner entirely. Returning true keeps every row.
		 *
		 * @param bool $skip Default false.
		 */
		return (bool) apply_filters( 'ai_site_connector_log_skip_prune', false );
	}

	/**
	 * Delete audit-log rows older than the retention window, while ALWAYS
	 * preserving the most recent MIN_KEEP_ROWS rows so debugging is possible
	 * even on misconfigured retention.
	 *
	 * Returns the number of rows deleted (0 if nothing to do, false on error).
	 * On error the database message is kept for {@see last_prune_error()}
	 * and written to the PHP error log (R5UX-07).
	 */
	public static function prune() {
		self::$last_prune_error = '';
		if ( self::prune_skipped() ) {
			return 0;
		}

		global $wpdb;
		$table = self::table_name();
		$days  = self::retention_days();

		// Floor: the id of the (MIN_KEEP_ROWS)th most recent row. Anything with
		// a smaller id is older than the floor and eligible for pruning, but
		// only if it ALSO predates the retention cutoff.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- Maintenance query, no caching.
		$floor_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MIN_KEEP_ROWS - 1 ) );
		if ( ! $floor_id ) {
			// Fewer than MIN_KEEP_ROWS rows exist — nothing to prune.
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$deleted = 0;
		do {
			// Separate bounded statements release row locks between batches.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- Maintenance query, no caching.
			$batch = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is self::table_name().
					"DELETE FROM {$table} WHERE id < %d AND created_at < %s ORDER BY id ASC LIMIT 5000",
					(int) $floor_id,
					$cutoff
				)
			);
			if ( false === $batch ) {
				self::note_prune_failure( (string) $wpdb->last_error, $deleted );
				return false;
			}
			$deleted += (int) $batch;
		} while ( 5000 === (int) $batch );

		if ( $deleted > 0 ) {
			self::record(
				'audit_log_pruned',
				array(
					'message' => sprintf(
						'Pruned %d audit log row(s) older than %d days. Floor row id preserved: %d.',
						$deleted,
						$days,
						(int) $floor_id
					),
				)
			);
		}

		return $deleted;
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'ai_site_connector_log';
	}

	public static function maybe_upgrade() {
		global $wpdb;
		$stored     = get_option( self::DB_VERSION_OPTION );
		$version_ok = self::DB_VERSION === $stored;
		// After a rollback to an older plugin the stored schema version is
		// newer than this code's. That schema is a superset of ours, so
		// re-running dbDelta on every request would only churn (and could
		// try to undo newer columns); fall through to the cheap self-heal
		// check instead.
		$newer = is_scalar( $stored ) && '' !== (string) $stored && version_compare( (string) $stored, self::DB_VERSION, '>' );
		if ( ! $version_ok && ! $newer ) {
			self::install_table_serialized();
			return;
		}
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}

		// Self-heal on admin/cron requests: verify the table exists, not just that
		// the version option is set. The option can drift if a previous
		// dbDelta run failed silently (some MySQL strict-mode configurations
		// reject schema variants), or if the database was restored from a
		// backup that predates plugin activation. Without this check, the
		// audit log silently disappears.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time install/upgrade check.
		$table_exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table_name() ) ) );

		if ( ! $table_exists ) {
			self::install_table_serialized();
		}
	}

	/**
	 * Run install_table() in at most one request at a time.
	 *
	 * Right after an update, every concurrent request sees the old schema
	 * version until the first install finishes; without this they would all
	 * run dbDelta / ALTER TABLE at once. Requests that lose the race skip
	 * the install (the winner bumps the version option for everyone).
	 *
	 * @return bool Whether this request ran the install.
	 */
	public static function install_table_serialized() {
		global $wpdb;
		$lock = '';
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			$lock = self::upgrade_lock_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
			if ( '0' === (string) $got ) {
				return false; // Another request is installing right now.
			}
			if ( '1' !== (string) $got ) {
				$lock = ''; // Named locks unavailable (non-MySQL drop-in): install unserialized.
			}
		}
		try {
			// Another request may have finished the install while this one
			// was starting up; skip a redundant dbDelta in that case.
			wp_cache_delete( self::DB_VERSION_OPTION, 'options' );
			if ( '' !== $lock && self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) && self::table_exists() ) {
				return false;
			}
			self::install_table();
			return true;
		} finally {
			if ( '' !== $lock ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/**
	 * Server-wide MySQL lock name for the schema install, scoped to this
	 * database and table prefix (max 64 characters).
	 *
	 * @return string
	 */
	public static function upgrade_lock_name() {
		global $wpdb;
		return 'asc_audit_install_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );
	}

	private static function table_exists() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table_name() ) ) );
	}

	public static function install_table() {
		global $wpdb;
		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// dbDelta is whitespace-sensitive — keep the format below stable.
		// `action` is intentionally not a reserved word in MySQL 8.0; quoting
		// it would actually break dbDelta's column-rename detection.
		// Schema v2 (Nov 2026): added tool, target_type, target_id, status,
		// summary, request_hash, ip_hash, meta columns to support per-tool
		// audit attribution. dbDelta will ALTER the existing v1 table in
		// place — pre-existing rows get default values for the new columns.
		// Schema v3 (Dec 2026): app_password_uuid, the Application Password
		// that made the request, so one of a user's N credentials can be
		// told apart from the others (SEC-30).
		// Schema v4 (Dec 2026): request_id, the correlation ID of the REST /
		// MCP request that wrote the row, also sent to the client as the
		// X-Request-Id header (R5UX-10).
		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			action VARCHAR(64) NOT NULL,
			tool VARCHAR(64) NOT NULL DEFAULT '',
			target_type VARCHAR(64) NOT NULL DEFAULT '',
			target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(32) NOT NULL DEFAULT '',
			actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			app_password_uuid VARCHAR(36) NOT NULL DEFAULT '',
			target_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ip VARCHAR(64) NOT NULL DEFAULT '',
			ip_hash VARCHAR(64) NOT NULL DEFAULT '',
			user_agent VARCHAR(255) NOT NULL DEFAULT '',
			message TEXT NOT NULL,
			summary TEXT NULL,
			request_hash VARCHAR(64) NOT NULL DEFAULT '',
			request_id VARCHAR(64) NOT NULL DEFAULT '',
			meta LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY idx_action (action),
			KEY idx_tool (tool),
			KEY idx_status (status),
			KEY idx_actor (actor_user_id),
			KEY idx_app_password (app_password_uuid),
			KEY idx_target (target_user_id),
			KEY idx_target_obj (target_type, target_id),
			KEY idx_created (created_at),
			KEY idx_request_id (request_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// Verify the table actually landed before bumping the version option.
		// dbDelta returns silently on failure under some MySQL configurations;
		// gating the version bump on real existence keeps maybe_upgrade() honest.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time install/upgrade check.
		$table_exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $table_exists ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		}
	}

	/**
	 * SHA-256 hash of an IP address, keyed by the site's auth salt. Same IP
	 * on a different WP install hashes to a different value — prevents
	 * cross-site IP correlation from a stolen audit dump.
	 *
	 * @param string $ip Raw IP.
	 * @return string 64-char hex hash, or '' for empty input.
	 */
	public static function hash_ip( $ip ) {
		$ip = (string) $ip;
		if ( '' === $ip ) {
			return '';
		}
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : '';
		return hash( 'sha256', $salt . '|' . $ip );
	}

	/**
	 * Record an audit-log entry.
	 *
	 * Accepts both the legacy v1 args ({ actor_user_id, target_user_id,
	 * message }) and the v2 tool-attribution args ({ tool, target_type,
	 * target_id, status, summary, request_hash, meta }). app_password_uuid
	 * defaults to the Application Password that authenticated the current
	 * request ('' for cookie, CLI and cron). request_id defaults to the
	 * current REST / MCP request's correlation ID. Unknown args are
	 * silently ignored — forward-compatible callers can pass extra keys
	 * without checking the running plugin version.
	 *
	 * No secrets are stored. `meta` is JSON-encoded but the caller is
	 * responsible for redacting before passing — wrap-handlers in
	 * class-rest-controller / class-media / class-cache strip headers,
	 * cookies, and credential payloads before invoking this method.
	 *
	 * @param string $action Action slug (sanitize_key()'d, truncated to 64).
	 * @param array  $args   See body for full list.
	 */
	public static function record( $action, $args = array() ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'actor_user_id'     => get_current_user_id(),
				'app_password_uuid' => null,
				'target_user_id'    => 0,
				'message'           => '',
				'tool'              => '',
				'target_type'       => '',
				'target_id'         => 0,
				'status'            => '',
				'summary'           => '',
				'request_hash'      => '',
				'request_id'        => null,
				'meta'              => null,
			)
		);

		$ip         = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$ip_hash    = self::hash_ip( $ip );

		if ( 'denied' === $args['status'] && self::suppress_denial( $action, $args, $ip_hash ) ) {
			return;
		}
		if ( self::STATUS_FAILURE === $args['status'] && self::suppress_repeated_failure( $action, $args, $ip_hash ) ) {
			return;
		}

		// Only the salted ip_hash is stored by default (SEC-29): it is enough
		// to correlate rows and throttle denials without keeping a recoverable
		// IP at rest. Sites that need the raw address opt in below.
		/**
		 * Filter whether the raw client IP is stored in the audit log.
		 *
		 * @param bool   $store  Default false (store only the hash).
		 * @param string $action Action slug being recorded.
		 */
		$raw_ip = apply_filters( 'ai_site_connector_store_raw_ip', false, $action ) ? $ip : '';
		/**
		 * Filter the raw IP that's about to be persisted.
		 *
		 * Receives '' unless ai_site_connector_store_raw_ip returned true.
		 * Return an empty string to store only the hashed form.
		 *
		 * @param string $raw_ip    IP to store ('' by default).
		 * @param string $action    Action slug being recorded.
		 * @param string $client_ip The client IP (REMOTE_ADDR).
		 */
		$ip = (string) apply_filters( 'ai_site_connector_log_raw_ip', $raw_ip, $action, $ip );

		$uuid = $args['app_password_uuid'];
		if ( null === $uuid ) {
			$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		}
		if ( '' === (string) $uuid ) {
			$args['meta'] = self::mark_bearer_auth( $args['meta'] );
		}

		$request_id = $args['request_id'];
		if ( null === $request_id ) {
			$request_id = class_exists( 'AI_Site_Connector_Request_Id' ) ? AI_Site_Connector_Request_Id::for_audit() : '';
		}
		$request_id = self::sanitize_request_id( $request_id );

		$meta = $args['meta'];
		if ( null !== $meta && ! is_string( $meta ) ) {
			$encoded = wp_json_encode( $meta );
			$meta    = false === $encoded ? '' : $encoded;
		}
		if ( is_string( $meta ) && strlen( $meta ) > 65535 ) {
			// Truncation guard — we never want a single oversize meta blob
			// to break audit-log writes for every tool call after it.
			$meta = substr( $meta, 0, 65500 ) . '"…truncated"';
		}

		$wpdb->insert(
			self::table_name(),
			array(
				'created_at'        => current_time( 'mysql', true ),
				'action'            => substr( sanitize_key( $action ), 0, 64 ),
				'tool'              => substr( sanitize_key( (string) $args['tool'] ), 0, 64 ),
				'target_type'       => substr( sanitize_key( (string) $args['target_type'] ), 0, 64 ),
				'target_id'         => (int) $args['target_id'],
				'status'            => substr( sanitize_key( (string) $args['status'] ), 0, 32 ),
				'actor_user_id'     => (int) $args['actor_user_id'],
				'app_password_uuid' => self::sanitize_uuid( $uuid ),
				'target_user_id'    => (int) $args['target_user_id'],
				'ip'                => $ip,
				'ip_hash'           => $ip_hash,
				'user_agent'        => $user_agent,
				'message'           => wp_kses_post( (string) $args['message'] ),
				'summary'           => wp_kses_post( (string) $args['summary'] ),
				'request_hash'      => substr( preg_replace( '/[^a-f0-9]/i', '', (string) $args['request_hash'] ), 0, 64 ),
				'request_id'        => $request_id,
				'meta'              => $meta,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$row_id = (int) $wpdb->insert_id;
		if ( $row_id > 0 ) {
			/**
			 * Fires after a row is inserted into the audit log. Used by the
			 * webhook forwarder to schedule non-blocking delivery. Listeners
			 * MUST NOT do synchronous network I/O here.
			 *
			 * @param int    $row_id  The inserted row id.
			 * @param string $action  Action slug.
			 */
			do_action( 'ai_site_connector_audit_recorded', $row_id, sanitize_key( $action ) );
		}
	}

	/**
	 * An Application Password UUID as stored: lowercase hex and dashes,
	 * at most 36 characters; anything else becomes ''.
	 *
	 * @param mixed $uuid UUID.
	 * @return string
	 */
	public static function sanitize_uuid( $uuid ) {
		$uuid = strtolower( is_scalar( $uuid ) ? (string) $uuid : '' );
		return 1 === preg_match( '/^[a-f0-9-]{1,36}$/', $uuid ) ? $uuid : '';
	}

	/**
	 * A request correlation ID as stored: the AI_Site_Connector_Request_Id
	 * shape (8-64 of letters, digits, dot, underscore, colon, dash), else ''.
	 *
	 * @param mixed $request_id ID.
	 * @return string
	 */
	public static function sanitize_request_id( $request_id ) {
		$request_id = is_scalar( $request_id ) ? (string) $request_id : '';
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:\-]{7,63}$/', $request_id ) ? $request_id : '';
	}

	/**
	 * Failure actions a caller can repeat at will (R5API-21): an agent
	 * retrying the same bad arguments gets the same error each time.
	 * Identical rows within the dedupe window are recorded once, like
	 * denials. Rows that carry a fresh error id (mcp_tool_failed) never
	 * repeat, so they are not listed.
	 */
	const DEDUPED_FAILURE_ACTIONS = array( 'mcp_tool_error', 'mcp_resource_error' );

	/**
	 * Bound denial rows (SEC-18): any logged-in user can trigger a denial on
	 * every request, and each row costs an insert plus a webhook queue entry.
	 * Within one minute, the same denial (action, tool, actor, IP, detail) is
	 * recorded once, and one actor+IP gets at most `per_actor_per_minute`
	 * denial rows. Filter `ai_site_connector_audit_denial_limits`.
	 *
	 * @param string $action  Action slug.
	 * @param array  $args    record() args.
	 * @param string $ip_hash Hashed client IP.
	 * @return bool True when the row should be skipped.
	 */
	private static function suppress_denial( $action, array $args, $ip_hash ) {
		if ( ! class_exists( 'AI_Site_Connector_Rate_Limiter' ) ) {
			return false;
		}
		$limits = self::denial_limits();
		$actor  = (int) $args['actor_user_id'] . '|' . (string) $ip_hash;

		if ( (int) $limits['dedupe_seconds'] > 0
			&& AI_Site_Connector_Rate_Limiter::hit( self::repeat_signature( 'deny', $action, $args, $actor ), (int) $limits['dedupe_seconds'] ) > 1 ) {
			return true;
		}
		if ( (int) $limits['per_actor_per_minute'] > 0
			&& AI_Site_Connector_Rate_Limiter::hit( 'deny-actor|' . $actor, 60 ) > (int) $limits['per_actor_per_minute'] ) {
			return true;
		}
		return false;
	}

	/**
	 * Bound repeated failure rows (R5API-21): within the denial dedupe
	 * window, the same failure (action, tool, actor, IP, message, detail)
	 * of a DEDUPED_FAILURE_ACTIONS action is recorded once. The first
	 * occurrence is always written; different failures are never merged.
	 *
	 * @param string $action  Action slug.
	 * @param array  $args    record() args.
	 * @param string $ip_hash Hashed client IP.
	 * @return bool True when the row should be skipped.
	 */
	private static function suppress_repeated_failure( $action, array $args, $ip_hash ) {
		if ( ! in_array( $action, self::DEDUPED_FAILURE_ACTIONS, true ) || ! class_exists( 'AI_Site_Connector_Rate_Limiter' ) ) {
			return false;
		}
		$limits = self::denial_limits();
		if ( (int) $limits['dedupe_seconds'] <= 0 ) {
			return false;
		}
		$actor = (int) $args['actor_user_id'] . '|' . (string) $ip_hash;
		return AI_Site_Connector_Rate_Limiter::hit( self::repeat_signature( 'fail', $action, $args, $actor ), (int) $limits['dedupe_seconds'] ) > 1;
	}

	/**
	 * Counter key identifying one repeated row.
	 *
	 * @param string $kind   'deny' or 'fail'.
	 * @param string $action Action slug.
	 * @param array  $args   record() args.
	 * @param string $actor  Actor id and IP hash.
	 * @return string
	 */
	private static function repeat_signature( $kind, $action, array $args, $actor ) {
		$meta = is_string( $args['meta'] ) ? $args['meta'] : wp_json_encode( $args['meta'] );
		return implode( '|', array( $kind, $action, (string) $args['tool'], $actor, (string) $args['summary'], (string) $args['message'], (string) $meta ) );
	}

	/**
	 * Denial (and repeated-failure) row limits after the filter.
	 *
	 * @return array{dedupe_seconds:int, per_actor_per_minute:int}
	 */
	private static function denial_limits() {
		/**
		 * Filter the denial-row limits. 0 turns a limit off. dedupe_seconds
		 * also bounds repeated identical MCP tool and resource errors.
		 *
		 * @param array $limits { dedupe_seconds: int, per_actor_per_minute: int }
		 */
		$limits = array_merge(
			array(
				'dedupe_seconds'       => 60,
				'per_actor_per_minute' => 30,
			),
			(array) apply_filters(
				'ai_site_connector_audit_denial_limits',
				array(
					'dedupe_seconds'       => 60,
					'per_actor_per_minute' => 30,
				)
			)
		);
		return array(
			'dedupe_seconds'       => (int) $limits['dedupe_seconds'],
			'per_actor_per_minute' => (int) $limits['per_actor_per_minute'],
		);
	}

	/**
	 * Fetch a single audit row by id.
	 */
	public static function get_row( $id ) {
		global $wpdb;
		$id    = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
	}

	public static function recent( $limit = 50, $filters = array() ) {
		global $wpdb;
		$table   = self::table_name();
		$limit   = max( 1, min( 500, (int) $limit ) );
		$offset  = isset( $filters['offset'] ) ? max( 0, (int) $filters['offset'] ) : 0;
		list( $where_sql, $prepare ) = self::build_filter_where( $filters );

		$prepare[] = $limit;
		$prepare[] = $offset;
		// R5SEC-24 reviewed: $table is the fixed table_name(); $where_sql is built
		// by build_filter_where() from literal column/placeholder fragments only,
		// and every caller-supplied value is bound through $prepare. Pinned by
		// tests/phpunit/test-audit-log-filter-sql.php.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- See the review note above; $where_sql carries the extra placeholders.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $prepare ) );
	}

	/**
	 * Total row count matching the same filters as recent(). Used by the
	 * Audit-tab pagination widget.
	 */
	public static function count( $filters = array() ) {
		global $wpdb;
		$table = self::table_name();
		list( $where_sql, $prepare ) = self::build_filter_where( $filters );
		if ( empty( $prepare ) ) {
			// No filters: a fixed query with nothing to bind.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery -- $table is the fixed table_name().
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		// R5SEC-24 reviewed: same fixed-fragment WHERE as recent(); every value
		// is bound through $prepare. Pinned by tests/phpunit/test-audit-log-filter-sql.php.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- See the review note above; $where_sql carries the placeholders.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $prepare ) );
	}

	/**
	 * Is this filter set? Only null and '' mean "no filter". 0 is a real
	 * value (actor 0 is signed-out, cron and CLI activity), so empty() would
	 * drop the clause and return every row (R58API-03).
	 *
	 * @param array  $filters Filters.
	 * @param string $key     Filter name.
	 * @return bool
	 */
	private static function has_filter( array $filters, $key ) {
		return isset( $filters[ $key ] ) && '' !== (string) $filters[ $key ];
	}

	/**
	 * Build the WHERE clause + prepared-statement values shared by recent()
	 * and count(). Supports filters: action, tool, status, actor_user_id,
	 * app_password_uuid, request_id, before_id (keyset paging: id < N),
	 * since (Y-m-d or Y-m-d H:i:s UTC), until (same), search (LIKE on
	 * message+summary+tool+action, or an exact request_id).
	 *
	 * @return array{0:string, 1:array}
	 */
	private static function build_filter_where( array $filters ) {
		$where   = array( '1=1' );
		$prepare = array();
		if ( self::has_filter( $filters, 'action' ) ) {
			$where[]   = 'action = %s';
			$prepare[] = substr( sanitize_key( (string) $filters['action'] ), 0, 64 );
		}
		if ( self::has_filter( $filters, 'tool' ) ) {
			$where[]   = 'tool = %s';
			$prepare[] = substr( sanitize_key( (string) $filters['tool'] ), 0, 64 );
		}
		if ( self::has_filter( $filters, 'status' ) ) {
			$where[]   = 'status = %s';
			$prepare[] = substr( sanitize_key( (string) $filters['status'] ), 0, 32 );
		}
		if ( self::has_filter( $filters, 'actor_user_id' ) ) {
			$where[]   = 'actor_user_id = %d';
			$prepare[] = (int) $filters['actor_user_id'];
		}
		if ( ! empty( $filters['app_password_uuid'] ) ) {
			$where[]   = 'app_password_uuid = %s';
			$prepare[] = self::sanitize_uuid( $filters['app_password_uuid'] );
		}
		if ( ! empty( $filters['request_id'] ) ) {
			$where[]   = 'request_id = %s';
			$prepare[] = self::sanitize_request_id( $filters['request_id'] );
		}
		if ( ! empty( $filters['before_id'] ) ) {
			$where[]   = 'id < %d';
			$prepare[] = (int) $filters['before_id'];
		}
		if ( ! empty( $filters['since'] ) ) {
			$where[]   = 'created_at >= %s';
			$prepare[] = (string) $filters['since'];
		}
		if ( ! empty( $filters['until'] ) ) {
			$where[]   = 'created_at <= %s';
			$prepare[] = (string) $filters['until'];
		}
		if ( self::has_filter( $filters, 'search' ) ) {
			$like_raw  = trim( (string) $filters['search'] );
			if ( '' !== $like_raw ) {
				global $wpdb;
				$like = '%' . $wpdb->esc_like( $like_raw ) . '%';
				if ( isset( $filters['search_owner'] ) ) {
					// R31SEC-01: an AI client's free-text search reads message
					// and summary only on rows that name no other user (actor
					// and target are the caller or nobody), so it cannot probe
					// another user's login through the row text.
					$owner     = max( 0, (int) $filters['search_owner'] );
					// live_signin_check rows written before they carried
					// target_user_id, and ai_user_admin_refused rows (whose
					// username has no user id), name a login only in
					// message, so their text is never searched for an AI
					// client.
					$where[]   = "((actor_user_id IN (0, %d) AND target_user_id IN (0, %d) AND action NOT IN ('live_signin_check', 'ai_user_admin_refused') AND (message LIKE %s OR summary LIKE %s)) OR tool LIKE %s OR action LIKE %s OR request_id = %s)";
					$prepare[] = $owner;
					$prepare[] = $owner;
				} else {
					$where[] = '(message LIKE %s OR summary LIKE %s OR tool LIKE %s OR action LIKE %s OR request_id = %s)';
				}
				$prepare[] = $like;
				$prepare[] = $like;
				$prepare[] = $like;
				$prepare[] = $like;
				$prepare[] = $like_raw;
			}
		}
		return array( implode( ' AND ', $where ), $prepare );
	}

	/**
	 * Distinct tool slugs ever recorded — drives the audit-tab filter dropdown.
	 *
	 * The cap sits far above the MCP tool catalog plus the REST tool and
	 * permission slugs, so no recorded tool is cut off (R43UX-01: the old
	 * cap of 50 hid tools late in the alphabet); it only bounds a table
	 * filled with junk slugs.
	 *
	 * @return string[]
	 */
	public static function distinct_tools() {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- UI dropdown, no caching.
		$rows = $wpdb->get_col( "SELECT DISTINCT tool FROM {$table} WHERE tool <> '' ORDER BY tool ASC LIMIT 1000" );
		return is_array( $rows ) ? array_values( array_filter( array_map( 'strval', $rows ) ) ) : array();
	}

	/**
	 * Distinct action names ever recorded — drives the audit-tab Action
	 * filter dropdown. The filter matches the exact action name, so the
	 * admin picks one instead of typing part of it and getting an empty
	 * log (R45UX-01). Same cap as distinct_tools().
	 *
	 * @return string[]
	 */
	public static function distinct_actions() {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- UI dropdown, no caching.
		$rows = $wpdb->get_col( "SELECT DISTINCT action FROM {$table} WHERE action <> '' ORDER BY action ASC LIMIT 1000" );
		return is_array( $rows ) ? array_values( array_filter( array_map( 'strval', $rows ) ) ) : array();
	}

	/**
	 * CSV export of every audit row matching $filters, as a string. Built
	 * through stream_csv() on a php://temp buffer (spills to disk past
	 * 2 MB). The admin download streams straight to the client instead.
	 *
	 * @param array $filters See recent(); offset is ignored.
	 * @return string CSV bytes.
	 */
	public static function export_csv( $filters = array() ) {
		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory CSV buffer, not a filesystem write.
		if ( false === $fh ) {
			return '';
		}
		self::stream_csv( $filters, $fh );
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the php://temp buffer above.
		return is_string( $csv ) ? $csv : '';
	}

	/**
	 * Write the CSV header and every row matching $filters to $fh, newest
	 * first, EXPORT_BATCH rows per query (keyset paging on id, so memory
	 * stays bounded and rows logged during the export cannot shift pages).
	 * There is no row cap: a compliance export must be complete (R5UX-02).
	 *
	 * @param array    $filters See recent(); offset is ignored.
	 * @param resource $fh      Writable stream (php://output, php://temp).
	 * @return int Rows written.
	 */
	public static function stream_csv( $filters, $fh ) {
		$filters = (array) $filters;
		unset( $filters['offset'] );

		fputcsv( $fh, array( 'id', 'created_at_utc', 'action', 'tool', 'status', 'actor_user_id', 'target_type', 'target_id', 'target_user_id', 'ip_hash', 'user_agent', 'summary', 'message', 'app_password_uuid', 'request_id', 'auth' ), ',', '"', '' );
		$written   = 0;
		$before_id = 0;
		do {
			// Keyset pagination through recent(): each batch reads ids below
			// the last row written, so no page is skipped or repeated while
			// new rows arrive.
			$batch = $filters;
			unset( $batch['before_id'] );
			if ( $before_id > 0 ) {
				$batch['before_id'] = $before_id;
			}
			$rows = self::recent( self::EXPORT_BATCH, $batch );
			$rows = is_array( $rows ) ? $rows : array();
			foreach ( $rows as $r ) {
				fputcsv( $fh, self::csv_row( $r ), ',', '"', '' );
				$before_id = (int) $r->id;
				++$written;
			}
			fflush( $fh );
		} while ( count( $rows ) === self::EXPORT_BATCH && $before_id > 0 );
		return $written;
	}

	/**
	 * Add meta.auth = oauth2_bearer to a row recorded for an OAuth Bearer
	 * AI client (R22SEC-03). Such a request has no Application Password, so
	 * without the marker its rows read as cookie, WP-CLI or cron activity.
	 * A caller's own auth key is kept. Meta that is a non-object JSON string
	 * (or not JSON) is left alone.
	 *
	 * @param mixed $meta Caller's meta (array, JSON string or null).
	 * @return mixed
	 */
	private static function mark_bearer_auth( $meta ) {
		if ( ! class_exists( 'AI_Site_Connector_Permissions' ) || ! AI_Site_Connector_Permissions::is_bearer_ai_request() ) {
			return $meta;
		}
		$decoded = $meta;
		if ( null === $meta ) {
			$decoded = array();
		} elseif ( is_string( $meta ) ) {
			$decoded = json_decode( $meta, true );
		}
		if ( is_object( $decoded ) ) {
			$decoded = get_object_vars( $decoded );
		}
		if ( ! is_array( $decoded ) || ( array() !== $decoded && array_keys( $decoded ) === range( 0, count( $decoded ) - 1 ) ) ) {
			return $meta;
		}
		if ( ! isset( $decoded['auth'] ) ) {
			$decoded['auth'] = 'oauth2_bearer';
		}
		return $decoded;
	}

	/**
	 * How the request behind an audit row authenticated: application_password
	 * when it carries an Application Password UUID, oauth2_bearer when it was
	 * an OAuth Bearer AI client (meta.auth, R22SEC-03), '' otherwise (cookie,
	 * WP-CLI, cron).
	 *
	 * @param object $r Table row.
	 * @return string
	 */
	public static function row_auth( $r ) {
		if ( isset( $r->app_password_uuid ) && '' !== (string) $r->app_password_uuid ) {
			return 'application_password';
		}
		$meta = isset( $r->meta ) && is_string( $r->meta ) ? json_decode( $r->meta, true ) : null;
		return is_array( $meta ) && isset( $meta['auth'] ) && 'oauth2_bearer' === $meta['auth'] ? 'oauth2_bearer' : '';
	}

	/**
	 * One audit row as CSV cells, formula-neutralized.
	 *
	 * @param object $r Table row.
	 * @return string[]
	 */
	private static function csv_row( $r ) {
		return array_map(
			array( __CLASS__, 'csv_cell' ),
			array(
				$r->id,
				$r->created_at,
				$r->action,
				$r->tool,
				$r->status,
				$r->actor_user_id,
				$r->target_type,
				$r->target_id,
				$r->target_user_id,
				$r->ip_hash,
				$r->user_agent,
				$r->summary,
				$r->message,
				isset( $r->app_password_uuid ) ? $r->app_password_uuid : '',
				isset( $r->request_id ) ? $r->request_id : '',
				self::row_auth( $r ),
			)
		);
	}

	/** Neutralize spreadsheet formulas, including whitespace-prefixed input. */
	private static function csv_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[\x00-\x20]*[=+@-]|^[\t\r\n]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Read the audit log for agents and operators (REST
	 * /diagnostics/audit-log, MCP wp_audit_log, WP-CLI audit-log).
	 * Read-only; newest first.
	 *
	 * Filters: tool, action, status (exact slugs; a value with no slug
	 * characters is a 400), actor (user id, login or email; 0 means events
	 * with no signed-in user, such as cron and WP-CLI; an AI client may give
	 * only a user id or its own login or email, R31SEC-01), since / until
	 * (UTC: Y-m-d, Y-m-d H:i:s, ISO 8601, or a relative window such as 30m,
	 * 24h, 7d meaning "that long ago"),
	 * search (substring of message, summary, tool or action), limit
	 * (1-200, default 50), offset.
	 *
	 * Rows never include the raw IP, IP hash or user agent.
	 *
	 * @param array $args Filters.
	 * @return array|WP_Error
	 */
	public static function tool_query( $args = array() ) {
		$limit   = isset( $args['limit'] ) && '' !== $args['limit'] ? (int) $args['limit'] : self::TOOL_DEFAULT_LIMIT;
		$limit   = max( 1, min( self::TOOL_MAX_LIMIT, $limit ) );
		$offset  = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$filters = array();
		foreach ( array( 'tool', 'action', 'status' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
				$slug = (string) sanitize_key( (string) $args[ $key ] );
				if ( '' === $slug ) {
					// R58API-03: refused, never dropped; no clause means every row.
					return AI_Site_Connector_Params::invalid( $key, sprintf( '%s must be a slug of lowercase letters, digits, dashes or underscores.', $key ) );
				}
				$filters[ $key ] = $slug;
			}
		}
		if ( isset( $args['search'] ) && '' !== trim( (string) $args['search'] ) ) {
			$filters['search'] = substr( trim( (string) $args['search'] ), 0, 200 );
		}
		$ai           = self::is_ai_request();
		$hidden_actor = false;
		if ( isset( $args['actor'] ) && '' !== trim( (string) $args['actor'] ) ) {
			$raw   = trim( (string) $args['actor'] );
			$actor = $ai ? self::resolve_ai_actor( $raw ) : self::resolve_actor( $raw );
			if ( is_wp_error( $actor ) ) {
				return $actor;
			}
			$filters['actor_user_id'] = $actor;
			$hidden_actor             = $ai && ! ctype_digit( $raw );
		}
		foreach ( array( 'since', 'until' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
				$when = self::parse_time_filter( trim( (string) $args[ $key ] ) );
				if ( null === $when ) {
					return new WP_Error(
						'asc_audit_bad_time',
						sprintf( '%s must be a UTC date (Y-m-d), datetime (Y-m-d H:i:s or ISO 8601) or a relative window such as 30m, 24h or 7d.', $key ),
						array( 'status' => 400 )
					);
				}
				$filters[ $key ] = $when;
			}
		}

		$self  = $ai ? get_current_user_id() : null;
		$query = $filters;
		if ( null !== $self ) {
			$query['search_owner'] = (int) $self;
		}
		$total = self::count( $query );
		$rows  = self::recent( $limit, $query + array( 'offset' => $offset ) );
		$out   = array();
		$users = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::public_row( $row, $users, $self );
		}
		$next = $offset + count( $out );
		if ( $hidden_actor ) {
			// R31SEC-01: never echo the id a login or email resolved to.
			unset( $filters['actor_user_id'] );
		}
		return array(
			'total'       => (int) $total,
			'count'       => count( $out ),
			'limit'       => $limit,
			'offset'      => $offset,
			'next_offset' => $next < $total ? $next : null,
			'filters'     => $filters,
			'rows'        => $out,
		);
	}

	/**
	 * Resolve an actor filter (id, login or email) to a user id.
	 *
	 * @param string $actor Raw filter.
	 * @return int|WP_Error
	 */
	private static function resolve_actor( $actor ) {
		if ( ctype_digit( $actor ) ) {
			return (int) $actor;
		}
		$user = get_user_by( 'login', $actor );
		if ( ! $user && is_email( $actor ) ) {
			$user = get_user_by( 'email', $actor );
		}
		if ( ! $user ) {
			return new WP_Error( 'asc_audit_unknown_actor', 'actor must be a user id, login or email of an existing user.', array( 'status' => 400 ) );
		}
		return (int) $user->ID;
	}

	/**
	 * Is this an AI client (an AI credential or an OAuth Bearer AI client)?
	 * Such callers never learn other users' login names or emails
	 * (R30SEC-01, R31SEC-01).
	 *
	 * @return bool
	 */
	private static function is_ai_request() {
		return class_exists( 'AI_Site_Connector_Permissions' ) && AI_Site_Connector_Permissions::is_ai_request();
	}

	/**
	 * Resolve an actor filter for an AI client (R31SEC-01): a numeric user
	 * id, or the caller's own login or email. Any other login or email is
	 * refused with the same error whether or not such a user exists, and
	 * without a user lookup, so the tool cannot confirm an account or map
	 * it to an id.
	 *
	 * @param string $actor Raw filter.
	 * @return int|WP_Error
	 */
	private static function resolve_ai_actor( $actor ) {
		if ( ctype_digit( $actor ) ) {
			return (int) $actor;
		}
		$me = wp_get_current_user();
		if ( $me->ID > 0 ) {
			$login = isset( $me->user_login ) ? (string) $me->user_login : '';
			$email = isset( $me->user_email ) ? (string) $me->user_email : '';
			if ( ( '' !== $login && 0 === strcasecmp( $actor, $login ) ) || ( '' !== $email && 0 === strcasecmp( $actor, $email ) ) ) {
				return (int) $me->ID;
			}
		}
		return new WP_Error( 'asc_audit_unknown_actor', 'AI clients may filter actor by user id, or by their own login or email.', array( 'status' => 400 ) );
	}

	/**
	 * Normalize a since/until filter to 'Y-m-d H:i:s' UTC.
	 *
	 * An impossible date is refused: strtotime() rolls 2026-02-31 over to
	 * March (R61API-02, R62QA-05).
	 *
	 * @param string $value Raw filter.
	 * @return string|null Null when unparseable.
	 */
	public static function parse_time_filter( $value ) {
		if ( preg_match( '/^(\d{1,6})\s*([mhdw])$/i', $value, $m ) ) {
			$unit = array(
				'm' => MINUTE_IN_SECONDS,
				'h' => HOUR_IN_SECONDS,
				'd' => DAY_IN_SECONDS,
				'w' => WEEK_IN_SECONDS,
			);
			return gmdate( 'Y-m-d H:i:s', time() - (int) $m[1] * $unit[ strtolower( $m[2] ) ] );
		}
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})([ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$has_zone = (bool) preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', $value );
		$ts       = strtotime( $has_zone ? $value : $value . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Meta keys an AI credential may read back through the audit-log tool
	 * (REST /diagnostics/audit-log, MCP wp_audit_log). Everything else is
	 * dropped: exception text, class and file:line (mcp_tool_failed), other
	 * credentials' Application Password UUIDs, IP hashes and free-form
	 * messages. The admin screen and CSV export read the full row (R5SEC-02).
	 *
	 * @return string[]
	 */
	public static function public_meta_keys() {
		$keys = array(
			'error_id',
			'code',
			'http',
			'reason',
			'status',
			'route',
			'method',
			'bucket',
			'limit',
			'tool',
			'arguments',
			'dry_run',
			'destructive',
			'read_only',
			'readonly',
			'idempotent',
			'kind',
			'format',
			'source',
			'source_host',
			'mime_type',
			'attachment_ids',
			'parent_post',
			'set_featured_image',
			'featured_image_set',
			'previous_thumbnail',
			'seo_social_image',
			'has_url',
			'bytes',
			'complete',
			'enabled',
			'disabled',
			'public',
			'show_in_rest',
			'cover_core',
			'events_count',
			'error_count',
			'warning_count',
			'pruned',
			'revoked',
			'reminded',
			'old_days',
			'new_days',
			'ttl_seconds',
		);
		/**
		 * Filter the audit-row meta keys the audit-log read tool returns to
		 * AI credentials. Keep secrets, paths and exception text out.
		 *
		 * @param string[] $keys Allowed top-level meta keys.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'ai_site_connector_audit_public_meta_keys', $keys ) ) );
	}

	/**
	 * Agent-facing meta: only public_meta_keys(), each a scalar (strings
	 * capped at 200 characters) or a flat list of scalars. Dropped keys are
	 * listed under `redacted` so the reader knows the admin screen has more.
	 *
	 * @param mixed $meta Decoded meta; anything but an array (a raw,
	 *                    non-JSON string decodes to null) is withheld whole.
	 * @return array
	 */
	public static function public_meta( $meta ) {
		if ( ! is_array( $meta ) ) {
			return array( 'redacted' => array( '*' ) );
		}
		$allowed  = array_flip( self::public_meta_keys() );
		$out      = array();
		$redacted = array();
		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			if ( isset( $allowed[ $key ] ) ) {
				$clean = self::public_meta_value( $value );
				if ( null !== $clean || null === $value ) {
					$out[ $key ] = $clean;
					continue;
				}
			}
			$redacted[] = $key;
		}
		if ( $redacted ) {
			$out['redacted'] = $redacted;
		}
		return $out;
	}

	/**
	 * One allowed meta value: a scalar or a flat list of scalars, strings
	 * capped at 200 characters; null for anything else.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function public_meta_value( $value ) {
		if ( is_string( $value ) ) {
			return substr( $value, 0, 200 );
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return null;
		}
		$list = array();
		foreach ( array_slice( $value, 0, 100 ) as $item ) {
			if ( is_array( $item ) || is_object( $item ) ) {
				return null;
			}
			$list[] = is_string( $item ) ? substr( $item, 0, 200 ) : $item;
		}
		return $list;
	}

	/**
	 * Agent-facing shape of one row: no raw IP, IP hash or user agent, and
	 * meta filtered through public_meta(). actor_name is the actor's
	 * display name, blanked for an AI client when it is another user's
	 * login name and hides_user_name_from_ai() hides it (R33SEC-01);
	 * actor_login is the login name, which an AI client ($self set) gets
	 * only for its own rows (R31SEC-01).
	 *
	 * @param object   $row   Table row.
	 * @param array    $users User cache, user id => array( login, name ) (by reference).
	 * @param int|null $self  The AI client's own user id, or null when the caller is not an AI client.
	 * @return array
	 */
	private static function public_row( $row, array &$users, $self = null ) {
		$actor = (int) $row->actor_user_id;
		if ( $actor > 0 && ! array_key_exists( $actor, $users ) ) {
			$user            = get_userdata( $actor );
			// R33SEC-01: core's default display name is the login name, so
			// an AI client gets no other user's display name that is their
			// login, unless the users routes would show it (a public author).
			$hide_name       = $user && null !== $self && (int) $self !== $actor && class_exists( 'AI_Site_Connector_Permissions' )
				&& AI_Site_Connector_Permissions::is_login_name( $user, $user->display_name )
				&& AI_Site_Connector_Permissions::hides_user_name_from_ai( $user );
			$users[ $actor ] = $user ? array( (string) $user->user_login, $hide_name ? '' : (string) $user->display_name ) : array( '', '' );
		}
		$login   = '';
		$name    = '';
		$message = (string) $row->message;
		$summary = (string) $row->summary;
		if ( $actor > 0 ) {
			list( $login, $name ) = $users[ $actor ];
		}
		if ( null !== $self ) {
			// R31SEC-01: rows the plugin writes name users by login in
			// message and summary; mask every login or email of a user
			// other than the caller that the row refers to.
			$hide = array();
			if ( $actor > 0 && (int) $self !== $actor ) {
				$hide[] = $actor;
				$login  = '';
			}
			$target = isset( $row->target_user_id ) ? (int) $row->target_user_id : 0;
			if ( $target > 0 && (int) $self !== $target ) {
				$hide[] = $target;
			}
			foreach ( array_unique( $hide ) as $uid ) {
				$message = self::mask_user( $message, $uid );
				$summary = self::mask_user( $summary, $uid );
			}
			if ( 'live_signin_check' === (string) $row->action ) {
				$message = self::mask_text_login( $message, (int) $self, '/^(Live sign-in check for )(.*?)(: [^:]*)$/s' );
			} elseif ( 'ai_user_admin_refused' === (string) $row->action ) {
				$message = self::mask_text_login( $message, (int) $self, '/^(.*?username ")(.*)(".*)$/s' );
			}
		}
		$meta = null;
		if ( isset( $row->meta ) && is_string( $row->meta ) && '' !== $row->meta ) {
			$meta = self::public_meta( json_decode( $row->meta, true ) );
		}
		return array(
			'id'             => (int) $row->id,
			'created_at'     => (string) $row->created_at,
			'action'         => (string) $row->action,
			'tool'           => (string) $row->tool,
			'status'         => (string) $row->status,
			'actor_user_id'  => $actor,
			'actor_login'    => $login,
			'actor_name'     => $name,
			'target_type'    => (string) $row->target_type,
			'target_id'      => (int) $row->target_id,
			'target_user_id' => (int) $row->target_user_id,
			'summary'        => $summary,
			'message'        => $message,
			'request_id'     => isset( $row->request_id ) ? (string) $row->request_id : '',
			'meta'           => $meta,
		);
	}

	/**
	 * Mask the login a row message names only in its text, unless it is
	 * the caller's own (R31SEC-01). live_signin_check rows written before
	 * they carried target_user_id, and ai_user_admin_refused rows (the
	 * refused username has no user id yet, but may belong to a user
	 * later), name the login only in the message, so it is masked from
	 * the text itself. $pattern captures prefix, login and suffix.
	 *
	 * @param string $text    Row message.
	 * @param int    $self    The AI client's own user id.
	 * @param string $pattern Regex with three groups: prefix, login, suffix.
	 * @return string
	 */
	private static function mask_text_login( $text, $self, $pattern ) {
		if ( ! preg_match( $pattern, $text, $m ) ) {
			return $text;
		}
		$me  = $self > 0 ? get_userdata( $self ) : false;
		$own = $me && isset( $me->user_login ) ? (string) $me->user_login : '';
		if ( '' !== $own && 0 === strcasecmp( $own, $m[2] ) ) {
			return $text;
		}
		return $m[1] . '[user]' . $m[3];
	}

	/**
	 * Replace a user's login and email in audit text with a placeholder
	 * (case-insensitive), for AI-client reads (R31SEC-01).
	 *
	 * The email is masked as a whole token: it holds an "@", so it never
	 * matches the plugin's own wording. The login is masked only in the
	 * slots where the plugin writes a login (LOGIN_SLOTS), never as a bare
	 * word: a login can be an ordinary word of the fixed text ("admin" in
	 * "Administrator", Bitnami's "user" in "disabled by user 1."), and
	 * marking that word would itself reveal the login.
	 *
	 * @param string $text Row text.
	 * @param int    $uid  User id.
	 * @return string
	 */
	private static function mask_user( $text, $uid ) {
		if ( '' === $text ) {
			return $text;
		}
		$user = get_userdata( (int) $uid );
		if ( ! $user ) {
			return $text;
		}
		$email = isset( $user->user_email ) ? (string) $user->user_email : '';
		if ( '' !== $email ) {
			// Token boundaries: no email character directly before, and none
			// after (a trailing "." counts only when a word follows it).
			$pattern  = '/(?<![A-Za-z0-9_.@\x80-\xff-])' . preg_quote( $email, '/' ) . '(?![A-Za-z0-9_@\x80-\xff-]|\.[A-Za-z0-9_\x80-\xff])/i';
			$replaced = preg_replace( $pattern, '[user]', $text );
			$text     = null === $replaced ? str_ireplace( $email, '[user]', $text ) : $replaced;
		}
		$login = isset( $user->user_login ) ? (string) $user->user_login : '';
		if ( '' !== $login ) {
			$quoted = preg_quote( $login, '/' );
			foreach ( self::LOGIN_SLOTS as $slot ) {
				$replaced = preg_replace( sprintf( $slot, $quoted ), '${1}[user]${2}', $text );
				if ( null !== $replaced ) {
					$text = $replaced;
				}
			}
		}
		return $text;
	}

	/**
	 * Fetch audit rows newer than $cutoff_unix_timestamp.
	 *
	 * @param int $cutoff_unix_timestamp Unix epoch. Rows with `created_at` strictly after this are returned.
	 * @param int $limit                 Max rows. Clamped to [1, 5000].
	 * @return array Rows (most recent first).
	 */
	public static function since( $cutoff_unix_timestamp, $limit = 1000 ) {
		global $wpdb;
		$table  = self::table_name();
		$limit  = max( 1, min( 5000, (int) $limit ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', (int) $cutoff_unix_timestamp );
		return $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is self::table_name().
			$wpdb->prepare( "SELECT * FROM {$table} WHERE created_at >= %s ORDER BY id DESC LIMIT %d", $cutoff, $limit )
		);
	}
}
