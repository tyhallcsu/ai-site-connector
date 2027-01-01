<?php
/**
 * OpenAPI 3 spec generator for /wp-json/ai-site-connector/v1/*.
 *
 * Walks the live REST route registry instead of being hand-maintained,
 * so the spec stays accurate as new routes are added. Parameters come from
 * each route's args (query for GET, a JSON requestBody for POST/PUT/PATCH);
 * operationId, summary, description and the 200 response schema come from
 * the tools catalog (AI_Site_Connector_REST_Controller::tools_catalog()).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_OpenAPI {

	const CACHE_TRANSIENT = 'ai_site_connector_openapi_cache';
	const CACHE_TTL       = HOUR_IN_SECONDS;
	/** Bump when the generator's output changes, so cached documents of the same plugin version are rebuilt. */
	const SPEC_REVISION   = 10; // 10: R60API-01 items on every array schema, R60API-05 bearerAuth.

	public static function register_hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		// Plugin (de)activation and updates can add or remove routes, such as
		// the ACF and WooCommerce integrations (R5API-24).
		add_action( 'activated_plugin', array( __CLASS__, 'invalidate_cache' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'invalidate_cache' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'invalidate_cache' ) );
		// Plain-permalink sites: accept query parameters glued onto
		// ?rest_route= with a second '?' (R17API-01).
		add_filter( 'request', array( __CLASS__, 'split_glued_rest_query' ) );
	}

	/**
	 * Whether this site's REST base carries the route in a query string
	 * (plain permalinks: home/index.php?rest_route=/). Clients must then join
	 * operation query parameters with '&', not '?' (R17API-01).
	 *
	 * @param string|null $base REST base URL; defaults to rest_url().
	 * @return bool
	 */
	public static function uses_query_rest_route( $base = null ) {
		$base = null === $base ? rest_url() : $base;
		return false !== strpos( (string) $base, '?' );
	}

	/**
	 * OpenAPI clients join servers[].url, the path and then the operation's
	 * query string with '?'. On a plain-permalink site that yields
	 * ?rest_route=/ai-site-connector/v1/x?limit=5, which WordPress routes as
	 * the path '/x?limit=5' (rest_no_route). For this plugin's namespace only,
	 * split the glued part back into query parameters. Parameters sent
	 * separately win over glued ones (R17API-01).
	 *
	 * @param mixed $query_vars Parsed query vars (the request filter; other plugins may return anything).
	 * @return mixed
	 */
	public static function split_glued_rest_query( $query_vars ) {
		if ( ! is_array( $query_vars ) || ! isset( $query_vars['rest_route'] ) || ! is_string( $query_vars['rest_route'] ) ) {
			return $query_vars;
		}
		// wp_magic_quotes() slashes $_SERVER too; unslash before parsing.
		$raw_query = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( (string) $_SERVER['QUERY_STRING'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed once by parse_str(); values reach routes as ordinary query parameters.
		$split     = self::split_rest_route( $query_vars['rest_route'], $raw_query );
		if ( null === $split ) {
			return $query_vars;
		}
		$query_vars['rest_route'] = $split['route'];
		// WP_REST_Server::serve_request() reads query parameters from wp_unslash( $_GET ),
		// and cookie auth reads _wpnonce from $_REQUEST, so add the recovered
		// parameters to both, slashed like WordPress slashes superglobals.
		// Parameters sent normally keep precedence. Each route's argument
		// schema sanitizes the values, as for any other query parameter.
		$extra = function_exists( 'wp_slash' ) ? wp_slash( $split['params'] ) : $split['params'];
		$_GET     = self::merge_glued_params( $_GET, $extra ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_REQUEST = self::merge_glued_params( $_REQUEST, $extra ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return $query_vars;
	}

	/**
	 * Add glued parameters to a superglobal. Scalars sent normally win. When
	 * both sides are lists, the glued entries come first: for
	 * ?rest_route=/ns/x?ids[]=1&ids[]=2 PHP already put ids[]=2 in $_GET and
	 * only ids[]=1 was glued (R17API-01).
	 *
	 * @param array $target Superglobal contents.
	 * @param array $extra  Recovered parameters.
	 * @return array
	 */
	public static function merge_glued_params( array $target, array $extra ) {
		foreach ( $extra as $key => $value ) {
			if ( ! array_key_exists( $key, $target ) ) {
				$target[ $key ] = $value;
			} elseif ( is_array( $value ) && is_array( $target[ $key ] ) && array_values( $value ) === $value && array_values( $target[ $key ] ) === $target[ $key ] ) {
				$target[ $key ] = array_merge( $value, $target[ $key ] );
			}
		}
		return $target;
	}

	/**
	 * Split '/ai-site-connector/v1/x?limit=5' into the route and the glued
	 * query parameters. The parameters come from the raw query string when it
	 * holds the glued '?', so values are URL-decoded exactly once ('AT%26T'
	 * stays 'AT&T'); otherwise from the already-decoded route. A glued
	 * rest_route is dropped. Null when there is nothing to split or the route
	 * belongs to another namespace (R17API-01).
	 *
	 * @param string      $route     Decoded rest_route value.
	 * @param string|null $raw_query Raw request query string, if known.
	 * @return array{route: string, params: array}|null
	 */
	public static function split_rest_route( $route, $raw_query = null ) {
		$route  = (string) $route;
		$prefix = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/';
		$at     = strpos( $route, '?' );
		// Core matches routes case-insensitively, so must this check (R18QA-03).
		if ( false === $at || 0 !== stripos( $route, $prefix ) ) {
			return null;
		}
		$glued = substr( $route, $at + 1 );
		foreach ( explode( '&', (string) $raw_query ) as $pair ) {
			if ( 0 === strpos( $pair, 'rest_route=' ) && false !== strpos( $pair, '?' ) ) {
				$glued = substr( $pair, strpos( $pair, '?' ) + 1 );
				break;
			}
		}
		$params = array();
		parse_str( $glued, $params );
		unset( $params['rest_route'] );
		return array(
			'route'  => substr( $route, 0, $at ),
			'params' => $params,
		);
	}

	/**
	 * Drop this site's cached document. On a network activation only the
	 * current site is cleared; the fingerprint check in cached_spec() catches
	 * the others on their next request.
	 */
	public static function invalidate_cache() {
		delete_transient( self::CACHE_TRANSIENT );
	}

	/**
	 * Fingerprint of everything that decides which routes the document lists:
	 * the conditional integrations plus the route and method list of this
	 * plugin's namespace, so a cached document is never served once a route
	 * appears or disappears (R5API-24). The advertised auth methods count
	 * too: they decide the security schemes (R60API-05).
	 *
	 * @param array|null $routes Route registry; defaults to the live REST server.
	 * @return string
	 */
	public static function fingerprint( $routes = null ) {
		if ( null === $routes ) {
			$routes = function_exists( 'rest_get_server' ) ? rest_get_server()->get_routes() : array();
		}
		$prefix    = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/';
		$signature = array();
		foreach ( (array) $routes as $route => $handlers ) {
			if ( 0 !== strpos( (string) $route, $prefix ) ) {
				continue;
			}
			$methods = array();
			foreach ( (array) $handlers as $handler ) {
				if ( is_array( $handler ) && isset( $handler['methods'] ) ) {
					$list    = is_string( $handler['methods'] ) ? explode( ',', $handler['methods'] ) : array_keys( array_filter( (array) $handler['methods'] ) );
					$methods = array_merge( $methods, array_map( 'strtoupper', array_map( 'trim', $list ) ) );
				}
			}
			$methods = array_unique( $methods );
			sort( $methods );
			$signature[] = $route . ' ' . implode( ',', $methods );
		}
		sort( $signature );
		$flags = array(
			'acf=' . ( AI_Site_Connector_Integrations::acf_active() ? '1' : '0' ),
			'woocommerce=' . ( AI_Site_Connector_Integrations::woocommerce_active() ? '1' : '0' ),
			'auth=' . implode( ',', AI_Site_Connector_Discovery::auth_methods() ),
		);
		return md5( implode( "\n", array_merge( $flags, $signature ) ) );
	}

	/**
	 * The cached document, when it was built for this plugin version,
	 * generator revision, server URL and route fingerprint.
	 *
	 * @param string $server      Current server URL.
	 * @param string $fingerprint Current fingerprint().
	 * @return array|null
	 */
	public static function cached_spec( $server, $fingerprint ) {
		$cached = get_transient( self::CACHE_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['version'], $cached['server'], $cached['spec'], $cached['revision'], $cached['fingerprint'] )
			&& AI_SITE_CONNECTOR_VERSION === $cached['version'] && $server === $cached['server']
			&& self::SPEC_REVISION === $cached['revision'] && $fingerprint === $cached['fingerprint'] ) {
			return $cached['spec'];
		}
		return null;
	}

	public static function register_route() {
		register_rest_route(
			AI_SITE_CONNECTOR_REST_NAMESPACE,
			'/openapi.json',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'serve_spec' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function serve_spec() {
		// Per-site cache keyed by version, server URL and route fingerprint:
		// the document names this site's REST endpoint, so a network-wide
		// cache could hand one Multisite site another site's URL (#129), and
		// its paths follow the conditional routes (R5API-24).
		$server      = self::server_url();
		$fingerprint = self::fingerprint();
		$spec        = self::cached_spec( $server, $fingerprint );
		if ( null === $spec ) {
			$spec = self::generate();
			set_transient(
				self::CACHE_TRANSIENT,
				array(
					'version'     => AI_SITE_CONNECTOR_VERSION,
					'revision'    => self::SPEC_REVISION,
					'server'      => $server,
					'fingerprint' => $fingerprint,
					'spec'        => $spec,
				),
				self::CACHE_TTL
			);
		}
		$response = new WP_REST_Response( $spec, 200 );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		return $response;
	}

	/**
	 * Build the OpenAPI 3.0 document from the live route registry.
	 *
	 * @return array
	 */
	public static function generate() {
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$bearer    = self::accepts_bearer();
		$paths     = array();

		if ( function_exists( 'rest_get_server' ) ) {
			// Tool metadata (operationId, summary, response shape) comes from
			// the tools catalog, keyed the way paths are (API-15).
			$catalog = array();
			foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
				$catalog[ $tool['method'] . ' ' . preg_replace( '/<([a-z_]+)>/', '{$1}', $tool['route'] ) ] = $tool;
			}
			$used   = array();
			$routes = rest_get_server()->get_routes();
			ksort( $routes );
			foreach ( $routes as $route => $handlers ) {
				if ( 0 !== strpos( $route, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/' ) ) {
					continue;
				}
				preg_match_all( '#\(\?P<([^>]+)>([^)]+)\)#', $route, $captures );
				$path_types = array();
				foreach ( $captures[1] as $i => $var ) {
					$path_types[ $var ] = '\\d+' === $captures[2][ $i ] ? 'integer' : 'string';
				}
				$path       = self::route_to_openapi_path( substr( $route, strlen( '/' . AI_SITE_CONNECTOR_REST_NAMESPACE ) ) );
				$operations = self::collect_operations( $handlers, $path_types, $path, $catalog, $used );
				if ( empty( $operations ) ) {
					continue;
				}
				$paths[ $path ] = $operations;
			}
		}
		ksort( $paths );

		return array(
			'openapi' => '3.0.3',
			'x-error-code-aliases' => AI_Site_Connector_Errors::ALIASES,
			'info'    => array(
				'title'       => 'AI Site Connector REST API',
				'version'     => AI_SITE_CONNECTOR_VERSION,
				'description' => 'REST endpoints exposed by the AI Site Connector WordPress plugin. All endpoints authenticate via HTTP Basic Auth using a WordPress Application Password' . ( $bearer ? ', or via an OAuth 2.0 Bearer access token.' : '.' ),
				'contact'     => array( 'url' => 'https://github.com/tyhallcsu/ai-site-connector' ),
				'license'     => array( 'name' => 'MIT', 'url' => 'https://opensource.org/licenses/MIT' ),
			),
			'servers' => array( self::server_object( $site_host ? $site_host : home_url() ) ),
			'components' => array(
				'schemas'         => array(
					'Error' => array(
						'type'       => 'object',
						'properties' => array(
							'code'    => array( 'type' => 'string' ),
							'message' => array( 'type' => 'string' ),
							'data'    => array(
								'type'       => 'object',
								'properties' => array(
									'canonical_code' => array( 'type' => 'string', 'description' => 'Stable error alias; see x-error-code-aliases. The top-level code remains the legacy value.' ),
									'status' => array( 'type' => 'integer' ),
									'reason' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'responses'       => self::error_responses( $bearer ),
				'securitySchemes' => self::security_schemes( $bearer ),
			),
			'security' => self::security_requirements( $bearer ),
			'paths'    => $paths,
		);
	}

	/**
	 * Whether the discovery document advertises OAuth Bearer tokens, so both
	 * documents name the same auth methods (R60API-05).
	 *
	 * @return bool
	 */
	private static function accepts_bearer() {
		return in_array( 'oauth2_bearer', AI_Site_Connector_Discovery::auth_methods(), true );
	}

	/**
	 * The `components.securitySchemes` object.
	 *
	 * @param bool $bearer Whether the site accepts OAuth Bearer tokens.
	 * @return array
	 */
	private static function security_schemes( $bearer ) {
		$schemes = array(
			'basicAuth' => array(
				'type'        => 'http',
				'scheme'      => 'basic',
				'description' => 'WordPress Application Password (Basic Auth). Per-password scopes / IP allowlist / expiry may further restrict access.',
			),
		);
		if ( $bearer ) {
			$schemes['bearerAuth'] = array(
				'type'        => 'http',
				'scheme'      => 'bearer',
				'description' => 'OAuth 2.0 access token from an authorization server configured for this site.',
			);
		}
		return $schemes;
	}

	/**
	 * The global `security` list. Each entry is an alternative: a client
	 * needs only one of them.
	 *
	 * @param bool $bearer Whether the site accepts OAuth Bearer tokens.
	 * @return array
	 */
	private static function security_requirements( $bearer ) {
		$security = array( array( 'basicAuth' => array() ) );
		if ( $bearer ) {
			$security[] = array( 'bearerAuth' => array() );
		}
		return $security;
	}

	/** Shared error responses, by status code. */
	const ERROR_RESPONSES = array(
		'400' => 'BadRequest',
		'401' => 'Unauthorized',
		'403' => 'Forbidden',
		'404' => 'NotFound',
		'409' => 'Conflict',
		'410' => 'Gone',
		'413' => 'PayloadTooLarge',
		'415' => 'UnsupportedMediaType',
		'422' => 'UnprocessableEntity',
		'429' => 'TooManyRequests',
		'501' => 'NotImplemented',
		'502' => 'BadGateway',
		'503' => 'Unavailable',
	);

	/** Status codes every operation documents. */
	const COMMON_ERROR_CODES = array( '400', '401', '403', '404', '429', '503' );

	/**
	 * Extra error statuses only some operations return (R19API-02), keyed by
	 * "METHOD /path": 409 for optimistic-concurrency / plan / state
	 * conflicts and an idempotency_key still in flight, 413 for a body or
	 * download over the size limit, 422 for an idempotency_key reused with
	 * different arguments. R59API-04: 410 for a spent or expired link,
	 * plan_token or scan, 415 for a refused file type, 501 for base64 uploads
	 * without sodium, 502 for a failed remote download.
	 */
	const EXTRA_ERROR_CODES = array(
		'POST /content/update'              => array( '409' ),
		'POST /content/rollback'            => array( '409' ),
		'POST /content/trash'               => array( '409' ),
		'POST /content/search-replace'      => array( '409', '410' ),
		'POST /content/batch-update'        => array( '409', '410' ),
		'POST /content/block-edit'          => array( '409' ),
		'POST /media/sideload'              => array( '409', '413', '415', '422', '502' ),
		'POST /media/upload'                => array( '409', '413', '415', '422', '501' ),
		'GET /media/duplicates'             => array( '410' ),
		'GET /connection-pack/{token}'      => array( '410' ),
		'POST /connection-pack/{token}'     => array( '410' ),
		// R20QA-02: asc_redirect_exists / asc_redirect_no_plugin, and
		// password_expired or core's duplicate name on rotation.
		'POST /redirects'                   => array( '409' ),
		'POST /redirects/delete'            => array( '409' ),
		'POST /credentials/rotate-password' => array( '409' ),
	);

	/**
	 * The `components.responses` object.
	 *
	 * @param bool $bearer Whether the site accepts OAuth Bearer tokens.
	 * @return array
	 */
	private static function error_responses( $bearer = false ) {
		$descriptions = array(
			'BadRequest'           => 'Invalid or missing argument; branch on data.canonical_code (see x-error-code-aliases).',
			'Unauthorized'         => 'Authentication required: HTTP Basic Auth with an Application Password' . ( $bearer ? ', or an OAuth 2.0 Bearer access token.' : '.' ),
			'Forbidden'            => 'Refused by a capability, tool permission (data.reason), read-only mode, route scope, IP allowlist or expiry.',
			'NotFound'             => 'Unknown route or object (e.g. a post ID that does not exist or that you cannot see).',
			'Conflict'             => 'The object changed or is in a state that refuses the write (e.g. asc_conflict: modified since expected_modified_gmt; asc_plan_changed: changed since the dry run; asc_redirect_exists: a redirect for that source exists; password_expired: an expired Application Password cannot be rotated), or a request with this idempotency_key is still running. Re-read the object (or re-run the dry run) and retry.',
			'Gone'                 => 'Expired or already used: a connection-pack link (pack_token_invalid; the landing page and browsers get text/html instead of JSON), a dry-run plan_token (asc_plan_expired) or a duplicate scan (asc_scan_expired). Create a new one.',
			'PayloadTooLarge'      => 'The upload or download is larger than the site allows; data.max_bytes gives the limit.',
			'UnsupportedMediaType' => 'WordPress refused the file, e.g. a file type this site does not allow (rest_upload_rejected); message gives the reason.',
			'UnprocessableEntity'  => 'The idempotency_key was already used with different arguments (asc_idempotency_key_reused); use a new key for a new request.',
			'TooManyRequests'      => 'Rate limited by the host, a security plugin or a proxy in front of WordPress; retry later.',
			'NotImplemented'       => 'This server cannot decode base64 uploads because sodium is unavailable (asc_base64_unavailable); upload from a URL instead.',
			'BadGateway'           => 'The file could not be downloaded from the remote URL (rest_download_failed); check the URL and retry.',
			'Unavailable'          => 'The connector is disabled on this site by an administrator (ai_site_connector_disabled), or the site is in maintenance.',
		);
		$out = array();
		foreach ( $descriptions as $name => $text ) {
			$out[ $name ] = array(
				'description' => $text,
				'content'     => array( 'application/json' => array( 'schema' => array( '$ref' => '#/components/schemas/Error' ) ) ),
			);
		}
		return $out;
	}

	/**
	 * The `servers` entry. Pretty permalinks: url + description, unchanged.
	 * Plain permalinks: the url holds ?rest_route=, so add an
	 * x-rest-route-style hint telling clients to append operation query
	 * parameters with '&' (a glued '?' is also accepted, see
	 * split_glued_rest_query()) (R17API-01).
	 *
	 * @param string $description Server description (site host).
	 * @return array
	 */
	private static function server_object( $description ) {
		$server = array(
			'url'         => self::server_url(),
			'description' => $description,
		);
		if ( self::uses_query_rest_route( $server['url'] ) ) {
			$server['description']        .= ' (plain permalinks: the route is in the rest_route query parameter, so join operation query parameters with &)';
			$server['x-rest-route-style'] = 'query';
		}
		return $server;
	}

	/** This site's plugin REST base, as advertised in `servers`. */
	private static function server_url() {
		return trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE;
	}

	/**
	 * @param array    $handlers  Route handlers.
	 * @param string[] $path_vars Path variable => integer|string, captured from the route pattern (#120).
	 * @param string   $path      OpenAPI path, e.g. /content/snapshots/{id}.
	 * @param array    $catalog   Tools catalog keyed by "METHOD /path".
	 * @param array    $used_ids  operationIds already taken (updated).
	 */
	private static function collect_operations( $handlers, array $path_vars, $path, array $catalog, array &$used_ids ) {
		$ops = array();
		foreach ( $handlers as $h ) {
			if ( ! is_array( $h ) ) {
				continue;
			}
			$methods = array();
			if ( isset( $h['methods'] ) ) {
				foreach ( (array) $h['methods'] as $m => $on ) {
					if ( $on ) {
						$methods[ strtolower( $m ) ] = true;
					}
				}
			}
			$args = isset( $h['args'] ) && is_array( $h['args'] ) ? $h['args'] : array();
			foreach ( array_keys( $methods ) as $method ) {
				$tool = isset( $catalog[ strtoupper( $method ) . ' ' . $path ] ) ? $catalog[ strtoupper( $method ) . ' ' . $path ] : null;
				$op   = array(
					'operationId' => self::operation_id( $method, $path, $tool, $used_ids ),
					'summary'     => self::summary( $h, $method, $path, $tool ),
					'description' => self::description( $h, $tool ),
					'tags'        => array( self::tag( $path ) ),
				);
				$body = in_array( $method, array( 'post', 'put', 'patch' ), true );
				list( $parameters, $request_body ) = self::args_to_parameters( $args, $body, $path_vars );
				if ( ! empty( $parameters ) ) {
					$op['parameters'] = $parameters;
				}
				if ( null !== $request_body ) {
					$op['requestBody'] = $request_body;
				}
				$op['responses'] = self::responses( $tool, $method, $path );
				if ( '/tools' === $path && 'get' === $method ) {
					$op = self::describe_tools_list( $op );
				}
				if ( '/mcp' === $path && 'post' === $method ) {
					$op = self::describe_mcp( $op );
				} elseif ( '/mcp' === $path ) {
					$op = self::describe_mcp_not_allowed( $op );
				}
				if ( isset( $h['permission_callback'] ) && '__return_true' === $h['permission_callback'] ) {
					// Public route: no credentials needed.
					$op['security'] = array();
				}
				$ops[ $method ] = $op;
			}
		}
		return $ops;
	}

	/**
	 * POST /mcp reads a JSON-RPC 2.0 message from the raw body, so the route
	 * declares no args; describe the envelope here (API-16).
	 *
	 * @param array $op Operation object.
	 * @return array
	 */
	private static function describe_mcp( array $op ) {
		$id       = array(
			'oneOf' => array(
				array( 'type' => 'string' ),
				array( 'type' => 'integer' ),
			),
		);
		$version  = array(
			'type' => 'string',
			'enum' => array( '2.0' ),
		);
		$reply    = array(
			'type'       => 'object',
			'required'   => array( 'jsonrpc' ),
			'properties' => array(
				'jsonrpc' => $version,
				'id'      => array( 'description' => 'The request id; null when it could not be read.' ),
				'result'  => array( 'type' => 'object' ),
				'error'   => array(
					'type'       => 'object',
					'properties' => array(
						'code'    => array( 'type' => 'integer' ),
						'message' => array( 'type' => 'string' ),
						'data'    => array( 'type' => 'object' ),
					),
				),
			),
		);
		$response = array( 'application/json' => array( 'schema' => $reply ) );

		$op['description'] = 'Model Context Protocol over HTTP: one JSON-RPC 2.0 message per request, or a JSON-RPC batch (an array of up to ' . AI_Site_Connector_MCP_Server::MAX_BATCH . ' messages, answered with an array) under protocol versions ' . implode( ' and ', AI_Site_Connector_MCP_Server::BATCH_PROTOCOL_VERSIONS ) . ' only; newer versions removed batching. Methods: ' . implode( ', ', AI_Site_Connector_MCP_Server::METHODS ) . '. A message without an id is a notification. A request from a browser Origin that is not allowed is refused with HTTP 403 (asc_mcp_origin_forbidden).';
		$message           = array(
			'type'       => 'object',
			'required'   => array( 'jsonrpc', 'method' ),
			'properties' => array(
				'jsonrpc' => $version,
				'id'      => $id,
				'method'  => array(
					'type'        => 'string',
					'description' => 'One of the methods above, or a notification such as notifications/initialized.',
					'example'     => 'tools/call',
				),
				'params'  => array(
					'type'        => 'object',
					'description' => 'Method parameters. tools/call takes name and arguments; resources/read takes uri; prompts/get takes name and arguments; completion/complete takes ref and argument.',
				),
			),
		);
		$op['parameters']  = array(
			array(
				'name'        => 'MCP-Protocol-Version',
				'in'          => 'header',
				'required'    => false,
				'description' => 'Protocol version negotiated by initialize. An unsupported value gets HTTP 400.',
				'schema'      => array(
					'type' => 'string',
					'enum' => AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS,
				),
			),
		);
		$op['requestBody'] = array(
			'required' => true,
			'content'  => array(
				'application/json' => array(
					'schema' => array(
						'oneOf' => array(
							$message,
							array(
								'type'        => 'array',
								'description' => 'JSON-RPC batch; only when MCP-Protocol-Version is ' . implode( ' or ', AI_Site_Connector_MCP_Server::BATCH_PROTOCOL_VERSIONS ) . ' (or absent). initialize may not be batched.',
								'minItems'    => 1,
								'maxItems'    => AI_Site_Connector_MCP_Server::MAX_BATCH,
								'items'       => $message,
							),
						),
					),
				),
			),
		);

		$op['responses']['200'] = array(
			'description' => 'JSON-RPC response (an array of responses for a batch). Protocol errors arrive here as error; tool failures as result.isError.',
			'content'     => array(
				'application/json' => array(
					'schema' => array(
						'oneOf' => array(
							$reply,
							array(
								'type'  => 'array',
								'items' => $reply,
							),
						),
					),
				),
				// FEAT-30: with a list_changed notification pending, the same
				// reply arrives as an SSE stream (R18API-03).
				'text/event-stream' => array(
					'schema' => array(
						'type'        => 'string',
						'description' => 'Server-Sent Events, sent when a notifications/*/list_changed message is pending for this Application Password: one "event: message" per notification, then one carrying the JSON-RPC response, each with a single data: line of JSON.',
					),
				),
			),
		);
		$op['responses']['202'] = array( 'description' => 'Notification or client response accepted; no body.' );
		$op['responses']['400'] = array(
			'description' => 'Unsupported MCP-Protocol-Version, as a JSON-RPC error.',
			'content'     => $response,
		);
		$op['responses']['403'] = array(
			'description' => 'Refused: a browser Origin that is not allowed (asc_mcp_origin_forbidden), or a capability, route scope, IP allowlist or expiry.',
			'content'     => array( 'application/json' => array( 'schema' => array( '$ref' => '#/components/schemas/Error' ) ) ),
		);
		return $op;
	}

	/**
	 * GET and DELETE /mcp always answer 405 with Allow: POST (no SSE stream,
	 * no sessions), never 200 (R18API-03). Authentication and connector
	 * errors still apply.
	 *
	 * @param array $op Operation object.
	 * @return array
	 */
	private static function describe_mcp_not_allowed( array $op ) {
		unset( $op['responses']['200'] );
		$op['responses']['405'] = array(
			'description' => 'Always: this MCP endpoint accepts POST only (asc_mcp_method_not_allowed). It offers no SSE stream (GET) and no sessions to terminate (DELETE).',
			'headers'     => array(
				// Core's rest_send_allow_header() rewrites the handler's Allow: POST
				// to every method the route registers for the caller.
				'Allow' => array(
					'description' => 'Includes POST, the only method that does not answer 405. WordPress may also list GET and DELETE, the methods this route registers.',
					'schema'      => array(
						'type'    => 'string',
						'example' => 'POST, GET, DELETE',
					),
				),
			),
			'content'     => array( 'application/json' => array( 'schema' => array( '$ref' => '#/components/schemas/Error' ) ) ),
		);
		ksort( $op['responses'] );
		return $op;
	}

	/**
	 * Stable, unique operationId: the tools-catalog name when the route is a
	 * tool (e.g. update_content), else method + path (e.g. get_openapi_json).
	 */
	private static function operation_id( $method, $path, $tool, array &$used ) {
		$id = $tool ? (string) $tool['name'] : $method . '_' . trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $path ) ), '_' );
		if ( isset( $used[ $id ] ) ) {
			$id .= '_' . $method;
		}
		$used[ $id ] = true;
		return $id;
	}

	private static function summary( array $h, $method, $path, $tool ) {
		if ( ! empty( $h['summary'] ) ) {
			return (string) $h['summary'];
		}
		if ( $tool && ! empty( $tool['title'] ) ) {
			return (string) $tool['title'];
		}
		if ( $tool && ! empty( $tool['mcp']['title'] ) ) {
			return (string) $tool['mcp']['title'];
		}
		if ( $tool ) {
			$first = preg_split( '/(?<=\.)\s|:\s/', (string) $tool['description'], 2 );
			return rtrim( (string) $first[0], '.' );
		}
		$known = array(
			'/mcp'                          => 'MCP JSON-RPC endpoint',
			'/openapi.json'                 => 'This OpenAPI document',
			'/tools'                        => 'Tool catalog with per-tool allow state',
			'/posts'                        => 'Recent posts (legacy list)',
			'/pages'                        => 'Pages (legacy list)',
			'/credentials/rotate-password'  => 'Rotate an Application Password',
			'/connection-pack/{token}'      => 'One-time connection-pack download',
		);
		return isset( $known[ $path ] ) ? $known[ $path ] : strtoupper( $method ) . ' ' . $path;
	}

	/**
	 * GET /tools response shape. last_successful_request is admin
	 * operational data and is only present for manage_options callers
	 * (R21SEC-03).
	 *
	 * @param array $op Operation.
	 * @return array
	 */
	private static function describe_tools_list( array $op ) {
		$op['responses']['200']['content'] = array(
			'application/json' => array(
				'schema' => array(
					'type'       => 'object',
					'required'   => array( 'tools', 'read_only_mode' ),
					'properties' => array(
						'tools'                   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'read_only_mode'          => array( 'type' => 'boolean' ),
						'last_successful_request' => array(
							'type'        => 'string',
							'description' => 'When the AI client last made a successful request. Only returned to administrators (manage_options).',
						),
					),
				),
			),
		);
		return $op;
	}

	private static function description( array $h, $tool ) {
		if ( ! empty( $h['description'] ) ) {
			return (string) $h['description'];
		}
		return $tool ? (string) $tool['description'] : '';
	}

	/** First path segment, e.g. /content/update => content. */
	private static function tag( $path ) {
		$parts = explode( '/', trim( $path, '/' ) );
		return '' !== $parts[0] ? (string) preg_replace( '/\.json$/', '', $parts[0] ) : 'root';
	}

	/**
	 * 200 with the tool's output schema when known, plus the error answers
	 * every route can give.
	 */
	private static function responses( $tool, $method = '', $path = '' ) {
		$schema = $tool && ! empty( $tool['output_schema'] ) ? self::to_openapi_schema( $tool['output_schema'] ) : array();
		$ok     = array( 'description' => 'OK' );
		if ( $schema ) {
			$ok['content'] = array( 'application/json' => array( 'schema' => $schema ) );
		}
		$out = array( '200' => $ok );
		$key   = strtoupper( (string) $method ) . ' ' . $path;
		$codes = self::COMMON_ERROR_CODES;
		if ( isset( self::EXTRA_ERROR_CODES[ $key ] ) ) {
			$codes = array_merge( $codes, self::EXTRA_ERROR_CODES[ $key ] );
		}
		sort( $codes );
		foreach ( $codes as $code ) {
			$out[ $code ] = array( '$ref' => '#/components/responses/' . self::ERROR_RESPONSES[ $code ] );
		}
		return $out;
	}

	/**
	 * Convert args declarations. Arguments captured by the route pattern
	 * are required `path` parameters (every template variable gets one,
	 * #120). For POST/PUT/PATCH the rest form a JSON requestBody (API-14);
	 * otherwise they are `query` parameters.
	 *
	 * @param array    $args      Route args.
	 * @param bool     $body      Whether the method carries a body.
	 * @param string[] $path_vars Path variable => integer|string.
	 * @return array { parameters[], requestBody|null }
	 */
	private static function args_to_parameters( array $args, $body, array $path_vars = array() ) {
		$path_types = $path_vars;
		$path_vars  = array_map( 'strval', array_keys( $path_vars ) );
		$out        = array();
		$seen       = array();
		$properties = array();
		$required   = array();
		foreach ( $args as $name => $spec ) {
			if ( ! is_array( $spec ) ) {
				continue;
			}
			$name   = (string) $name;
			$seen[] = $name;
			$schema = self::arg_schema( $spec );
			if ( ! in_array( $name, $path_vars, true ) && $body ) {
				$properties[ $name ] = $schema;
				if ( ! empty( $spec['required'] ) ) {
					$required[] = $name;
				}
				continue;
			}
			$in    = in_array( $name, $path_vars, true ) ? 'path' : 'query';
			$param = array(
				'name'     => $name,
				'in'       => $in,
				'required' => 'path' === $in || ! empty( $spec['required'] ),
			);
			$description = isset( $schema['description'] ) ? $schema['description'] : '';
			unset( $schema['description'] );
			if ( ! empty( $schema ) ) {
				$param['schema'] = $schema;
			}
			if ( isset( $schema['type'] ) && 'array' === $schema['type'] ) {
				// R23API-01: comma-separated (?a=1,2), which WordPress's array
				// sanitizer splits. explode=true (?a=1&a=2) would lose all but
				// the last value: PHP's query parser keeps only the last repeat.
				$param['style']   = 'form';
				$param['explode'] = false;
			}
			if ( '' !== $description ) {
				$param['description'] = $description;
			}
			$out[] = $param;
		}
		foreach ( array_diff( $path_vars, $seen ) as $name ) {
			$out[] = array(
				'name'     => (string) $name,
				'in'       => 'path',
				'required' => true,
				'schema'   => array( 'type' => $path_types[ $name ] ),
			);
		}
		$request_body = null;
		if ( $body && $properties ) {
			$schema = array(
				'type'       => 'object',
				'properties' => $properties,
			);
			if ( $required ) {
				$schema['required'] = $required;
			}
			$request_body = array(
				'required' => ! empty( $required ),
				'content'  => array( 'application/json' => array( 'schema' => $schema ) ),
			);
		}
		return array( $out, $request_body );
	}

	/**
	 * OpenAPI schema of one REST arg declaration.
	 */
	private static function arg_schema( array $spec ) {
		$schema = array();
		foreach ( array( 'type', 'default', 'enum', 'items', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'properties', 'description' ) as $key ) {
			if ( isset( $spec[ $key ] ) ) {
				$schema[ $key ] = $spec[ $key ];
			}
		}
		return self::to_openapi_schema( $schema );
	}

	/**
	 * JSON Schema (as used by WordPress and the tools catalog) to the
	 * OpenAPI 3.0 dialect: a type list with null becomes nullable, and an
	 * array without items gets the empty schema {}, because OpenAPI 3.0
	 * requires items on every array (R60API-01).
	 *
	 * @param array $schema Schema.
	 * @return array
	 */
	private static function to_openapi_schema( array $schema ) {
		if ( isset( $schema['type'] ) && is_array( $schema['type'] ) ) {
			$types = array_values( array_diff( $schema['type'], array( 'null' ) ) );
			if ( count( $types ) < count( $schema['type'] ) ) {
				$schema['nullable'] = true;
			}
			$schema['type'] = $types ? $types[0] : 'string';
		}
		if ( ! empty( $schema['items'] ) && is_array( $schema['items'] ) ) {
			$schema['items'] = self::to_openapi_schema( $schema['items'] );
		} elseif ( isset( $schema['type'] ) && 'array' === $schema['type'] && empty( $schema['items'] ) ) {
			// An object, not array(): an empty PHP array encodes as [].
			$schema['items'] = new stdClass();
		}
		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			foreach ( $schema['properties'] as $key => $prop ) {
				if ( is_array( $prop ) ) {
					$schema['properties'][ $key ] = self::to_openapi_schema( $prop );
				}
			}
		}
		return $schema;
	}

	/**
	 * Convert a WP route pattern like '/posts/(?P<id>\d+)' into the
	 * OpenAPI shape '/posts/{id}'.
	 */
	private static function route_to_openapi_path( $route ) {
		return preg_replace( '#\(\?P<([^>]+)>[^)]+\)#', '{$1}', $route );
	}
}
