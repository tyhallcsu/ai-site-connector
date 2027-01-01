<?php
/**
 * Per-Application-Password sidecar metadata.
 *
 * WordPress core stores Application Password records in user-meta key
 * `_application_passwords` with fields: uuid, app_id, name, password,
 * created, last_used, last_ip, ip. That structure is owned by core and
 * we shouldn't extend it directly — it could change between WP versions
 * and our extras would get clobbered.
 *
 * Instead, this class owns a parallel user-meta key
 * `ai_site_connector_app_password_extras` holding a map keyed by the
 * WP-issued password UUID:
 *
 *   [
 *     '<uuid>' => [
 *       'scopes'         => [ ['method' => 'GET', 'route' => '/wp/v2/posts'], ... ],
 *       'ip_allowlist'   => [ '192.0.2.0/24', '2001:db8::/32' ],
 *       'blog_ids'       => [ 1, 3 ],                   // multisite site allowlist; empty = every site
 *       'expires_at'     => 1735689600,                 // unix ts, nullable
 *       'created_by'     => 7,                          // admin user id who minted
 *       'reminder_sent'  => false,                      // expiry reminder flag
 *       'usage_counters' => [ 'YYYY-MM-DD' => [ 'requests' => N, 'errors' => N, 'by_route' => [...], 'by_tool' => [...],
 *                             'latency' => [ 'ms' => N, 'n' => N, 'max' => N ], 'latency_by_route' => [...],
 *                             'status' => [ '2xx' => N, ... ] ] ],
 *     ],
 *   ]
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_App_Password_Meta {

	const META_KEY       = 'ai_site_connector_app_password_extras';
	/** Seconds to wait for the usage-counter lock before writing anyway. */
	const USAGE_LOCK_WAIT = 2;
	/** Seconds a write of password limits waits for the same lock before it fails (R57SEC-02). */
	const LIMITS_LOCK_WAIT = 5;

	/**
	 * Most distinct routes kept per day in by_route and latency_by_route;
	 * the rest are counted under OTHER_ROUTE_KEY (R14SEC-02).
	 */
	const MAX_ROUTES_PER_DAY = 50;

	/** Longest route key stored; longer routes count under OTHER_ROUTE_KEY. */
	const MAX_ROUTE_KEY_LENGTH = 200;

	/** Usage-counter bucket for routes past the per-day caps. */
	const OTHER_ROUTE_KEY = '(other)';
	/** HTTP methods a route scope may name; '*' means any method. */
	const SCOPE_METHODS = array( '*', 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS' );
	/**
	 * Stored in place of a scope list whose entries were all invalid. Its
	 * method is no HTTP method, so route_matches_scopes() never matches it
	 * and the password is refused on every route (R20SEC-01).
	 */
	const DENY_ALL_SCOPE = array(
		'method' => 'NONE',
		'route'  => '/',
	);
	const CRON_HOOK      = 'ai_site_connector_app_password_sweep';
	const REMINDER_DAYS  = 7;
	/** Core's Application Password user-meta key. */
	const CORE_PASSWORDS_KEY = '_application_passwords';
	/** Marks a restricted hash so core alone cannot verify it (D1). */
	const WRAP_PREFIX = '$asc-site$';

	/** @var bool Read core password meta without unwrapping. */
	private static $raw_core_read = false;
	/** @var bool Inside our own core password meta write. */
	private static $writing_core = false;
	/** @var bool|null Per-request needs_wrap() answer for restricted hashes. */
	private static $wrap_needed = null;
	/** @var bool|null Per-request answer: is the current site guard installed (D3). */
	private static $site_guard_active = null;
	/** Must-use plugin file name of the site guard (D3). */
	const SITE_GUARD_FILE = 'ai-site-connector-site-guard.php';
	/** Network option: last seen site guard state, see site_guard_state(). */
	const SITE_GUARD_OPTION = 'ai_site_connector_site_guard';
	/** Network option: connector version the site guard was last refreshed for (R17QA-02). */
	const SITE_GUARD_VERSION_OPTION = 'ai_site_connector_site_guard_version';
	/**
	 * Version of the rules deciding which hashes are wrapped. Bumping it
	 * re-syncs the wrapping once on upgrade, even when the guard state is
	 * unchanged (2: expiry, scopes and IP allowlist, R16SEC-01).
	 */
	const WRAP_RULES_VERSION = 2;

	/* ---------------------------------------------------------------------
	 * Public API.
	 * ------------------------------------------------------------------ */

	public static function register_hooks() {
		// Wipe a password's extras when its parent password is revoked. The
		// Application_Passwords wrapper fires this action right after the
		// successful delete in WP core, so we never orphan extras.
		add_action( 'ai_site_connector_application_password_revoked', array( __CLASS__, 'on_revoked' ), 10, 2 );

		// Daily sweep cron that auto-revokes expired passwords, sends 7-day
		// reminder emails, and prunes old usage counters.
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_schedule_cron' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_sweep' ) );

		// Password limits where this plugin does not run (D1, R16SEC-01). On
		// a multisite with per-site activation, blogs without the connector
		// never load our checks, and no site does once it is deactivated, so
		// core alone would accept a password that is site-limited, expired,
		// scoped or IP-limited. Unless the site guard must-use plugin
		// enforces those limits, the stored hash of such a password is
		// wrapped so core cannot verify it; wherever the connector runs,
		// reads unwrap it and the allowlist check answers instead.
		add_filter( 'get_user_metadata', array( __CLASS__, 'filter_get_core_passwords' ), 10, 4 );
		add_filter( 'update_user_metadata', array( __CLASS__, 'filter_save_core_passwords' ), 10, 5 );
		add_filter( 'add_user_metadata', array( __CLASS__, 'filter_save_core_passwords' ), 10, 5 );
		// Network activation and the site guard decide which hashes are
		// wrapped (D2, D3).
		add_action( 'activated_plugin', array( __CLASS__, 'schedule_resync_all' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'schedule_resync_all' ) );
		// Self-heal a missing or stale site guard (e.g. after an update).
		add_action( 'admin_init', array( __CLASS__, 'heal_site_guard' ) );
		// After an update by WP-CLI, cron or auto-update too (R17QA-02).
		add_action( 'init', array( __CLASS__, 'maybe_refresh_site_guard' ) );
	}

	/**
	 * get_user_metadata callback: unwrap site-limited password hashes so
	 * core verifies them on sites where the connector runs (the site
	 * allowlist check in AI_Site_Connector_Permissions then decides).
	 *
	 * @param mixed  $value     Short-circuit value (null to read normally).
	 * @param int    $object_id User ID.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Whether one value is wanted.
	 * @return mixed
	 */
	public static function filter_get_core_passwords( $value, $object_id, $meta_key, $single ) {
		if ( null !== $value || self::CORE_PASSWORDS_KEY !== $meta_key || self::$raw_core_read || ! function_exists( 'get_metadata_raw' ) ) {
			return $value;
		}
		self::$raw_core_read = true;
		try {
			$raw = get_metadata_raw( 'user', (int) $object_id, $meta_key, false );
		} finally {
			self::$raw_core_read = false;
		}
		if ( ! is_array( $raw ) ) {
			return $value;
		}
		$out = array();
		foreach ( $raw as $entry ) {
			$out[] = self::unwrap_core_passwords( $entry );
		}
		if ( $single ) {
			return empty( $out ) ? array( '' ) : array( $out[0] );
		}
		return $out;
	}

	/**
	 * update_user_metadata / add_user_metadata callback: store core password
	 * records with the hash of every restricted password wrapped when core
	 * alone could accept it (see needs_wrap()) and every other hash unwrapped.
	 *
	 * @param mixed  $check      Short-circuit value (null to write normally).
	 * @param int    $object_id  User ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Value about to be stored (already unslashed).
	 * @param mixed  $prev_value update: previous value to match; add: unique flag.
	 * @return mixed
	 */
	public static function filter_save_core_passwords( $check, $object_id, $meta_key, $meta_value, $prev_value = '' ) {
		if ( null !== $check || self::CORE_PASSWORDS_KEY !== $meta_key || self::$writing_core || ! is_array( $meta_value ) ) {
			return $check;
		}
		$records = self::wrap_core_passwords( (int) $object_id, $meta_value );
		$adding  = 'add_user_metadata' === current_filter();
		self::$writing_core  = true;
		self::$raw_core_read = true;
		try {
			// Core unslashes the value again; slash it so it is stored as given.
			$result = $adding
				? add_metadata( 'user', (int) $object_id, $meta_key, wp_slash( $records ), (bool) $prev_value )
				: update_metadata( 'user', (int) $object_id, $meta_key, wp_slash( $records ), $prev_value );
		} finally {
			self::$writing_core  = false;
			self::$raw_core_read = false;
		}
		return $result;
	}

	/**
	 * Whether a password carries a limit that core alone would not enforce:
	 * a site allowlist (multisite), an expiry, route scopes or an IP
	 * allowlist (R16SEC-01).
	 *
	 * @param mixed $extras The password's extras.
	 * @return bool
	 */
	public static function is_restricted( $extras ) {
		if ( ! is_array( $extras ) ) {
			return false;
		}
		if ( ! empty( $extras['blog_ids'] ) && function_exists( 'is_multisite' ) && is_multisite() ) {
			return true;
		}
		return ! empty( $extras['expires_at'] ) || ! empty( $extras['scopes'] ) || ! empty( $extras['ip_allowlist'] );
	}

	/**
	 * Wrap the hash of each restricted password that core alone would
	 * otherwise accept where the connector does not run; unwrap the rest.
	 *
	 * @param int   $user_id Owner.
	 * @param array $records Core password records.
	 * @return array
	 */
	private static function wrap_core_passwords( $user_id, array $records ) {
		$records = self::unwrap_core_passwords( $records );
		if ( $user_id <= 0 ) {
			return $records;
		}
		foreach ( $records as $i => $item ) {
			if ( ! is_array( $item ) || empty( $item['uuid'] ) || ! isset( $item['password'] ) || ! is_string( $item['password'] ) ) {
				continue;
			}
			if ( self::needs_wrap( self::get_extras( $user_id, (string) $item['uuid'] ) ) ) {
				$records[ $i ]['password'] = self::WRAP_PREFIX . $item['password'];
			}
		}
		return $records;
	}

	/**
	 * Whether a restricted hash must be wrapped (D1, D2, D3, R16SEC-01):
	 * only when core alone could accept it somewhere the connector does not
	 * check its limits.
	 *
	 * Not when the site guard must-use plugin is installed (it enforces the
	 * limits wherever the connector does not run, including sites created
	 * later and after the connector is deactivated or deleted), and not
	 * while the connector runs everywhere: network-active on a network, or
	 * active on a single site. Deactivation re-syncs the wrapping at
	 * shutdown, after core stored the new active plugin lists. Otherwise
	 * the hash is wrapped (fail closed).
	 *
	 * @param array $extras The password's extras.
	 * @return bool
	 */
	private static function needs_wrap( array $extras ) {
		if ( ! self::is_restricted( $extras ) ) {
			return false;
		}
		if ( null === self::$wrap_needed ) {
			$basename = defined( 'AI_SITE_CONNECTOR_BASENAME' ) ? AI_SITE_CONNECTOR_BASENAME : 'ai-site-connector/ai-site-connector.php';
			if ( function_exists( 'is_multisite' ) && is_multisite() ) {
				$network = (array) get_site_option( 'active_sitewide_plugins', array() );
				$running = isset( $network[ $basename ] );
			} else {
				$running = in_array( $basename, (array) get_option( 'active_plugins', array() ), true );
			}
			self::$wrap_needed = ! $running && ! self::site_guard_active();
		}
		return self::$wrap_needed;
	}

	/**
	 * Path of the installed site guard must-use plugin ('' when unknown).
	 *
	 * @return string
	 */
	public static function site_guard_path() {
		return defined( 'WPMU_PLUGIN_DIR' ) ? rtrim( (string) WPMU_PLUGIN_DIR, '/\\' ) . '/' . self::SITE_GUARD_FILE : '';
	}

	/**
	 * Whether the current site guard is installed as a must-use plugin.
	 *
	 * @return bool
	 */
	public static function site_guard_active() {
		if ( null === self::$site_guard_active ) {
			$path   = self::site_guard_path();
			$source = dirname( __DIR__ ) . '/mu-plugin/site-guard.php';
			self::$site_guard_active = '' !== $path && is_readable( $path ) && is_readable( $source )
				&& md5_file( $path ) === md5_file( $source );
		}
		return self::$site_guard_active;
	}

	/**
	 * admin_init callback: install a missing or stale site guard.
	 *
	 * @return void
	 */
	public static function heal_site_guard() {
		self::ensure_site_guard();
	}

	/**
	 * Install (or refresh) the site guard must-use plugin (D3, R16SEC-01).
	 * It enforces site allowlists, expiry, IP allowlists and scopes where
	 * the connector does not run, which no hook of this plugin can reach
	 * (a site created while the connector is not active there, or any site
	 * after the connector is deactivated or deleted). On success the
	 * wrapping is re-synced; when the file cannot be written, restricted
	 * hashes stay wrapped wherever the connector may not run (fail closed).
	 *
	 * @return bool Whether the guard is installed.
	 */
	public static function ensure_site_guard() {
		self::$site_guard_active = null;
		if ( ! self::site_guard_active() ) {
			$path = self::site_guard_path();
			if ( '' !== $path && wp_mkdir_p( dirname( $path ) ) ) {
				self::write_site_guard( dirname( __DIR__ ) . '/mu-plugin/site-guard.php', $path );
			}
			self::$site_guard_active = null;
		}
		$active = self::site_guard_active();
		// Re-sync the wrapping only when the guard state or the wrap rules
		// change (an upgrade stored a bare 0 or 1 before rules version 2).
		$state = self::site_guard_state( $active );
		if ( (string) get_site_option( self::SITE_GUARD_OPTION, '' ) !== $state ) {
			update_site_option( self::SITE_GUARD_OPTION, $state );
			self::$wrap_needed = null;
			self::schedule_resync_all();
		}
		return $active;
	}

	/**
	 * Publish the site guard at $path atomically (R17QA-04). Must-use
	 * plugins load on every request, so a half-written guard must never
	 * load: copy to a temporary non-.php name unique to this request (two
	 * concurrent requests must not write the same file), check it is a
	 * complete copy, then rename it over $path. The temporary file is
	 * removed whenever it is not published.
	 *
	 * @param string $source Template path.
	 * @param string $path   Must-use plugin path.
	 * @return bool Whether the guard was published.
	 */
	public static function write_site_guard( $source, $path ) {
		$tmp = $path . '.' . md5( uniqid( (string) getmypid(), true ) ) . '.tmp';
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Unwritable mu-plugins dir: fall back to wrapping.
		$published = @copy( $source, $tmp )
			&& md5_file( $tmp ) === md5_file( $source )
			&& @rename( $tmp, $path );
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! $published && file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		return $published;
	}

	/**
	 * init callback: refresh the site guard once after the
	 * connector's version changes (R17QA-02). Updates by WP-CLI, cron or
	 * background auto-update never reach admin_init, so without this a
	 * missing or stale guard would stay until someone opens wp-admin. One
	 * network option read per request; the guard file is only checked when
	 * the stored version differs.
	 *
	 * @return void
	 */
	public static function maybe_refresh_site_guard() {
		$version = defined( 'AI_SITE_CONNECTOR_VERSION' ) ? (string) AI_SITE_CONNECTOR_VERSION : '';
		if ( '' === $version || (string) get_site_option( self::SITE_GUARD_VERSION_OPTION, '' ) === $version ) {
			return;
		}
		// Store first, so a guard that cannot be written (the hashes then
		// stay wrapped) is not retried on every request; admin_init still
		// retries it.
		update_site_option( self::SITE_GUARD_VERSION_OPTION, $version );
		self::ensure_site_guard();
	}

	/**
	 * Stored site guard state: wrap rules version and whether the guard is
	 * installed, e.g. '2:1'.
	 *
	 * @param bool $active Whether the guard is installed.
	 * @return string
	 */
	public static function site_guard_state( $active ) {
		return self::WRAP_RULES_VERSION . ':' . ( $active ? 1 : 0 );
	}

	/**
	 * Re-store the core password records of every user with a restricted
	 * password, so the wrapping follows changes to where the connector runs
	 * (activation, deactivation, new sites). Runs at shutdown, after core
	 * has stored the new active plugin lists.
	 *
	 * @return void
	 */
	public static function schedule_resync_all() {
		if ( false === has_action( 'shutdown', array( __CLASS__, 'resync_all' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'resync_all' ) );
		}
	}

	/**
	 * Re-apply the wrapping for every user with a restricted password.
	 *
	 * @return void
	 */
	public static function resync_all() {
		self::ensure_site_guard();
		self::$wrap_needed = null;
		foreach ( self::all_users_with_extras() as $user_id ) {
			foreach ( self::all_for_user( $user_id ) as $extras ) {
				if ( self::is_restricted( $extras ) ) {
					self::sync_core_password_wrapping( $user_id );
					break;
				}
			}
		}
	}

	/**
	 * Strip the wrap marker from every record's hash.
	 *
	 * @param mixed $records Core password records.
	 * @return mixed
	 */
	private static function unwrap_core_passwords( $records ) {
		if ( ! is_array( $records ) ) {
			return $records;
		}
		foreach ( $records as $i => $item ) {
			if ( is_array( $item ) && isset( $item['password'] ) && is_string( $item['password'] ) && 0 === strpos( $item['password'], self::WRAP_PREFIX ) ) {
				$records[ $i ]['password'] = substr( $item['password'], strlen( self::WRAP_PREFIX ) );
			}
		}
		return $records;
	}

	/**
	 * Re-store a user's core password records so each hash is wrapped or
	 * unwrapped to match its current limits.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function sync_core_password_wrapping( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! function_exists( 'get_metadata_raw' ) ) {
			return;
		}
		self::$raw_core_read = true;
		try {
			$stored = get_metadata_raw( 'user', $user_id, self::CORE_PASSWORDS_KEY, true );
		} finally {
			self::$raw_core_read = false;
		}
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			return;
		}
		// The update_user_metadata callback re-applies the wrapping.
		update_user_meta( $user_id, self::CORE_PASSWORDS_KEY, wp_slash( self::unwrap_core_passwords( $stored ) ) );
	}

	public static function maybe_schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule_cron() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Daily sweep: walk every user with extras, revoke any expired passwords,
	 * send reminder emails for passwords entering the 7-day warning window,
	 * and prune old usage counters.
	 *
	 * Runs as the CRON_HOOK action callback, so it returns nothing. The
	 * revoked, reminded and pruned counts go to the audit log as an
	 * app_password_sweep_run event.
	 *
	 * @return void
	 */
	public static function run_sweep() {
		$now           = time();
		$reminder_secs = self::REMINDER_DAYS * DAY_IN_SECONDS;
		$revoked       = 0;
		$reminded      = 0;

		foreach ( self::all_users_with_extras() as $user_id ) {
			$all = self::all_for_user( $user_id );
			foreach ( $all as $uuid => $extras ) {
				if ( empty( $extras['expires_at'] ) ) {
					continue;
				}
				$expires_at = (int) $extras['expires_at'];

				// 1. Past expiry → revoke the underlying App Password.
				if ( $expires_at <= $now ) {
					if ( class_exists( 'AI_Site_Connector_Application_Passwords' ) ) {
						$res = AI_Site_Connector_Application_Passwords::revoke( $user_id, $uuid );
						// The revoke method fires the revoked action which deletes
						// this UUID's extras for us, so don't touch $all here.
						if ( ! is_wp_error( $res ) ) {
							$revoked++;
							AI_Site_Connector_Audit_Log::record(
								'application_password_expired',
								array(
									'target_user_id' => $user_id,
									'message'        => sprintf( 'Auto-revoked expired Application Password (uuid=%s) for user %d.', $uuid, $user_id ),
								)
							);
						}
					}
					continue;
				}

				// 2. Inside the reminder window AND haven't sent one yet.
				if ( ( $expires_at - $now ) <= $reminder_secs && empty( $extras['reminder_sent'] ) ) {
					if ( self::send_reminder_email( $user_id, $uuid, $expires_at ) ) {
						self::mark_reminder_sent( $user_id, $uuid );
						$reminded++;
					}
				}
			}
		}

		$retention_days = class_exists( 'AI_Site_Connector_Audit_Log' )
			? (int) AI_Site_Connector_Audit_Log::retention_days()
			: 90;
		$pruned = self::prune_old_usage_counters( $retention_days );

		AI_Site_Connector_Audit_Log::record(
			'app_password_sweep_run',
			array(
				'message' => sprintf( 'Sweep ran: %d revoked, %d reminded, %d usage rows pruned.', $revoked, $reminded, $pruned ),
				'meta'    => array( 'revoked' => $revoked, 'reminded' => $reminded, 'pruned' => $pruned ),
			)
		);
	}

	/**
	 * Email the user that their Application Password is about to expire.
	 *
	 * @return bool wp_mail() result.
	 */
	private static function send_reminder_email( $user_id, $uuid, $expires_at ) {
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return false;
		}
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$days    = max( 0, (int) ceil( ( $expires_at - time() ) / DAY_IN_SECONDS ) );
		$subject = sprintf(
			/* translators: 1: site name. */
			__( '[%1$s] AI Site Connector: Application Password expires soon', 'ai-site-connector' ),
			$site
		);
		$body  = sprintf(
			/* translators: 1: site name, 2: days remaining, 3: expiry date and time in the site timezone, 4: site timezone name, e.g. America/Denver, 5: UUID. */
			_n(
				"Your Application Password on %1\$s will expire in %2\$d day, on %3\$s (%4\$s).\n\nUUID: %5\$s\n\nTo keep access, generate a new Application Password with a later expiry from Tools → AI Site Connector → Credentials before then, switch the AI client to it, then revoke this one. Rotating this password does not help: it keeps the same expiry. After expiry, REST requests using this password will be rejected and a daily cron will auto-revoke the credential.\n",
				"Your Application Password on %1\$s will expire in %2\$d days, on %3\$s (%4\$s).\n\nUUID: %5\$s\n\nTo keep access, generate a new Application Password with a later expiry from Tools → AI Site Connector → Credentials before then, switch the AI client to it, then revoke this one. Rotating this password does not help: it keeps the same expiry. After expiry, REST requests using this password will be rejected and a daily cron will auto-revoke the credential.\n",
				$days,
				'ai-site-connector'
			),
			$site,
			$days,
			AI_Site_Connector_Admin_Page::format_local_time( $expires_at ),
			AI_Site_Connector_Admin_Page::site_timezone_label(),
			$uuid
		);
		return wp_mail( $user->user_email, $subject, $body );
	}

	/**
	 * Read the full extras blob for one password.
	 *
	 * @param int    $user_id
	 * @param string $uuid
	 * @return array Always returns an array (empty if none set).
	 */
	public static function get_extras( $user_id, $uuid ) {
		$user_id = (int) $user_id;
		$uuid    = (string) $uuid;
		if ( ! $user_id || '' === $uuid ) {
			return array();
		}
		$all = self::all_for_user( $user_id );
		return isset( $all[ $uuid ] ) && is_array( $all[ $uuid ] ) ? $all[ $uuid ] : array();
	}

	/**
	 * Replace the full extras blob for one password. Runs under the per-user
	 * lock (R57SEC-02); when another process holds it for too long nothing is
	 * written, so the limits already stored stay in force.
	 *
	 * @param int    $user_id
	 * @param string $uuid
	 * @param array  $extras
	 * @return bool True on update, false on no-op or when the lock was busy.
	 */
	public static function set_extras( $user_id, $uuid, array $extras ) {
		$user_id = (int) $user_id;
		$uuid    = (string) $uuid;
		if ( ! $user_id || '' === $uuid ) {
			return false;
		}
		$before  = false;
		$after   = false;
		$updated = (bool) self::with_extras_lock(
			$user_id,
			static function () use ( $user_id, $uuid, $extras, &$before, &$after ) {
				$all          = self::all_for_user( $user_id );
				$before       = isset( $all[ $uuid ] ) && self::is_restricted( $all[ $uuid ] );
				$all[ $uuid ] = self::normalize_extras( $extras );
				$after        = self::is_restricted( $all[ $uuid ] );
				return update_user_meta( $user_id, self::META_KEY, $all );
			}
		);
		// The site guard and the hash wrapping cover restricted passwords
		// where the connector does not run (D3, R16SEC-01).
		if ( $before !== $after ) {
			if ( $after ) {
				self::ensure_site_guard();
			}
			self::sync_core_password_wrapping( $user_id );
		}
		return $updated;
	}

	/**
	 * Change some keys of one password's extras, reading and writing them
	 * under one hold of the per-user lock (R57SEC-02).
	 *
	 * @param int    $user_id User.
	 * @param string $uuid    Password UUID.
	 * @param array  $changes Extras keys to replace.
	 * @return bool As set_extras().
	 */
	private static function change_extras( $user_id, $uuid, array $changes ) {
		return (bool) self::with_extras_lock(
			(int) $user_id,
			static function () use ( $user_id, $uuid, $changes ) {
				return self::set_extras( $user_id, $uuid, array_merge( self::get_extras( $user_id, $uuid ), $changes ) );
			}
		);
	}

	public static function get_scopes( $user_id, $uuid ) {
		$extras = self::get_extras( $user_id, $uuid );
		return isset( $extras['scopes'] ) && is_array( $extras['scopes'] ) ? $extras['scopes'] : array();
	}

	public static function set_scopes( $user_id, $uuid, array $scopes ) {
		return self::change_extras( $user_id, $uuid, array( 'scopes' => self::normalize_scopes( $scopes ) ) );
	}

	public static function get_ip_allowlist( $user_id, $uuid ) {
		$extras = self::get_extras( $user_id, $uuid );
		return isset( $extras['ip_allowlist'] ) && is_array( $extras['ip_allowlist'] ) ? $extras['ip_allowlist'] : array();
	}

	public static function set_ip_allowlist( $user_id, $uuid, array $cidrs ) {
		return self::change_extras( $user_id, $uuid, array( 'ip_allowlist' => self::normalize_cidrs( $cidrs ) ) );
	}

	/**
	 * Site allowlist (R5SEC-05). Application Passwords and these extras are
	 * network-wide user meta, so on multisite one credential works on every
	 * site its user can reach. A non-empty list limits it to those blog IDs;
	 * an empty list (the default) keeps every site.
	 *
	 * @param int    $user_id
	 * @param string $uuid
	 * @return int[]
	 */
	public static function get_site_allowlist( $user_id, $uuid ) {
		$extras = self::get_extras( $user_id, $uuid );
		return isset( $extras['blog_ids'] ) && is_array( $extras['blog_ids'] ) ? array_map( 'intval', $extras['blog_ids'] ) : array();
	}

	public static function set_site_allowlist( $user_id, $uuid, array $blog_ids ) {
		return self::change_extras( $user_id, $uuid, array( 'blog_ids' => self::normalize_blog_ids( $blog_ids ) ) );
	}

	/**
	 * Whether a password may be used on a site. True when no site allowlist
	 * is set.
	 *
	 * @param int    $user_id
	 * @param string $uuid
	 * @param int    $blog_id Site being called.
	 * @return bool
	 */
	public static function site_allowed( $user_id, $uuid, $blog_id ) {
		$allowed = self::get_site_allowlist( $user_id, $uuid );
		return empty( $allowed ) || in_array( (int) $blog_id, $allowed, true );
	}

	/**
	 * Split admin/CLI input (comma, space or newline separated blog IDs)
	 * into valid and invalid entries. An entry is valid when it is a
	 * positive integer naming an existing site (on multisite).
	 *
	 * @param string|array $raw Input.
	 * @return array{valid:int[], invalid:string[]}
	 */
	public static function validate_blog_ids( $raw ) {
		$entries = is_array( $raw ) ? $raw : preg_split( '/[\s,]+/', (string) $raw );
		$valid   = array();
		$invalid = array();
		foreach ( (array) $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			$id     = ctype_digit( $entry ) ? (int) $entry : 0;
			$exists = $id > 0 && ( is_multisite() ? (bool) get_site( $id ) : (int) get_current_blog_id() === $id );
			if ( $exists ) {
				$valid[] = $id;
			} else {
				$invalid[] = $entry;
			}
		}
		$valid = array_values( array_unique( $valid ) );
		sort( $valid );
		return array( 'valid' => $valid, 'invalid' => $invalid );
	}

	/**
	 * Get the expiry timestamp (unix). Null if no expiry.
	 *
	 * @return int|null
	 */
	public static function get_expires_at( $user_id, $uuid ) {
		$extras = self::get_extras( $user_id, $uuid );
		return isset( $extras['expires_at'] ) && (int) $extras['expires_at'] > 0 ? (int) $extras['expires_at'] : null;
	}

	public static function set_expires_at( $user_id, $uuid, $expires_at ) {
		return self::change_extras(
			$user_id,
			$uuid,
			array(
				'expires_at'    => $expires_at ? (int) $expires_at : null,
				'reminder_sent' => false, // Reset reminder so the new expiry gets its own warning email.
			)
		);
	}

	public static function is_expired( $user_id, $uuid ) {
		$expires_at = self::get_expires_at( $user_id, $uuid );
		return $expires_at && $expires_at <= time();
	}

	public static function mark_reminder_sent( $user_id, $uuid ) {
		return self::change_extras( $user_id, $uuid, array( 'reminder_sent' => true ) );
	}

	/**
	 * Copy a password's extras to another UUID (used by atomic rotation).
	 */
	public static function copy_extras( $user_id, $from_uuid, $to_uuid ) {
		self::with_extras_lock(
			(int) $user_id,
			static function () use ( $user_id, $from_uuid, $to_uuid ) {
				$extras = self::get_extras( $user_id, $from_uuid );
				if ( empty( $extras ) ) {
					return false;
				}
				// Reset reminder flag on the new password so the user gets a fresh warning if the expiry stays the same.
				$extras['reminder_sent'] = false;
				return self::set_extras( $user_id, $to_uuid, $extras );
			}
		);
	}

	/**
	 * Drop one password's extras, under the per-user lock (R57SEC-02). When
	 * the lock is busy they stay: the password they belonged to is already
	 * revoked, and rewriting the other passwords' limits from a stale read
	 * would be worse than a leftover entry.
	 *
	 * @param int    $user_id User.
	 * @param string $uuid    Password UUID.
	 * @return void
	 */
	public static function delete_extras( $user_id, $uuid ) {
		$user_id = (int) $user_id;
		$uuid    = (string) $uuid;
		if ( ! $user_id || '' === $uuid ) {
			return;
		}
		$had_sites = self::with_extras_lock(
			$user_id,
			static function () use ( $user_id, $uuid ) {
				$all = self::all_for_user( $user_id );
				if ( ! isset( $all[ $uuid ] ) ) {
					return false;
				}
				$had_sites = ! empty( $all[ $uuid ]['blog_ids'] );
				unset( $all[ $uuid ] );
				if ( empty( $all ) ) {
					delete_user_meta( $user_id, self::META_KEY );
				} else {
					update_user_meta( $user_id, self::META_KEY, $all );
				}
				return $had_sites;
			}
		);
		if ( $had_sites ) {
			self::sync_core_password_wrapping( $user_id );
		}
	}

	/**
	 * Bump usage counter for today on a password by one request.
	 *
	 * @param int    $user_id
	 * @param string $uuid
	 * @param string $route   The REST route the request hit.
	 * @param bool   $is_error Whether the status code was 4xx/5xx.
	 */
	public static function increment_usage( $user_id, $uuid, $route, $is_error = false ) {
		$route_key = self::canonicalize_route( $route );
		self::add_usage( $user_id, $uuid, 1, $is_error ? 1 : 0, '' === $route_key ? array() : array( $route_key => 1 ) );
	}

	/**
	 * Add a batch of requests to today's counters of one password in a
	 * single write (PERF-04). The read-modify-write runs under a MySQL named
	 * lock on a fresh (uncached) read, so concurrent requests flushing their
	 * counts at the same time no longer overwrite each other's increments.
	 * Without the lock (timeout, or a database without GET_LOCK) it still
	 * tries one write, best effort. The write only goes through while the
	 * stored blob is the one that was read, so it can never undo a change to
	 * a password's scopes, expiry or allowlists; the counts are dropped
	 * instead (R57SEC-02).
	 *
	 * @param int            $user_id
	 * @param string         $uuid
	 * @param int            $requests Requests to add.
	 * @param int            $errors   Of which failed (4xx/5xx).
	 * @param array<string,int> $by_route Route => requests to add (routes are canonicalized).
	 * @param array          $timing   Optional (FEAT-20): 'latency_by_route' => route =>
	 *                                 array( ms, n, max ) — summed handler milliseconds, timed
	 *                                 requests and slowest request — and 'status' => class
	 *                                 ('2xx', '3xx', '4xx', '5xx') => requests.
	 * @param array<array-key,int> $by_tool MCP tool name => calls to add (numeric-looking names arrive as int keys).
	 */
	public static function add_usage( $user_id, $uuid, $requests, $errors, array $by_route = array(), array $timing = array(), array $by_tool = array() ) {
		$user_id  = (int) $user_id;
		$uuid     = (string) $uuid;
		$requests = max( 0, (int) $requests );
		$errors   = max( 0, min( $requests, (int) $errors ) );
		if ( ! $user_id || '' === $uuid || 0 === $requests ) {
			return;
		}
		$held = isset( self::$extras_locks[ $user_id ] );
		$lock = $held ? '' : (string) self::usage_lock( $user_id, self::USAGE_LOCK_WAIT );
		try {
			self::forget_cached_extras( $user_id );
			$stored = self::all_for_user( $user_id );
			$extras = isset( $stored[ $uuid ] ) && is_array( $stored[ $uuid ] ) ? $stored[ $uuid ] : array();
			$day    = gmdate( 'Y-m-d' );
			if ( ! isset( $extras['usage_counters'] ) || ! is_array( $extras['usage_counters'] ) ) {
				$extras['usage_counters'] = array();
			}
			if ( ! isset( $extras['usage_counters'][ $day ] ) ) {
				$extras['usage_counters'][ $day ] = array( 'requests' => 0, 'errors' => 0, 'by_route' => array() );
			}
			$extras['usage_counters'][ $day ]['requests'] += $requests;
			$extras['usage_counters'][ $day ]['errors']   += $errors;
			foreach ( $by_route as $route => $hits ) {
				$route_key = self::canonicalize_route( $route );
				if ( '' === $route_key || (int) $hits <= 0 ) {
					continue;
				}
				if ( ! isset( $extras['usage_counters'][ $day ]['by_route'] ) || ! is_array( $extras['usage_counters'][ $day ]['by_route'] ) ) {
					$extras['usage_counters'][ $day ]['by_route'] = array();
				}
				$route_key = self::bounded_route_key( $extras['usage_counters'][ $day ]['by_route'], $route_key );
				if ( ! isset( $extras['usage_counters'][ $day ]['by_route'][ $route_key ] ) ) {
					$extras['usage_counters'][ $day ]['by_route'][ $route_key ] = 0;
				}
				$extras['usage_counters'][ $day ]['by_route'][ $route_key ] += (int) $hits;
			}
			foreach ( $by_tool as $tool => $hits ) {
				$tool = (string) $tool;
				if ( ! preg_match( '/^[a-zA-Z0-9_.-]{1,128}$/D', $tool ) || (int) $hits <= 0 ) {
					continue;
				}
				if ( ! isset( $extras['usage_counters'][ $day ]['by_tool'][ $tool ] ) ) {
					$extras['usage_counters'][ $day ]['by_tool'][ $tool ] = 0;
				}
				$extras['usage_counters'][ $day ]['by_tool'][ $tool ] += (int) $hits;
			}
			$extras['usage_counters'][ $day ] = self::merge_timing( $extras['usage_counters'][ $day ], $timing );
			$all          = $stored;
			$all[ $uuid ] = self::normalize_extras( $extras );
			// Compare-and-swap on the blob read above (R57SEC-02).
			if ( array() === $stored ) {
				add_user_meta( $user_id, self::META_KEY, $all, true );
			} else {
				update_user_meta( $user_id, self::META_KEY, $all, $stored );
			}
		} finally {
			self::usage_unlock( $lock );
		}
	}

	/**
	 * Fold per-call latency and status counts into one day's counters.
	 *
	 * Day keys: 'latency' => array( ms, n, max ) over all timed requests,
	 * 'latency_by_route' => route => array( ms, n, max ), and 'status' =>
	 * class => requests.
	 *
	 * @param array $counters One day's counters.
	 * @param array $timing   See add_usage().
	 * @return array
	 */
	private static function merge_timing( array $counters, array $timing ) {
		if ( ! empty( $timing['latency_by_route'] ) && is_array( $timing['latency_by_route'] ) ) {
			foreach ( $timing['latency_by_route'] as $route => $lat ) {
				$route_key = self::canonicalize_route( $route );
				$n         = isset( $lat['n'] ) ? max( 0, (int) $lat['n'] ) : 0;
				if ( '' === $route_key || 0 === $n ) {
					continue;
				}
				$route_key = self::bounded_route_key( isset( $counters['latency_by_route'] ) && is_array( $counters['latency_by_route'] ) ? $counters['latency_by_route'] : array(), $route_key );
				$add       = array(
					'ms'  => isset( $lat['ms'] ) ? max( 0, (int) $lat['ms'] ) : 0,
					'n'   => $n,
					'max' => isset( $lat['max'] ) ? max( 0, (int) $lat['max'] ) : 0,
				);
				$counters['latency']                        = self::sum_latency( isset( $counters['latency'] ) ? $counters['latency'] : null, $add );
				$counters['latency_by_route'][ $route_key ] = self::sum_latency( isset( $counters['latency_by_route'][ $route_key ] ) ? $counters['latency_by_route'][ $route_key ] : null, $add );
			}
		}
		if ( ! empty( $timing['status'] ) && is_array( $timing['status'] ) ) {
			foreach ( $timing['status'] as $class => $hits ) {
				if ( ! in_array( $class, array( '1xx', '2xx', '3xx', '4xx', '5xx' ), true ) || (int) $hits <= 0 ) {
					continue;
				}
				$counters['status'][ $class ] = ( isset( $counters['status'][ $class ] ) ? (int) $counters['status'][ $class ] : 0 ) + (int) $hits;
			}
		}
		return $counters;
	}

	/**
	 * Key to count a route under in one day's per-route map: the route
	 * itself while the map has room, OTHER_ROUTE_KEY once it holds
	 * MAX_ROUTES_PER_DAY routes or when the route is too long. Keeps a
	 * caller that sends many distinct paths from growing the user-meta
	 * row without limit (R14SEC-02).
	 *
	 * @param array  $existing  Route => counter map for the day.
	 * @param string $route_key Canonical route.
	 * @return string
	 */
	public static function bounded_route_key( array $existing, $route_key ) {
		$route_key = (string) $route_key;
		if ( isset( $existing[ $route_key ] ) ) {
			return $route_key;
		}
		$routes = count( $existing ) - ( isset( $existing[ self::OTHER_ROUTE_KEY ] ) ? 1 : 0 );
		if ( strlen( $route_key ) > self::MAX_ROUTE_KEY_LENGTH || $routes >= self::MAX_ROUTES_PER_DAY ) {
			return self::OTHER_ROUTE_KEY;
		}
		return $route_key;
	}

	/**
	 * Add one latency triple to another.
	 *
	 * @param mixed $cur Stored array( ms, n, max ) or null.
	 * @param array $add Triple to add.
	 * @return array{ms:int,n:int,max:int}
	 */
	private static function sum_latency( $cur, array $add ) {
		$cur = is_array( $cur ) ? $cur : array();
		return array(
			'ms'  => ( isset( $cur['ms'] ) ? (int) $cur['ms'] : 0 ) + $add['ms'],
			'n'   => ( isset( $cur['n'] ) ? (int) $cur['n'] : 0 ) + $add['n'],
			'max' => max( isset( $cur['max'] ) ? (int) $cur['max'] : 0, $add['max'] ),
		);
	}

	/**
	 * Users whose extras lock this request holds (or runs without, on a
	 * database that has no GET_LOCK), so nested writers do not take it again.
	 *
	 * @var array<int, bool>
	 */
	private static $extras_locks = array();

	/**
	 * Run one read-modify-write of a user's extras under the per-user lock
	 * the usage counters use, on a fresh read (R57SEC-02). Re-entrant within
	 * a request. When another process keeps the lock past LIMITS_LOCK_WAIT
	 * the callback does not run: a limit is never written from a read that
	 * may be stale. A database without GET_LOCK (SQLite, some clusters) runs
	 * it unlocked, as no limited password could be created there otherwise;
	 * add_usage() still cannot overwrite the result.
	 *
	 * @param int      $user_id  User.
	 * @param callable $callback Reads and writes the extras.
	 * @return mixed The callback's result, or false when the lock was busy.
	 */
	private static function with_extras_lock( $user_id, callable $callback ) {
		$user_id = (int) $user_id;
		if ( isset( self::$extras_locks[ $user_id ] ) ) {
			return $callback();
		}
		$lock = self::usage_lock( $user_id, self::LIMITS_LOCK_WAIT );
		if ( false === $lock ) {
			return false;
		}
		self::$extras_locks[ $user_id ] = true;
		try {
			self::forget_cached_extras( $user_id );
			return $callback();
		} finally {
			unset( self::$extras_locks[ $user_id ] );
			self::usage_unlock( $lock );
		}
	}

	/**
	 * Drop the cached user meta: another process may have written since
	 * this request read it.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	private static function forget_cached_extras( $user_id ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $user_id, 'user_meta' );
		}
	}

	/**
	 * Take the per-user lock on the extras blob.
	 *
	 * @param int $user_id User.
	 * @param int $wait    Seconds to wait for it.
	 * @return string|false Lock name when held, false when another process
	 *                      kept it, '' when the database has no such locks.
	 */
	private static function usage_lock( $user_id, $wait ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return '';
		}
		// Named locks are server-wide: scope the name to this database and
		// user-meta table (max 64 chars). Every site of a network shares that
		// table, so the name must not depend on the current site's prefix.
		$table = isset( $wpdb->usermeta ) ? (string) $wpdb->usermeta : $wpdb->prefix . 'usermeta';
		$name  = 'asc_usage_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $table . '|' . (int) $user_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) );
		if ( '0' === (string) $got ) {
			return false;
		}
		return '1' === (string) $got ? $name : '';
	}

	private static function usage_unlock( $name ) {
		global $wpdb;
		if ( '' === $name ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * Drop usage_counters entries older than $retention_days. Returns the
	 * number of (user, day) entries pruned. Called from the daily sweep
	 * cron so we don't grow user_meta unboundedly.
	 */
	public static function prune_old_usage_counters( $retention_days ) {
		$retention_days = max( 1, (int) $retention_days );
		$cutoff_day     = gmdate( 'Y-m-d', time() - ( $retention_days * DAY_IN_SECONDS ) );
		$pruned         = 0;
		foreach ( self::all_users_with_extras() as $user_id ) {
			// A user whose lock is busy is left for the next daily run (R57SEC-02).
			$pruned += (int) self::with_extras_lock(
				$user_id,
				static function () use ( $user_id, $cutoff_day ) {
					return self::prune_user_counters( $user_id, $cutoff_day );
				}
			);
		}
		return $pruned;
	}

	/**
	 * Drop one user's usage counters from before a day. Call it under
	 * with_extras_lock().
	 *
	 * @param int    $user_id    User.
	 * @param string $cutoff_day First day to keep (Y-m-d).
	 * @return int (user, day) entries dropped.
	 */
	private static function prune_user_counters( $user_id, $cutoff_day ) {
		$all    = self::all_for_user( $user_id );
		$pruned = 0;
		foreach ( $all as $uuid => $extras ) {
			if ( empty( $extras['usage_counters'] ) || ! is_array( $extras['usage_counters'] ) ) {
				continue;
			}
			foreach ( array_keys( $extras['usage_counters'] ) as $day ) {
				if ( $day < $cutoff_day ) {
					unset( $all[ $uuid ]['usage_counters'][ $day ] );
					$pruned++;
				}
			}
		}
		if ( $pruned > 0 ) {
			update_user_meta( $user_id, self::META_KEY, $all );
		}
		return $pruned;
	}

	/**
	 * Return user IDs that have at least one password with extras stored.
	 *
	 * @return array<int>
	 */
	public static function all_users_with_extras() {
		global $wpdb;
		$key = self::META_KEY;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only sweep; small result set.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", $key ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Collapse an IPv4-mapped IPv6 address (::ffff:a.b.c.d) to its 4-byte
	 * IPv4 form, so dual-stack servers that report REMOTE_ADDR that way still
	 * match IPv4 allowlist entries (SEC2-18).
	 *
	 * @param string|false $bin inet_pton() output.
	 * @return string|false
	 */
	private static function unmap_ipv4( $bin ) {
		if ( is_string( $bin ) && 16 === strlen( $bin ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $bin, 0, 12 ) ) {
			return substr( $bin, 12 );
		}
		return $bin;
	}

	/**
	 * IP-against-CIDR matcher. Handles IPv4 and IPv6.
	 *
	 * @param string $ip
	 * @param array  $cidrs
	 * @return bool
	 */
	public static function ip_matches_cidr( $ip, array $cidrs ) {
		if ( '' === (string) $ip || empty( $cidrs ) ) {
			return false;
		}
		$ip_bin = self::unmap_ipv4( @inet_pton( $ip ) );
		if ( false === $ip_bin ) {
			return false;
		}
		foreach ( $cidrs as $cidr ) {
			$cidr = trim( (string) $cidr );
			if ( '' === $cidr ) {
				continue;
			}
			// Bare IP match.
			if ( false === strpos( $cidr, '/' ) ) {
				if ( self::unmap_ipv4( @inet_pton( $cidr ) ) === $ip_bin ) {
					return true;
				}
				continue;
			}
			list( $subnet, $mask ) = explode( '/', $cidr, 2 );
			// Same prefix rule as is_valid_cidr(): '1.2.3.4/', '1.2.3.4/x'
			// or '1.2.3.4/ 8' would cast to /0 (or a stray width) and match
			// far more than meant, so such an entry never matches (R20SEC-02).
			if ( '' === $mask || ! ctype_digit( $mask ) || strlen( $mask ) > 3 ) {
				continue;
			}
			$subnet_bin = @inet_pton( $subnet );
			$mask       = (int) $mask;
			// An IPv4-mapped subnet (::ffff:a.b.c.d/96+) is the IPv4 subnet.
			if ( is_string( $subnet_bin ) && 16 === strlen( $subnet_bin ) && $mask >= 96 ) {
				$unmapped = self::unmap_ipv4( $subnet_bin );
				if ( 4 === strlen( $unmapped ) ) {
					$subnet_bin = $unmapped;
					$mask      -= 96;
				}
			}
			if ( false === $subnet_bin || strlen( $subnet_bin ) !== strlen( $ip_bin ) ) {
				continue; // Different address families.
			}
			$max_bits = strlen( $subnet_bin ) * 8;
			if ( $mask < 0 || $mask > $max_bits ) {
				continue;
			}
			$full_bytes = (int) ( $mask / 8 );
			$rem_bits   = $mask % 8;
			// Compare full bytes.
			if ( $full_bytes > 0 && strncmp( $ip_bin, $subnet_bin, $full_bytes ) !== 0 ) {
				continue;
			}
			// Compare remaining bits if any.
			if ( $rem_bits > 0 ) {
				$byte_mask = ~( ( 1 << ( 8 - $rem_bits ) ) - 1 ) & 0xff;
				if ( ( ord( $ip_bin[ $full_bytes ] ) & $byte_mask ) !== ( ord( $subnet_bin[ $full_bytes ] ) & $byte_mask ) ) {
					continue;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * Is $cidr a bare IPv4/IPv6 address or an address/prefix-length pair
	 * whose prefix length fits the address family (0-32 or 0-128)?
	 *
	 * @param string $cidr Entry to check (already trimmed).
	 * @return bool
	 */
	public static function is_valid_cidr( $cidr ) {
		$cidr = (string) $cidr;
		if ( '' === $cidr ) {
			return false;
		}
		if ( false === strpos( $cidr, '/' ) ) {
			return false !== @inet_pton( $cidr ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton warns on bad input.
		}
		list( $subnet, $mask ) = explode( '/', $cidr, 2 );
		$subnet_bin            = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton warns on bad input.
		if ( false === $subnet_bin || '' === $mask || ! ctype_digit( $mask ) || strlen( $mask ) > 3 ) {
			return false;
		}
		return (int) $mask <= strlen( $subnet_bin ) * 8;
	}

	/**
	 * Split admin/CLI IP allowlist input into valid entries and the lines
	 * that are not valid IPs or CIDR ranges, so callers can refuse the input
	 * instead of silently dropping entries (an all-invalid list would
	 * otherwise leave the password with no IP restriction at all).
	 *
	 * @param string[] $lines Raw entries.
	 * @return array{valid: string[], invalid: string[]}
	 */
	public static function validate_cidrs( array $lines ) {
		$valid   = array();
		$invalid = array();
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			if ( self::is_valid_cidr( $line ) ) {
				$valid[] = $line;
			} else {
				$invalid[] = $line;
			}
		}
		return array(
			'valid'   => array_values( array_unique( $valid ) ),
			'invalid' => $invalid,
		);
	}

	/**
	 * Route allow-list matcher. Each scope entry is { method, route }.
	 * Method '*' matches any HTTP method. Route may end in '*' for prefix
	 * match (e.g. '/wp/v2/posts/*' matches '/wp/v2/posts' and
	 * '/wp/v2/posts/123'); the prefix only matches on a '/' boundary, so it
	 * never reaches a sibling route such as '/wp/v2/posts-evil'. Otherwise
	 * it's an exact match.
	 *
	 * @param string $method  HTTP method of the current request.
	 * @param string $route   REST route of the current request (e.g. '/wp/v2/posts').
	 * @param array  $scopes  Array of { method, route } entries.
	 * @return bool
	 */
	public static function route_matches_scopes( $method, $route, array $scopes ) {
		if ( empty( $scopes ) ) {
			// Empty scopes array = no restriction (caller decides).
			return true;
		}
		$method = strtoupper( (string) $method );
		$route  = '/' . ltrim( (string) $route, '/' );
		foreach ( $scopes as $scope ) {
			if ( ! is_array( $scope ) || empty( $scope['route'] ) ) {
				continue;
			}
			$scope_method = isset( $scope['method'] ) ? strtoupper( (string) $scope['method'] ) : '*';
			$scope_route  = '/' . ltrim( (string) $scope['route'], '/' );
			if ( '*' !== $scope_method && $scope_method !== $method ) {
				continue;
			}
			if ( '*' === substr( $scope_route, -1 ) ) {
				// Prefix match on a path-segment boundary: '/wp/v2/posts/*'
				// (or '/wp/v2/posts*') covers '/wp/v2/posts' and anything
				// below it, never '/wp/v2/posts-evil' or '/wp/v2/post-types'.
				$prefix = rtrim( substr( $scope_route, 0, -1 ), '/' );
				if ( '' === $prefix || $route === $prefix || 0 === strpos( $route, $prefix . '/' ) ) {
					return true;
				}
			} elseif ( $scope_route === $route ) {
				return true;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Hook callbacks.
	 * ------------------------------------------------------------------ */

	public static function on_revoked( $user_id, $uuid ) {
		self::delete_extras( $user_id, $uuid );
	}

	/* ---------------------------------------------------------------------
	 * Internals.
	 * ------------------------------------------------------------------ */

	private static function all_for_user( $user_id ) {
		$raw = get_user_meta( (int) $user_id, self::META_KEY, true );
		return is_array( $raw ) ? $raw : array();
	}

	private static function normalize_extras( array $extras ) {
		$out = array();
		if ( isset( $extras['scopes'] ) && is_array( $extras['scopes'] ) ) {
			$out['scopes'] = self::normalize_scopes( $extras['scopes'] );
		}
		if ( isset( $extras['ip_allowlist'] ) && is_array( $extras['ip_allowlist'] ) ) {
			$out['ip_allowlist'] = self::normalize_cidrs( $extras['ip_allowlist'] );
		}
		if ( isset( $extras['blog_ids'] ) && is_array( $extras['blog_ids'] ) ) {
			$out['blog_ids'] = self::normalize_blog_ids( $extras['blog_ids'] );
		}
		if ( array_key_exists( 'expires_at', $extras ) ) {
			$out['expires_at'] = $extras['expires_at'] ? (int) $extras['expires_at'] : null;
		}
		if ( isset( $extras['created_by'] ) ) {
			$out['created_by'] = (int) $extras['created_by'];
		}
		if ( isset( $extras['reminder_sent'] ) ) {
			$out['reminder_sent'] = (bool) $extras['reminder_sent'];
		}
		if ( isset( $extras['usage_counters'] ) && is_array( $extras['usage_counters'] ) ) {
			$out['usage_counters'] = $extras['usage_counters'];
		}
		return $out;
	}

	/**
	 * Keep only well-formed scope entries, failing closed (R20SEC-01): an
	 * entry with an unknown method ('GTE', 'READ', 'GET,POST') or an empty
	 * route is dropped rather than widened to every method, and if the
	 * input held entries but none survives, the result is the deny-all
	 * marker instead of an empty list, which would mean "no restriction".
	 * Admin and CLI input is refused up front by validate_scopes().
	 *
	 * @param array $scopes Raw entries.
	 * @return array[] { method, route } entries.
	 */
	private static function normalize_scopes( array $scopes ) {
		$out  = array();
		$seen = false;
		foreach ( $scopes as $scope ) {
			$seen  = true;
			$entry = is_array( $scope ) ? self::scope_entry( isset( $scope['method'] ) ? $scope['method'] : '*', isset( $scope['route'] ) ? $scope['route'] : '' ) : null;
			if ( null !== $entry ) {
				$out[] = $entry;
			}
		}
		if ( empty( $out ) && $seen ) {
			return array( self::DENY_ALL_SCOPE );
		}
		return $out;
	}

	/**
	 * One normalized { method, route } entry, or null when the method is
	 * not one of SCOPE_METHODS or the route is empty.
	 *
	 * @param mixed $method Raw method ('*' = any).
	 * @param mixed $route  Raw route, with or without the leading '/'.
	 * @return array|null
	 */
	private static function scope_entry( $method, $route ) {
		$method = is_scalar( $method ) ? strtoupper( trim( sanitize_text_field( (string) $method ) ) ) : '';
		$route  = is_scalar( $route ) ? trim( sanitize_text_field( (string) $route ) ) : '';
		if ( '' === $route || ! in_array( $method, self::SCOPE_METHODS, true ) ) {
			return null;
		}
		return array(
			'method' => $method,
			'route'  => '/' . ltrim( $route, '/' ),
		);
	}

	/**
	 * Split admin/CLI scope input into well-formed entries and the entries
	 * to refuse (R20SEC-01), like validate_cidrs(). A mistyped method must
	 * not be stored as '*', which would let a read-only route scope write
	 * and delete too.
	 *
	 * @param array $scopes Entries shaped { method, route }; the route may
	 *                      lack its leading '/'.
	 * @return array{valid: array[], invalid: string[]} Invalid entries as METHOD:route.
	 */
	public static function validate_scopes( array $scopes ) {
		$valid   = array();
		$invalid = array();
		foreach ( $scopes as $scope ) {
			$method = is_array( $scope ) && isset( $scope['method'] ) ? $scope['method'] : '*';
			$route  = is_array( $scope ) && isset( $scope['route'] ) ? $scope['route'] : '';
			$entry  = self::scope_entry( $method, $route );
			if ( null === $entry ) {
				$invalid[] = ( is_scalar( $method ) ? sanitize_text_field( (string) $method ) : '?' ) . ':' . ( is_scalar( $route ) ? sanitize_text_field( (string) $route ) : '' );
				continue;
			}
			$valid[] = $entry;
		}
		return array(
			'valid'   => $valid,
			'invalid' => $invalid,
		);
	}

	/**
	 * Positive, unique, sorted blog IDs. Fails closed like normalize_cidrs():
	 * a non-empty list with no usable ID becomes array( 0 ), which matches no
	 * site, instead of an empty list that would mean "every site".
	 *
	 * @param array $blog_ids Raw entries.
	 * @return int[]
	 */
	private static function normalize_blog_ids( array $blog_ids ) {
		$out  = array();
		$seen = false;
		foreach ( $blog_ids as $id ) {
			if ( is_string( $id ) ) {
				$id = trim( $id );
				if ( '' === $id ) {
					continue;
				}
			}
			$seen = true;
			$id   = is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? (int) $id : 0;
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}
		if ( empty( $out ) && $seen ) {
			return array( 0 );
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * Drop invalid IP allowlist entries, but fail closed: if the input held
	 * entries and none of them is valid, keep them as stored instead of
	 * returning an empty list. An empty list means "no IP restriction", so
	 * silently emptying a stored all-invalid list (e.g. a legacy '10.0.0.0/33'
	 * that the older, looser check accepted) on the next set_extras()
	 * round-trip would turn a deny-all password into an unrestricted one.
	 * ip_matches_cidr() never matches an invalid entry, so a kept list still
	 * denies every IP. Admin/CLI input is refused up front by validate_cidrs().
	 *
	 * @param array $cidrs Raw entries.
	 * @return string[]
	 */
	private static function normalize_cidrs( array $cidrs ) {
		$out     = array();
		$entries = array();
		foreach ( $cidrs as $cidr ) {
			$cidr = trim( sanitize_text_field( (string) $cidr ) );
			if ( '' === $cidr ) {
				continue;
			}
			$entries[] = $cidr;
			if ( self::is_valid_cidr( $cidr ) ) {
				$out[] = $cidr;
			}
		}
		if ( empty( $out ) && ! empty( $entries ) ) {
			$out = $entries;
		}
		return array_values( array_unique( $out ) );
	}

	private static function canonicalize_route( $route ) {
		$route = (string) $route;
		if ( '' === $route || self::OTHER_ROUTE_KEY === $route ) {
			return $route;
		}
		// Normalize: replace numeric IDs with {id} so aggregates don't explode.
		$route = preg_replace( '#/\d+(?=/|$)#', '/{id}', $route );
		return $route ? '/' . ltrim( $route, '/' ) : '';
	}
}
