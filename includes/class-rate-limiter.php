<?php
/**
 * Per-credential rate limiting for the plugin's REST/MCP surface (SEC-19)
 * and the fixed-window counters the audit log uses to bound denial rows
 * (SEC-18).
 *
 * Counters are fixed one-minute windows keyed by credential: the
 * Application Password UUID when the request used one, otherwise the user
 * ID. They live in the object cache when a persistent one is installed and
 * in short-lived transients otherwise.
 *
 * Two buckets apply to authenticated requests in this plugin's REST
 * namespace (MCP included, /health excluded):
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
		 *     @type int      $requests_per_minute  Plugin REST/MCP requests per minute.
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
	 * @param string $key    Counter identity (hashed).
	 * @param int    $window Window length in seconds.
	 * @return int
	 */
	public static function hit( $key, $window = self::WINDOW ) {
		$window = max( 1, (int) $window );
		$name   = 'asc_rl_' . md5( (string) $key ) . '_' . (int) floor( time() / $window );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $name, 0, self::CACHE_GROUP, $window * 2 );
			$count = wp_cache_incr( $name, 1, self::CACHE_GROUP );
			if ( false !== $count ) {
				return (int) $count;
			}
		}
		$count = (int) get_transient( $name ) + 1;
		set_transient( $name, $count, $window * 2 );
		return $count;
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
		if ( 0 !== strpos( $route . '/', $prefix . '/' ) || $route === $prefix . '/health' ) {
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
			$count         = self::hit( 'req|' . $who );
			if ( $count > $limits['requests_per_minute'] ) {
				return self::refuse( 'requests', $limits['requests_per_minute'], $count, $route, $who );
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
	 * Build the 429 and audit the first refusal of each window.
	 *
	 * @param string $bucket 'requests' or 'expensive'.
	 * @param int    $limit  Limit that was exceeded.
	 * @param int    $count  Current count.
	 * @param string $route  Route.
	 * @param string $who    Credential key.
	 * @return WP_Error
	 */
	private static function refuse( $bucket, $limit, $count, $route, $who ) {
		$retry = self::retry_after();
		if ( $count === $limit + 1 && class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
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
