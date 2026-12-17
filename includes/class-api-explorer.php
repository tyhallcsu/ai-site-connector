<?php
/**
 * In-admin REST endpoint explorer.
 *
 * Renders a "Try it" view of the REST routes most relevant to AI tools.
 * Each Try-it click goes through admin-ajax → rest_do_request() so we
 * dispatch the request in-process (no HTTP loopback, no WAF/SSL surprises).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_API_Explorer {

	const AJAX_ACTION = 'ai_site_connector_try_rest';
	const NONCE       = 'ai_site_connector_try_rest_nonce';

	/**
	 * Curated allowlist of core WP routes — the ones AI tools hit most often.
	 *
	 * @var string[]
	 */
	private static $core_allowlist = array(
		'/wp/v2/users/me',
		'/wp/v2/posts',
		'/wp/v2/pages',
		'/wp/v2/media',
		'/wp/v2/categories',
		'/wp/v2/tags',
		'/wp/v2/settings',
	);

	public static function register_hooks() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'handle_ajax' ) );
	}

	/**
	 * Build the structured list of routes to show.
	 *
	 * @return array<int, array{namespace:string, route:string, methods:array<int,string>, description:string}>
	 */
	public static function discoverable_routes() {
		if ( ! function_exists( 'rest_get_server' ) ) {
			return array();
		}
		$server    = rest_get_server();
		$routes    = AI_Site_Connector_Params::rest_routes( $server );
		$summaries = self::route_summaries( class_exists( 'AI_Site_Connector_REST_Controller' ) ? AI_Site_Connector_REST_Controller::tools_catalog() : array() );
		$out       = array();
		foreach ( $routes as $route => $handlers ) {
			$keep = false;
			$ns   = 'core';
			if ( self::under_prefix( $route, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE ) ) {
				$keep = true;
				$ns   = 'ai-site-connector';
			} elseif ( in_array( $route, self::$core_allowlist, true ) ) {
				$keep = true;
				$ns   = 'wordpress';
			}
			if ( ! $keep ) {
				continue;
			}
			// Collapse repeated handlers into the set of accepted methods.
			$methods = array();
			foreach ( (array) $handlers as $h ) {
				if ( ! is_array( $h ) ) {
					continue;
				}
				if ( isset( $h['methods'] ) ) {
					foreach ( (array) $h['methods'] as $m => $on ) {
						if ( $on ) {
							$methods[ $m ] = true;
						}
					}
				}
			}
			$out[] = array(
				'namespace'   => $ns,
				'route'       => $route,
				'methods'     => array_keys( $methods ),
				'description' => self::route_description( $route, $summaries ),
			);
		}
		// Sort: plugin namespace first, then wordpress allowlist.
		usort( $out, static function ( $a, $b ) {
			if ( $a['namespace'] === $b['namespace'] ) {
				return strcmp( $a['route'], $b['route'] );
			}
			return $a['namespace'] === 'ai-site-connector' ? -1 : 1;
		} );
		return $out;
	}

	/**
	 * Whether $route is $prefix itself or a path below it.
	 *
	 * @param string $route  Route.
	 * @param string $prefix Allowed prefix without a trailing slash.
	 * @return bool
	 */
	public static function under_prefix( $route, $prefix ) {
		$route  = (string) $route;
		$prefix = rtrim( (string) $prefix, '/' );
		return $route === $prefix || 0 === strpos( $route, $prefix . '/' );
	}

	/**
	 * Route summaries from the tools catalog (UX-29), keyed by the full
	 * route with every path parameter written as <name>, the catalog's own
	 * notation. A route with several tools (one per method) lists each
	 * summary once.
	 *
	 * @param array $catalog AI_Site_Connector_REST_Controller::tools_catalog().
	 * @return array<string, string>
	 */
	public static function route_summaries( array $catalog ) {
		$out = array();
		foreach ( $catalog as $tool ) {
			if ( ! is_array( $tool ) || empty( $tool['route'] ) ) {
				continue;
			}
			$summary = ! empty( $tool['mcp']['title'] ) ? (string) $tool['mcp']['title'] : self::first_sentence( isset( $tool['description'] ) ? (string) $tool['description'] : '' );
			if ( '' === $summary ) {
				continue;
			}
			$key = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . (string) $tool['route'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $summary;
			} elseif ( false === strpos( $out[ $key ], $summary ) ) {
				$out[ $key ] .= ' / ' . $summary;
			}
		}
		return $out;
	}

	/**
	 * Summary for one registered route (UX-29): the plugin tools catalog
	 * for plugin routes, a fixed label for the allow-listed core routes,
	 * and '' otherwise. Never an argument's description, which used to show
	 * text such as "Unique identifier for the post" as the route summary.
	 *
	 * @param string $route     Registered route pattern.
	 * @param array  $summaries {@see route_summaries()} output.
	 * @return string
	 */
	public static function route_description( $route, array $summaries ) {
		$key = self::template_key( $route );
		if ( isset( $summaries[ $key ] ) ) {
			return $summaries[ $key ];
		}
		$core = array(
			'/wp/v2/users/me'   => __( 'The signed-in user', 'ai-site-connector' ),
			'/wp/v2/posts'      => __( 'Posts: list or create', 'ai-site-connector' ),
			'/wp/v2/pages'      => __( 'Pages: list or create', 'ai-site-connector' ),
			'/wp/v2/media'      => __( 'Media library: list or upload', 'ai-site-connector' ),
			'/wp/v2/categories' => __( 'Categories: list or create', 'ai-site-connector' ),
			'/wp/v2/tags'       => __( 'Tags: list or create', 'ai-site-connector' ),
			'/wp/v2/settings'   => __( 'Site settings: read or update', 'ai-site-connector' ),
		);
		return isset( $core[ $route ] ) ? $core[ $route ] : '';
	}

	/**
	 * A route pattern with each named group replaced by <name>.
	 *
	 * @param string $route Route pattern.
	 * @return string
	 */
	private static function template_key( $route ) {
		$route = (string) $route;
		foreach ( array_reverse( self::route_groups( $route ) ) as $group ) {
			$route = substr_replace( $route, '<' . $group['name'] . '>', $group['start'], $group['length'] );
		}
		return $route;
	}

	/**
	 * Text up to the first sentence end or colon, for catalog entries
	 * without an MCP title.
	 *
	 * @param string $text Description.
	 * @return string
	 */
	private static function first_sentence( $text ) {
		$text = trim( (string) $text );
		if ( preg_match( '/^(.+?)(?:[.:](?:\s|$))/', $text, $m ) ) {
			return $m[1];
		}
		return $text;
	}

	/**
	 * Methods the explorer will dispatch.
	 *
	 * @var string[]
	 */
	const METHODS = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );

	/**
	 * Validate one Try-it request before dispatch.
	 *
	 * Anything other than GET runs a real action as the signed-in admin
	 * (a cache purge, a sideload, a content update), so it is refused
	 * unless the admin explicitly confirmed it in the browser (UX-04).
	 *
	 * @param string $method    Upper-case HTTP method.
	 * @param string $route     Concrete route, e.g. /wp/v2/posts.
	 * @param bool   $confirmed Whether the admin confirmed a non-GET request.
	 * @return true|WP_Error
	 */
	public static function check_request( $method, $route, $confirmed ) {
		$method = strtoupper( (string) $method );
		$route  = (string) $route;
		if ( '' === $route || '/' !== substr( $route, 0, 1 ) ) {
			return new WP_Error( 'asc_explorer_invalid_route', __( 'Invalid route.', 'ai-site-connector' ) );
		}
		if ( false !== strpos( $route, '(?P<' ) ) {
			return new WP_Error( 'asc_explorer_route_template', __( 'Fill in the path parameters before sending this route.', 'ai-site-connector' ) );
		}
		if ( ! in_array( $method, self::METHODS, true ) ) {
			return new WP_Error( 'asc_explorer_invalid_method', __( 'Invalid HTTP method.', 'ai-site-connector' ) );
		}

		// Confine to known namespaces/allowlist to avoid being a generic REST
		// proxy. Prefixes end at a path boundary (SEC2-24): /wp/v2/posts
		// admits /wp/v2/posts/12, never /wp/v2/posts-foo, and the plugin
		// namespace never admits /ai-site-connector-pro/....
		$allowed = self::under_prefix( $route, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE );
		foreach ( self::$core_allowlist as $allow_prefix ) {
			if ( self::under_prefix( $route, $allow_prefix ) ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			return new WP_Error( 'asc_explorer_not_allowed', __( 'Route is not in the explorer allowlist.', 'ai-site-connector' ) );
		}

		if ( 'GET' !== $method && ! $confirmed ) {
			return new WP_Error(
				'asc_explorer_unconfirmed_write',
				sprintf(
					/* translators: %s: HTTP method. */
					__( '%s requests run a real action as your account. Confirm the request in the explorer to send it.', 'ai-site-connector' ),
					$method
				)
			);
		}
		return true;
	}

	/**
	 * Find the named groups in a WP route pattern, e.g. the "id" in
	 * /export/page/(?P<id>\d+). Handles nested groups, escapes and
	 * character classes so a ")" inside [...] does not end the group.
	 *
	 * @param string $route Route pattern.
	 * @return array<int, array{name:string, pattern:string, start:int, length:int}>
	 */
	private static function route_groups( $route ) {
		$route  = (string) $route;
		$len    = strlen( $route );
		$groups = array();
		$offset = 0;
		while ( false !== ( $start = strpos( $route, '(?P<', $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition,WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$name_end = strpos( $route, '>', $start + 4 );
			if ( false === $name_end ) {
				break;
			}
			$name     = substr( $route, $start + 4, $name_end - $start - 4 );
			$depth    = 1;
			$in_class = false;
			$i        = $name_end + 1;
			for ( ; $i < $len && $depth > 0; $i++ ) {
				$c = $route[ $i ];
				if ( '\\' === $c ) {
					++$i;
					continue;
				}
				if ( $in_class ) {
					if ( ']' === $c ) {
						$in_class = false;
					}
					continue;
				}
				if ( '[' === $c ) {
					$in_class = true;
				} elseif ( '(' === $c ) {
					++$depth;
				} elseif ( ')' === $c ) {
					--$depth;
				}
			}
			if ( 0 !== $depth ) {
				break;
			}
			$groups[] = array(
				'name'    => $name,
				'pattern' => substr( $route, $name_end + 1, $i - 1 - ( $name_end + 1 ) ),
				'start'   => $start,
				'length'  => $i - $start,
			);
			$offset = $i;
		}
		return $groups;
	}

	/**
	 * Path parameter names in a route pattern, in order (UX-05).
	 *
	 * @param string $route Route pattern.
	 * @return string[]
	 */
	public static function route_params( $route ) {
		return array_column( self::route_groups( $route ), 'name' );
	}

	/**
	 * Substitute path parameter values into a route pattern so it can be
	 * dispatched: /export/page/(?P<id>\d+) + {id: 12} => /export/page/12.
	 * Each value must match its group's own pattern.
	 *
	 * @param string $route  Route pattern.
	 * @param array  $params Values keyed by parameter name.
	 * @return string|WP_Error Concrete route.
	 */
	public static function fill_route( $route, array $params ) {
		$route  = (string) $route;
		$groups = self::route_groups( $route );
		// Replace right to left so earlier offsets stay valid.
		foreach ( array_reverse( $groups ) as $group ) {
			$value = isset( $params[ $group['name'] ] ) ? trim( (string) $params[ $group['name'] ] ) : '';
			if ( '' === $value ) {
				return new WP_Error(
					'asc_explorer_missing_param',
					/* translators: %s: path parameter name. */
					sprintf( __( 'Enter a value for the path parameter "%s".', 'ai-site-connector' ), $group['name'] )
				);
			}
			if ( 1 !== preg_match( '#^(?:' . str_replace( '#', '\#', $group['pattern'] ) . ')$#', $value ) ) {
				return new WP_Error(
					'asc_explorer_invalid_param',
					/* translators: 1: path parameter name, 2: expected pattern. */
					sprintf( __( 'The value for "%1$s" does not match the route pattern %2$s.', 'ai-site-connector' ), $group['name'], $group['pattern'] )
				);
			}
			$route = substr_replace( $route, $value, $group['start'], $group['length'] );
		}
		return $route;
	}

	/**
	 * Longest query string the explorer accepts (R5UX-24).
	 */
	const MAX_QUERY_LENGTH = 4096;

	/**
	 * Query keys never forwarded to the REST request (R5UX-24): a REST
	 * nonce and the REST method/route overrides. The admin-ajax action and
	 * nonce travel in their own POST fields, so a REST argument named
	 * "action" (content/trash action=restore) is forwarded as typed.
	 *
	 * @var string[]
	 */
	const RESERVED_QUERY_KEYS = array( '_wpnonce', '_method', 'rest_route' );

	/**
	 * Parse the Try-it query string into REST query parameters (R5UX-24).
	 *
	 * The string arrives in its own POST field, so it can never change the
	 * route that check_request() validates, the ajax action or the nonce.
	 * Keys are limited to word characters, dots and dashes. Values are
	 * passed as typed, like the JSON body: each REST route validates and
	 * sanitizes its own arguments, and sanitize_text_field() would corrupt
	 * percent-encoded URLs or HTML in search and replace values.
	 *
	 * @param string $raw URL-encoded query string, with or without a leading "?".
	 * @return array<string, mixed>|WP_Error Error when the string is too long.
	 */
	public static function parse_query( $raw ) {
		$raw = ltrim( trim( (string) $raw ), '?' );
		if ( '' === $raw ) {
			return array();
		}
		if ( strlen( $raw ) > self::MAX_QUERY_LENGTH ) {
			return new WP_Error(
				'asc_explorer_query_too_long',
				/* translators: %d: maximum length in characters. */
				sprintf( __( 'Query arguments must be at most %d characters.', 'ai-site-connector' ), self::MAX_QUERY_LENGTH )
			);
		}
		$parsed = array();
		parse_str( $raw, $parsed );
		return self::sanitize_query_values( $parsed, true );
	}

	/**
	 * Clean parsed query keys recursively; values stay as typed.
	 *
	 * @param array $values Parsed values.
	 * @param bool  $top    Whether these are top-level keys.
	 * @return array<string|int, mixed>
	 */
	private static function sanitize_query_values( array $values, $top ) {
		$out = array();
		foreach ( $values as $key => $value ) {
			$key = is_int( $key ) ? $key : preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $key );
			if ( '' === $key || ( $top && in_array( strtolower( (string) $key ), self::RESERVED_QUERY_KEYS, true ) ) ) {
				continue;
			}
			$out[ $key ] = is_array( $value ) ? self::sanitize_query_values( $value, false ) : (string) $value;
		}
		return $out;
	}

	/**
	 * Decode the Try it JSON body (R14UX-01).
	 *
	 * GET requests never carry a body, and an empty body means none. Any
	 * other body must be a JSON object: malformed JSON, a bare value or a
	 * list is refused instead of being silently dropped.
	 *
	 * @param mixed  $body   Raw body from the request: a string, or null for none.
	 * @param string $method Upper-case HTTP method.
	 * @return array<string|int, mixed>|null|WP_Error Body params, null for no body, or an error.
	 */
	public static function decode_body( $body, $method ) {
		if ( 'GET' === $method ) {
			return null;
		}
		if ( null === $body || ( is_string( $body ) && '' === trim( $body ) ) ) {
			return null;
		}
		// A non-string body (body[]=… in the POST) is refused like bad JSON.
		$object = is_string( $body ) ? json_decode( $body ) : null;
		if ( ! is_object( $object ) ) {
			return new WP_Error(
				'asc_explorer_invalid_body',
				__( 'The JSON body is not a valid JSON object, so nothing was sent. Fix the body, for example remove a trailing comma or quote the keys, or clear it to send no body.', 'ai-site-connector' )
			);
		}
		return (array) json_decode( $body, true );
	}

	public static function handle_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'ai-site-connector' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$method = isset( $_POST['method'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['method'] ) ) ) : 'GET';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Templated routes are only used after an exact match against the server's own route list below.
		$raw_route = isset( $_POST['route'] ) ? (string) wp_unslash( $_POST['route'] ) : '';
		$route     = sanitize_text_field( $raw_route );
		if ( false !== strpos( $raw_route, '(?P<' ) ) {
			// sanitize_text_field() would strip "<id>" as a tag, so a route
			// template is accepted only verbatim from discoverable_routes().
			$known = wp_list_pluck( self::discoverable_routes(), 'route' );
			if ( ! in_array( $raw_route, $known, true ) ) {
				wp_send_json_error( array( 'message' => __( 'Route is not in the explorer allowlist.', 'ai-site-connector' ) ), 400 );
			}
			$params = array();
			if ( isset( $_POST['params'] ) && is_array( $_POST['params'] ) ) {
				foreach ( wp_unslash( $_POST['params'] ) as $key => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keys and values are sanitized here, and fill_route() checks each value against its pattern.
					$params[ preg_replace( '/[^A-Za-z0-9_]/', '', (string) $key ) ] = sanitize_text_field( (string) $value );
				}
			}
			$filled = self::fill_route( $raw_route, $params );
			if ( is_wp_error( $filled ) ) {
				wp_send_json_error( array( 'message' => $filled->get_error_message(), 'code' => $filled->get_error_code() ), 400 );
			}
			$route = $filled;
		}
		// JSON body is intentionally raw — it's parsed via json_decode below and we feed only the
		// structured result into WP_REST_Request, never echoing the raw bytes back.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$body = isset( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '';

		// Query arguments (R5UX-24) are parsed apart from the route, so the
		// allowlist check below still sees the path only.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Like the body: keys are cleaned in parse_query(), values are validated by the REST route's own argument schema and never echoed.
		$query = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? self::parse_query( wp_unslash( $_POST['query'] ) ) : array();
		if ( is_wp_error( $query ) ) {
			wp_send_json_error( array( 'message' => $query->get_error_message(), 'code' => $query->get_error_code() ), 400 );
		}

		$confirmed = ! empty( $_POST['confirm_write'] );
		$check     = self::check_request( $method, $route, $confirmed );
		if ( is_wp_error( $check ) ) {
			wp_send_json_error( array( 'message' => $check->get_error_message(), 'code' => $check->get_error_code() ), 400 );
		}

		// R14UX-01: a body that is not a JSON object is refused rather than
		// dropped, so a typo never turns into a write with no arguments.
		$decoded = self::decode_body( $body, $method );
		if ( is_wp_error( $decoded ) ) {
			wp_send_json_error( array( 'message' => $decoded->get_error_message(), 'code' => $decoded->get_error_code() ), 400 );
		}

		$request = new WP_REST_Request( $method, $route );
		if ( $query ) {
			$request->set_query_params( $query );
		}
		if ( null !== $decoded ) {
			$request->set_body_params( $decoded );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $decoded ) );
		}

		$response = rest_do_request( $request );
		$status   = method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 200;
		$data     = method_exists( $response, 'get_data' ) ? $response->get_data() : null;

		if ( $query ) {
			// Argument names only: values can hold passwords or signed URLs.
			// Names are comma-joined: record() runs wp_kses_post(), which would
			// store a bare "&" as "&amp;" in the row and in every export.
			$message = sprintf(
				/* translators: 1: method, 2: route, 3: comma-separated query argument names, 4: status code. */
				__( 'API explorer dispatched %1$s %2$s with query arguments %3$s — HTTP %4$d.', 'ai-site-connector' ),
				$method,
				$route,
				implode( ', ', array_keys( $query ) ),
				$status
			);
		} else {
			$message = sprintf(
				/* translators: 1: method, 2: route, 3: status code. */
				__( 'API explorer dispatched %1$s %2$s — HTTP %3$d.', 'ai-site-connector' ),
				$method,
				$route,
				$status
			);
		}
		AI_Site_Connector_Audit_Log::record( 'api_explorer_used', array( 'message' => $message ) );

		wp_send_json_success(
			array(
				'status' => $status,
				'data'   => $data,
			)
		);
	}
}
