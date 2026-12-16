<?php
/**
 * Per-credential rate limiting for the plugin's REST/MCP surface (SEC-19)
 * and the fixed-window counters the audit log uses to bound denial rows
 * (SEC-18).
 *
 * Counters are fixed one-minute windows keyed by credential: the
 * Application Password UUID when the request used one, otherwise the user
 * ID. They live in the object cache when a persistent one is installed and
 * otherwise in option rows incremented atomically in the database
 * (R5SEC-18), swept once their window has passed.
 *
 * Two buckets apply to authenticated requests in this plugin's REST
 * namespace (MCP included, /health excluded). Requests that an AI
 * credential (Permissions::is_ai_credential(): a plugin-minted Application
 * Password or one owned by an AI Site Operator) sends to any other route,
 * such as core /wp/v2/* or /batch/v1, count against the same request
 * bucket; a /batch/v1 call counts once per sub-request (R5SEC-03). Other
 * traffic outside the namespace (cookie sessions, ordinary Application
 * Passwords) is never counted.
 *
 *  - requests: every top-level request (default 120 per minute);
 *  - expensive: routes flagged `expensive` in the tools catalog (they
 *    hash media, crawl links, scan or rewrite many posts, sideload or
 *    build bundles), counted on every dispatch so MCP tool calls count
 *    too (default 10 per minute).
 *
 * Over the limit the request is answered 429 ai_site_connector_rate_limited
 * with a Retry-After header. Limits are filterable
 * (`ai_site_connector_rate_limits`); 0 turns a bucket off. WP-CLI runs are
 * not limited.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Rate_Limiter {

	const WINDOW      = 60;
	const CACHE_GROUP = 'ai_site_connector_rl';
	const ERROR_CODE  = 'ai_site_connector_rate_limited';

	/** Option-row counters (no persistent object cache): asc_rl_{window end}_{md5}. */
	const OPTION_PREFIX = 'asc_rl_';

	/** Seconds after a window ends before its counter row is swept. */
	const SWEEP_GRACE = 600;

	/** Compare-and-swap attempts before a plain increment. */
	const CAS_ATTEMPTS = 8;

	/**
	 * Whether this PHP request's top-level REST request has been counted.
	 * MCP tool calls dispatch inner REST requests; those must not count
	 * against the request bucket a second time.
	 *
	 * @var bool
	 */
	private static $counted = false;

	/**
	 * Catalog-derived expensive routes, built once per PHP request.
	 *
	 * @var string[]|null
	 */
	private static $expensive_routes = null;

	public static function register_hooks() {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'enforce' ), 6, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'add_retry_after' ), 10, 1 );
	}

	/**
	 * Effective limits.
	 *
	 * @return array{requests_per_minute:int, expensive_per_minute:int, expensive_routes:string[]}
	 */
	public static function limits() {
		$defaults = array(
			'requests_per_minute'  => 120,
			'expensive_per_minute' => 10,
			'expensive_routes'     => self::default_expensive_routes(),
		);
		/**
		 * Filter the per-credential rate limits. A limit of 0 turns that
		 * bucket off.
		 *
		 * @param array $limits {
		 *     @type int      $requests_per_minute  Plugin REST/MCP requests (and AI-credential core REST requests) per minute.
		 *     @type int      $expensive_per_minute Calls to expensive_routes per minute.
		 *     @type string[] $expensive_routes     Route paths (no /wp-json prefix).
		 * }
		 */
		$limits = (array) apply_filters( 'ai_site_connector_rate_limits', $defaults );
		$limits = array_merge( $defaults, $limits );
		return array(
			'requests_per_minute'  => max( 0, (int) $limits['requests_per_minute'] ),
			'expensive_per_minute' => max( 0, (int) $limits['expensive_per_minute'] ),
			'expensive_routes'     => array_map( 'strtolower', array_map( 'strval', (array) $limits['expensive_routes'] ) ),
		);
	}

	/**
	 * Expensive routes: every tools-catalog entry flagged `expensive`, so a
	 * new heavy route joins the bucket by declaring it there instead of in
	 * a list here that can drift (R5SEC-04).
	 *
	 * @return string[] Route paths with the namespace, no /wp-json prefix.
	 */
	public static function default_expensive_routes() {
		if ( null !== self::$expensive_routes ) {
			return self::$expensive_routes;
		}
		if ( ! class_exists( 'AI_Site_Connector_REST_Controller' ) ) {
			return array();
		}
		$ns     = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$routes = array();
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( ! empty( $tool['expensive'] ) && ! empty( $tool['route'] ) ) {
				$routes[] = $ns . (string) $tool['route'];
			}
		}
		self::$expensive_routes = array_values( array_unique( $routes ) );
		return self::$expensive_routes;
	}

	/**
	 * Whether limits apply in this context at all.
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Filter whether per-credential rate limits apply. Default: on,
		 * except for WP-CLI runs.
		 *
		 * @param bool $enabled
		 */
		return (bool) apply_filters( 'ai_site_connector_rate_limit_enabled', ! ( defined( 'WP_CLI' ) && WP_CLI ) );
	}

	/**
	 * Increment a fixed-window counter and return its new value.
	 *
	 * With a persistent object cache the counter is wp_cache_incr(). Without
	 * one it is an option row bumped by a single UPDATE ... SET value = value
	 * + n, so concurrent requests cannot read the same count and both pass
	 * (R5SEC-18); a get_transient()/set_transient() pair lost increments.
	 *
	 * @param string $key    Counter identity (hashed).
	 * @param int    $window Window length in seconds.
	 * @param int    $amount How much to add (at least 1).
	 * @return int
	 */
	public static function hit( $key, $window = self::WINDOW, $amount = 1 ) {
		$window = max( 1, (int) $window );
		$amount = max( 1, (int) $amount );
		$name   = 'asc_rl_' . md5( (string) $key ) . '_' . (int) floor( time() / $window );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $name, 0, self::CACHE_GROUP, $window * 2 );
			$count = wp_cache_incr( $name, $amount, self::CACHE_GROUP );
			if ( false !== $count ) {
				return (int) $count;
			}
		}
		$count = self::db_hit( $key, $window, $amount );
		if ( null !== $count ) {
			return $count;
		}
		// No usable database handle: best-effort, non-atomic transient.
		$count = (int) get_transient( $name ) + $amount;
		set_transient( $name, $count, $window * 2 );
		return $count;
	}

	/**
	 * Option row holding a counter's current window. The name starts with
	 * the window's end time (ten digits until 2286), so expired rows sort
	 * below a cutoff name and are swept with one range DELETE whatever each
	 * counter's window length.
	 *
	 * @param string   $key    Counter identity.
	 * @param int      $window Window length in seconds.
	 * @param int|null $now    Unix time (default: now).
	 * @return string asc_rl_{window end}_{md5}, at most 50 characters.
	 */
	public static function counter_option( $key, $window = self::WINDOW, $now = null ) {
		$window = max( 1, (int) $window );
		$now    = null === $now ? time() : (int) $now;
		$ends   = ( (int) floor( $now / $window ) + 1 ) * $window;
		return self::OPTION_PREFIX . $ends . '_' . md5( $window . '|' . (string) $key );
	}

	/**
	 * Atomic database counter. INSERT IGNORE claims the window's row;
	 * otherwise a compare-and-swap UPDATE (WHERE option_value = the value
	 * read) adds $amount, retried when another request got there first. The
	 * returned count is exactly this request's, so two parallel requests
	 * never see the same value (R5SEC-18). Plain SQL, so it also runs on
	 * the SQLite Database Integration plugin.
	 *
	 * @param string $key    Counter identity.
	 * @param int    $window Window length in seconds.
	 * @param int    $amount Amount to add.
	 * @return int|null New count, or null when the database is unusable.
	 */
	private static function db_hit( $key, $window, $amount ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return null;
		}
		$option = self::counter_option( $key, $window );
		for ( $try = 0; $try < self::CAS_ATTEMPTS; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option, (string) $amount ) );
			if ( false === $inserted ) {
				return null;
			}
			if ( 1 === (int) $inserted ) {
				// First hit of this counter's window: drop expired counters.
				self::sweep();
				return $amount;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
			if ( null === $current ) {
				continue; // Swept between the two statements: claim it again.
			}
			$next = (int) $current + $amount;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$swapped = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $next, $option, (string) $current ) );
			if ( false === $swapped ) {
				return null;
			}
			if ( 1 === (int) $swapped ) {
				return $next;
			}
		}
		// Heavy contention: add in one statement and read back. The read can
		// include other requests' increments, which only errs towards refusing.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s", $amount, $option ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		return max( $amount, (int) $count );
	}

	/**
	 * Delete every counter row whose window ended more than SWEEP_GRACE
	 * seconds ago, in one range DELETE on the option_name index. A row is
	 * only read during its own window; the grace covers a request that
	 * computed the name just before the window ended.
	 */
	private static function sweep() {
		global $wpdb;
		$cutoff = self::OPTION_PREFIX . ( time() - self::SWEEP_GRACE ) . '_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s", $wpdb->esc_like( self::OPTION_PREFIX ) . '%', $cutoff ) );
	}

	/**
	 * Seconds until the current window ends.
	 *
	 * @return int
	 */
	public static function retry_after() {
		return max( 1, self::WINDOW - ( time() % self::WINDOW ) );
	}

	/**
	 * Identity of the calling credential.
	 *
	 * @return string '' for anonymous requests.
	 */
	public static function credential_key() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? AI_Site_Connector_App_Password_Resolver::current_uuid() : null;
		return $uuid ? 'pw:' . $uuid : 'user:' . $user_id;
	}

	/**
	 * rest_pre_dispatch: count the request and refuse it over the limit.
	 *
	 * @param mixed           $result  Short-circuit value.
	 * @param WP_REST_Server  $server  Server.
	 * @param mixed           $request Request (WP_REST_Request when dispatched by core).
	 * @return mixed
	 */
	public static function enforce( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result || ! ( $request instanceof WP_REST_Request ) ) {
			return $result;
		}
		$route  = strtolower( untrailingslashit( (string) $request->get_route() ) );
		$prefix = '/' . strtolower( AI_SITE_CONNECTOR_REST_NAMESPACE );
		$ours   = 0 === strpos( $route . '/', $prefix . '/' );
		if ( $route === $prefix . '/health' ) {
			return $result;
		}
		if ( ! $ours && ( self::$counted || ! self::is_ai_request() ) ) {
			return $result;
		}
		if ( ! self::enabled() ) {
			return $result;
		}
		$who = self::credential_key();
		if ( '' === $who ) {
			return $result;
		}
		$limits = self::limits();

		if ( ! self::$counted && $limits['requests_per_minute'] > 0 ) {
			self::$counted = true;
			$weight        = $ours ? self::own_weight( $route, $request ) : self::request_weight( $route, $request );
			$count         = self::hit( 'req|' . $who, self::WINDOW, $weight );
			if ( $count > $limits['requests_per_minute'] ) {
				return self::refuse( 'requests', $limits['requests_per_minute'], $count, $route, $who, $weight );
			}
		}

		if ( $limits['expensive_per_minute'] > 0 && in_array( $route, $limits['expensive_routes'], true ) ) {
			$count = self::hit( 'exp|' . $who );
			if ( $count > $limits['expensive_per_minute'] ) {
				return self::refuse( 'expensive', $limits['expensive_per_minute'], $count, $route, $who );
			}
		}
		return $result;
	}

	/**
	 * Was this request authenticated by an AI credential's Application
	 * Password? Cookie sessions and ordinary Application Passwords are not.
	 *
	 * @return bool
	 */
	private static function is_ai_request() {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) || ! class_exists( 'AI_Site_Connector_Permissions' ) ) {
			return false;
		}
		$user_id = get_current_user_id();
		if ( ! $user_id || null === AI_Site_Connector_App_Password_Resolver::current_uuid() ) {
			return false;
		}
		return AI_Site_Connector_Permissions::is_ai_credential( $user_id, AI_Site_Connector_App_Password_Resolver::current_app_id() );
	}

	/**
	 * Request-bucket cost of a request outside the plugin namespace: one,
	 * or one per sub-request for core /batch/v1.
	 *
	 * @param string          $route   Lower-cased route.
	 * @param WP_REST_Request $request Request.
	 * @return int
	 */
	private static function request_weight( $route, $request ) {
		if ( '/batch/v1' !== $route ) {
			return 1;
		}
		$subs = $request->get_param( 'requests' );
		return is_array( $subs ) ? max( 1, count( $subs ) ) : 1;
	}

	/**
	 * Request-bucket cost of a request to this plugin's namespace: one, or
	 * one per message of an MCP JSON-RPC batch (R5API-09).
	 *
	 * @param string          $route   Lower-cased route.
	 * @param WP_REST_Request $request Request.
	 * @return int
	 */
	private static function own_weight( $route, $request ) {
		if ( '/' . strtolower( AI_SITE_CONNECTOR_REST_NAMESPACE ) . '/mcp' !== $route || ! class_exists( 'AI_Site_Connector_MCP_Server' ) ) {
			return 1;
		}
		return AI_Site_Connector_MCP_Server::request_weight( $request );
	}

	/**
	 * Build the 429 and audit the first refusal of each window.
	 *
	 * @param string $bucket 'requests' or 'expensive'.
	 * @param int    $limit  Limit that was exceeded.
	 * @param int    $count  Current count.
	 * @param string $route  Route.
	 * @param string $who    Credential key.
	 * @param int    $amount Amount this request added to the counter.
	 * @return WP_Error
	 */
	private static function refuse( $bucket, $limit, $count, $route, $who, $amount = 1 ) {
		$retry = self::retry_after();
		// First refusal of the window: the counter was within the limit
		// before this hit. A weighted batch can jump straight past limit + 1.
		if ( $count - $amount <= $limit && class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'rate_limited',
				array(
					'tool'    => 'rest',
					'status'  => 'denied',
					'summary' => sprintf( 'Rate limit hit (%s, %d per minute) on %s.', $bucket, $limit, $route ),
					'meta'    => array(
						'bucket'     => $bucket,
						'limit'      => $limit,
						'route'      => $route,
						'credential' => 0 === strpos( $who, 'pw:' ) ? $who : '',
					),
				)
			);
		}
		return new WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: 1: limit per minute, 2: seconds to wait. */
				__( 'Rate limit exceeded for this credential (%1$d requests per minute). Retry in %2$d seconds.', 'ai-site-connector' ),
				$limit,
				$retry
			),
			array(
				'status'      => 429,
				'bucket'      => $bucket,
				'limit'       => $limit,
				'retry_after' => $retry,
			)
		);
	}

	/**
	 * rest_post_dispatch: add Retry-After to a 429 from this class.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function add_retry_after( $response ) {
		if ( ! ( $response instanceof WP_REST_Response ) || 429 !== $response->get_status() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['code'] ) && self::ERROR_CODE === $data['code'] ) {
			$retry = isset( $data['data']['retry_after'] ) ? (int) $data['data']['retry_after'] : self::retry_after();
			$response->header( 'Retry-After', (string) max( 1, $retry ) );
		}
		return $response;
	}

	/**
	 * Forget that this PHP request was counted (tests, long-running workers).
	 */
	public static function reset_request_state() {
		self::$counted          = false;
		self::$expensive_routes = null;
	}
}
