<?php
/**
 * Per-Application-Password usage roll-ups.
 *
 * Hooks rest_request_after_callbacks to increment per-day counters in
 * App_Password_Meta::usage_counters for the in-use App Password UUID.
 * Sampling rate is controlled via the AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE
 * constant (default 1.0). On high-traffic sites, set it to e.g. 0.1 to
 * reduce DB write pressure; the display layer multiplies up by 1/rate
 * and labels the data as sampled.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Usage_Tracker {

	/**
	 * In-memory accumulator flushed on shutdown OR every N increments.
	 *
	 * @var array<string, array{user_id:int, uuid:string, route:string, tools?:array<string,int>, requests:int, errors:int, ms?:int, timed?:int, max_ms?:int, status?:array<string,int>}>
	 */
	private static $buffer = array();

	/**
	 * Handler start times (microtime) keyed by spl_object_id of the request.
	 *
	 * @var array<int, float>
	 */
	private static $started = array();
	private static $flushed = false;

	/**
	 * Request path => route label, for this PHP process.
	 *
	 * @var array<string, string>
	 */
	private static $route_labels = array();
	const FLUSH_EVERY = 50;

	public static function register_hooks() {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'start_timer' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'observe_request' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush_buffer' ) );
	}

	/**
	 * Get the sampling rate (0.0–1.0). Default 1.0 = track every request.
	 */
	public static function sample_rate() {
		$rate = defined( 'AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE' )
			? (float) AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE
			: 1.0;
		return max( 0.0, min( 1.0, $rate ) );
	}

	public static function is_sampled() {
		$rate = self::sample_rate();
		if ( $rate >= 1.0 ) {
			return true;
		}
		if ( $rate <= 0.0 ) {
			return false;
		}
		// Normalize the random sample to the same inclusive 0–1 range.
		return ( wp_rand( 0, mt_getrandmax() ) / mt_getrandmax() ) < $rate;
	}

	/**
	 * rest_request_before_callbacks: note when the handler starts, so the
	 * after-callbacks observer can record its latency (FEAT-20). Each
	 * sub-request of a batch is its own request object and is timed alone.
	 *
	 * @param mixed $response Pre-callback response (returned untouched).
	 * @param array $handler  Route handler.
	 * @param mixed $request  Request (a WP_REST_Request from core).
	 * @return mixed
	 */
	public static function start_timer( $response, $handler, $request ) {
		unset( $handler );
		if ( is_object( $request ) ) {
			if ( count( self::$started ) > 1000 ) {
				self::$started = array(); // Bound memory in long-running processes.
			}
			self::$started[ spl_object_id( $request ) ] = microtime( true );
		}
		return $response;
	}

	/**
	 * Filter callback. Returns $response untouched after observing.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response
	 * @param array            $handler
	 * @param WP_REST_Request  $request
	 * @return mixed
	 */
	public static function observe_request( $response, $handler, $request ) {
		if ( ! ( $request instanceof WP_REST_Request ) ) {
			return $response;
		}
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			return $response;
		}
		$uuid = AI_Site_Connector_App_Password_Resolver::current_uuid();
		if ( ! $uuid ) {
			return $response;
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return $response;
		}
		if ( ! self::is_sampled() ) {
			return $response;
		}

		$status = self::extract_status( $response );
		$is_err = $status >= 400;
		$ms     = self::elapsed_ms( $request );
		$class  = self::status_class( $status );

		$route = self::route_label( $request, $handler );
		$key   = $user_id . '|' . $uuid . '|' . $route;
		if ( ! isset( self::$buffer[ $key ] ) ) {
			self::$buffer[ $key ] = array(
				'user_id'  => $user_id,
				'uuid'     => $uuid,
				'route'    => $route,
				'tools'    => array(),
				'requests' => 0,
				'errors'   => 0,
				'ms'       => 0,
				'timed'    => 0,
				'max_ms'   => 0,
				'status'   => array(),
			);
		}
		self::$buffer[ $key ]['requests']++;
		// One hit per dispatched tool call: a JSON-RPC batch is one request
		// that can call several tools (R20API-01).
		foreach ( self::mcp_tools( $request ) as $tool ) {
			self::$buffer[ $key ]['tools'][ $tool ] = ( isset( self::$buffer[ $key ]['tools'][ $tool ] ) ? self::$buffer[ $key ]['tools'][ $tool ] : 0 ) + 1;
		}
		if ( $is_err ) {
			self::$buffer[ $key ]['errors']++;
		}
		if ( null !== $ms ) {
			self::$buffer[ $key ]['ms']    += $ms;
			self::$buffer[ $key ]['timed']++;
			self::$buffer[ $key ]['max_ms'] = max( self::$buffer[ $key ]['max_ms'], $ms );
		}
		self::$buffer[ $key ]['status'][ $class ] = ( isset( self::$buffer[ $key ]['status'][ $class ] ) ? self::$buffer[ $key ]['status'][ $class ] : 0 ) + 1;

		if ( count( self::$buffer ) >= self::FLUSH_EVERY ) {
			self::flush_buffer();
		}

		return $response;
	}

	/**
	 * Drain the in-memory buffer to user_meta. Idempotent — safe to call
	 * from shutdown AND from the threshold trigger. The buffer is emptied
	 * before writing, so a re-entrant call cannot count a request twice.
	 */
	public static function flush_buffer() {
		if ( empty( self::$buffer ) || ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			self::$buffer = array();
			self::$flushed = true;
			return;
		}
		// One locked write per password with the summed deltas (PERF-04),
		// instead of a full read-modify-write of the blob per request.
		$batches = array();
		foreach ( self::$buffer as $row ) {
			$key = $row['user_id'] . '|' . $row['uuid'];
			if ( ! isset( $batches[ $key ] ) ) {
				$batches[ $key ] = array(
					'user_id'  => $row['user_id'],
					'uuid'     => $row['uuid'],
					'requests' => 0,
					'errors'   => 0,
					'by_route' => array(),
					'by_tool'  => array(),
					'timing'   => array( 'latency_by_route' => array(), 'status' => array() ),
				);
			}
			$batches[ $key ]['requests'] += $row['requests'];
			$batches[ $key ]['errors']   += $row['errors'];
			if ( '' !== $row['route'] ) {
				$batches[ $key ]['by_route'][ $row['route'] ] = ( isset( $batches[ $key ]['by_route'][ $row['route'] ] ) ? $batches[ $key ]['by_route'][ $row['route'] ] : 0 ) + $row['requests'];
				if ( ! empty( $row['timed'] ) ) {
					// Rows for several passwords or users can share a route.
					$prev = isset( $batches[ $key ]['timing']['latency_by_route'][ $row['route'] ] ) ? $batches[ $key ]['timing']['latency_by_route'][ $row['route'] ] : array( 'ms' => 0, 'n' => 0, 'max' => 0 );
					$batches[ $key ]['timing']['latency_by_route'][ $row['route'] ] = array(
						'ms'  => $prev['ms'] + (int) $row['ms'],
						'n'   => $prev['n'] + (int) $row['timed'],
						'max' => max( $prev['max'], (int) $row['max_ms'] ),
					);
				}
			}
			if ( ! empty( $row['status'] ) ) {
				foreach ( $row['status'] as $class => $hits ) {
					$batches[ $key ]['timing']['status'][ $class ] = ( isset( $batches[ $key ]['timing']['status'][ $class ] ) ? $batches[ $key ]['timing']['status'][ $class ] : 0 ) + (int) $hits;
				}
			}
			if ( ! empty( $row['tools'] ) ) {
				foreach ( $row['tools'] as $tool => $hits ) {
					$batches[ $key ]['by_tool'][ $tool ] = ( isset( $batches[ $key ]['by_tool'][ $tool ] ) ? $batches[ $key ]['by_tool'][ $tool ] : 0 ) + (int) $hits;
				}
			}
		}
		self::$buffer = array();
		foreach ( $batches as $batch ) {
			AI_Site_Connector_App_Password_Meta::add_usage( $batch['user_id'], $batch['uuid'], $batch['requests'], $batch['errors'], $batch['by_route'], $batch['timing'], $batch['by_tool'] );
		}
		self::$flushed = true;
	}

	/**
	 * Compute a 7-day rollup for a single password from the stored counters.
	 * Returns aggregate totals, top routes, all MCP tools and sampling-aware multipliers.
	 *
	 * @return array{requests:int, errors:int, by_route:array, by_tool:array, days:array, sampled:bool, rate:float, avg_ms:int|null, max_ms:int|null, slow_routes:array, status:array}
	 */
	public static function rollup_for( $user_id, $uuid, $days = 7 ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return array( 'requests' => 0, 'errors' => 0, 'by_route' => array(), 'by_tool' => array(), 'days' => array(), 'sampled' => false, 'rate' => 1.0, 'avg_ms' => null, 'max_ms' => null, 'slow_routes' => array(), 'status' => array() );
		}
		$extras = AI_Site_Connector_App_Password_Meta::get_extras( $user_id, $uuid );
		$counters = isset( $extras['usage_counters'] ) && is_array( $extras['usage_counters'] ) ? $extras['usage_counters'] : array();
		$cutoff = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );

		$rate     = self::sample_rate();
		$multiply = $rate > 0.0 ? ( 1.0 / $rate ) : 1.0;
		$requests = 0;
		$errors   = 0;
		$by_route = array();
		$by_tool  = array();
		$by_day   = array();
		$lat      = array( 'ms' => 0, 'n' => 0, 'max' => 0 );
		$lat_by   = array();
		$statuses = array();
		foreach ( $counters as $day => $row ) {
			if ( $day < $cutoff ) {
				continue;
			}
			if ( ! empty( $row['latency']['n'] ) ) {
				$lat['ms']  += (int) $row['latency']['ms'];
				$lat['n']   += (int) $row['latency']['n'];
				$lat['max']  = max( $lat['max'], (int) $row['latency']['max'] );
			}
			if ( ! empty( $row['latency_by_route'] ) && is_array( $row['latency_by_route'] ) ) {
				foreach ( $row['latency_by_route'] as $route => $r ) {
					if ( empty( $r['n'] ) ) {
						continue;
					}
					if ( ! isset( $lat_by[ $route ] ) ) {
						$lat_by[ $route ] = array( 'ms' => 0, 'n' => 0, 'max' => 0 );
					}
					$lat_by[ $route ]['ms']  += (int) $r['ms'];
					$lat_by[ $route ]['n']   += (int) $r['n'];
					$lat_by[ $route ]['max']  = max( $lat_by[ $route ]['max'], (int) $r['max'] );
				}
			}
			if ( ! empty( $row['status'] ) && is_array( $row['status'] ) ) {
				foreach ( $row['status'] as $class => $hits ) {
					$statuses[ $class ] = ( isset( $statuses[ $class ] ) ? $statuses[ $class ] : 0 ) + (int) $hits;
				}
			}
			$d_req  = isset( $row['requests'] ) ? (int) $row['requests'] : 0;
			$d_err  = isset( $row['errors'] ) ? (int) $row['errors'] : 0;
			$requests += $d_req;
			$errors   += $d_err;
			$by_day[ $day ] = array(
				'requests' => (int) round( $d_req * $multiply ),
				'errors'   => (int) round( $d_err * $multiply ),
			);
			if ( ! empty( $row['by_route'] ) && is_array( $row['by_route'] ) ) {
				foreach ( $row['by_route'] as $route => $hits ) {
					if ( ! isset( $by_route[ $route ] ) ) {
						$by_route[ $route ] = 0;
					}
					$by_route[ $route ] += (int) $hits;
				}
			}
			if ( ! empty( $row['by_tool'] ) && is_array( $row['by_tool'] ) ) {
				foreach ( $row['by_tool'] as $tool => $hits ) {
					$by_tool[ $tool ] = ( isset( $by_tool[ $tool ] ) ? $by_tool[ $tool ] : 0 ) + (int) $hits;
				}
			}
		}
		// Apply sampling multiplier for totals, routes and tools.
		$requests = (int) round( $requests * $multiply );
		$errors   = (int) round( $errors * $multiply );
		foreach ( $by_route as $r => $hits ) {
			$by_route[ $r ] = (int) round( $hits * $multiply );
		}
		foreach ( $by_tool as $tool => $hits ) {
			$by_tool[ $tool ] = (int) round( $hits * $multiply );
		}
		arsort( $by_route );
		arsort( $by_tool );
		foreach ( $statuses as $class => $hits ) {
			$statuses[ $class ] = (int) round( $hits * $multiply );
		}
		ksort( $statuses );
		// Latency is an average over the timed requests, so sampling does
		// not scale it.
		$slow = array();
		foreach ( $lat_by as $route => $r ) {
			$slow[ $route ] = array(
				'avg_ms' => (int) round( $r['ms'] / $r['n'] ),
				'max_ms' => (int) $r['max'],
				'calls'  => (int) $r['n'],
			);
		}
		uasort(
			$slow,
			static function ( $a, $b ) {
				return $b['avg_ms'] <=> $a['avg_ms'];
			}
		);
		return array(
			'requests'    => $requests,
			'errors'      => $errors,
			'by_route'    => array_slice( $by_route, 0, 5, true ),
			'by_tool'     => $by_tool,
			'days'        => $by_day,
			'sampled'     => $rate < 1.0,
			'rate'        => $rate,
			'avg_ms'      => $lat['n'] > 0 ? (int) round( $lat['ms'] / $lat['n'] ) : null,
			'max_ms'      => $lat['n'] > 0 ? (int) $lat['max'] : null,
			'slow_routes' => array_slice( $slow, 0, 5, true ),
			'status'      => $statuses,
		);
	}

	/**
	 * Milliseconds since start_timer() saw this request, or null when it
	 * was not timed. Forgets the start time.
	 *
	 * @param object $request Request.
	 * @return int|null
	 */
	private static function elapsed_ms( $request ) {
		$id = spl_object_id( $request );
		if ( ! isset( self::$started[ $id ] ) ) {
			return null;
		}
		$ms = (int) round( ( microtime( true ) - self::$started[ $id ] ) * 1000 );
		unset( self::$started[ $id ] );
		return max( 0, $ms );
	}

	/**
	 * '2xx' … '5xx' for an HTTP status.
	 *
	 * @param int $status HTTP status.
	 * @return string
	 */
	private static function status_class( $status ) {
		$status = (int) $status;
		return ( $status >= 100 && $status < 600 ) ? floor( $status / 100 ) . 'xx' : '5xx';
	}

	/**
	 * Tools an MCP request called, one name per tools/call the server
	 * dispatched (R20API-01): every element of a JSON-RPC batch counts.
	 * The server already resolved each name against its catalog while it
	 * answered, so only catalogued names are counted, never arguments or
	 * arbitrary client strings, and the catalog is not built a second time
	 * after the callback (R20API-02). Notifications, other methods and
	 * unknown tools never reach dispatch and are not counted.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return string[] Tool names.
	 */
	private static function mcp_tools( $request ) {
		if ( 'POST' !== $request->get_method() || ! class_exists( 'AI_Site_Connector_MCP_Server' ) ) {
			return array();
		}
		return AI_Site_Connector_MCP_Server::take_tool_calls( $request );
	}

	private static function extract_status( $response ) {
		if ( $response instanceof WP_Error ) {
			$data = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) ) {
				return (int) $data['status'];
			}
			return 500;
		}
		if ( $response instanceof WP_HTTP_Response ) {
			return (int) $response->get_status();
		}
		return 200;
	}

	/**
	 * Label to count a request under: the registered route pattern it
	 * matched, with named groups shown as {name} ('/wp/v2/posts/{id}'),
	 * never the raw path. A caller can put any slug in a path such as
	 * /wp/v2/types/<slug>, so counting raw paths let it add a new counter
	 * key per request (R14SEC-02). The route is the one holding the handler
	 * core dispatched to; failing that, the first pattern that matches the
	 * path and method, as core picks it. Falls back to the path with numeric
	 * segments collapsed only when no REST server is loaded.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param array           $handler Handler core dispatched to.
	 * @return string
	 */
	private static function route_label( $request, array $handler = array() ) {
		$path = (string) $request->get_route();
		if ( '' === $path ) {
			return '';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( ! function_exists( 'rest_get_server' ) ) {
			return self::canonical_route( $path );
		}
		$method = strtoupper( (string) $request->get_method() );
		$key    = $method . ' ' . $path;
		// Core's handler choice depends only on method and path, so cache by those.
		if ( isset( self::$route_labels[ $key ] ) ) {
			return self::$route_labels[ $key ];
		}
		$by_handler = '';
		$by_method  = '';
		$by_path    = '';
		$server     = rest_get_server();
		foreach ( $server->get_routes() as $pattern => $handlers ) {
			// Same match rule as WP_REST_Server::match_request_to_handler().
			if ( ! preg_match( '@^' . $pattern . '$@i', $path ) ) {
				continue;
			}
			$pattern  = (string) $pattern;
			if ( array() !== $handler && in_array( $handler, $handlers, true ) ) {
				$by_handler = $pattern;
				break;
			}
			if ( '' === $by_method && self::handlers_accept( $handlers, $method ) ) {
				$by_method = $pattern;
			}
			if ( '' === $by_path ) {
				$by_path = $pattern;
			}
			if ( array() === $handler && '' !== $by_method ) {
				break;
			}
		}
		$pattern = '' !== $by_handler ? $by_handler : ( '' !== $by_method ? $by_method : $by_path );
		$label   = '' === $pattern ? AI_Site_Connector_App_Password_Meta::OTHER_ROUTE_KEY : self::pattern_label( $pattern );
		if ( count( self::$route_labels ) >= 200 ) {
			self::$route_labels = array(); // Bound memory in long-running processes.
		}
		self::$route_labels[ $key ] = $label;
		return $label;
	}

	/**
	 * Does any of a route's handlers accept $method? HEAD falls back to GET,
	 * as in core.
	 *
	 * @param array  $handlers Route handlers.
	 * @param string $method   Upper-case HTTP method.
	 * @return bool
	 */
	private static function handlers_accept( array $handlers, $method ) {
		foreach ( $handlers as $h ) {
			$methods = is_array( $h ) && isset( $h['methods'] ) ? (array) $h['methods'] : array();
			if ( ! empty( $methods[ $method ] ) || ( 'HEAD' === $method && ! empty( $methods['GET'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace each named group in a route pattern with {name}:
	 * '/wp/v2/users/(?P<user_id>(?:[\d]+|me))/application-passwords'
	 * becomes '/wp/v2/users/{user_id}/application-passwords'.
	 *
	 * @param string $pattern Registered route pattern.
	 * @return string
	 */
	public static function pattern_label( $pattern ) {
		$pattern = (string) $pattern;
		$len     = strlen( $pattern );
		$out     = '';
		$i       = 0;
		while ( $i < $len ) {
			if ( '(' === $pattern[ $i ] && preg_match( '/\G\(\?P?<([A-Za-z_][A-Za-z0-9_]*)>/', $pattern, $m, 0, $i ) ) {
				$depth = 0;
				for ( $j = $i; $j < $len; $j++ ) {
					$c = $pattern[ $j ];
					if ( '\\' === $c ) {
						++$j; // Skip the escaped character.
					} elseif ( '(' === $c ) {
						++$depth;
					} elseif ( ')' === $c ) {
						--$depth;
						if ( 0 === $depth ) {
							break;
						}
					}
				}
				$out .= '{' . $m[1] . '}';
				$i    = $j + 1;
				continue;
			}
			$out .= $pattern[ $i ];
			++$i;
		}
		return $out;
	}

	private static function canonical_route( $route ) {
		if ( '' === $route ) {
			return '';
		}
		return preg_replace( '#/\d+(?=/|$)#', '/{id}', '/' . ltrim( $route, '/' ) );
	}
}
