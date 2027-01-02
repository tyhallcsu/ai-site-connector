<?php
/**
 * GitHub-driven self-updater.
 *
 * Hooks WordPress's native plugin-update flow so that Dashboard → Updates,
 * the Plugins screen, WP-CLI `wp plugin update`, and the in-plugin status
 * card all converge on the latest release published at
 * github.com/tyhallcsu/ai-site-connector/releases.
 *
 * No third-party libraries. Uses only core WordPress APIs.
 *
 * Opt-in constants (define in wp-config.php):
 *   AI_SITE_CONNECTOR_UPDATE_PRERELEASE    (bool)   — include pre-release tags.
 *   AI_SITE_CONNECTOR_UPDATE_DISABLE       (bool)   — kill switch; no hooks fire.
 *   AI_SITE_CONNECTOR_UPDATE_PIN           (string) — only offer this version
 *     line: "0.15" offers 0.15.x, "0.15.2" offers exactly 0.15.2 (OPS-13).
 *   AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS (int)    — soak window: offer a
 *     release only once it has been published this many hours (OPS-13).
 *
 * A maintainer withdraws a release by adding the line
 * "ai-site-connector: withdrawn <reason>" to its GitHub release notes
 * (docs/RELEASE_CHECKLIST.md). It is then never offered, and sites already
 * running it are told so (OPS-14).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Updater {

	const TRANSIENT_KEY    = 'ai_site_connector_remote_release';
	const TRANSIENT_TTL    = 6 * HOUR_IN_SECONDS;
	const ERROR_TTL        = 30 * MINUTE_IN_SECONDS;
	const CRON_HOOK        = 'ai_site_connector_update_check';
	const PLUGIN_SLUG      = 'ai-site-connector';
	const GITHUB_OWNER     = 'tyhallcsu';
	const GITHUB_REPO      = 'ai-site-connector';
	const ASSET_PATTERN    = '/^ai-site-connector-v\d.+\.zip$/';
	const VERSION_PATTERN  = '/^\d+\.\d+(\.\d+)?(-[A-Za-z0-9\.\-]+)?$/';
	const RAW_BRAND_BASE   = 'https://raw.githubusercontent.com/tyhallcsu/ai-site-connector/main/assets/brand/';
	const API_BASE         = 'https://api.github.com/repos/tyhallcsu/ai-site-connector/';
	const DOWNLOAD_BASE    = 'https://github.com/tyhallcsu/ai-site-connector/releases/download/';
	const CHECKSUM_SUFFIX  = '.sha256';
	const SIGNATURE_SUFFIX = '.sig';
	const RAW_BASE         = 'https://raw.githubusercontent.com/tyhallcsu/ai-site-connector/';
	const RELEASES_URL     = 'https://api.github.com/repos/tyhallcsu/ai-site-connector/releases?per_page=20';
	const WITHDRAWN_MARKER = '/ai-site-connector:[ \t]*withdrawn\b[ \t:\-]*([^\r\n]*)/i';
	const API_TIMEOUT      = 8;
	const HEALTH_ACTION    = 'ai_site_connector_health';
	const HEALTH_TOKEN     = 'ai_site_connector_health_token';

	/**
	 * Hex Ed25519 public keys (64 hex digits) that sign release ZIPs (OPS-01). While this
	 * list is empty no signature is required (the SHA-256 checksum still is).
	 * Once a key is pinned, every package must carry `<zip>.sig`, a hex
	 * Ed25519 signature over the ZIP bytes made by one of these keys, so a
	 * release published without the private key is never installed.
	 * docs/RELEASE_CHECKLIST.md describes creating and rotating the key.
	 */
	const SIGNING_KEYS = array();
	const README_TIMEOUT   = 5;

	/**
	 * Memoized readme.txt parse result. NULL = not parsed yet, false = unreadable.
	 *
	 * @var array|false|null
	 */
	private static $readme_cache = null;

	public static function register_hooks() {
		// Installed Plugins screen (#127): status line even when updates are
		// disabled, so that state is visible too.
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'plugins_screen_notice' ) );

		if ( self::is_disabled() ) {
			return;
		}
		add_filter( 'plugin_action_links_' . AI_SITE_CONNECTOR_BASENAME, array( __CLASS__, 'plugin_action_links' ) );

		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugins_api_filter' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'source_selection' ), 10, 4 );
		add_filter( 'http_request_args', array( __CLASS__, 'http_request_args' ), 10, 2 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'verify_package' ), 10, 4 );
		add_action( 'in_plugin_update_message-' . AI_SITE_CONNECTOR_BASENAME, array( __CLASS__, 'update_message' ), 10, 2 );

		add_action( 'admin_post_ai_site_connector_check_updates', array( __CLASS__, 'handle_check_updates' ) );
		add_action( 'admin_post_ai_site_connector_run_update', array( __CLASS__, 'handle_run_update' ) );
		// Loopback health probe used right after "Update now" (OPS-03).
		add_action( 'wp_ajax_' . self::HEALTH_ACTION, array( __CLASS__, 'handle_health' ) );
		add_action( 'wp_ajax_nopriv_' . self::HEALTH_ACTION, array( __CLASS__, 'handle_health' ) );

		// Daily background check so the Updates card always has fresh data
		// without depending on WP's update_plugins schedule (which can lag
		// 12+ hours on quiet sites).
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_schedule_cron' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
	}

	public static function maybe_schedule_cron() {
		if ( self::is_disabled() ) {
			self::unschedule_cron();
			return;
		}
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

	public static function run_cron() {
		// Force a fresh fetch by clearing the cache first; get_remote_release()
		// will repopulate the transient as a side effect.
		delete_site_transient( self::TRANSIENT_KEY );
		self::get_remote_release();
		// inject_update() never calls GitHub during an admin page load
		// (OPS-19), so re-run it here with the fresh cache: a newer release
		// reaches Dashboard → Updates without waiting for WordPress's own
		// 12-hour check.
		$plugins = get_site_transient( 'update_plugins' );
		if ( is_object( $plugins ) ) {
			set_site_transient( 'update_plugins', $plugins );
		}
	}

	/**
	 * Public on-demand check. Called from the admin page Updates card when
	 * the cache is empty so the operator sees real status on first visit
	 * rather than "Not checked yet" until WP's own update_plugins schedule
	 * gets around to firing pre_set_site_transient_update_plugins.
	 *
	 * Returns the cached release (or null on failure). Caller can use the
	 * return value to render immediately.
	 *
	 * @return array|null Parsed release on success, null on failure / disabled.
	 */
	public static function ensure_check() {
		if ( self::is_disabled() ) {
			return null;
		}
		$cached = self::cached_release();
		if ( $cached ) {
			return $cached;
		}
		if ( self::cached_error() ) {
			// Recent failure — don't re-hammer GitHub. Caller can show error state.
			return null;
		}
		// No cache at all — synchronous fetch. Caps at the 10s timeout in fetch_from_github().
		$remote = self::get_remote_release();
		return is_array( $remote ) ? $remote : null;
	}

	/**
	 * Queue a one-off background check when nothing usable is cached yet, so the
	 * admin page never waits on GitHub while it renders (UX-23). The
	 * next WP-Cron run fills the cache; reloading the page shows it.
	 *
	 * @return bool True when a check is queued (now or already pending).
	 */
	public static function schedule_background_check() {
		if ( self::is_disabled() ) {
			return false;
		}
		// A release cached under other rollout settings, or by the previously
		// installed version, counts as no cache (see cached_release()), so it
		// still queues the refetch instead of waiting out the TTL.
		if ( self::cached_release() || self::cached_error() ) {
			return false;
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next && $next <= time() + 5 * MINUTE_IN_SECONDS ) {
			return true;
		}
		return (bool) wp_schedule_single_event( time(), self::CRON_HOOK );
	}

	/* ---------------------------------------------------------------------
	 * Public status accessors — used by the admin page status card.
	 * ------------------------------------------------------------------ */

	/**
	 * Return cached release info if present, else null. Does NOT trigger a
	 * network fetch — safe to call from page renders.
	 *
	 * A release cached under other rollout settings (AI_SITE_CONNECTOR_UPDATE_PIN,
	 * MIN_AGE_HOURS, PRERELEASE) counts as no cache, exactly as in
	 * get_remote_release(), so wp-admin never offers a release outside the
	 * current policy while it waits for the refetch.
	 *
	 * @return array|null { version, zip_url, asset_name, body, published_at, is_prerelease, html_url }
	 */
	public static function cached_release() {
		$cached = get_site_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) && empty( $cached['error'] ) && ! empty( $cached['version'] ) && self::cache_matches_policy( $cached ) ) {
			return $cached;
		}
		return null;
	}

	/**
	 * Return last error sentinel if a recent check failed, else null.
	 *
	 * @return array|null { error, cached_at }
	 */
	public static function cached_error() {
		$cached = get_site_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) && ! empty( $cached['error'] ) ) {
			return $cached;
		}
		return null;
	}

	public static function is_disabled() {
		return defined( 'AI_SITE_CONNECTOR_UPDATE_DISABLE' ) && AI_SITE_CONNECTOR_UPDATE_DISABLE;
	}

	public static function include_prerelease() {
		return defined( 'AI_SITE_CONNECTOR_UPDATE_PRERELEASE' ) && AI_SITE_CONNECTOR_UPDATE_PRERELEASE;
	}

	/**
	 * Rollout controls from wp-config.php (OPS-13).
	 *
	 * @return array{prerelease:bool, pin:string, min_age_hours:int}
	 */
	public static function rollout_policy() {
		$pin = defined( 'AI_SITE_CONNECTOR_UPDATE_PIN' ) ? trim( (string) AI_SITE_CONNECTOR_UPDATE_PIN ) : '';
		$age = defined( 'AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS' ) ? (int) AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS : 0;
		return array(
			'prerelease'    => self::include_prerelease(),
			'pin'           => $pin,
			'min_age_hours' => max( 0, $age ),
		);
	}

	/**
	 * Why the installed version was withdrawn, or null when it was not (OPS-14).
	 * Reads the cached release check only.
	 *
	 * @return string|null Reason ('' when none was given).
	 */
	public static function installed_withdrawn() {
		$remote = self::cached_release();
		if ( ! $remote || ! isset( $remote['installed_withdrawn'] ) ) {
			return null;
		}
		return (string) $remote['installed_withdrawn'];
	}

	public static function update_available() {
		$remote = self::cached_release();
		if ( ! $remote ) {
			return false;
		}
		return version_compare( $remote['version'], AI_SITE_CONNECTOR_VERSION, '>' );
	}

	/* ---------------------------------------------------------------------
	 * Filter callbacks.
	 * ------------------------------------------------------------------ */

	/**
	 * Inject our plugin into the update-plugins site transient when a newer
	 * version is available on GitHub.
	 *
	 * @param mixed $transient The transient value (usually stdClass with ->response array).
	 * @return mixed Modified transient.
	 */
	public static function inject_update( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			// WP sometimes passes false during the very first install of a site;
			// hand it back untouched and let core fill it in.
			return $transient;
		}

		if ( self::may_call_github_now() ) {
			$remote = self::get_remote_release();
		} else {
			// Admin page load: never wait on GitHub here (OPS-19). Use the
			// cache, or queue a background check that re-runs this filter.
			$remote = self::cached_release();
			if ( ! $remote && ! self::cached_error() ) {
				self::schedule_background_check();
			}
		}
		if ( ! $remote ) {
			return self::drop_foreign_offer( $transient );
		}

		if ( ! version_compare( $remote['version'], AI_SITE_CONNECTOR_VERSION, '>' ) ) {
			// No update — but make sure stale entries don't linger.
			if ( isset( $transient->response[ AI_SITE_CONNECTOR_BASENAME ] ) ) {
				unset( $transient->response[ AI_SITE_CONNECTOR_BASENAME ] );
			}
			return $transient;
		}

		$plugin_info = (object) array(
			'id'             => 'github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO,
			'slug'           => self::PLUGIN_SLUG,
			'plugin'         => AI_SITE_CONNECTOR_BASENAME,
			'new_version'    => $remote['version'],
			'url'            => 'https://github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO,
			'package'        => $remote['zip_url'],
			'icons'          => self::asset_icons(),
			'banners'        => self::asset_banners(),
			'banners_rtl'    => array(),
			// Requirements of the release being offered, not of the installed
			// copy: WordPress uses these to refuse incompatible updates.
			'requires'       => isset( $remote['requires'] ) ? $remote['requires'] : '',
			'tested'         => isset( $remote['tested'] ) ? $remote['tested'] : '',
			'requires_php'   => isset( $remote['requires_php'] ) ? $remote['requires_php'] : '',
			'compatibility'  => new stdClass(),
		);

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		$transient->response[ AI_SITE_CONNECTOR_BASENAME ] = $plugin_info;

		return $transient;
	}

	/**
	 * Whether inject_update() may call GitHub synchronously (OPS-19): yes in
	 * WP-Cron, WP-CLI, AJAX (wp.updates), outside wp-admin and on an explicit
	 * Dashboard → Updates "Check again"; not while an ordinary wp-admin page
	 * renders, where up to two GitHub requests would delay the page.
	 *
	 * @return bool
	 */
	private static function may_call_github_now() {
		if ( wp_doing_cron() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! is_admin() ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch; core's own force-check link.
		return isset( $_GET['force-check'] );
	}

	/**
	 * Remove an update offer for this plugin that does not point at this
	 * repository's releases (OPS-02). WordPress 5.8+ honours the "Update URI"
	 * header and never asks WordPress.org about the slug; on 5.6/5.7 a
	 * WordPress.org plugin with the same slug could otherwise be offered
	 * whenever the GitHub check fails.
	 *
	 * @param object $transient update_plugins transient.
	 * @return object
	 */
	private static function drop_foreign_offer( $transient ) {
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) || ! isset( $transient->response[ AI_SITE_CONNECTOR_BASENAME ] ) ) {
			return $transient;
		}
		$offer   = $transient->response[ AI_SITE_CONNECTOR_BASENAME ];
		$package = is_object( $offer ) && isset( $offer->package ) ? (string) $offer->package : '';
		if ( ! self::is_release_download_url( $package ) ) {
			unset( $transient->response[ AI_SITE_CONNECTOR_BASENAME ] );
		}
		return $transient;
	}

	/**
	 * Provide plugin info for the "View details" modal.
	 *
	 * @param false|object|array $result Default value (false).
	 * @param string             $action API action.
	 * @param object             $args   API args.
	 * @return false|object|array
	 */
	public static function plugins_api_filter( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}
		if ( ! isset( $args->slug ) || self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$remote = self::get_remote_release();
		if ( ! $remote ) {
			return $result;
		}

		return self::build_plugin_info( $remote );
	}

	/**
	 * Inline upgrade notice on the Plugins screen, under our row.
	 *
	 * @param array  $plugin_data Plugin header data.
	 * @param object $response    Update info object.
	 */
	public static function update_message( $plugin_data, $response ) {
		unset( $plugin_data );
		$remote = self::get_remote_release();
		if ( ! $remote || empty( $remote['body'] ) ) {
			return;
		}
		echo '<br /><strong>' . esc_html__( 'Release notes:', 'ai-site-connector' ) . '</strong> ' . esc_html( self::release_teaser( $remote['body'] ) );
		unset( $response );
	}

	/**
	 * The first 280 characters of the release notes as plain text. Counts
	 * characters, not bytes, so a multibyte character is never split
	 * (QA-25).
	 *
	 * @param string $body Release notes (Markdown/HTML).
	 * @return string
	 */
	private static function release_teaser( $body ) {
		$body = wp_strip_all_tags( (string) $body );
		$body = trim( (string) preg_replace( '/\s+/u', ' ', $body ) );
		if ( mb_strlen( $body, 'UTF-8' ) > 280 ) {
			$body = mb_substr( $body, 0, 280, 'UTF-8' ) . '…';
		}
		return $body;
	}

	/**
	 * Defensive folder-rename hook. The release ZIP extracts to `ai-site-connector/`
	 * already; this only matters if a package ever extracts to another folder
	 * name. (GitHub's auto-zipball is never installed: see parse_release().)
	 *
	 * @param string      $source        Source dir.
	 * @param string      $remote_source Parent dir.
	 * @param WP_Upgrader $upgrader      Upgrader instance.
	 * @param array       $hook_extra    Extra context.
	 * @return string|WP_Error
	 */
	public static function source_selection( $source, $remote_source, $upgrader, $hook_extra ) {
		unset( $upgrader );
		if ( ! is_array( $hook_extra ) || empty( $hook_extra['plugin'] ) ) {
			return $source;
		}
		if ( AI_SITE_CONNECTOR_BASENAME !== $hook_extra['plugin'] ) {
			return $source;
		}

		$desired_basename = self::PLUGIN_SLUG;
		$actual_basename  = basename( untrailingslashit( $source ) );

		if ( $desired_basename === $actual_basename ) {
			return $source;
		}

		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$new_source = trailingslashit( $remote_source ) . $desired_basename;
		if ( $wp_filesystem->exists( $new_source ) ) {
			$wp_filesystem->delete( $new_source, true );
		}
		if ( ! $wp_filesystem->move( $source, $new_source, true ) ) {
			return new WP_Error( 'ai_site_connector_rename_failed', __( 'Could not rename plugin folder to ai-site-connector after download.', 'ai-site-connector' ) );
		}
		return trailingslashit( $new_source );
	}

	/**
	 * User-Agent for every request this plugin sends to GitHub. Names the
	 * plugin and version only: WordPress's default User-Agent appends the
	 * site URL, which would tell a third party which site is asking.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION;
	}

	/**
	 * Replace WordPress's default User-Agent (which contains home_url()) on
	 * requests to this plugin's GitHub repository, including the package
	 * download WP_Upgrader makes through download_url().
	 *
	 * @param array  $args HTTP request args.
	 * @param string $url  Request URL.
	 * @return array
	 */
	public static function http_request_args( $args, $url ) {
		$repo = self::GITHUB_OWNER . '/' . self::GITHUB_REPO . '/';
		foreach ( array( 'https://github.com/' . $repo, self::API_BASE, 'https://raw.githubusercontent.com/' . $repo ) as $prefix ) {
			if ( 0 === strpos( (string) $url, $prefix ) ) {
				$args['user-agent'] = self::user_agent();
				break;
			}
		}
		return $args;
	}

	/**
	 * Verify this plugin's update package against the release's published
	 * SHA-256 before WP_Upgrader unpacks it. Hooked to upgrader_pre_download,
	 * so it covers Dashboard → Updates, the Plugins screen, WP-CLI and the
	 * in-plugin "Update now" button.
	 *
	 * A package is ours when it equals the cached release's zip_url, or when
	 * it is any download from this repository's releases (so an expired
	 * release cache cannot skip the check). Fails closed: no checksum, an
	 * unreadable checksum or a mismatch all stop the update.
	 *
	 * @param false|string|WP_Error $reply    Short-circuit value from earlier filters.
	 * @param string                $package  Package URL or local path.
	 * @param WP_Upgrader|null      $upgrader Upgrader instance.
	 * @param array                 $hook_extra Extra context (WP 5.5+).
	 * @return false|string|WP_Error Path of the verified file, the unchanged
	 *                               $reply for other packages, or WP_Error.
	 */
	public static function verify_package( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		unset( $upgrader, $hook_extra );
		if ( false !== $reply || ! is_string( $package ) || '' === $package ) {
			return $reply;
		}

		$remote     = self::cached_release();
		$is_release = self::is_release_download_url( $package ) && ! preg_match( '/\.sha256$/', $package );
		if ( $remote && ! empty( $remote['zip_url'] ) && $package === $remote['zip_url'] ) {
			$source = array_intersect_key( $remote, array_flip( array( 'sha256', 'sha256_url' ) ) );
		} elseif ( $is_release ) {
			$source = array();
		} else {
			return $reply;
		}
		// The workflow always publishes <zip>.sha256 beside the ZIP; this also
		// covers a release cached before sha256_url was recorded.
		if ( empty( $source['sha256'] ) && empty( $source['sha256_url'] ) && $is_release ) {
			$source['sha256_url'] = $package . self::CHECKSUM_SUFFIX;
		}

		$expected = self::expected_sha256( $source, $package );
		if ( is_wp_error( $expected ) ) {
			return self::checksum_failed( $expected );
		}

		$is_local = ! preg_match( '!^(?:https?|ftp)://!i', $package ) && file_exists( $package );
		if ( $is_local ) {
			$file = $package;
		} else {
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$file = download_url( $package, 300 );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
		}

		$actual = hash_file( 'sha256', $file );
		if ( ! is_string( $actual ) || ! hash_equals( $expected, strtolower( $actual ) ) ) {
			if ( ! $is_local ) {
				wp_delete_file( $file );
			}
			return self::checksum_failed(
				new WP_Error(
					'ai_site_connector_checksum_mismatch',
					__( 'The downloaded AI Site Connector package does not match the SHA-256 checksum published with the release. The update was stopped and nothing was installed.', 'ai-site-connector' )
				)
			);
		}

		$signed = self::verify_release_signature( $file, $package, $remote && ! empty( $remote['zip_url'] ) && $package === $remote['zip_url'] ? $remote : array(), self::signing_keys() );
		if ( is_wp_error( $signed ) ) {
			if ( ! $is_local ) {
				wp_delete_file( $file );
			}
			return self::checksum_failed( $signed );
		}

		AI_Site_Connector_Audit_Log::record(
			'update_checksum_verified',
			array(
				'message' => sprintf(
					'Update package matches the published SHA-256 (%s).',
					$expected
				),
			)
		);
		return $file;
	}

	/**
	 * Resolve the expected SHA-256 for a package: a hex digest already known
	 * to the cached release (tests, local packages), else the published
	 * `<zip>.sha256` file in sha256sum format.
	 *
	 * @param array  $source  { sha256?, sha256_url? }.
	 * @param string $package Package URL or path (its basename must match the checksum file's name).
	 * @return string|WP_Error Lower-case hex digest.
	 */
	private static function expected_sha256( array $source, $package ) {
		if ( ! empty( $source['sha256'] ) ) {
			$hex = strtolower( (string) $source['sha256'] );
			return preg_match( '/^[a-f0-9]{64}$/', $hex )
				? $hex
				: new WP_Error( 'ai_site_connector_checksum_invalid', __( 'The release checksum is not a SHA-256 digest.', 'ai-site-connector' ) );
		}
		if ( empty( $source['sha256_url'] ) || ! self::is_release_download_url( $source['sha256_url'] ) ) {
			return new WP_Error( 'ai_site_connector_checksum_missing', __( 'The release has no published SHA-256 checksum, so the update package cannot be verified.', 'ai-site-connector' ) );
		}

		$response = wp_remote_get(
			$source['sha256_url'],
			array(
				'timeout'             => 10,
				'sslverify'           => true,
				'user-agent'          => self::user_agent(),
				'limit_response_size' => 4096,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'ai_site_connector_checksum_unavailable', __( 'Could not download the release SHA-256 checksum from GitHub, so the update package cannot be verified. Try again later.', 'ai-site-connector' ) );
		}
		return self::parse_sha256_file( (string) wp_remote_retrieve_body( $response ), $package );
	}

	/**
	 * Pinned release signing keys (OPS-01).
	 *
	 * @return string[]
	 */
	public static function signing_keys() {
		return self::SIGNING_KEYS;
	}

	/**
	 * Check the package's Ed25519 signature against the pinned keys (OPS-01).
	 * Nothing to check while no key is pinned. Fails closed otherwise: a
	 * missing, unreadable or non-matching signature stops the update.
	 *
	 * @param string   $file    Downloaded package path.
	 * @param string   $package Package URL or path.
	 * @param array    $remote  Cached release for this package ({ signature?, sig_url? }), or empty.
	 * @param string[] $keys    Hex Ed25519 public keys.
	 * @return true|WP_Error
	 */
	public static function verify_release_signature( $file, $package, array $remote, array $keys ) {
		if ( empty( $keys ) ) {
			return true;
		}
		if ( ! empty( $remote['signature'] ) ) {
			$signature = (string) $remote['signature'];
		} else {
			$sig_url = ! empty( $remote['sig_url'] ) ? (string) $remote['sig_url'] : ( self::is_release_download_url( $package . self::SIGNATURE_SUFFIX ) ? $package . self::SIGNATURE_SUFFIX : '' );
			if ( '' === $sig_url || ! self::is_release_download_url( $sig_url ) ) {
				return new WP_Error( 'ai_site_connector_signature_missing', __( 'The release has no signature, so the update package cannot be verified.', 'ai-site-connector' ) );
			}
			$response = wp_remote_get(
				$sig_url,
				array(
					'timeout'             => 10,
					'sslverify'           => true,
					'user-agent'          => self::user_agent(),
					'limit_response_size' => 4096,
				)
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return new WP_Error( 'ai_site_connector_signature_missing', __( 'Could not download the release signature from GitHub, so the update package cannot be verified. Try again later.', 'ai-site-connector' ) );
			}
			$signature = (string) wp_remote_retrieve_body( $response );
		}

		$sig_hex = strtolower( trim( $signature ) );
		$raw_sig = preg_match( '/^[a-f0-9]{128}$/', $sig_hex ) ? hex2bin( $sig_hex ) : false;
		if ( false === $raw_sig ) {
			return new WP_Error( 'ai_site_connector_signature_invalid', __( 'The release signature is not an Ed25519 signature.', 'ai-site-connector' ) );
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) && file_exists( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
			require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return new WP_Error( 'ai_site_connector_signature_unsupported', __( 'This server cannot check Ed25519 signatures, so the update package cannot be verified.', 'ai-site-connector' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local package file; at most a few hundred KB.
		$bytes = file_get_contents( $file );
		if ( false === $bytes ) {
			return new WP_Error( 'ai_site_connector_signature_invalid', __( 'The update package could not be read for signature verification.', 'ai-site-connector' ) );
		}
		foreach ( $keys as $key ) {
			$key_hex = strtolower( trim( (string) $key ) );
			$raw_key = preg_match( '/^[a-f0-9]{64}$/', $key_hex ) ? hex2bin( $key_hex ) : false;
			if ( false === $raw_key ) {
				continue;
			}
			try {
				if ( sodium_crypto_sign_verify_detached( $raw_sig, $bytes, $raw_key ) ) {
					return true;
				}
			} catch ( Exception $e ) {
				continue;
			}
		}
		return new WP_Error( 'ai_site_connector_signature_mismatch', __( 'The update package is not signed by a trusted AI Site Connector release key. The update was stopped and nothing was installed.', 'ai-site-connector' ) );
	}

	/**
	 * Parse a sha256sum line ("<hex>  <file>" or "<hex> *<file>").
	 *
	 * @param string $body    Checksum file contents.
	 * @param string $package Package URL or path; when the line names a file it must be this one.
	 * @return string|WP_Error Lower-case hex digest.
	 */
	private static function parse_sha256_file( $body, $package ) {
		if ( ! preg_match( '/^\s*([A-Fa-f0-9]{64})(?:[ \t]+\*?([^\r\n]+))?\s*$/', $body, $m ) ) {
			return new WP_Error( 'ai_site_connector_checksum_invalid', __( 'The release checksum file is not in sha256sum format.', 'ai-site-connector' ) );
		}
		if ( isset( $m[2] ) && '' !== trim( $m[2] ) ) {
			$path = wp_parse_url( $package, PHP_URL_PATH );
			if ( basename( trim( $m[2] ) ) !== basename( is_string( $path ) ? $path : $package ) ) {
				return new WP_Error( 'ai_site_connector_checksum_invalid', __( 'The release checksum file names a different package.', 'ai-site-connector' ) );
			}
		}
		return strtolower( $m[1] );
	}

	/**
	 * Audit-log a refused package and hand the error back to WP_Upgrader.
	 *
	 * @param WP_Error $error Why the package was refused.
	 * @return WP_Error
	 */
	private static function checksum_failed( WP_Error $error ) {
		// The error message is translated for the admin; the audit row keeps
		// the stable error code so it stays English (R15-02).
		AI_Site_Connector_Audit_Log::record(
			'update_checksum_failed',
			array(
				'message' => sprintf(
					'Update package refused (%s). The update was stopped and nothing was installed.',
					$error->get_error_code()
				),
			)
		);
		return $error;
	}

	/* ---------------------------------------------------------------------
	 * admin-post handlers.
	 * ------------------------------------------------------------------ */

	public static function handle_check_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions to check for plugin updates.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_check_updates' );

		delete_site_transient( self::TRANSIENT_KEY );
		delete_site_transient( 'update_plugins' );

		$remote = self::get_remote_release();
		$err    = self::cached_error();

		if ( $remote ) {
			$is_newer = version_compare( $remote['version'], AI_SITE_CONNECTOR_VERSION, '>' );
			AI_Site_Connector_Audit_Log::record(
				'update_check_success',
				array(
					'message' => sprintf(
						'Update check OK. Remote: %1$s, local: %2$s, channel: %3$s.',
						$remote['version'],
						AI_SITE_CONNECTOR_VERSION,
						self::include_prerelease() ? 'prerelease' : 'stable'
					),
				)
			);
			self::flash(
				$is_newer
					? sprintf(
						/* translators: %s: new version. */
						__( 'Update available: %s. Click "Update now" to install.', 'ai-site-connector' ),
						$remote['version']
					)
					: sprintf(
						/* translators: %s: current version. */
						__( 'You are running the latest version (%s).', 'ai-site-connector' ),
						AI_SITE_CONNECTOR_VERSION
					),
				'success'
			);
		} else {
			if ( $err ) {
				AI_Site_Connector_Audit_Log::record(
					'update_check_failed',
					array(
						'message' => sprintf(
							'Update check failed. Code: %s.',
							$err['error']
						),
					)
				);
			}
			self::flash_failed_lookup( $err );
		}

		self::redirect_back();
	}

	/**
	 * Notice for a release lookup that returned nothing.
	 *
	 * @param array|null $err cached_error() result.
	 */
	private static function flash_failed_lookup( $err ) {
		if ( ! $err ) {
			self::flash( __( 'Update check completed but no release info was returned.', 'ai-site-connector' ), 'error' );
			return;
		}
		$about = self::describe_error( $err );
		$text  = trim( $about['message'] . ' ' . $about['retry'] );
		self::flash(
			$about['neutral']
				? $text
				/* translators: %s: why the check failed and when it is retried. */
				: sprintf( __( 'The update check failed. %s', 'ai-site-connector' ), $text ),
			$about['neutral'] ? 'info' : 'error'
		);
	}

	/**
	 * Put this plugin's offer from the cached release into the update_plugins
	 * transient, keeping every other plugin's entry (OPS-20). With no
	 * transient yet, last_checked stays 0 so WordPress still runs its own
	 * full check later.
	 *
	 * @return void
	 */
	private static function prime_update_transient() {
		$transient = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) ) {
			$transient               = new stdClass();
			$transient->last_checked = 0;
			$transient->response     = array();
			$transient->translations = array();
			$transient->no_update    = array();
			$transient->checked      = array();
		}
		// set_site_transient() runs inject_update() again through
		// pre_set_site_transient_update_plugins; that pass is idempotent.
		set_site_transient( 'update_plugins', self::inject_update( $transient ) );
	}

	public static function handle_run_update() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions to update plugins.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_run_update' );

		// R61UX-02: a second click must not start another swap of the folder.
		if ( class_exists( 'AI_Site_Connector_Backup_Manager' ) && ! AI_Site_Connector_Backup_Manager::acquire_lock() ) {
			self::flash( AI_Site_Connector_Backup_Manager::busy_message(), 'info' );
			self::redirect_back();
		}

		$remote = self::get_remote_release();
		if ( ! $remote ) {
			// R61UX-01: a failed lookup says nothing about the installed version.
			$err = self::cached_error();
			AI_Site_Connector_Audit_Log::record(
				'update_failed',
				array(
					'message' => sprintf(
						'Self-update not started: the release lookup failed. Code: %s.',
						$err ? $err['error'] : 'unknown'
					),
				)
			);
			self::flash_failed_lookup( $err );
			self::redirect_back();
		}
		if ( ! version_compare( $remote['version'], AI_SITE_CONNECTOR_VERSION, '>' ) ) {
			self::flash( __( 'Nothing to update — you are already on the latest version.', 'ai-site-connector' ), 'success' );
			self::redirect_back();
		}

		$incompatible = self::incompatibility( $remote );
		if ( null !== $incompatible ) {
			AI_Site_Connector_Audit_Log::record( 'update_failed', array( 'message' => $incompatible['log'] ) );
			self::flash( $incompatible['message'], 'error' );
			self::redirect_back();
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		// Plugin_Upgrader reads the package URL from the update_plugins
		// transient. Add this plugin's offer to it directly rather than
		// running a full core update check, which would re-check every installed
		// plugin against wordpress.org inside this request (OPS-20).
		self::prime_update_transient();

		$from_version = AI_SITE_CONNECTOR_VERSION;
		$to_version   = $remote['version'];
		$source       = ! empty( $remote['asset_name'] ) ? $remote['asset_name'] : 'release_asset';

		// Remember whether the plugin was active before the upgrade.
		// Plugin_Upgrader::upgrade() deactivates via upgrader_pre_install but
		// never re-activates — fixing that gap is the whole point of this
		// handler (see issue #44). If the plugin wasn't active to begin with,
		// we leave it deactivated.
		// Record the scope too: network activation must survive the update (#130).
		$activation = AI_Site_Connector_Plugin::activation_state();
		$was_active = $activation['active'];

		// OPS-03: probe the site through a loopback before the update, so a
		// failure afterwards is known to be caused by the new code rather
		// than by a host that blocks loopback requests.
		$baseline = $was_active && self::health_check_enabled() ? self::loopback_health() : null;

		// R63QA-01: what has to be on disk again before a failed update may
		// switch the plugin back on.
		$plugin_dir = trailingslashit( WP_PLUGIN_DIR ) . self::PLUGIN_SLUG;
		$files      = $was_active && class_exists( 'AI_Site_Connector_Backup_Manager' ) ? AI_Site_Connector_Backup_Manager::file_hashes( $plugin_dir ) : array();

		AI_Site_Connector_Audit_Log::record(
			'update_started',
			array(
				'message' => sprintf(
					'Self-update started: %1$s → %2$s (source: %3$s).',
					$from_version,
					$to_version,
					$source
				),
			)
		);

		// R5UX-08: the Ajax skin collects the upgrader's errors (get_errors());
		// Automatic_Upgrader_Skin only keeps a flat message list. Neither prints.
		$skin     = class_exists( 'WP_Ajax_Upgrader_Skin' ) ? new WP_Ajax_Upgrader_Skin() : new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->upgrade( AI_SITE_CONNECTOR_BASENAME );

		if ( is_wp_error( $result ) ) {
			AI_Site_Connector_Audit_Log::record(
				'update_failed',
				array(
					'message' => sprintf(
						'Self-update to %1$s failed: %2$s',
						$to_version,
						$result->get_error_message()
					),
				)
			);
			self::flash(
				sprintf(
					/* translators: %s: error message. */
					__( 'Update failed: %s', 'ai-site-connector' ),
					$result->get_error_message()
				),
				'error'
			);
		} elseif ( true !== $result ) {
			$msg = self::incomplete_update_reason( $skin );
			AI_Site_Connector_Audit_Log::record(
				'update_failed',
				array(
					'message' => sprintf(
						'Self-update to %1$s did not complete: %2$s',
						$to_version,
						$msg
					),
				)
			);
			// R5UX-08: show the cause the skin gave, and where the audit trail is.
			self::flash(
				sprintf(
					/* translators: %s: reason the update stopped. */
					__( 'Update did not complete: %s', 'ai-site-connector' ),
					$msg
				),
				'error',
				array( 'audit_url' => self::update_audit_url() )
			);
		} else {
			AI_Site_Connector_Audit_Log::record(
				'update_completed',
				array(
					'message' => sprintf(
						'Self-update completed: %1$s → %2$s.',
						$from_version,
						$to_version
					),
				)
			);

			// Re-activate post-swap (fixes #44). Plugin_Upgrader::upgrade()
			// deactivates via upgrader_pre_install but never re-activates on
			// the single-plugin code path — only the bulk-upgrade path does.
			// If the plugin wasn't active before the upgrade we leave it as-is.
			$reactivation_failed = false;
			$reactivation_error  = null;
			$reactivation_notice = null;
			if ( $was_active && ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) ) {
				$reactivation        = self::reactivate( $activation );
				$reactivation_error  = $reactivation['error'];
				$reactivation_notice = $reactivation['notice'];
				$reactivation_failed = null !== $reactivation_error;
				self::record_reactivation( $reactivation, sprintf( 'self-update to %s', $to_version ) );
			}

			// OPS-03: the new code must load. A failed re-activation, or a
			// loopback that worked before the update and fails now, puts the
			// previous version back automatically.
			if ( null !== $baseline ) {
				$reason = self::health_failure( $baseline, $reactivation_error, $to_version );
				if ( '' !== $reason ) {
					self::auto_rollback( $from_version, $to_version, $reason, $activation );
				}
			}

			if ( $reactivation_notice ) {
				self::flash(
					sprintf(
						/* translators: 1: from version, 2: to version, 3: message WordPress returned. */
						__( 'Updated AI Site Connector from %1$s to %2$s. The plugin is active, but WordPress reported a problem while activating it: %3$s', 'ai-site-connector' ),
						$from_version,
						$to_version,
						$reactivation_notice->get_error_message()
					),
					'warning'
				);
			} else {
				self::flash(
					sprintf(
						/* translators: 1: from version, 2: to version. */
						__( 'Updated AI Site Connector from %1$s to %2$s.', 'ai-site-connector' ),
						$from_version,
						$to_version
					),
					$reactivation_failed ? 'error' : 'success'
				);
			}
			// Clear our own cached release so the card refreshes.
			delete_site_transient( self::TRANSIENT_KEY );

			// If re-activation failed, the plugin's admin page isn't
			// registered — redirecting there would 403. Bounce to the core
			// Plugins screen instead so the operator sees the activation
			// error inline and can recover.
			if ( $reactivation_failed ) {
				wp_safe_redirect( self::inactive_plugins_url( $activation ) );
				exit;
			}
		}

		// R63QA-01: the upgrader deactivates the plugin before it checks and
		// copies the new files, so a failure in those steps leaves it inactive.
		if ( true !== $result && $was_active && ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) ) {
			if ( ! self::reactivate_after_failure( $upgrader, $activation, $plugin_dir, $files, $to_version ) ) {
				wp_safe_redirect( self::inactive_plugins_url( $activation ) );
				exit;
			}
		}

		self::redirect_back();
	}

	/* ---------------------------------------------------------------------
	 * Post-update health check and automatic rollback (OPS-03).
	 * ------------------------------------------------------------------ */

	/**
	 * Whether "Update now" runs the post-update health check. On by default;
	 * define AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK as false to skip it, or use
	 * the ai_site_connector_update_health_check filter.
	 *
	 * @return bool
	 */
	public static function health_check_enabled() {
		$enabled = ! defined( 'AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK' ) || AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK;
		return (bool) apply_filters( 'ai_site_connector_update_health_check', $enabled );
	}

	/**
	 * admin-ajax handler for the loopback probe. Answers only a request that
	 * carries the one-time token loopback_health() stored, so it reveals
	 * nothing (not even the version) to anyone else.
	 */
	public static function handle_health() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authenticated by the one-time token; loopback requests carry no cookies.
		$token   = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$payload = self::health_payload( $token );
		if ( is_wp_error( $payload ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( $payload );
	}

	/**
	 * What the health probe reports for $token.
	 *
	 * @param mixed $token Token sent by the loopback request.
	 * @return array|WP_Error { version }
	 */
	public static function health_payload( $token ) {
		$expected = get_site_transient( self::HEALTH_TOKEN );
		if ( ! is_string( $expected ) || strlen( $expected ) < 32 || ! is_string( $token ) || ! hash_equals( $expected, $token ) ) {
			return new WP_Error( 'forbidden', 'forbidden' );
		}
		return array( 'version' => AI_SITE_CONNECTOR_VERSION );
	}

	/**
	 * Ask this site, through a loopback request, which plugin version loads.
	 * A fatal error on load comes back as a 500 or a non-JSON body.
	 *
	 * @return array{ok:bool, version:string, error:string}
	 */
	public static function loopback_health() {
		$token = wp_generate_password( 40, false );
		set_site_transient( self::HEALTH_TOKEN, $token, 5 * MINUTE_IN_SECONDS );
		$response = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 15,
				// Same rule WordPress uses for its own loopback requests.
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ),
				'body'      => array(
					'action' => self::HEALTH_ACTION,
					'token'  => $token,
				),
			)
		);
		delete_site_transient( self::HEALTH_TOKEN );
		return self::evaluate_health( $response );
	}

	/**
	 * Interpret a loopback health response.
	 *
	 * @param array|WP_Error $response wp_remote_post() result.
	 * @return array{ok:bool, version:string, error:string}
	 */
	public static function evaluate_health( $response ) {
		$out = array(
			'ok'      => false,
			'version' => '',
			'error'   => '',
		);
		if ( is_wp_error( $response ) ) {
			$out['error'] = 'loopback_failed: ' . $response->get_error_message();
			return $out;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) || empty( $data['success'] ) || ! isset( $data['data']['version'] ) || ! is_string( $data['data']['version'] ) ) {
			$out['error'] = 'http_' . $code;
			return $out;
		}
		$out['ok']      = true;
		$out['version'] = $data['data']['version'];
		return $out;
	}

	/**
	 * Why the updated plugin is unhealthy, or '' when it is healthy or the
	 * check cannot tell. A loopback that already failed before the update
	 * (blocked by the host) never triggers a rollback.
	 *
	 * @param array         $baseline           evaluate_health() result from before the update.
	 * @param string|null   $reactivation_error Re-activation error, null when it succeeded.
	 * @param string        $to_version         Version that was installed.
	 * @param callable|null $probe              Health probe (tests); defaults to loopback_health().
	 * @param int           $retry_delay        Seconds before the single retry.
	 * @return string
	 */
	public static function health_failure( array $baseline, $reactivation_error, $to_version, $probe = null, $retry_delay = 2 ) {
		if ( null !== $reactivation_error ) {
			return sprintf(
				/* translators: %s: error message. */
				__( 'the plugin could not be re-activated (%s)', 'ai-site-connector' ),
				$reactivation_error
			);
		}
		if ( empty( $baseline['ok'] ) ) {
			return '';
		}
		$probe = $probe ? $probe : array( __CLASS__, 'loopback_health' );
		$after = call_user_func( $probe );
		if ( empty( $after['ok'] ) ) {
			// One retry: a single slow or dropped request is not a fatal error.
			if ( $retry_delay > 0 ) {
				sleep( (int) $retry_delay );
			}
			$after = call_user_func( $probe );
		}
		if ( empty( $after['ok'] ) ) {
			return sprintf(
				/* translators: %s: error code. */
				__( 'the site did not answer the health check after the update (%s)', 'ai-site-connector' ),
				$after['error']
			);
		}
		if ( (string) $after['version'] !== (string) $to_version ) {
			return sprintf(
				/* translators: 1: version that answered, 2: expected version. */
				__( 'the site still runs v%1$s instead of v%2$s', 'ai-site-connector' ),
				$after['version'],
				$to_version
			);
		}
		return '';
	}

	/**
	 * Re-activate the plugin with its activation hook (crons, roles, options)
	 * and report whether it is active now. activate_plugin() returns
	 * unexpected_output after it activated the plugin, so an error alone is
	 * not a failure (R60QA-02).
	 *
	 * @param array $activation activation_state() from before the update.
	 * @return array{error:string|null, notice:WP_Error|null} error: why the
	 *         plugin is inactive, null when it is active. notice: what
	 *         WordPress reported although the plugin is active.
	 */
	private static function reactivate( array $activation ) {
		$result = AI_Site_Connector_Plugin::restore_activation( $activation, false );
		$result = is_wp_error( $result ) ? $result : null;
		if ( is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) ) {
			return array(
				'error'  => null,
				'notice' => $result,
			);
		}
		return array(
			'error'  => $result ? $result->get_error_message() : __( 'WordPress did not activate the plugin.', 'ai-site-connector' ),
			'notice' => null,
		);
	}

	/**
	 * Audit row for a reactivate() result.
	 *
	 * @param array  $reactivation reactivate() result.
	 * @param string $after        What the re-activation followed, in English.
	 */
	private static function record_reactivation( array $reactivation, $after ) {
		if ( null !== $reactivation['error'] ) {
			AI_Site_Connector_Audit_Log::record(
				'update_reactivation_failed',
				array( 'message' => sprintf( 'Re-activation after %1$s failed: %2$s', $after, $reactivation['error'] ) )
			);
			return;
		}
		$message = sprintf( 'Plugin re-activated after %s.', $after );
		if ( $reactivation['notice'] ) {
			$message .= sprintf( ' Reactivation reported: %s', $reactivation['notice']->get_error_code() );
		}
		AI_Site_Connector_Audit_Log::record( 'update_reactivated', array( 'message' => $message ) );
	}

	/**
	 * Switch the plugin back on after an upgrade that failed once the
	 * upgrader had deactivated it (R63QA-01), provided every file installed
	 * before the update is still there unchanged. Activating a half-copied
	 * folder could take the whole site down.
	 *
	 * @param object                $upgrader   Plugin_Upgrader that ran the update.
	 * @param array                 $activation activation_state() from before the update.
	 * @param string                $plugin_dir Installed plugin directory.
	 * @param array<string, string> $files      Backup_Manager::file_hashes() of it from before the update.
	 * @param string                $to_version Version that was not installed.
	 * @return bool Whether the plugin is active again.
	 */
	private static function reactivate_after_failure( $upgrader, array $activation, $plugin_dir, array $files, $to_version ) {
		// WordPress 6.3+ moves the old folder aside and only puts it back on
		// shutdown, after this request's redirect. Do it now; the shutdown
		// run then finds nothing left to restore.
		if ( method_exists( $upgrader, 'restore_temp_backup' ) ) {
			$upgrader->restore_temp_backup();
		}
		clearstatcache();
		// The plugin list may have been cached while the folder was away, and
		// activate_plugin() refuses a plugin that is not in it.
		wp_clean_plugins_cache( false );
		$intact = $files && ! array_diff_assoc( $files, AI_Site_Connector_Backup_Manager::file_hashes( $plugin_dir ) );
		if ( $intact ) {
			$reactivation = self::reactivate( $activation );
		} else {
			$reactivation = array(
				'error'  => 'the installed plugin files are missing or changed. See docs/RECOVERY.md for manual recovery.',
				'notice' => null,
			);
		}
		self::record_reactivation( $reactivation, sprintf( 'the failed self-update to %s', $to_version ) );
		return null === $reactivation['error'];
	}

	/**
	 * Put $from_version back after a failed health check, then send the
	 * operator to the Installed Plugins screen with the reason.
	 *
	 * @param string $from_version Version that was running before the update.
	 * @param string $to_version   Version that failed.
	 * @param string $reason       health_failure() text.
	 * @param array  $activation   activation_state() from before the update.
	 */
	private static function auto_rollback( $from_version, $to_version, $reason, array $activation ) {
		AI_Site_Connector_Audit_Log::record(
			'update_health_failed',
			array(
				'message' => sprintf(
					'Health check after the update to v%1$s failed: %2$s.',
					$to_version,
					$reason
				),
			)
		);
		$result = class_exists( 'AI_Site_Connector_Backup_Manager' )
			? AI_Site_Connector_Backup_Manager::rollback_to(
				$from_version,
				null,
				array(
					'installed'    => $to_version,
					'save_current' => false,
				)
			)
			: new WP_Error( 'rollback_unavailable', __( 'The backup manager is not installed.', 'ai-site-connector' ) );

		$inactive = null;
		if ( is_wp_error( $result ) ) {
			$message = sprintf(
				/* translators: 1: new version, 2: reason, 3: rollback error. */
				__( 'AI Site Connector v%1$s failed its health check (%2$s) and the automatic rollback did not complete: %3$s See docs/RECOVERY.md for manual recovery.', 'ai-site-connector' ),
				$to_version,
				$reason,
				$result->get_error_message()
			);
		} else {
			// A failed re-activation leaves the plugin inactive; the restored
			// version takes back the activation scope recorded before the update.
			if ( ! is_plugin_active( AI_SITE_CONNECTOR_BASENAME ) ) {
				$reactivation = self::reactivate( $activation );
				$inactive     = $reactivation['error'];
			}
			$message = self::record_auto_rollback( $from_version, $to_version, $reason, $inactive );
		}
		self::flash( $message, 'error' );
		delete_site_transient( self::TRANSIENT_KEY );
		// plugins_screen_notice() cannot run while the plugin is inactive, so
		// land on the list that offers Activate (R60QA-01), like
		// Backup_Manager::rollback_outcome().
		wp_safe_redirect(
			is_plugin_active( AI_SITE_CONNECTOR_BASENAME )
				? add_query_arg( 'asc_update_check', '1', self_admin_url( 'plugins.php' ) )
				: self::inactive_plugins_url( $activation )
		);
		exit;
	}

	/**
	 * Plugins list that offers Activate for the inactive plugin. Only the
	 * network admin can restore a network activation.
	 *
	 * @param array $activation activation_state() from before the update, or
	 *                          a rollback_to() result: both carry `network`.
	 * @return string
	 */
	public static function inactive_plugins_url( array $activation ) {
		$path = 'plugins.php?plugin_status=inactive&s=ai-site-connector';
		return empty( $activation['network'] ) ? admin_url( $path ) : network_admin_url( $path );
	}

	/**
	 * Audit row and notice for an automatic rollback whose files were
	 * restored. It only counts as restored when the plugin is active (R60QA-01).
	 *
	 * @param string      $from_version Restored version.
	 * @param string      $to_version   Version that failed.
	 * @param string      $reason       health_failure() text.
	 * @param string|null $inactive     Why the plugin is inactive, null when it is active.
	 * @return string Notice text.
	 */
	private static function record_auto_rollback( $from_version, $to_version, $reason, $inactive ) {
		if ( null !== $inactive ) {
			AI_Site_Connector_Audit_Log::record(
				'update_rollback_failed',
				array(
					'message' => sprintf(
						'Automatic rollback from v%1$s to v%2$s restored the files, but the plugin is inactive: %3$s',
						$to_version,
						$from_version,
						$inactive
					),
				)
			);
			return sprintf(
				/* translators: 1: new version, 2: reason, 3: restored version, 4: why the plugin is inactive. */
				__( 'AI Site Connector v%1$s failed its health check (%2$s). The files of v%3$s were restored, but the plugin could not be reactivated. Activate it on the Plugins screen. %4$s', 'ai-site-connector' ),
				$to_version,
				$reason,
				$from_version,
				$inactive
			);
		}
		AI_Site_Connector_Audit_Log::record(
			'update_auto_rollback',
			array(
				'message' => sprintf(
					'Rolled back automatically from v%1$s to v%2$s after a failed health check.',
					$to_version,
					$from_version
				),
			)
		);
		return sprintf(
			/* translators: 1: new version, 2: reason, 3: restored version. */
			__( 'AI Site Connector v%1$s failed its health check (%2$s), so v%3$s was restored automatically.', 'ai-site-connector' ),
			$to_version,
			$reason,
			$from_version
		);
	}

	/* ---------------------------------------------------------------------
	 * GitHub fetch + parse.
	 * ------------------------------------------------------------------ */

	/**
	 * Cached GitHub release fetch.
	 *
	 * @return array|false Parsed release on success, false on cached error or fresh failure.
	 */
	private static function get_remote_release() {
		if ( self::is_disabled() ) {
			return false;
		}

		$cached = get_site_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) ) {
			if ( ! empty( $cached['error'] ) ) {
				return false; // Recent failure — don't hammer.
			}
			// A cache written under other rollout settings is refetched. One
			// written before rollout settings existed (no policy key) is still
			// valid while none are configured.
			if ( ! empty( $cached['version'] ) && self::cache_matches_policy( $cached ) ) {
				return $cached;
			}
		}

		$release = self::fetch_from_github( self::include_prerelease() );
		if ( is_wp_error( $release ) ) {
			self::cache_error( $release, self::error_ttl( $release ) );
			return false;
		}

		$parsed = self::parse_release( $release );
		if ( ! is_wp_error( $parsed ) ) {
			$parsed['policy']              = self::policy_key();
			$parsed['installed_withdrawn'] = isset( $release['_installed_withdrawn'] ) ? $release['_installed_withdrawn'] : null;
		}
		if ( is_wp_error( $parsed ) ) {
			self::cache_error( $parsed, self::ERROR_TTL );
			return false;
		}

		// A newer release is offered with its own requirements, read from the
		// readme.txt at its tag; the installed readme describes the old code.
		if ( version_compare( $parsed['version'], AI_SITE_CONNECTOR_VERSION, '>' ) ) {
			$requirements = self::fetch_release_requirements( $parsed['tag'] );
			if ( is_wp_error( $requirements ) ) {
				self::cache_error( $requirements, self::ERROR_TTL );
				return false;
			}
			$parsed = array_merge( $parsed, $requirements );
		}

		set_site_transient( self::TRANSIENT_KEY, $parsed, self::TRANSIENT_TTL );
		return $parsed;
	}

	/**
	 * Read Requires at least / Tested up to / Requires PHP from the readme.txt
	 * of a release tag. Fails closed: without them WordPress would offer the
	 * update to sites the release no longer supports.
	 *
	 * @param string $tag Release tag (already validated by parse_release()).
	 * @return array|WP_Error { requires, tested, requires_php }
	 */
	private static function fetch_release_requirements( $tag ) {
		$response = wp_remote_get(
			self::RAW_BASE . rawurlencode( (string) $tag ) . '/readme.txt',
			array(
				'timeout'             => self::README_TIMEOUT,
				'sslverify'           => true,
				'user-agent'          => self::user_agent(),
				'limit_response_size' => 262144,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'readme_unavailable', 'readme_unavailable' );
		}
		$headers = self::parse_readme( (string) wp_remote_retrieve_body( $response ) )['headers'];
		if ( empty( $headers['stable_tag'] ) ) {
			return new WP_Error( 'readme_unavailable', 'readme_unavailable' );
		}
		$out = array();
		foreach ( array(
			'requires'     => 'requires_at_least',
			'tested'       => 'tested_up_to',
			'requires_php' => 'requires_php',
		) as $field => $key ) {
			$value         = isset( $headers[ $key ] ) ? trim( (string) $headers[ $key ] ) : '';
			$out[ $field ] = preg_match( '/^\d+(\.\d+){0,2}$/', $value ) ? $value : '';
		}
		return $out;
	}

	/**
	 * Why the cached release cannot run on this site, or null when it can.
	 *
	 * 'message' is translated for the admin notice; 'log' is the same text
	 * in English for the audit row and webhooks (R15-02).
	 *
	 * @param array $remote Cached release.
	 * @return array{message:string, log:string}|null
	 */
	private static function incompatibility( array $remote ) {
		if ( ! empty( $remote['requires_php'] ) && version_compare( PHP_VERSION, $remote['requires_php'], '<' ) ) {
			$args = array( $remote['version'], $remote['requires_php'], PHP_VERSION );
			return array(
				'message' => vsprintf(
					/* translators: 1: new version, 2: required PHP version, 3: running PHP version. */
					__( 'AI Site Connector %1$s requires PHP %2$s; this site runs PHP %3$s. The update was not installed.', 'ai-site-connector' ),
					$args
				),
				'log'     => vsprintf( 'AI Site Connector %1$s requires PHP %2$s; this site runs PHP %3$s. The update was not installed.', $args ),
			);
		}
		$wp_version = get_bloginfo( 'version' );
		if ( ! empty( $remote['requires'] ) && version_compare( $wp_version, $remote['requires'], '<' ) ) {
			$args = array( $remote['version'], $remote['requires'], $wp_version );
			return array(
				'message' => vsprintf(
					/* translators: 1: new version, 2: required WordPress version, 3: running WordPress version. */
					__( 'AI Site Connector %1$s requires WordPress %2$s; this site runs WordPress %3$s. The update was not installed.', 'ai-site-connector' ),
					$args
				),
				'log'     => vsprintf( 'AI Site Connector %1$s requires WordPress %2$s; this site runs WordPress %3$s. The update was not installed.', $args ),
			);
		}
		return null;
	}

	/**
	 * Fetch the release list and pick the release to offer.
	 *
	 * One request to /releases (newest 20) for both channels: the highest
	 * eligible version wins, not the first in API order (QA-22), and the same
	 * list tells whether the installed version was withdrawn (OPS-14).
	 *
	 * @param bool $include_prerelease Whether to consider pre-release tags.
	 * @return array|WP_Error The selected raw release on success; its
	 *                        `_installed_withdrawn` key holds the reason the
	 *                        installed version was withdrawn, or null.
	 */
	private static function fetch_from_github( $include_prerelease ) {
		$policy               = self::rollout_policy();
		$policy['prerelease'] = (bool) $include_prerelease;
		if ( '' !== $policy['pin'] && ! preg_match( '/^\d+(\.\d+){0,2}$/', $policy['pin'] ) ) {
			return new WP_Error( 'invalid_update_pin', 'invalid_update_pin' );
		}

		$args = array(
			'timeout'             => self::API_TIMEOUT,
			'sslverify'           => true,
			'user-agent'          => self::user_agent(),
			'limit_response_size' => 2097152,
			'headers'             => array(
				'Accept' => 'application/vnd.github+json',
			),
		);

		$response = wp_remote_get( self::RELEASES_URL, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'http_error', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$wait = self::rate_limit_wait( $code, $response, time() );
		if ( null !== $wait ) {
			AI_Site_Connector_Audit_Log::record(
				'update_check_rate_limited',
				array(
					'message' => 'GitHub API rate limit reached during update check.',
				)
			);
			return new WP_Error( 'rate_limited', 'rate_limited', array( 'retry_after' => $wait ) );
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'http_' . $code, 'github_status_' . $code );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'json_decode', 'invalid_json' );
		}

		return self::select_release( $data, $policy, time() );
	}

	/**
	 * Whether a GitHub API response is a rate limit, and how long GitHub
	 * asks us to wait (QA-24). Covers the primary limit (403/429 with
	 * x-ratelimit-remaining: 0) and secondary limits (429, or 403 with
	 * Retry-After or a "rate limit" message), which carry no remaining=0.
	 *
	 * @param int   $code     HTTP status.
	 * @param array $response wp_remote_get() response.
	 * @param int   $now      Current Unix time.
	 * @return int|null Seconds to wait (0 when GitHub gave no hint), or null when not rate limited.
	 */
	private static function rate_limit_wait( $code, $response, $now ) {
		if ( 403 !== $code && 429 !== $code ) {
			return null;
		}
		$retry_after = trim( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
		$remaining   = (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
		$reset       = trim( (string) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' ) );
		$limited     = 429 === $code || '' !== $retry_after || '0' === $remaining
			|| false !== stripos( (string) wp_remote_retrieve_body( $response ), 'rate limit' );
		if ( ! $limited ) {
			return null;
		}
		if ( ctype_digit( $retry_after ) ) {
			return (int) $retry_after;
		}
		if ( '' !== $retry_after ) {
			$at = strtotime( $retry_after ); // HTTP-date form.
			if ( false !== $at ) {
				return max( 0, $at - $now );
			}
		}
		if ( '0' === $remaining && ctype_digit( $reset ) ) {
			return max( 0, (int) $reset - $now );
		}
		return 0;
	}

	/**
	 * How long to cache a failed check. A rate limit is cached until GitHub
	 * says requests are allowed again, never shorter than ERROR_TTL and
	 * never longer than TRANSIENT_TTL (QA-24).
	 *
	 * @param WP_Error $error Failed check.
	 * @return int Seconds.
	 */
	private static function error_ttl( WP_Error $error ) {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['retry_after'] ) ) {
			return (int) min( self::TRANSIENT_TTL, max( self::ERROR_TTL, (int) $data['retry_after'] ) );
		}
		return self::ERROR_TTL;
	}

	/**
	 * Cache a failed check (R19UX-03): the code, the transport error text
	 * of an http_error (a timeout reads differently from a DNS failure) and
	 * when the cached failure expires, so describe_error() can explain it.
	 *
	 * @param WP_Error $error Failed check.
	 * @param int      $ttl   Seconds to cache it.
	 */
	private static function cache_error( WP_Error $error, $ttl ) {
		$now    = time();
		$detail = '';
		if ( 'http_error' === $error->get_error_code() ) {
			$detail = mb_substr( sanitize_text_field( (string) $error->get_error_message() ), 0, 200, 'UTF-8' );
		}
		set_site_transient(
			self::TRANSIENT_KEY,
			array(
				'error'     => $error->get_error_code(),
				'detail'    => $detail,
				'cached_at' => $now,
				'retry_at'  => $now + (int) $ttl,
			),
			(int) $ttl
		);
	}

	/**
	 * Explain a cached failed check to an admin (R19UX-03). Translated at
	 * display time, so the text follows the viewer's locale rather than the
	 * one the background check ran under.
	 *
	 * @param array      $error  cached_error() shape: error, detail?, retry_at?.
	 * @param array|null $policy rollout_policy() shape; null reads wp-config.php.
	 * @return array{code:string, message:string, retry:string, neutral:bool}
	 *         Plain text; `neutral` is true when nothing is broken (every
	 *         release is held back by the rollout settings).
	 */
	public static function describe_error( array $error, $policy = null ) {
		$code    = isset( $error['error'] ) ? (string) $error['error'] : '';
		$detail  = isset( $error['detail'] ) ? (string) $error['detail'] : '';
		$neutral = false;
		$status  = array();

		if ( 'invalid_update_pin' === $code ) {
			$message = __( 'AI_SITE_CONNECTOR_UPDATE_PIN in wp-config.php is not a version number, so no release is offered. Use a form such as 0.30 or 0.30.1, or remove the constant.', 'ai-site-connector' );
		} elseif ( 'no_valid_release' === $code ) {
			$neutral  = true;
			$policy   = is_array( $policy ) ? $policy : self::rollout_policy();
			$settings = array();
			if ( isset( $policy['pin'] ) && '' !== (string) $policy['pin'] ) {
				$settings[] = 'AI_SITE_CONNECTOR_UPDATE_PIN';
			}
			if ( ! empty( $policy['min_age_hours'] ) ) {
				$settings[] = 'AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS';
			}
			$message = $settings
				/* translators: %s: wp-config.php constant name(s). */
				? sprintf( __( 'No release matches the rollout settings in wp-config.php (%s) yet. This is not an error.', 'ai-site-connector' ), implode( ', ', $settings ) )
				: __( 'GitHub lists no release this site can install yet. This is not an error.', 'ai-site-connector' );
		} elseif ( 'rate_limited' === $code ) {
			$message = __( 'The GitHub API rate limit for this server was reached.', 'ai-site-connector' );
		} elseif ( 'http_error' === $code ) {
			$message = '' !== $detail
				/* translators: %s: transport error from WordPress, e.g. a cURL timeout. */
				? sprintf( __( 'Could not connect to GitHub: %s', 'ai-site-connector' ), $detail )
				: __( 'Could not connect to GitHub.', 'ai-site-connector' );
		} elseif ( preg_match( '/^http_(\d{3})$/', $code, $status ) ) {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'GitHub answered with HTTP status %d.', 'ai-site-connector' ), (int) $status[1] );
		} elseif ( 'json_decode' === $code ) {
			$message = __( 'GitHub sent a response that could not be read.', 'ai-site-connector' );
		} elseif ( 'readme_unavailable' === $code ) {
			$message = __( 'Could not read the requirements of the new release from GitHub.', 'ai-site-connector' );
		} elseif ( in_array( $code, array( 'invalid_release', 'no_release_zip', 'invalid_asset_url', 'no_release_checksum', 'no_release_signature' ), true ) ) {
			/* translators: %s: error code. */
			$message = sprintf( __( 'The newest release on GitHub is incomplete, so it is not offered (%s).', 'ai-site-connector' ), $code );
		} else {
			/* translators: %s: error code. */
			$message = sprintf( __( 'The update check failed (%s).', 'ai-site-connector' ), $code );
		}

		$retry    = '';
		$retry_at = isset( $error['retry_at'] ) ? (int) $error['retry_at'] : 0;
		if ( $retry_at > time() ) {
			$retry = sprintf(
				/* translators: %s: human time span, e.g. "25 mins". */
				__( 'Automatic checks resume in about %s.', 'ai-site-connector' ),
				human_time_diff( time(), $retry_at )
			);
		}

		return array(
			'code'    => $code,
			'message' => $message,
			'retry'   => $retry,
			'neutral' => $neutral,
		);
	}

	/**
	 * Pick the release to offer from a GitHub release list.
	 *
	 * Skips drafts, invalid tags, pre-releases (unless opted in), withdrawn
	 * releases, versions outside the pin and releases younger than the soak
	 * window, then takes the highest remaining version.
	 *
	 * @param array $list   Decoded /releases response.
	 * @param array $policy rollout_policy() shape.
	 * @param int   $now    Current Unix time.
	 * @return array|WP_Error Raw release plus `_installed_withdrawn`.
	 */
	private static function select_release( array $list, array $policy, $now ) {
		$best      = null;
		$withdrawn = null;
		foreach ( $list as $release ) {
			if ( ! is_array( $release ) || empty( $release['tag_name'] ) || ! is_string( $release['tag_name'] ) || ! empty( $release['draft'] ) ) {
				continue;
			}
			$version = ltrim( $release['tag_name'], 'vV' );
			if ( ! self::is_valid_version( $version ) ) {
				continue;
			}
			$reason = self::withdrawn_reason( $release );
			if ( null !== $reason ) {
				if ( AI_SITE_CONNECTOR_VERSION === $version ) {
					$withdrawn = $reason;
				}
				continue;
			}
			if ( ! empty( $release['prerelease'] ) && empty( $policy['prerelease'] ) ) {
				continue;
			}
			if ( ! self::matches_pin( $version, (string) $policy['pin'] ) ) {
				continue;
			}
			if ( ! empty( $policy['min_age_hours'] ) ) {
				$published = isset( $release['published_at'] ) ? strtotime( (string) $release['published_at'] ) : false;
				if ( ! $published || $now - $published < (int) $policy['min_age_hours'] * HOUR_IN_SECONDS ) {
					continue;
				}
			}
			if ( null === $best || version_compare( $version, ltrim( $best['tag_name'], 'vV' ), '>' ) ) {
				$best = $release;
			}
		}
		if ( null === $best ) {
			return new WP_Error( 'no_valid_release', 'no_valid_release' );
		}
		$best['_installed_withdrawn'] = $withdrawn;
		return $best;
	}

	/**
	 * The reason given in a release's "ai-site-connector: withdrawn" line,
	 * or null when the release is not withdrawn.
	 *
	 * @param array $release Raw GitHub release.
	 * @return string|null
	 */
	private static function withdrawn_reason( array $release ) {
		$body = isset( $release['body'] ) ? (string) $release['body'] : '';
		if ( ! preg_match( self::WITHDRAWN_MARKER, $body, $m ) ) {
			return null;
		}
		$reason = trim( str_replace( '-->', '', $m[1] ) );
		return mb_substr( sanitize_text_field( $reason ), 0, 200, 'UTF-8' );
	}

	/**
	 * Whether $version is inside the pinned line ("" pins nothing).
	 *
	 * @param string $version Release version.
	 * @param string $pin     Pin: X, X.Y or X.Y.Z.
	 * @return bool
	 */
	private static function matches_pin( $version, $pin ) {
		if ( '' === $pin ) {
			return true;
		}
		return $version === $pin || 0 === strpos( $version, $pin . '.' ) || 0 === strpos( $version, $pin . '-' );
	}

	/**
	 * Whether a cached release was chosen under the current rollout settings.
	 *
	 * @param array $cached Cached release.
	 * @return bool
	 */
	private static function cache_matches_policy( array $cached ) {
		if ( isset( $cached['policy'] ) ) {
			return self::policy_key() === $cached['policy'];
		}
		$policy = self::rollout_policy();
		return '' === $policy['pin'] && 0 === $policy['min_age_hours'];
	}

	/**
	 * Fingerprint of the rollout settings a cached release was chosen under.
	 *
	 * @return string
	 */
	private static function policy_key() {
		return md5( (string) wp_json_encode( self::rollout_policy() ) . '|' . AI_SITE_CONNECTOR_VERSION );
	}

	/**
	 * Validate & normalize a release into the cached shape.
	 *
	 * Only the built release ZIP attached by .github/workflows/release-zip.yml
	 * is installable. GitHub's auto-generated zipball is the raw repository
	 * (tests, bin, development docs), so a release whose ZIP upload failed is
	 * refused rather than falling back to it.
	 *
	 * @param array $release Raw GitHub release object.
	 * @return array|WP_Error { version, tag, zip_url, asset_name, sha256_url, body, published_at, is_prerelease, html_url }
	 */
	private static function parse_release( array $release ) {
		if ( empty( $release['tag_name'] ) || ! is_string( $release['tag_name'] ) ) {
			return new WP_Error( 'invalid_release', 'invalid_release' );
		}
		$version = ltrim( $release['tag_name'], 'vV' );
		if ( ! self::is_valid_version( $version ) ) {
			return new WP_Error( 'invalid_release', 'invalid_release' );
		}

		$asset_url  = '';
		$asset_name = '';
		if ( ! empty( $release['assets'] ) && is_array( $release['assets'] ) ) {
			foreach ( $release['assets'] as $asset ) {
				if ( ! is_array( $asset ) || empty( $asset['name'] ) || empty( $asset['browser_download_url'] ) ) {
					continue;
				}
				if ( preg_match( self::ASSET_PATTERN, (string) $asset['name'] ) ) {
					$asset_url  = (string) $asset['browser_download_url'];
					$asset_name = (string) $asset['name'];
					break;
				}
			}
		}

		if ( '' === $asset_url ) {
			return new WP_Error( 'no_release_zip', 'no_release_zip' );
		}
		if ( ! self::is_release_download_url( $asset_url ) ) {
			return new WP_Error( 'invalid_asset_url', 'invalid_asset_url' );
		}

		// The workflow publishes <zip>.sha256 next to the ZIP; the package is
		// verified against it before install (verify_package()).
		$sha256_url = '';
		foreach ( $release['assets'] as $asset ) {
			if ( is_array( $asset ) && isset( $asset['name'], $asset['browser_download_url'] ) && $asset_name . self::CHECKSUM_SUFFIX === $asset['name'] ) {
				$sha256_url = (string) $asset['browser_download_url'];
				break;
			}
		}
		if ( '' === $sha256_url ) {
			return new WP_Error( 'no_release_checksum', 'no_release_checksum' );
		}
		if ( ! self::is_release_download_url( $sha256_url ) ) {
			return new WP_Error( 'invalid_asset_url', 'invalid_asset_url' );
		}

		// Ed25519 signature (OPS-01), required only once a key is pinned.
		$sig_url = '';
		foreach ( $release['assets'] as $asset ) {
			if ( is_array( $asset ) && isset( $asset['name'], $asset['browser_download_url'] ) && $asset_name . self::SIGNATURE_SUFFIX === $asset['name'] && self::is_release_download_url( (string) $asset['browser_download_url'] ) ) {
				$sig_url = (string) $asset['browser_download_url'];
				break;
			}
		}
		if ( '' === $sig_url && array() !== self::signing_keys() ) {
			return new WP_Error( 'no_release_signature', 'no_release_signature' );
		}

		return array(
			'version'       => $version,
			'tag'           => (string) $release['tag_name'],
			'zip_url'       => $asset_url,
			'asset_name'    => $asset_name,
			'sha256_url'    => $sha256_url,
			'sig_url'       => $sig_url,
			'body'          => isset( $release['body'] ) ? (string) $release['body'] : '',
			'published_at'  => isset( $release['published_at'] ) ? (string) $release['published_at'] : '',
			'is_prerelease' => ! empty( $release['prerelease'] ),
			'html_url'      => isset( $release['html_url'] ) ? (string) $release['html_url'] : '',
		);
	}

	/**
	 * Whether a URL is an asset download from this plugin's own releases.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_release_download_url( $url ) {
		$url = (string) $url;
		if ( 0 !== strpos( $url, self::DOWNLOAD_BASE ) ) {
			return false;
		}
		// Only "<tag>/<asset>" may follow: no dot segments, encoded
		// characters, backslashes, query or fragment that could make a
		// client resolve the URL outside this repository's releases (QA-23).
		return (bool) preg_match( '#^[A-Za-z0-9._+\-]+/[A-Za-z0-9._+\-]+$#', substr( $url, strlen( self::DOWNLOAD_BASE ) ) )
			&& ! preg_match( '#(^|/)\.{1,2}(/|$)#', substr( $url, strlen( self::DOWNLOAD_BASE ) ) );
	}

	private static function is_valid_version( $version ) {
		return (bool) preg_match( self::VERSION_PATTERN, (string) $version );
	}

	/* ---------------------------------------------------------------------
	 * plugins_api response builder.
	 * ------------------------------------------------------------------ */

	private static function build_plugin_info( array $remote ) {
		$header = function_exists( 'get_plugin_data' ) ? get_plugin_data( AI_SITE_CONNECTOR_FILE, false, false ) : array();

		$changelog_md = trim( (string) $remote['body'] );
		$changelog    = $changelog_md ? wpautop( wp_kses_post( $changelog_md ) ) : __( 'See the GitHub release page for full release notes.', 'ai-site-connector' );

		$info                    = new stdClass();
		$info->name              = isset( $header['Name'] ) ? $header['Name'] : 'AI Site Connector';
		$info->slug              = self::PLUGIN_SLUG;
		$info->version           = $remote['version'];
		$info->author            = isset( $header['AuthorName'] ) ? $header['AuthorName'] : 'sharmanhall';
		$info->author_profile    = isset( $header['AuthorURI'] ) ? $header['AuthorURI'] : 'https://github.com/tyhallcsu';
		$info->homepage          = isset( $header['PluginURI'] ) ? $header['PluginURI'] : ( 'https://github.com/' . self::GITHUB_OWNER . '/' . self::GITHUB_REPO );
		$info->download_link     = $remote['zip_url'];
		$info->trunk             = $remote['zip_url'];
		$info->requires          = ! empty( $remote['requires'] ) ? $remote['requires'] : self::readme_field( 'requires_at_least', '5.6' );
		$info->tested            = ! empty( $remote['tested'] ) ? $remote['tested'] : self::readme_field( 'tested_up_to', '' );
		$info->requires_php      = ! empty( $remote['requires_php'] ) ? $remote['requires_php'] : self::readme_field( 'requires_php', '7.4' );
		$info->last_updated      = $remote['published_at'];
		$info->added             = '';
		$info->banners           = self::asset_banners();
		$info->icons             = self::asset_icons();

		$readme = self::read_local_readme();
		$info->sections = array(
			'description'  => isset( $readme['sections']['description'] )
				? wpautop( wp_kses_post( $readme['sections']['description'] ) )
				: esc_html( isset( $header['Description'] ) ? $header['Description'] : '' ),
			'installation' => isset( $readme['sections']['installation'] )
				? wpautop( wp_kses_post( $readme['sections']['installation'] ) )
				: '',
			'faq'          => isset( $readme['sections']['frequently_asked_questions'] )
				? wpautop( wp_kses_post( $readme['sections']['frequently_asked_questions'] ) )
				: '',
			'changelog'    => $changelog,
		);

		return $info;
	}

	private static function asset_icons() {
		return array(
			'1x'      => self::RAW_BRAND_BASE . 'ai-site-connector-logo-256.png',
			'2x'      => self::RAW_BRAND_BASE . 'ai-site-connector-logo-512.png',
			'svg'     => self::RAW_BRAND_BASE . 'ai-site-connector-mark.svg',
			'default' => self::RAW_BRAND_BASE . 'ai-site-connector-logo-256.png',
		);
	}

	private static function asset_banners() {
		return array(
			'low'  => self::RAW_BRAND_BASE . 'ai-site-connector-banner.png',
			'high' => self::RAW_BRAND_BASE . 'ai-site-connector-banner.png',
		);
	}

	/* ---------------------------------------------------------------------
	 * readme.txt parser — minimal, just enough for the modal.
	 * ------------------------------------------------------------------ */

	private static function read_local_readme() {
		if ( null !== self::$readme_cache ) {
			return is_array( self::$readme_cache ) ? self::$readme_cache : array();
		}

		$path = AI_SITE_CONNECTOR_DIR . 'readme.txt';
		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			self::$readme_cache = false;
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file read; WP_Filesystem is overkill here.
		$raw = file_get_contents( $path );
		if ( false === $raw ) {
			self::$readme_cache = false;
			return array();
		}

		$parsed = self::parse_readme( $raw );

		self::$readme_cache = $parsed;
		return $parsed;
	}

	/**
	 * Parse a WordPress readme.txt into header fields and sections. Header
	 * keys are lower-cased with spaces as underscores ("Tested up to" is
	 * tested_up_to).
	 *
	 * @param string $raw readme.txt contents.
	 * @return array { headers: array, sections: array }
	 */
	private static function parse_readme( $raw ) {
		$parsed = array(
			'headers'  => array(),
			'sections' => array(),
		);

		// Header block: lines like `Stable tag: 0.1.0` before the first `== Section ==`
		// heading. The title must not start with "=", or the `=== Plugin Name ===`
		// line would itself split off as a section and leave no headers.
		$parts = preg_split( '/^==\s*([^=\s].*?)\s*==\s*$/m', (string) $raw, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( is_array( $parts ) && count( $parts ) >= 1 ) {
			$header_block = $parts[0];
			if ( preg_match_all( '/^([A-Za-z][A-Za-z0-9 _]+):\s*(.+)$/m', $header_block, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					$key                       = strtolower( str_replace( ' ', '_', trim( $m[1] ) ) );
					$parsed['headers'][ $key ] = trim( $m[2] );
				}
			}

			// Remaining elements alternate: section title, section body.
			for ( $i = 1; $i + 1 < count( $parts ); $i += 2 ) {
				$title = strtolower( str_replace( ' ', '_', trim( $parts[ $i ] ) ) );
				$body  = trim( $parts[ $i + 1 ] );
				$parsed['sections'][ $title ] = $body;
			}
		}

		return $parsed;
	}

	private static function readme_field( $key, $default ) {
		$readme = self::read_local_readme();
		if ( isset( $readme['headers'][ $key ] ) ) {
			return $readme['headers'][ $key ];
		}
		return $default;
	}

	/* ---------------------------------------------------------------------
	 * Flash + redirect — uses the admin page's existing pattern so the same
	 * notice rendering logic handles updater messages.
	 * ------------------------------------------------------------------ */

	private static function flash( $msg, $type = 'success', array $extra = array() ) {
		AI_Site_Connector_Admin_Page::flash_public( (string) $msg, (string) $type, $extra );
	}

	/**
	 * Why an upgrade that returned neither true nor a WP_Error stopped
	 * (R5UX-08): the skin's first collected error (WP_Ajax_Upgrader_Skin),
	 * else the last message the skin recorded, else a generic note.
	 *
	 * @param mixed $skin Upgrader skin.
	 * @return string Plain text; callers escape on output.
	 */
	private static function incomplete_update_reason( $skin ) {
		if ( is_object( $skin ) && method_exists( $skin, 'get_errors' ) ) {
			$skin_errors = $skin->get_errors();
			if ( is_wp_error( $skin_errors ) && $skin_errors->has_errors() ) {
				$message = trim( wp_strip_all_tags( (string) $skin_errors->get_error_message() ) );
				if ( '' !== $message ) {
					return $message;
				}
			}
		}
		if ( is_object( $skin ) && method_exists( $skin, 'get_upgrade_messages' ) ) {
			$messages = array_filter( array_map( 'trim', array_map( 'wp_strip_all_tags', array_map( 'strval', (array) $skin->get_upgrade_messages() ) ) ) );
			if ( $messages ) {
				return (string) end( $messages );
			}
		}
		return __( 'Update reported no result; check error log.', 'ai-site-connector' );
	}

	/**
	 * Audit tab filtered to failed self-updates (R5UX-08).
	 *
	 * @return string
	 */
	public static function update_audit_url() {
		return AI_Site_Connector_Admin_Page::tab_url( 'audit', array( 'filter_action' => 'update_failed' ) );
	}

	private static function redirect_back() {
		// The Installed Plugins row's "Check for updates" link returns there (#127).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers verified the nonce; this only picks the return screen.
		if ( isset( $_GET['return'] ) && 'plugins' === sanitize_key( wp_unslash( $_GET['return'] ) ) ) {
			wp_safe_redirect( add_query_arg( 'asc_update_check', '1', self_admin_url( 'plugins.php' ) ) );
			exit;
		}
		wp_safe_redirect(
			AI_Site_Connector_Admin_Page::tab_url( 'overview' )
		);
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Installed Plugins screen (#127).
	 * ------------------------------------------------------------------ */

	/**
	 * Row actions: "Update to vX.Y.Z" through WordPress's normal upgrader
	 * when a newer release is known, otherwise "Check for updates".
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public static function plugin_action_links( $links ) {
		if ( ! current_user_can( 'update_plugins' ) || self::is_disabled() ) {
			return $links;
		}
		$remote = self::cached_release();
		if ( $remote && self::update_available() ) {
			$url = wp_nonce_url(
				self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( AI_SITE_CONNECTOR_BASENAME ) ),
				'upgrade-plugin_' . AI_SITE_CONNECTOR_BASENAME
			);
			$links['asc_update'] = sprintf(
				'<a href="%1$s"><strong>%2$s</strong></a>',
				esc_url( $url ),
				/* translators: %s: version. */
				esc_html( sprintf( __( 'Update to v%s', 'ai-site-connector' ), $remote['version'] ) )
			);
		} else {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'ai_site_connector_check_updates',
						'return' => 'plugins',
					),
					admin_url( 'admin-post.php' )
				),
				'ai_site_connector_check_updates'
			);
			$links['asc_check'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url ), esc_html__( 'Check for updates', 'ai-site-connector' ) );
		}
		return $links;
	}

	/**
	 * Status line under the plugin description: installed vs latest
	 * version, failed check, or updates disabled; plus the changelog modal
	 * and the GitHub release.
	 *
	 * @param string[] $meta Existing row meta.
	 * @param string   $file Plugin basename of the row.
	 * @return string[]
	 */
	public static function plugin_row_meta( $meta, $file ) {
		if ( AI_SITE_CONNECTOR_BASENAME !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $meta;
		}
		if ( self::is_disabled() ) {
			$meta[] = esc_html__( 'Self-updates disabled (AI_SITE_CONNECTOR_UPDATE_DISABLE)', 'ai-site-connector' );
			return $meta;
		}
		$error  = self::cached_error();
		$remote = self::cached_release();
		if ( $error ) {
			$about  = self::describe_error( $error );
			$text   = trim( $about['message'] . ' ' . $about['retry'] );
			$meta[] = $about['neutral']
				? esc_html( $text )
				/* translators: %s: why the check failed and when it is retried. */
				: esc_html( sprintf( __( 'Update check failed: %s', 'ai-site-connector' ), $text ) );
		} elseif ( $remote ) {
			$meta[] = self::update_available()
				/* translators: 1: available version, 2: installed version. */
				? esc_html( sprintf( __( 'Update available: v%1$s (installed v%2$s)', 'ai-site-connector' ), $remote['version'], AI_SITE_CONNECTOR_VERSION ) )
				/* translators: %s: installed version. */
				: esc_html( sprintf( __( 'Up to date (v%s)', 'ai-site-connector' ), AI_SITE_CONNECTOR_VERSION ) );
		} else {
			$meta[] = esc_html__( 'Update status not checked yet', 'ai-site-connector' );
		}
		if ( null !== self::installed_withdrawn() ) {
			$meta[] = '<strong>' . esc_html__( 'This version was withdrawn by the maintainer; update or roll back', 'ai-site-connector' ) . '</strong>';
		}
		$changelog = self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . self::PLUGIN_SLUG . '&section=changelog&TB_iframe=true&width=772&height=600' );
		$meta[]    = sprintf( '<a href="%1$s" class="thickbox open-plugin-details-modal">%2$s</a>', esc_url( $changelog ), esc_html__( 'Changelog', 'ai-site-connector' ) );
		if ( $remote && ! empty( $remote['html_url'] ) ) {
			// Same new-tab cue as every other external link (R5UX-22, R30UX-02).
			$meta[] = sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s%3$s</a>', esc_url( $remote['html_url'] ), esc_html__( 'GitHub release', 'ai-site-connector' ), AI_Site_Connector_Admin_Page::new_tab_cue() );
		}
		return $meta;
	}

	/**
	 * Show the "Check for updates" result on the Installed Plugins screen.
	 * Only after that link redirected here, so flashes meant for the plugin
	 * page are not consumed.
	 */
	public static function plugins_screen_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( empty( $_GET['asc_update_check'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 0 !== strpos( (string) $screen->id, 'plugins' ) ) {
			return;
		}
		$flash = AI_Site_Connector_Admin_Page::consume_flash_public();
		if ( ! is_array( $flash ) || empty( $flash['msg'] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p><strong>%2$s</strong> %3$s',
			esc_attr( in_array( $flash['type'], array( 'success', 'warning', 'info' ), true ) ? $flash['type'] : 'error' ),
			esc_html__( 'AI Site Connector:', 'ai-site-connector' ),
			esc_html( (string) $flash['msg'] )
		);
		if ( ! empty( $flash['extra']['audit_url'] ) ) {
			printf(
				' <a href="%1$s">%2$s</a>',
				esc_url( (string) $flash['extra']['audit_url'] ),
				esc_html__( 'View the audit log', 'ai-site-connector' )
			);
		}
		echo '</p></div>';
	}
}
