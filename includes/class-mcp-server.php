<?php
/**
 * MCP HTTP transport — speaks JSON-RPC 2.0 over a single REST endpoint.
 *
 * Lets AI tools that support HTTP MCP (Claude Desktop / Cursor with the
 * appropriate config, plus any custom client) talk to this WordPress
 * install without needing a separate Node/Python MCP bridge.
 *
 * Endpoint: POST /wp-json/ai-site-connector/v1/mcp
 * Auth:     HTTP Basic Auth (Application Password), same as the rest
 *           of the plugin.
 *
 * Supported MCP methods: `initialize`, `tools/list`, `tools/call`,
 * `resources/list`, `resources/templates/list`, `resources/read`,
 * `prompts/list`, `prompts/get` (FEAT-12, includes/mcp/class-mcp-prompts.php),
 * `completion/complete` (R5API-29, includes/mcp/class-mcp-completions.php)
 * and `ping`. tools.listChanged and resources.listChanged are declared: see
 * includes/mcp/class-mcp-list-changed.php (FEAT-30).
 * GET (an SSE stream) and DELETE (session termination) get 405 with
 * Allow: POST, as Streamable HTTP asks of servers without them. A request
 * whose Origin header is not this site (or an origin added with the
 * ai_site_connector_mcp_allowed_origins filter) gets 403, against DNS
 * rebinding (API-28).
 * Notifications (messages without an id, e.g. notifications/initialized)
 * and client responses are acknowledged with 202 Accepted and no body.
 * The protocol version requested in `initialize` is echoed back when it is
 * in SUPPORTED_PROTOCOL_VERSIONS; later requests may carry an
 * MCP-Protocol-Version header, and an unsupported value gets HTTP 400.
 *
 * Tools exposed (call by name via tools/call): every entry of
 * AI_Site_Connector_REST_Controller::tools_catalog() with an `mcp` key (the
 * single source of truth shared with GET /tools, API-09), plus the core
 * /wp/v2 proxies in core_tools(): wp_list_posts, wp_list_pages,
 * wp_get_post, wp_create_post and wp_update_post, and the in-process read
 * tools of includes/mcp/class-mcp-read-tools.php (menus, revisions, blocks,
 * comments, users, patterns and template parts).
 *
 * Resources (FEAT-11, read-only, see resource_definitions()):
 * wp://site/manifest, wp://media/manifest and the template wp://post/{id}.
 * Each is read through its REST route, so the same permissions apply.
 *
 * Constants:
 *   AI_SITE_CONNECTOR_MCP_DISABLE — when true, the route is not registered.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_MCP_Server {

	const SERVER_NAME          = 'ai-site-connector';
	/** @deprecated Kept for back-compat; see SUPPORTED_PROTOCOL_VERSIONS. */
	const PROTOCOL_VERSION     = '2025-06-18';
	/** Newest first; the first entry answers clients asking for an unknown version. */
	const SUPPORTED_PROTOCOL_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );
	/** Revisions that allow JSON-RPC batches; 2025-06-18 removed them (R5API-09). */
	const BATCH_PROTOCOL_VERSIONS = array( '2025-03-26', '2024-11-05' );
	/** Most messages one JSON-RPC batch may carry. */
	const MAX_BATCH = 20;
	const JSONRPC_PARSE_ERROR  = -32700;
	const JSONRPC_INVALID_REQ  = -32600;
	const JSONRPC_METHOD_NF    = -32601;
	const JSONRPC_INVALID_PARM = -32602;
	const JSONRPC_INTERNAL     = -32603;
	/** MCP "resource not found" error code. */
	const JSONRPC_RESOURCE_NF  = -32002;
	/** Paginated MCP list methods (R21API-02); all are answered in one page. */
	const LIST_METHODS = array( 'tools/list', 'resources/list', 'resources/templates/list', 'prompts/list' );
	/** resources/read refused: 401/403 from the REST route (R17API-03). */
	const JSONRPC_ACCESS_DENIED = -32001;
	/** resources/read rate-limited or unavailable (429/503): retry later (R17API-03). */
	const JSONRPC_RETRY_LATER = -32003;

	/**
	 * JSON-RPC methods handle_message() answers. The OpenAPI /mcp operation
	 * lists these, and a unit test keeps them in step with the switch.
	 */
	const METHODS = array( 'initialize', 'ping', 'tools/list', 'tools/call', 'resources/list', 'resources/templates/list', 'resources/read', 'prompts/list', 'prompts/get', 'completion/complete' );

	/** Audit action for an unexpected PHP error per method; others use mcp_request_failed. */
	const FAILURE_ACTIONS = array(
		'tools/call'          => 'mcp_tool_failed',
		'resources/read'      => 'mcp_resource_failed',
		'prompts/get'         => 'mcp_prompt_failed',
		'completion/complete' => 'mcp_completion_failed',
	);

	/** orderby values wp_list_posts accepts (core may still refuse e.g. menu_order on posts). */
	const LIST_ORDERBY = array( 'date', 'modified', 'title', 'id', 'slug', 'author', 'parent', 'menu_order', 'relevance' );

	/**
	 * Seconds a future date must lead now (R15API-01): wp_insert_post
	 * publishes a future post dated less than a minute ahead, so allow
	 * that minute plus a margin for the request itself.
	 */
	const FUTURE_MIN_LEAD = 120;

	/** Statuses wp_create_post accepts (API-30). */
	const CREATE_STATUSES = array( 'draft', 'pending', 'private', 'publish', 'future' );

	/** Largest per_page wp_list_posts / wp_list_pages pass to core (core's own cap). */
	const LIST_MAX_PER_PAGE = 100;

	/**
	 * Post statuses WordPress registers by default, for the status enums
	 * when get_post_stati() is unavailable (outside a loaded WordPress).
	 */
	const DEFAULT_POST_STATI = array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit', 'request-pending', 'request-confirmed', 'request-failed', 'request-completed' );

	/** Fields wp_list_posts returns with compact=true (FEAT-07). */
	const COMPACT_FIELDS = array( 'id', 'title', 'status', 'link', 'modified' );

	/**
	 * HTTP method each core /wp/v2 proxy in core_tools() dispatches with
	 * (SEC-24). dispatched_scopes() turns these into route scopes, and a
	 * unit test fails when a core tool is missing here.
	 */
	const CORE_TOOL_METHODS = array(
		'wp_list_posts'  => 'GET',
		'wp_get_post'    => 'GET',
		'wp_create_post' => 'POST',
		'wp_update_post' => 'POST',
		'wp_list_pages'  => 'GET',
	);

	/**
	 * What the mcp_tool_called row names as its target (R18API-02), per
	 * tool: target_type => the argument holding that object's id. Only
	 * these arguments count: wp_delete_redirect's id is a redirect id and
	 * wp_upload_media's post_id is the parent post, so neither may be
	 * logged as the target post. A unit test fails when a tool with an id
	 * or post_id argument is missing here or in AUDIT_UNTARGETED_ARGS.
	 */
	const AUDIT_ARG_TARGETS = array(
		'wp_get_post'               => array( 'post', 'id' ),
		'wp_update_post'            => array( 'post', 'id' ),
		'wp_export_page'            => array( 'post', 'id' ),
		'wp_list_revisions'         => array( 'post', 'post_id' ),
		'wp_get_blocks'             => array( 'post', 'post_id' ),
		'wp_list_comments'          => array( 'post', 'post_id' ),
		'wp_update_content'         => array( 'post', 'post_id' ),
		'wp_list_content_snapshots' => array( 'post', 'post_id' ),
		'wp_rollback_content'       => array( 'post', 'post_id' ),
		'wp_trash_content'          => array( 'post', 'post_id' ),
		'wp_list_blocks'            => array( 'post', 'post_id' ),
		'wp_edit_block'             => array( 'post', 'post_id' ),
		'wp_acf_fields'             => array( 'post', 'post_id' ),
		'wp_delete_redirect'        => array( 'redirect', 'id' ),
	);

	/**
	 * Tools whose result names the object (R18API-02): target_type => path
	 * of result keys to its id. Checked before the arguments. Create tools
	 * return the id they made (0 on a dry run, which has no target).
	 */
	const AUDIT_RESULT_TARGETS = array(
		'wp_create_post'         => array( 'post', array( 'id' ) ),
		'wp_upload_media'        => array( 'attachment', array( 'attachment_id' ) ),
		'wp_upload_media_inline' => array( 'attachment', array( 'attachment_id' ) ),
		'wp_create_redirect'     => array( 'redirect', array( 'redirect', 'id' ) ),
	);

	/**
	 * Batch tools whose target is the item of a one-item result that did
	 * not fail (R18API-02): target_type => array( list key, id key ), the
	 * rule the tool's own audit row follows.
	 */
	const AUDIT_ITEM_TARGETS = array(
		'wp_update_media_metadata' => array( 'attachment', array( 'items', 'attachment_id' ) ),
	);

	/**
	 * Tools whose id-like argument is not the object the call acts on
	 * (R18API-02): an upload's post_id is the post it is attached to (the
	 * created attachment is the target), and wp_update_media_metadata's
	 * attachment_id is ignored when items is given.
	 */
	const AUDIT_UNTARGETED_ARGS = array( 'wp_upload_media', 'wp_upload_media_inline', 'wp_update_media_metadata' );

	/**
	 * Per-request memo of tool_definitions() and list_signature()
	 * (R18QA-04). handle() opens a scope for one HTTP request: the
	 * list_changed check, tools/list and tools/call share one catalog build
	 * instead of building it two or three times. Outside a scope (WP-CLI,
	 * the admin page, tests) nothing is memoized, and every request starts
	 * from a fresh build, so an upgrade or a newly registered post type or
	 * status still moves the signature on the next request.
	 *
	 * @var array{depth:int, defs:array|null, signature:string|null, builds:int}
	 */
	private static $definitions_memo = array(
		'depth'     => 0,
		'defs'      => null,
		'signature' => null,
		'builds'    => 0,
	);

	/**
	 * Catalogued tools that tools/call dispatched for the outermost
	 * handle() request (R20API-01): one name per call, so a batch lists
	 * every element. The usage tracker reads it with take_tool_calls()
	 * after the callback instead of re-parsing the body and rebuilding the
	 * catalog (R20API-02). The request object is held, not its id, so a
	 * later request cannot match a stale entry.
	 *
	 * @var array{request:WP_REST_Request|null, names:string[]}
	 */
	private static $tool_calls = array(
		'request' => null,
		'names'   => array(),
	);

	public static function register_hooks() {
		if ( defined( 'AI_SITE_CONNECTOR_MCP_DISABLE' ) && AI_SITE_CONNECTOR_MCP_DISABLE ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_accepted' ), 10, 3 );
		add_filter( 'rest_pre_serve_request', array( 'AI_Site_Connector_MCP_List_Changed', 'serve' ), 11, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'allow_invalid_json' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'add_auth_challenge' ), 10, 3 );
	}

	/**
	 * A 401 from the MCP route carries a WWW-Authenticate challenge (RFC 9110
	 * section 11.6.1), so MCP clients learn how to sign in: Basic with an
	 * Application Password, plus a Bearer challenge with the RFC 9728
	 * resource_metadata URL when OAuth is configured (API-29). Covers both
	 * the route's own 401 and core's failed-credential 401s.
	 *
	 * @param WP_HTTP_Response|mixed $response Response about to be served.
	 * @param WP_REST_Server|mixed   $server   Server.
	 * @param WP_REST_Request|mixed  $request  Request.
	 * @return WP_HTTP_Response|mixed
	 */
	public static function add_auth_challenge( $response, $server, $request ) {
		unset( $server );
		if ( ! ( $response instanceof WP_HTTP_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $response;
		}
		if ( 401 !== (int) $response->get_status() || ! self::is_mcp_route( $request->get_route() ) ) {
			return $response;
		}
		$response->header( 'WWW-Authenticate', AI_Site_Connector_Discovery::www_authenticate_header() );
		return $response;
	}

	/**
	 * WordPress rejects an application/json body it cannot parse with a
	 * rest_invalid_json 400 before any callback runs. On the MCP route the
	 * error is cleared so the permission callback still runs and handle()
	 * answers with the JSON-RPC parse error (-32700) clients expect.
	 *
	 * @param WP_REST_Response|WP_Error|null $response Result so far.
	 * @param array                          $handler  Route handler.
	 * @param WP_REST_Request                $request  Request.
	 * @return WP_REST_Response|WP_Error|null
	 */
	public static function allow_invalid_json( $response, $handler, $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) && 'rest_invalid_json' === $response->get_error_code() && $request instanceof WP_REST_Request && self::is_mcp_route( $request->get_route() ) ) {
			return null;
		}
		return $response;
	}

	/**
	 * Streamable HTTP: a 202 for a notification or client response has no
	 * body. WordPress would otherwise print "null", so the MCP route's
	 * 202 responses are marked served before the body is echoed (status and
	 * headers have already been sent at this point).
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Response about to be sent.
	 * @param WP_REST_Request  $request Request being served.
	 * @return bool
	 */
	public static function serve_accepted( $served, $result, $request ) {
		if ( $served || ! ( $result instanceof WP_HTTP_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $served;
		}
		if ( 202 === $result->get_status() && null === $result->get_data() && self::is_mcp_route( $request->get_route() ) ) {
			return true;
		}
		return $served;
	}

	private static function is_mcp_route( $route ) {
		// WordPress matches routes case-insensitively; so must this check.
		return strtolower( '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ) === strtolower( untrailingslashit( (string) $route ) );
	}

	public static function register_route() {
		register_rest_route(
			AI_SITE_CONNECTOR_REST_NAMESPACE,
			'/mcp',
			array(
				array(
					'methods'             => array( 'POST' ),
					'callback'            => array( __CLASS__, 'handle' ),
					// Auth is handled by core Basic Auth + Application Password.
					// We just require an authenticated user with REST access.
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				array(
					// No server-to-client SSE stream and no sessions to end.
					'methods'             => array( 'GET', 'DELETE' ),
					'callback'            => array( __CLASS__, 'method_not_allowed' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
					'summary'             => 'Not supported: 405 (no SSE stream, no sessions)',
				),
			)
		);
	}

	/**
	 * GET and DELETE on the MCP endpoint: 405 with Allow: POST.
	 *
	 * @return WP_REST_Response
	 */
	public static function method_not_allowed() {
		$res = new WP_REST_Response(
			array(
				'code'    => 'asc_mcp_method_not_allowed',
				'message' => 'This MCP endpoint accepts POST only: it offers no SSE stream (GET) and no sessions to terminate (DELETE).',
				'data'    => array( 'status' => 405 ),
			),
			405
		);
		$res->header( 'Allow', 'POST' );
		return $res;
	}

	/**
	 * Whether a request's Origin header may reach the MCP endpoint: absent
	 * (non-browser clients), or one of this site's own origins, or one added
	 * with the ai_site_connector_mcp_allowed_origins filter.
	 *
	 * @param string|null $origin Origin header value.
	 * @return bool
	 */
	public static function origin_allowed( $origin ) {
		if ( null === $origin || '' === trim( (string) $origin ) ) {
			return true;
		}
		$wanted = self::normalize_origin( $origin );
		if ( '' === $wanted ) {
			// "null" (sandboxed frames, file://) and anything unparsable.
			return false;
		}
		$allowed = array();
		foreach ( array( home_url(), site_url() ) as $url ) {
			$allowed[] = self::normalize_origin( $url );
		}
		/**
		 * Extra browser origins allowed to call the MCP endpoint, e.g. a
		 * web-based MCP client on another host. Requests without an Origin
		 * header (desktop and server clients) are never affected.
		 *
		 * @param string[] $origins Origins such as https://client.example.com.
		 */
		foreach ( (array) apply_filters( 'ai_site_connector_mcp_allowed_origins', array() ) as $extra ) {
			$allowed[] = self::normalize_origin( $extra );
		}
		return in_array( $wanted, array_filter( $allowed ), true );
	}

	/**
	 * scheme://host[:port] in lowercase, with the default port dropped;
	 * '' when the value has no http(s) scheme and host.
	 *
	 * @param mixed $url URL or origin.
	 * @return string
	 */
	private static function normalize_origin( $url ) {
		$parts = is_string( $url ) ? wp_parse_url( trim( $url ) ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		return $scheme . '://' . strtolower( $parts['host'] ) . ( $port ? ':' . $port : '' );
	}

	/**
	 * @param WP_REST_Request|null $request Request (null in older callers).
	 * @return true|WP_Error
	 */
	public static function permission( $request = null ) {
		// Defence in depth behind the REST gate: several MCP tools dispatch
		// straight to core /wp/v2 routes.
		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return new WP_Error( 'ai_site_connector_disabled', __( 'AI Site Connector is disabled on this site by an administrator.', 'ai-site-connector' ), array( 'status' => 503 ) );
		}
		if ( $request instanceof WP_REST_Request && ! self::origin_allowed( $request->get_header( 'origin' ) ) ) {
			return new WP_Error( 'asc_mcp_origin_forbidden', __( 'This Origin may not call the MCP endpoint.', 'ai-site-connector' ), array( 'status' => 403 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'MCP requires authentication (Basic Auth with an Application Password).', 'ai-site-connector' ), array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Answer one MCP HTTP request (a message or a batch).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ) {
		if ( 0 === self::$definitions_memo['depth'] ) {
			self::$tool_calls = array(
				'request' => $request,
				'names'   => array(),
			);
		}
		++self::$definitions_memo['depth'];
		try {
			return self::handle_body( $request );
		} finally {
			--self::$definitions_memo['depth'];
			if ( 0 === self::$definitions_memo['depth'] ) {
				self::$definitions_memo['defs']      = null;
				self::$definitions_memo['signature'] = null;
			}
		}
	}

	/**
	 * Names of the catalogued tools tools/call dispatched while handle()
	 * answered $request, one per call (a batch can list several, or the
	 * same name twice). Clears the record, so each request is counted
	 * once. Empty for any other request.
	 *
	 * @param WP_REST_Request $request Request handle() answered.
	 * @return string[]
	 */
	public static function take_tool_calls( WP_REST_Request $request ) {
		if ( self::$tool_calls['request'] !== $request ) {
			return array();
		}
		$names            = self::$tool_calls['names'];
		self::$tool_calls = array(
			'request' => null,
			'names'   => array(),
		);
		return $names;
	}

	/**
	 * How many times tool_definitions() built the catalog since the class
	 * loaded. For tests (R18QA-04).
	 *
	 * @return int
	 */
	public static function definitions_builds() {
		return (int) self::$definitions_memo['builds'];
	}

	/**
	 * handle() inside its memo scope.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	private static function handle_body( WP_REST_Request $request ) {
		$raw = $request->get_body();
		$msg = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_REST_Response( self::jsonrpc_error( null, self::JSONRPC_PARSE_ERROR, 'Parse error' ), 200 );
		}
		if ( ! is_array( $msg ) ) {
			// Valid JSON that is neither a message object nor a batch (5,
			// "x", true, null): -32700 is only for invalid JSON (R14API-05).
			return new WP_REST_Response( self::jsonrpc_error( null, self::JSONRPC_INVALID_REQ, 'Invalid Request: the body must be a JSON-RPC message object or a batch array' ), 200 );
		}
		if ( self::is_batch_body( $raw, $msg ) ) {
			return self::handle_batch( $request, $msg );
		}
		return self::handle_message( $request, $msg, true );
	}

	/**
	 * Whether a decoded body is a JSON-RPC batch (a JSON array, even an
	 * empty one) rather than a single message object.
	 *
	 * @param string $raw Raw body.
	 * @param array  $msg Decoded body.
	 * @return bool
	 */
	private static function is_batch_body( $raw, array $msg ) {
		return self::is_list( $msg ) && '[' === substr( ltrim( (string) $raw ), 0, 1 );
	}

	/**
	 * Rate-limit weight of an MCP HTTP request (R5API-09): one per batch
	 * element (at most MAX_BATCH), so a batch costs what its messages
	 * would cost sent one by one; 1 for anything else.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int
	 */
	public static function request_weight( WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( '[' !== substr( ltrim( $raw ), 0, 1 ) ) {
			return 1;
		}
		$msg = json_decode( $raw, true );
		return is_array( $msg ) && self::is_list( $msg ) ? max( 1, min( count( $msg ), self::MAX_BATCH ) ) : 1;
	}

	/**
	 * A JSON-RPC batch (R5API-09). Protocol revisions 2024-11-05 and
	 * 2025-03-26 allow them; 2025-06-18 removed batching, so a client that
	 * declared a newer version in MCP-Protocol-Version gets one Invalid
	 * Request. Without the header the server assumes 2025-03-26, as the
	 * Streamable HTTP transport specifies. Each element goes through
	 * handle_message(), so tool calls are permission-checked and audited
	 * one by one; the request is rate-limited by its element count (see
	 * request_weight()). Notifications and client responses get no entry;
	 * a batch of only those is answered 202 with no body.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param array           $batch   Decoded batch (a list).
	 * @return WP_REST_Response
	 */
	private static function handle_batch( WP_REST_Request $request, array $batch ) {
		$header = $request->get_header( 'mcp_protocol_version' );
		if ( null !== $header && '' !== $header && ! in_array( (string) $header, self::BATCH_PROTOCOL_VERSIONS, true ) ) {
			if ( ! in_array( (string) $header, self::SUPPORTED_PROTOCOL_VERSIONS, true ) ) {
				return new WP_REST_Response(
					self::jsonrpc_error(
						null,
						self::JSONRPC_INVALID_REQ,
						'Unsupported MCP-Protocol-Version: ' . sanitize_text_field( (string) $header ),
						array( 'supported' => self::SUPPORTED_PROTOCOL_VERSIONS )
					),
					400
				);
			}
			return new WP_REST_Response(
				self::jsonrpc_error(
					null,
					self::JSONRPC_INVALID_REQ,
					'Invalid Request: JSON-RPC batches are not supported in MCP protocol version ' . sanitize_text_field( (string) $header ),
					array( 'batch_protocol_versions' => self::BATCH_PROTOCOL_VERSIONS )
				),
				200
			);
		}
		if ( array() === $batch ) {
			return new WP_REST_Response( self::jsonrpc_error( null, self::JSONRPC_INVALID_REQ, 'Invalid Request: empty batch' ), 200 );
		}
		if ( count( $batch ) > self::MAX_BATCH ) {
			return new WP_REST_Response(
				self::jsonrpc_error( null, self::JSONRPC_INVALID_REQ, 'Invalid Request: a batch may hold at most ' . self::MAX_BATCH . ' messages', array( 'max_batch' => self::MAX_BATCH ) ),
				200
			);
		}

		// One list_changed check per HTTP reply, not per element: observe()
		// starts a fresh queue each call and would drop an earlier element's
		// notification. A batch that re-lists tools or resources just
		// records that list.
		if ( class_exists( 'AI_Site_Connector_MCP_List_Changed' ) ) {
			$methods = array();
			foreach ( $batch as $msg ) {
				// Only requests handle_message() will execute: not batched
				// initialize, not malformed messages.
				if ( is_array( $msg ) && isset( $msg['jsonrpc'], $msg['method'] ) && '2.0' === $msg['jsonrpc'] && is_string( $msg['method'] ) && '' !== $msg['method'] && 'initialize' !== $msg['method'] && array_key_exists( 'id', $msg ) && self::is_valid_id( $msg['id'] ) ) {
					$methods[] = self::observed_method( $msg['method'], isset( $msg['params'] ) && is_array( $msg['params'] ) ? $msg['params'] : array() );
				}
			}
			if ( $methods ) {
				AI_Site_Connector_MCP_List_Changed::observe( $request, $methods );
			}
		}

		$out = array();
		foreach ( $batch as $msg ) {
			if ( ! is_array( $msg ) || ( array() !== $msg && self::is_list( $msg ) ) ) {
				$out[] = self::jsonrpc_error( null, self::JSONRPC_INVALID_REQ, 'Invalid Request' );
				continue;
			}
			if ( isset( $msg['method'] ) && 'initialize' === $msg['method'] && array_key_exists( 'id', $msg ) ) {
				// 2025-03-26: the initialize request MUST NOT be part of a batch.
				$out[] = self::jsonrpc_error( self::is_valid_id( $msg['id'] ) ? $msg['id'] : null, self::JSONRPC_INVALID_REQ, 'Invalid Request: initialize must not be part of a JSON-RPC batch' );
				continue;
			}
			$res  = self::handle_message( $request, $msg, false );
			$data = $res->get_data();
			if ( 202 === $res->get_status() || ! is_array( $data ) ) {
				continue;
			}
			$out[] = $data;
		}
		return $out ? new WP_REST_Response( $out, 200 ) : self::accepted();
	}

	/**
	 * One JSON-RPC message (a request, notification or client response).
	 *
	 * @param WP_REST_Request $request Request (headers).
	 * @param array           $msg     Decoded message.
	 * @param bool            $observe Whether to run the list_changed check (false inside a batch, which runs it once).
	 * @return WP_REST_Response
	 */
	private static function handle_message( WP_REST_Request $request, array $msg, $observe ) {
		$has_id   = array_key_exists( 'id', $msg );
		$valid_id = ! $has_id || self::is_valid_id( $msg['id'] );
		// An id that is not a string or an integer cannot be echoed back
		// (R5API-28): the error reply carries id null, as JSON-RPC requires
		// when the request id cannot be determined.
		$id = $has_id && $valid_id ? $msg['id'] : null;
		if ( empty( $msg['jsonrpc'] ) || '2.0' !== $msg['jsonrpc'] ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_REQ, 'Invalid Request' ), 200 );
		}
		if ( empty( $msg['method'] ) ) {
			// A client's response to a server request: nothing to answer.
			// A client error response may carry id null (JSON-RPC 5.1).
			if ( $has_id && ( $valid_id || null === $msg['id'] ) && ( array_key_exists( 'result', $msg ) || array_key_exists( 'error', $msg ) ) ) {
				return self::accepted();
			}
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_REQ, 'Invalid Request' ), 200 );
		}
		if ( ! $valid_id ) {
			return new WP_REST_Response( self::jsonrpc_error( null, self::JSONRPC_INVALID_REQ, 'Invalid Request: id must be a string or an integer' ), 200 );
		}
		if ( ! is_string( $msg['method'] ) ) {
			// R15API-04: JSON-RPC 2.0 requires a string method. An array
			// would raise an Array to string conversion warning (printed
			// ahead of the JSON body with WP_DEBUG_DISPLAY) and a number
			// would get -32601; both are malformed requests.
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_REQ, 'Invalid Request: method must be a string' ), 200 );
		}

		$method = $msg['method'];
		$params = isset( $msg['params'] ) && is_array( $msg['params'] ) ? $msg['params'] : array();

		if ( 'initialize' !== $method ) {
			$header = $request->get_header( 'mcp_protocol_version' );
			if ( null !== $header && '' !== $header && ! in_array( (string) $header, self::SUPPORTED_PROTOCOL_VERSIONS, true ) ) {
				return new WP_REST_Response(
					self::jsonrpc_error(
						$id,
						self::JSONRPC_INVALID_REQ,
						'Unsupported MCP-Protocol-Version: ' . sanitize_text_field( (string) $header ),
						array( 'supported' => self::SUPPORTED_PROTOCOL_VERSIONS )
					),
					400
				);
			}
		}

		// Notifications (no id) never get a JSON-RPC response.
		if ( ! $has_id ) {
			return self::accepted();
		}
		if ( $observe && class_exists( 'AI_Site_Connector_MCP_List_Changed' ) ) {
			AI_Site_Connector_MCP_List_Changed::observe( $request, self::observed_method( $method, $params ) );
		}

		try {
			return self::dispatch_method( $id, $method, $params );
		} catch ( Throwable $e ) {
			// R14API-02: a PHP Error or exception outside handle_tool_call()'s
			// own catch (resources/read, prompts/get, completion/complete,
			// ...) is still a JSON-RPC reply with an audit row, not a fatal
			// HTML 500.
			return self::internal_failure( $id, $method, $params, $e );
		}
	}

	/**
	 * Whether a list request carries a cursor this server never issued
	 * (R21API-02): anything but an absent, null or empty-string cursor.
	 * A JSON null means "not provided", as in validate_arguments(), so a
	 * client that sends unset optional fields as null still gets page one
	 * (R27API-01).
	 *
	 * @param string $method Method name.
	 * @param array  $params Params.
	 * @return bool
	 */
	private static function rejects_cursor( $method, array $params ) {
		return in_array( $method, self::LIST_METHODS, true ) && isset( $params['cursor'] ) && '' !== $params['cursor'];
	}

	/**
	 * The method list_changed observation should see. A list request whose
	 * cursor is rejected returns no list, so it must not record the list as
	 * fetched; it counts as any other request (an empty label).
	 *
	 * @param string $method Method name.
	 * @param array  $params Params.
	 * @return string
	 */
	private static function observed_method( $method, array $params ) {
		return self::rejects_cursor( $method, $params ) ? '' : $method;
	}

	/**
	 * Answer one JSON-RPC request (id present, headers checked).
	 *
	 * @param mixed  $id     JSON-RPC id.
	 * @param string $method Method name.
	 * @param array  $params Params.
	 * @return WP_REST_Response
	 */
	private static function dispatch_method( $id, $method, array $params ) {
		// R21API-02: this server returns every list in one page and never
		// issues a nextCursor, so any cursor a client sends is unknown.
		// MCP pagination says invalid cursors SHOULD get -32602 rather
		// than a silent first page the client may merge as a duplicate.
		if ( self::rejects_cursor( $method, $params ) ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, 'Invalid params: unknown cursor' ), 200 );
		}
		switch ( $method ) {
			case 'initialize':
				return new WP_REST_Response( self::jsonrpc_result( $id, self::initialize( $params ) ), 200 );
			case 'ping':
				return new WP_REST_Response( self::jsonrpc_result( $id, (object) array() ), 200 );
			case 'tools/list':
				return new WP_REST_Response( self::jsonrpc_result( $id, array( 'tools' => self::tools_descriptors() ) ), 200 );
			case 'tools/call':
				return self::handle_tool_call( $id, $params );
			case 'resources/list':
				return new WP_REST_Response( self::jsonrpc_result( $id, array( 'resources' => self::resources_list() ) ), 200 );
			case 'resources/templates/list':
				return new WP_REST_Response( self::jsonrpc_result( $id, array( 'resourceTemplates' => self::resource_templates_list() ) ), 200 );
			case 'resources/read':
				return self::handle_resource_read( $id, $params );
			case 'prompts/list':
				return new WP_REST_Response( self::jsonrpc_result( $id, array( 'prompts' => AI_Site_Connector_MCP_Prompts::list_prompts() ) ), 200 );
			case 'prompts/get':
				$prompt = AI_Site_Connector_MCP_Prompts::get_prompt( isset( $params['name'] ) ? $params['name'] : null, isset( $params['arguments'] ) ? $params['arguments'] : array() );
				if ( is_wp_error( $prompt ) ) {
					return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, $prompt->get_error_message(), $prompt->get_error_data() ), 200 );
				}
				return new WP_REST_Response( self::jsonrpc_result( $id, $prompt ), 200 );
			case 'completion/complete':
				return self::handle_completion( $id, $params );
			default:
				return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_METHOD_NF, 'Method not found: ' . $method ), 200 );
		}
	}

	/**
	 * -32603 reply plus an audit row for a Throwable that escaped a method
	 * handler, as handle_tool_call() does for tools (API-06). Neither the
	 * client nor the audit message (which webhooks forward) gets the
	 * exception text, only an error id; the detail stays in the local
	 * row's meta (SEC2-16).
	 *
	 * @param mixed     $id     JSON-RPC id.
	 * @param string    $method Method name.
	 * @param array     $params Params.
	 * @param Throwable $e      What was thrown.
	 * @return WP_REST_Response
	 */
	private static function internal_failure( $id, $method, array $params, Throwable $e ) {
		$error_id = bin2hex( random_bytes( 6 ) );
		$method   = substr( sanitize_text_field( $method ), 0, 100 );
		$action   = isset( self::FAILURE_ACTIONS[ $method ] ) ? self::FAILURE_ACTIONS[ $method ] : 'mcp_request_failed';
		$meta     = array(
			'error_id' => $error_id,
			'method'   => $method,
			'class'    => get_class( $e ),
			'detail'   => substr( (string) $e->getMessage(), 0, 1000 ),
			'where'    => basename( (string) $e->getFile() ) . ':' . (int) $e->getLine(),
		);
		if ( 'resources/read' === $method && isset( $params['uri'] ) && is_string( $params['uri'] ) ) {
			$meta['uri'] = substr( sanitize_text_field( $params['uri'] ), 0, 200 );
		}
		$args = array(
			'message' => sprintf(
				'MCP request %1$s failed (error id %2$s).',
				$method,
				$error_id
			),
			'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
			'meta'    => $meta,
		);
		if ( 'tools/call' === $method && isset( $params['name'] ) && is_string( $params['name'] ) ) {
			$args['tool'] = substr( sanitize_text_field( $params['name'] ), 0, 100 );
		}
		AI_Site_Connector_Audit_Log::record( $action, $args );
		return new WP_REST_Response(
			self::jsonrpc_error(
				$id,
				self::JSONRPC_INTERNAL,
				'Internal error (error id ' . $error_id . '). An administrator can find the details in the AI Site Connector audit log.',
				array( 'error_id' => $error_id )
			),
			200
		);
	}

	/**
	 * Whether a JSON-RPC request id is one MCP allows: a string or an
	 * integer, never null, a float, a boolean, an array or an object
	 * (R5API-28).
	 *
	 * @param mixed $id Decoded id.
	 * @return bool
	 */
	private static function is_valid_id( $id ) {
		return is_string( $id ) || is_int( $id );
	}

	/**
	 * 202 Accepted with no body, for notifications and client responses.
	 *
	 * @return WP_REST_Response
	 */
	private static function accepted() {
		return new WP_REST_Response( null, 202 );
	}

	/**
	 * The protocol version to answer an initialize request with: the
	 * client's own when supported, otherwise the newest this server speaks.
	 *
	 * @param mixed $requested Client protocolVersion.
	 * @return string
	 */
	public static function negotiate_protocol_version( $requested ) {
		if ( is_string( $requested ) && in_array( $requested, self::SUPPORTED_PROTOCOL_VERSIONS, true ) ) {
			return $requested;
		}
		return self::SUPPORTED_PROTOCOL_VERSIONS[0];
	}

	private static function initialize( $params ) {
		return array(
			'protocolVersion' => self::negotiate_protocol_version( isset( $params['protocolVersion'] ) ? $params['protocolVersion'] : null ),
			'serverInfo'      => array(
				'name'    => self::SERVER_NAME,
				'version' => defined( 'AI_SITE_CONNECTOR_VERSION' ) ? AI_SITE_CONNECTOR_VERSION : '0',
			),
			'capabilities'    => array(
				// Sent on the next reply after access changes (FEAT-30).
				'tools'       => array( 'listChanged' => true ),
				// Filtered by the same access state as tools (R16API-04).
				'resources'   => array(
					'subscribe'   => false,
					'listChanged' => true,
				),
				'prompts'     => array( 'listChanged' => false ),
				// completion/complete for prompt arguments and wp://post/{id} (R5API-29).
				'completions' => (object) array(),
			),
			'instructions'    => self::instructions(),
		);
	}

	/**
	 * initialize instructions (API-35): which site this is, whether this
	 * credential can write at all, and the dry-run-then-apply flow, so an
	 * agent does not have to discover them by trial and error.
	 *
	 * @return string
	 */
	public static function instructions() {
		$lines = array();
		$name  = function_exists( 'get_bloginfo' ) ? html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) : '';
		$name  = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $name ) );
		$name  = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
		$url   = function_exists( 'home_url' ) ? home_url( '/' ) : '';
		if ( '' !== $name || '' !== $url ) {
			$lines[] = trim( sprintf( 'WordPress site "%s" %s', '' !== $name ? $name : $url, '' !== $name && '' !== $url ? '(' . $url . ')' : '' ) ) . ', exposed via AI Site Connector.';
		} else {
			$lines[] = 'WordPress site exposed via AI Site Connector.';
		}
		$lines[] = 'Use tools/list to discover operations; a tool this credential cannot use is marked UNAVAILABLE (or DRY RUNS ONLY) in its description and _meta.';
		$lines[] = 'Read-only site context (site manifest, media manifest, wp://post/{id}) is also available through resources/list and resources/templates/list.';
		if ( class_exists( 'AI_Site_Connector_Permissions' ) && function_exists( 'rest_get_server' ) ) {
			// R24API-02: dry runs need read_content (R22SEC-04), so only
			// promise them when that switch is on.
			$can_dry = AI_Site_Connector_Permissions::can( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
			if ( AI_Site_Connector_Permissions::is_read_only() ) {
				$lines[] = $can_dry
					? 'READ-ONLY MODE is on for this site: every write tool is refused and content updates only dry-run. Do not retry writes; an administrator must turn read-only mode off.'
					: 'READ-ONLY MODE is on for this site: every write tool is refused, and content tools are unavailable because read_content is off too (dry runs need it). Do not retry; an administrator must change these settings.';
			} elseif ( ! AI_Site_Connector_Permissions::can( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT ) ) {
				$lines[] = $can_dry
					? 'Content writes are off for this credential (write_content permission): wp_update_content and wp_rollback_content only dry-run, and wp_create_post and wp_update_post are refused.'
					: 'Content writes are off for this credential (write_content permission) and read_content is off too: wp_update_content, wp_rollback_content, wp_create_post and wp_update_post are unavailable, dry runs included.';
			}
		}
		$lines[] = 'Safe edit flow: read with wp_get_post (content.raw keeps block markup); preview with wp_update_content, whose dry_run defaults to true and returns a diff; apply by repeating the same call with dry_run=false, which returns a snapshot_id; undo with wp_rollback_content. Prefer wp_update_content to the legacy wp_update_post. Look up term ids with wp_list_terms rather than guessing.';
		$lines[] = 'Writes that create something (wp_create_post, wp_upload_media, wp_upload_media_inline) accept an idempotency_key: send a fresh UUID per intended write and reuse it when retrying a timed-out call, so the retry cannot create a duplicate.';
		$lines[] = 'Errors come back as isError results with status, code, message and, when known, data naming the field that failed.';
		return implode( "\n", $lines );
	}

	/**
	 * tools/list entries, built from tool_definitions().
	 *
	 * @return array
	 */
	private static function tools_descriptors() {
		$tools = array();
		$check = function_exists( 'rest_get_server' ) && class_exists( 'AI_Site_Connector_Permissions' );
		/**
		 * Whether tools/list includes tools the caller cannot use. They are
		 * listed by default, flagged in _meta and in their description
		 * (API-19); return false to omit them. tools/call is unaffected.
		 *
		 * @param bool $list Default true.
		 */
		$list_unavailable = $check ? (bool) apply_filters( 'ai_site_connector_mcp_list_unavailable_tools', true ) : true;
		foreach ( self::tool_definitions() as $def ) {
			$descriptor = self::descriptor_for( $def );
			if ( $check ) {
				$access = self::access( $def );
				if ( ! $access['allowed'] && ! $list_unavailable ) {
					continue;
				}
				$descriptor = self::flag_access( $descriptor, $access );
			}
			$tools[] = $descriptor;
		}
		return $tools;
	}

	/**
	 * Whether the caller can use a tool now (same rules as GET /tools).
	 *
	 * @param array $def Entry of tool_definitions().
	 * @return array See AI_Site_Connector_REST_Controller::tool_access().
	 */
	private static function access( array $def ) {
		if ( ! empty( $def['catalog'] ) ) {
			return AI_Site_Connector_REST_Controller::tool_access( $def['catalog'] );
		}
		$tool  = array( 'permission' => $def['permission'] );
		$scope = self::core_scope( (string) $def['name'] );
		if ( null !== $scope ) {
			$tool['scope'] = $scope;
		}
		return AI_Site_Connector_REST_Controller::tool_access( $tool );
	}

	/**
	 * Core REST routes a tool without a catalog entry calls, so tool_access()
	 * can apply the Application Password's route scopes and the core-route
	 * switches to it (R5API-01). Post-type tools accept any REST-enabled
	 * post type, so any one of those routes being in scope is enough;
	 * calls for other types are still refused by the live gate.
	 * wp_list_pages only ever calls the page route, so only that counts.
	 * wp_list_block_parts checks several routes and drops the out-of-scope
	 * ones, so it is never flagged.
	 *
	 * @param string $name Tool name.
	 * @return array{method:string, routes:string[]}|null
	 */
	private static function core_scope( $name ) {
		$fixed = array(
			'wp_list_menus'    => '/wp/v2/menus',
			'wp_list_comments' => '/wp/v2/comments',
			'wp_list_users'    => '/wp/v2/users',
		);
		if ( isset( $fixed[ $name ] ) ) {
			return array( 'method' => 'GET', 'routes' => array( $fixed[ $name ] ) );
		}
		if ( 'wp_list_pages' === $name ) {
			// Always lists the page post type, so only its route counts.
			try {
				return array( 'method' => 'GET', 'routes' => array( self::post_type_route( 'page' ) ) );
			} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
				return null;
			}
		}
		$suffix = array(
			'wp_list_posts'     => '',
			'wp_create_post'    => '',
			'wp_get_post'       => '/1',
			'wp_update_post'    => '/1',
			'wp_get_blocks'     => '/1',
			'wp_list_revisions' => '/1/revisions',
		);
		if ( ! isset( $suffix[ $name ] ) ) {
			return null;
		}
		$routes = array();
		// The write proxies only ever write public types (R5SEC-01), so only
		// those routes count; a scope on, say, /wp/v2/media must not make
		// wp_create_post look allowed when every call would be refused.
		$writes     = in_array( $name, array( 'wp_create_post', 'wp_update_post' ), true );
		$candidates = $writes ? self::writable_post_type_routes() : self::post_type_routes();
		foreach ( $candidates as $route ) {
			$routes[] = $route . $suffix[ $name ];
		}
		if ( ! $routes ) {
			return null;
		}
		return array(
			'method' => isset( self::CORE_TOOL_METHODS[ $name ] ) ? self::CORE_TOOL_METHODS[ $name ] : 'GET',
			'routes' => $routes,
		);
	}

	/**
	 * Collection routes of every REST-enabled post type.
	 *
	 * @return string[]
	 */
	private static function post_type_routes() {
		$routes = array();
		if ( ! function_exists( 'get_post_types' ) || ! function_exists( 'get_post_type_object' ) ) {
			return $routes;
		}
		foreach ( array_keys( (array) get_post_types( array( 'show_in_rest' => true ), 'names' ) ) as $pt ) {
			try {
				$routes[] = self::post_type_route( (string) $pt );
			} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
				continue;
			}
		}
		return $routes;
	}

	/**
	 * Collection routes of every post type the write proxies may write.
	 *
	 * @return string[]
	 */
	private static function writable_post_type_routes() {
		$routes = array();
		foreach ( self::writable_post_types() as $pt ) {
			try {
				$routes[] = self::writable_post_type_route( (string) $pt );
			} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
				continue;
			}
		}
		return $routes;
	}

	/**
	 * Tell the agent up front that a tool will be refused, or only dry-run,
	 * so it does not spend calls discovering it: in the description (what
	 * models read) and machine-readably in _meta.
	 *
	 * @param array $descriptor tools/list entry.
	 * @param array $access     Result of access().
	 * @return array
	 */
	private static function flag_access( array $descriptor, array $access ) {
		$descriptor['_meta'] = array( 'ai-site-connector/allowed' => (bool) $access['allowed'] );
		if ( ! $access['allowed'] ) {
			$descriptor['_meta']['ai-site-connector/reason'] = $access['reason'];
			$descriptor['description']                       = sprintf( 'UNAVAILABLE to this credential (%s); calls will be refused. ', $access['reason'] ) . $descriptor['description'];
		} elseif ( $access['dry_run_only'] ) {
			$descriptor['_meta']['ai-site-connector/dry_run_only'] = true;
			$descriptor['_meta']['ai-site-connector/reason']       = $access['reason'];
			$descriptor['description']                             = sprintf( 'DRY RUNS ONLY for this credential (%s); dry_run=false will be refused. ', $access['reason'] ) . $descriptor['description'];
		}
		return $descriptor;
	}

	/**
	 * The MCP descriptor of one tool definition.
	 *
	 * @param array $def Entry of tool_definitions().
	 * @return array
	 */
	private static function descriptor_for( array $def ) {
		return array(
			'name'         => $def['name'],
			'description'  => $def['description'],
			'inputSchema'  => $def['input_schema'],
			'title'        => $def['title'],
			'outputSchema' => self::output_schema( $def['output'] ),
			// Clients use the hints for auto-approval and confirmation
			// prompts: anything that can write is not read-only, and anything
			// that can overwrite existing content is destructive (even when
			// it dry-runs by default).
			'annotations'  => array(
				'title'           => $def['title'],
				'readOnlyHint'    => $def['read_only'],
				'destructiveHint' => $def['destructive'],
				// Writes snapshot, bump modified dates or create posts: never "safe to repeat".
				'idempotentHint'  => $def['read_only'],
				// R35API-01: tools that reach hosts other than this site (a
				// URL download, third-party cache purge APIs) are open-world.
				'openWorldHint'   => ! empty( $def['open_world'] ),
			),
		);
	}

	/**
	 * Short hash of what tools/list and resources/(templates/)list are
	 * built from, apart from the caller's access (R17API-02): every tool's
	 * name, title, description, input schema, hints and output kind, the
	 * REST post type routes core_scope() checks route scopes against, and
	 * the resource definitions. It moves when an upgrade adds, removes or
	 * re-schemas a tool, or when a plugin registers a post status or a
	 * REST post type (the status enums and route lists change), so
	 * AI_Site_Connector_MCP_List_Changed tells clients to re-list.
	 * Computed once per MCP HTTP request (R18QA-04, see $definitions_memo).
	 *
	 * @return string
	 */
	public static function list_signature() {
		if ( self::$definitions_memo['depth'] > 0 && null !== self::$definitions_memo['signature'] ) {
			return self::$definitions_memo['signature'];
		}
		$tools = array();
		foreach ( self::tool_definitions() as $name => $def ) {
			$tools[ $name ] = array(
				$def['title'],
				$def['description'],
				$def['input_schema'],
				$def['read_only'],
				$def['destructive'],
				! empty( $def['open_world'] ),
				$def['output'],
				$def['permission'],
			);
		}
		ksort( $tools );
		$routes   = self::post_type_routes();
		$writable = self::writable_post_type_routes();
		sort( $routes );
		sort( $writable );
		$state = array(
			'tools'     => $tools,
			'routes'    => $routes,
			'writable'  => $writable,
			'resources' => self::resource_definitions(),
		);
		$signature = substr( md5( (string) wp_json_encode( $state ) ), 0, 16 );
		if ( self::$definitions_memo['depth'] > 0 ) {
			self::$definitions_memo['signature'] = $signature;
		}
		return $signature;
	}

	/**
	 * Every MCP tool, keyed by name (API-09). Tools backed by one of this
	 * plugin's routes come from AI_Site_Connector_REST_Controller::tools_catalog()
	 * (entries with an `mcp` key), so names, schemas, permissions and the
	 * route they call cannot drift from GET /tools. Only the proxies to core
	 * /wp/v2 routes in core_tools() are defined here.
	 *
	 * Fields: name, title, description, input_schema, read_only,
	 * destructive, open_world (optional, default false: the tool can reach
	 * hosts other than this site), output (object|list|paged), permission, catalog (the
	 * catalog entry, or null for core proxies), path_args.
	 *
	 * Built once per MCP HTTP request (R18QA-04, see $definitions_memo).
	 *
	 * @return array[]
	 */
	public static function tool_definitions() {
		if ( self::$definitions_memo['depth'] > 0 && null !== self::$definitions_memo['defs'] ) {
			return self::$definitions_memo['defs'];
		}
		++self::$definitions_memo['builds'];
		$defs = self::build_tool_definitions();
		if ( self::$definitions_memo['depth'] > 0 ) {
			self::$definitions_memo['defs'] = $defs;
		}
		return $defs;
	}

	/**
	 * tool_definitions() without the memo.
	 *
	 * @return array[]
	 */
	private static function build_tool_definitions() {
		$defs = array();
		foreach ( self::core_tools() as $def ) {
			$defs[ $def['name'] ] = $def;
		}
		if ( class_exists( 'AI_Site_Connector_MCP_Read_Tools' ) ) {
			foreach ( AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
				$defs[ $def['name'] ] = $def;
			}
		}
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( empty( $tool['mcp'] ) ) {
				continue;
			}
			$mcp = $tool['mcp'];
			// R16API-01: dispatch_tool() forwards declared arguments only, so
			// an undeclared one (a typo such as expected_modified) would be
			// dropped without a word. tools_catalog() closes every schema
			// (additionalProperties: false), so it is refused, and GET /tools,
			// tools/list and the catalog advertise the same schema (API-10).
			$schema = isset( $mcp['input_schema'] ) ? $mcp['input_schema'] : $tool['input_schema'];
			$defs[ $mcp['name'] ] = array(
				'name'         => $mcp['name'],
				'title'        => $mcp['title'],
				'description'  => isset( $mcp['description'] ) ? $mcp['description'] : $tool['description'],
				'input_schema' => $schema,
				'read_only'    => (bool) $tool['read_only'],
				// R15API-03: a catalog entry may flag itself destructive
				// (it overwrites existing data) even at risk_level medium.
				'destructive'  => isset( $mcp['destructive'] ) ? (bool) $mcp['destructive'] : in_array( $tool['risk_level'], array( 'high', 'destructive' ), true ),
				// R35API-01: a catalog entry that contacts other hosts says so.
				'open_world'   => ! empty( $mcp['open_world'] ),
				'output'       => isset( $tool['output_schema']['type'] ) && 'array' === $tool['output_schema']['type'] ? 'list' : 'object',
				'permission'   => (string) $tool['permission'],
				'catalog'      => $tool,
				'path_args'    => isset( $mcp['path_args'] ) ? (array) $mcp['path_args'] : array(),
			);
		}
		return $defs;
	}

	/**
	 * MCP tools that proxy core /wp/v2 routes rather than one of this
	 * plugin's routes, so they have no GET /tools catalog entry.
	 *
	 * @return array[] Same fields as tool_definitions().
	 */
	public static function core_tools() {
		// R5API-15: declare the bounds list_query() enforces and the
		// statuses core's collection route accepts, so a bad value is a
		// clear validation error instead of a silent clamp or an opaque
		// error from core. R5API-17: limit is the shared paging alias.
		$paging = array(
			'status'   => array(
				'type' => 'string',
				'enum' => self::post_status_enum( true ),
			),
			'per_page' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => self::LIST_MAX_PER_PAGE,
				'description' => 'Page size (default 10, max 100).',
			),
			'limit'    => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => self::LIST_MAX_PER_PAGE,
				'description' => AI_Site_Connector_Paging::PER_PAGE_LIMIT_ALIAS,
			),
			// R53API-01: (page - 1) * per_page must stay an integer.
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => AI_Site_Connector_Paging::max_page( self::LIST_MAX_PER_PAGE ),
			),
			'offset'   => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => AI_Site_Connector_Paging::PAGE_OFFSET_ALIAS,
			),
			'search'   => array( 'type' => 'string' ),
			// FEAT-07: smaller items, so a 100-item page fits an agent's context.
			'compact'  => array(
				'type'        => 'boolean',
				'description' => 'Return only id, title (plain string), status, link and modified per item.',
			),
			'fields'   => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'maxItems'    => 30,
				'description' => 'REST fields to keep per item, e.g. ["id","slug","date"]; dotted names keep one sub-field, e.g. "title.rendered". Invalid names are rejected. Overrides the compact field set.',
			),
			// FEAT-08: server-side filters instead of paging through everything.
			'author'   => array( 'type' => 'integer', 'minimum' => 1 ),
			'after'    => array(
				'type'        => 'string',
				'description' => 'Only items published after this ISO 8601 date, e.g. 2026-01-31T00:00:00.',
			),
			'before'   => array(
				'type'        => 'string',
				'description' => 'Only items published before this ISO 8601 date.',
			),
			'slug'     => array( 'type' => 'string' ),
			'orderby'  => array(
				'type' => 'string',
				'enum' => self::LIST_ORDERBY,
			),
			'order'    => array(
				'type' => 'string',
				'enum' => array( 'asc', 'desc' ),
			),
		);
		// R45API-01: term ids are positive. Without a minimum, -5 passed
		// validation and absint() turned it into term 5.
		$terms  = array(
			'categories' => array(
				'type'     => 'array',
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems' => 100,
			),
			'tags'       => array(
				'type'     => 'array',
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems' => 100,
			),
		);
		$tools  = array(
			array(
				'name'         => 'wp_list_posts',
				'title'        => 'List posts',
				'description'  => 'List posts. Optional: status (publish/draft/any or another registered status; default publish, or inherit for attachments), per_page or limit (1-100, default 10), page (default 1) or offset, search (string), post_type (default post; any REST-enabled type, e.g. page or attachment; unknown types are rejected). Filters: categories and tags (term ID arrays; post types with those taxonomies only), author (user ID), after/before (ISO 8601 publish date), slug, orderby (date, modified, title, id, slug, author, parent, menu_order, relevance) and order (asc/desc). Set compact=true for just id, title, status, link and modified per item (far fewer tokens), or fields=[...] to pick top-level fields. The first text block is the item array; the second gives pagination (limit, offset, total, has_more, next_offset; plus total_pages, per_page, and page/next_page when paging by page).',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array_merge( $paging, $terms, array( 'post_type' => array( 'type' => 'string' ) ) ),
				),
				'read_only'    => true,
				'destructive'  => false,
				'output'       => 'paged',
				'permission'   => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			),
			array(
				'name'         => 'wp_get_post',
				'title'        => 'Get post',
				'description'  => 'Fetch a single post by ID. Required: id. Optional: post_type (default post; any REST-enabled type, e.g. page or attachment; unknown types are rejected), fields (REST fields to return, e.g. ["id","content","meta"], or dotted sub-fields such as "content.raw"; core skips preparing the rest), compact (true: title/content/excerpt/guid become one string each, the raw value when you can edit the post, else the rendered one, instead of a {raw, rendered} object; far fewer tokens on long pages). Uses the edit context when you can edit the post, so title/content/excerpt include raw (block markup and shortcodes intact) next to rendered; edit the raw value with wp_update_content.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'        => array( 'type' => 'integer', 'minimum' => 1 ),
						'post_type' => array( 'type' => 'string' ),
						'fields'    => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'maxItems'    => 30,
							'description' => 'REST fields to keep, e.g. ["id","modified_gmt","content"]; dotted names keep one sub-field, e.g. "content.raw".',
						),
						'compact'   => array(
							'type'        => 'boolean',
							'description' => 'Collapse {raw, rendered} objects to one string (raw when available).',
						),
					),
					'required'   => array( 'id' ),
				),
				'read_only'    => true,
				'destructive'  => false,
				'output'       => 'object',
				'permission'   => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			),
			array(
				'name'         => 'wp_create_post',
				'title'        => 'Create post',
				'description'  => 'Create a post. Required: title, content. Optional: status (draft, the default; pending, private, publish, or future with date), date (publish date in the site timezone, ISO 8601, e.g. 2030-01-31T09:00:00; required for future), excerpt, categories and tags (term ID arrays, from wp_list_terms; post types with those taxonomies only), featured_media (attachment ID), post_type (default post; public REST-enabled types only, the same set wp_update_content accepts; templates, global styles, navigation, fonts, reusable blocks and attachments are rejected), idempotency_key (e.g. a UUID: a retry with the same key and arguments within a day returns the first result instead of creating a duplicate). Writes immediately (no dry run). The result adds edit_link and, for drafts, preview_link to hand a human for review. Requires the write_content permission (off by default); blocked in read-only mode. To change an existing post, use wp_update_content instead.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'title'           => array( 'type' => 'string' ),
						'content'         => array( 'type' => 'string' ),
						'status'          => array(
							'type' => 'string',
							'enum' => self::CREATE_STATUSES,
						),
						'date'            => array( 'type' => 'string' ),
						'excerpt'         => array( 'type' => 'string' ),
						'categories'      => $terms['categories'],
						'tags'            => $terms['tags'],
						'featured_media'  => array( 'type' => 'integer', 'minimum' => 0 ),
						'post_type'       => array( 'type' => 'string' ),
						'idempotency_key' => array(
							'type'      => 'string',
							'maxLength' => AI_Site_Connector_Idempotency::MAX_KEY_LENGTH,
						),
					),
					'required'   => array( 'title', 'content' ),
				),
				'read_only'    => false,
				'destructive'  => false,
				'output'       => 'object',
				'permission'   => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
			),
			array(
				'name'         => 'wp_update_post',
				'title'        => 'Update post (legacy, no rollback)',
				'description'  => 'Update a post by ID. Required: id. Optional: title, content, status (draft, pending, private, publish, future or another non-internal registered status; future needs a future date), date (publish date in the site timezone, ISO 8601, e.g. 2030-01-31T09:00:00; required for future unless the post already has a future date), post_type (public REST-enabled types only, the same set wp_update_content accepts). Legacy: writes immediately with no dry run, no snapshot and no rollback. Requires the write_content permission (off by default); blocked in read-only mode. Prefer wp_update_content, which previews the change first and returns a snapshot_id for wp_rollback_content.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'        => array( 'type' => 'integer', 'minimum' => 1 ),
						'title'     => array( 'type' => 'string' ),
						'content'   => array( 'type' => 'string' ),
						'status'    => array(
							'type' => 'string',
							'enum' => self::post_status_enum( false ),
						),
						'date'      => array( 'type' => 'string' ),
						'post_type' => array( 'type' => 'string' ),
					),
					'required'   => array( 'id' ),
				),
				'read_only'    => false,
				'destructive'  => true,
				'output'       => 'object',
				'permission'   => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
			),
			array(
				'name'         => 'wp_list_pages',
				'title'        => 'List pages',
				'description'  => 'Alias for wp_list_posts with post_type=page: status, per_page or limit (1-100, default 10), page or offset, search, compact/fields and the author/after/before/slug/orderby/order filters work the same; pagination in the second text block.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => $paging,
				),
				'read_only'    => true,
				'destructive'  => false,
				'output'       => 'paged',
				'permission'   => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			),
		);
		foreach ( $tools as &$tool ) {
			$tool['catalog']   = null;
			$tool['path_args'] = array();
			// R16API-01: an unknown argument (excerpt on wp_update_post,
			// parent on wp_list_posts) is an asc_invalid_arguments error,
			// not silently ignored.
			$tool['input_schema']['additionalProperties'] = false;
		}
		unset( $tool );
		return $tools;
	}

	/**
	 * Status values core's post routes accept (R5API-15): for listing, every
	 * registered status plus any (WP_REST_Posts_Controller's collection
	 * enum); for updates, the non-internal statuses (its item schema enum).
	 *
	 * @param bool $listing Collection filter (true) or update value (false).
	 * @return string[]
	 */
	private static function post_status_enum( $listing ) {
		$stati = array();
		if ( function_exists( 'get_post_stati' ) ) {
			$stati = array_keys( (array) ( $listing ? get_post_stati() : get_post_stati( array( 'internal' => false ) ) ) );
		}
		$stati = array_values( array_unique( array_map( 'strval', $stati ) ) );
		if ( ! $stati ) {
			$stati = $listing ? self::DEFAULT_POST_STATI : self::CREATE_STATUSES;
		}
		return $listing ? array_values( array_unique( array_merge( $stati, array( 'any' ) ) ) ) : $stati;
	}

	/**
	 * Every route scope an MCP request needs (SEC-24): POST to the MCP
	 * endpoint plus each route its tools and resources dispatch to through
	 * rest_do_request(). Those inner requests pass the per-password scope
	 * gate again, so a password scoped only to the endpoint can call no
	 * tool. The "MCP (all tools)" Credentials preset stores this list.
	 *
	 * Catalog routes with an <id> placeholder become a prefix scope
	 * (/export/page/* for /export/page/<id>). Core proxies get GET and/or
	 * POST prefix scopes on every REST-enabled post type route, because
	 * their post_type argument picks the route.
	 *
	 * @return array<int, array{method:string, route:string}>
	 */
	public static function dispatched_scopes() {
		return self::collect_dispatched_scopes( false );
	}

	/**
	 * Scopes the "MCP (all tools)" preset stored up to 0.64.0 that it no
	 * longer stores (R52UX-01): routes then cut only at the first "<", so
	 * a regex group such as the wp_font_face rest_base
	 * "font-families/(?P<font_family_id>[\d]+)/font-faces" became the
	 * dead scope "GET /wp/v2/font-families/(?P/*". Stale-preset detection
	 * (R4-06) adds them back when it rebuilds an older expansion.
	 *
	 * @return string[] "METHOD /route" keys.
	 */
	public static function legacy_fragment_scopes() {
		$current = array();
		foreach ( self::collect_dispatched_scopes( false ) as $scope ) {
			$current[ $scope['method'] . ' ' . $scope['route'] ] = true;
		}
		$keys = array();
		foreach ( self::collect_dispatched_scopes( true ) as $scope ) {
			$key = $scope['method'] . ' ' . $scope['route'];
			if ( ! isset( $current[ $key ] ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * The dispatched scope list, with routes cut as now or, when $legacy,
	 * as up to 0.64.0 (at the first "<" only).
	 *
	 * @param bool $legacy Use the 0.64.0 cut.
	 * @return array<int, array{method:string, route:string}>
	 */
	private static function collect_dispatched_scopes( $legacy ) {
		$ns     = '/' . trim( AI_SITE_CONNECTOR_REST_NAMESPACE, '/' );
		$scopes = array( 'POST ' . $ns . '/mcp' => array( 'method' => 'POST', 'route' => $ns . '/mcp' ) );
		$add    = static function ( $method, $route ) use ( &$scopes, $legacy ) {
			$method = strtoupper( (string) $method );
			$route  = self::scope_route( $route, $legacy ? '<' : '<(' );
			$scopes[ $method . ' ' . $route ] = array( 'method' => $method, 'route' => $route );
		};
		$catalogs = array();
		foreach ( self::resource_definitions() as $def ) {
			$catalogs[ $def['catalog'] ] = true;
		}
		foreach ( self::tool_definitions() as $def ) {
			if ( ! empty( $def['catalog'] ) ) {
				$add( $def['catalog']['method'], $ns . $def['catalog']['route'] );
				unset( $catalogs[ $def['catalog']['name'] ] );
			}
		}
		if ( class_exists( 'AI_Site_Connector_MCP_Read_Tools' ) ) {
			// In-process read tools check these core routes themselves.
			foreach ( AI_Site_Connector_MCP_Read_Tools::scopes() as $scope ) {
				$add( $scope['method'], $scope['route'] );
			}
		}
		foreach ( array_keys( $catalogs ) as $name ) {
			$entry = self::catalog_entry( $name );
			if ( null !== $entry ) {
				$add( $entry['method'], $ns . $entry['route'] );
			}
		}
		foreach ( self::core_type_scopes() as $scope ) {
			if ( $scope['granted'] ) {
				$add( $scope['method'], $scope['route'] );
			}
		}
		return array_values( $scopes );
	}

	/**
	 * A route as a scope: a route with a placeholder ("<id>") or a regex
	 * group ("(?P<id>[\d]+)", as in the wp_font_face rest_base
	 * "font-families/(?P<font_family_id>[\d]+)/font-faces") is cut before
	 * it and becomes a prefix scope, so no stored scope holds a pattern
	 * fragment such as "/wp/v2/font-families/(?P/*" (R52UX-01).
	 *
	 * @param string $route Route.
	 * @param string $stops Characters to cut at; "<" alone is the 0.64.0 cut.
	 * @return string
	 */
	private static function scope_route( $route, $stops = '<(' ) {
		$route = (string) $route;
		$cut   = strcspn( $route, $stops );
		if ( $cut < strlen( $route ) ) {
			$route = rtrim( substr( $route, 0, $cut ), '/' ) . '/*';
		}
		return $route;
	}

	/**
	 * Write scopes on REST-enabled post types that the "MCP (all tools)"
	 * preset no longer grants (R5SEC-01): templates, global styles, fonts,
	 * navigation, reusable blocks, attachments and other non-public types.
	 * Before R5SEC-01 the preset granted them, so stale-preset detection
	 * (R4-06) adds them back when it rebuilds an older expansion.
	 *
	 * With $as_stored, each route is also cut the way the preset cut it
	 * up to 0.64.0 (at the first "<" only), because that is what a
	 * pre-0.17.1 password holds: on a site with wp_font_face it stored
	 * "POST /wp/v2/font-families/(?P/*" next to the font family scope
	 * (R53UX-01).
	 *
	 * @param bool $as_stored Add the 0.64.0 cut of each route as well.
	 * @return string[] "METHOD /route" keys.
	 */
	public static function withheld_write_scopes( $as_stored = false ) {
		$keys = array();
		foreach ( self::core_type_scopes() as $scope ) {
			if ( ! $scope['granted'] ) {
				$keys[] = $scope['method'] . ' ' . self::scope_route( $scope['route'] );
				if ( $as_stored ) {
					$keys[] = $scope['method'] . ' ' . self::scope_route( $scope['route'], '<' );
				}
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Prefix scopes the core proxies (wp_list_posts, wp_create_post, ...)
	 * use on each REST-enabled post type route, because their post_type
	 * argument picks the route. Writes are granted only on the types the
	 * guarded tools may change (R5SEC-01).
	 *
	 * @return array<int, array{method:string, route:string, granted:bool}>
	 */
	private static function core_type_scopes() {
		$methods = array();
		foreach ( self::tool_definitions() as $def ) {
			if ( empty( $def['catalog'] ) && isset( self::CORE_TOOL_METHODS[ $def['name'] ] ) ) {
				$methods[ self::CORE_TOOL_METHODS[ $def['name'] ] ] = true;
			}
		}
		if ( ! $methods || ! function_exists( 'get_post_types' ) ) {
			return array();
		}
		$types = array_keys( (array) get_post_types( array( 'show_in_rest' => true ), 'names' ) );
		sort( $types );
		$writable = self::writable_post_types();
		$out      = array();
		foreach ( $types as $pt ) {
			try {
				// The registered route, nested ones included: their regex
				// group collapses into a prefix scope (R52UX-01), and the
				// stored scopes of older presets still hold them.
				$route = self::post_type_rest_path( (string) $pt );
			} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
				continue;
			}
			foreach ( array_keys( $methods ) as $method ) {
				$out[] = array(
					'method'  => (string) $method,
					'route'   => $route . '/*',
					'granted' => 'GET' === $method || in_array( (string) $pt, $writable, true ),
				);
			}
		}
		return $out;
	}

	/**
	 * MCP resources (FEAT-11): read-only site context an MCP client can
	 * attach without a tool call. Each is backed by a catalog route, read
	 * through rest_do_request() with exactly the REST permissions.
	 *
	 * Fields: uri (static) or uriTemplate, name, title, description,
	 * catalog (tools catalog name), pattern (templates: regex with the id).
	 *
	 * @return array[]
	 */
	public static function resource_definitions() {
		return array(
			array(
				'uri'         => 'wp://site/manifest',
				'name'        => 'site-manifest',
				'title'       => 'Site manifest',
				'description' => 'Site overview: published post/page/attachment counts, the 20 most recent changes and detected page builders, SEO and cache plugins. Admin only; needs the export_manifest permission.',
				'catalog'     => 'export_site_manifest',
			),
			array(
				'uri'         => 'wp://media/manifest',
				'name'        => 'media-manifest',
				'title'       => 'Media manifest',
				'description' => 'The first 1000 Media Library attachments with url, filename, alt, caption, mime type and size. Page further with the wp_media_manifest tool. Needs the export_manifest permission.',
				'catalog'     => 'export_media_manifest',
			),
			array(
				'uriTemplate' => 'wp://post/{id}',
				'name'        => 'post',
				'title'       => 'Post or page export',
				'description' => 'One post or page you can edit: raw content, excerpt, status, slug, permalink, dates, featured image and public meta keys. Find the id with wp_resolve_url or wp_list_posts. Needs the export_manifest permission.',
				'catalog'     => 'export_page_content',
				'pattern'     => '#^wp://post/([1-9][0-9]{0,17})\z#',
			),
		);
	}

	/**
	 * The tools catalog entry backing a resource.
	 *
	 * @param string $name Catalog tool name.
	 * @return array|null
	 */
	private static function catalog_entry( $name ) {
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( $tool['name'] === $name ) {
				return $tool;
			}
		}
		return null;
	}

	/**
	 * Whether the caller may read a resource now (same rules as its tool).
	 *
	 * @param array $def Entry of resource_definitions().
	 * @return bool
	 */
	private static function resource_allowed( array $def ) {
		if ( ! function_exists( 'rest_get_server' ) || ! class_exists( 'AI_Site_Connector_Permissions' ) ) {
			return true;
		}
		$entry = self::catalog_entry( $def['catalog'] );
		if ( null === $entry ) {
			return false;
		}
		$access = AI_Site_Connector_REST_Controller::tool_access( $entry );
		return (bool) $access['allowed'];
	}

	/**
	 * Whether the caller may read a resource template now (R5API-29: the
	 * completion of its arguments follows the same rule).
	 *
	 * @param string $uri_template Template such as wp://post/{id}.
	 * @return bool
	 */
	public static function template_readable( $uri_template ) {
		foreach ( self::resource_definitions() as $def ) {
			if ( isset( $def['uriTemplate'] ) && $def['uriTemplate'] === $uri_template ) {
				return self::resource_allowed( $def );
			}
		}
		return false;
	}

	/**
	 * Whether the caller can use a tool now (R5API-29: prompt target
	 * completion follows wp_get_post).
	 *
	 * @param string $name Tool name.
	 * @return bool
	 */
	public static function tool_allowed( $name ) {
		if ( ! function_exists( 'rest_get_server' ) || ! class_exists( 'AI_Site_Connector_Permissions' ) ) {
			return true;
		}
		$def = self::definition( $name );
		if ( null === $def ) {
			return false;
		}
		$access = self::access( $def );
		return (bool) $access['allowed'];
	}

	/**
	 * REST collection route of a post type (/wp/v2/posts), or null when it
	 * is not REST-enabled (R5API-29).
	 *
	 * @param string $pt Post type.
	 * @return string|null
	 */
	public static function post_rest_route( $pt ) {
		try {
			return self::post_type_route( $pt );
		} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
			return null;
		}
	}

	/**
	 * completion/complete (R5API-29). Unknown refs, prompts, templates and
	 * arguments are -32602.
	 *
	 * @param mixed $id     JSON-RPC id.
	 * @param array $params Request params.
	 * @return WP_REST_Response
	 */
	private static function handle_completion( $id, $params ) {
		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return self::disabled_error( $id );
		}
		$result = AI_Site_Connector_MCP_Completions::complete( $params );
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, $result->get_error_message() ), 200 );
		}
		return new WP_REST_Response( self::jsonrpc_result( $id, $result ), 200 );
	}

	/**
	 * resources/list: the static resources the caller can read.
	 *
	 * @return array[]
	 */
	private static function resources_list() {
		$out = array();
		foreach ( self::resource_definitions() as $def ) {
			if ( isset( $def['uri'] ) && self::resource_allowed( $def ) ) {
				$out[] = array(
					'uri'         => $def['uri'],
					'name'        => $def['name'],
					'title'       => $def['title'],
					'description' => $def['description'],
					'mimeType'    => 'application/json',
				);
			}
		}
		return $out;
	}

	/**
	 * resources/templates/list: the parameterised resources the caller can read.
	 *
	 * @return array[]
	 */
	private static function resource_templates_list() {
		$out = array();
		foreach ( self::resource_definitions() as $def ) {
			if ( isset( $def['uriTemplate'] ) && self::resource_allowed( $def ) ) {
				$out[] = array(
					'uriTemplate' => $def['uriTemplate'],
					'name'        => $def['name'],
					'title'       => $def['title'],
					'description' => $def['description'],
					'mimeType'    => 'application/json',
				);
			}
		}
		return $out;
	}

	/**
	 * The REST route a resource URI reads, or null when no resource matches.
	 *
	 * @param string $uri Resource URI.
	 * @return string|null Route such as /export/page/5.
	 */
	public static function resource_route( $uri ) {
		foreach ( self::resource_definitions() as $def ) {
			$entry = self::catalog_entry( $def['catalog'] );
			if ( null === $entry ) {
				continue;
			}
			if ( isset( $def['uri'] ) && $def['uri'] === $uri ) {
				return (string) $entry['route'];
			}
			if ( isset( $def['pattern'] ) && 1 === preg_match( $def['pattern'], $uri, $m ) ) {
				return str_replace( '<id>', (string) (int) $m[1], (string) $entry['route'] );
			}
		}
		return null;
	}

	/**
	 * resources/read. Unknown URIs and missing posts are -32002 (resource
	 * not found); a denied or failed read is a JSON-RPC error carrying the
	 * REST {status, code, message}, coded by resource_error_code().
	 *
	 * @param mixed $id     JSON-RPC id.
	 * @param array $params Request params.
	 * @return WP_REST_Response
	 */
	private static function handle_resource_read( $id, $params ) {
		$uri = isset( $params['uri'] ) && is_string( $params['uri'] ) ? $params['uri'] : '';
		if ( '' === $uri ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, 'Missing resource uri' ), 200 );
		}
		$route = self::resource_route( $uri );
		if ( null === $route ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_RESOURCE_NF, 'Resource not found', array( 'uri' => sanitize_text_field( $uri ) ) ), 200 );
		}
		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return self::disabled_error( $id );
		}
		try {
			$data = self::dispatch_checked( 'GET', $route );
		} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
			$status = isset( $e->payload['status'] ) ? (int) $e->payload['status'] : 500;
			$code   = self::resource_error_code( $status );
			self::audit_resource_error( $uri, $e->payload );
			return new WP_REST_Response( self::jsonrpc_error( $id, $code, (string) $e->payload['message'], array_merge( array( 'uri' => $uri ), $e->payload ) ), 200 );
		}
		$text = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		if ( false === $text ) {
			// R14API-06: INF/NAN or nesting too deep is an error, not a
			// successful empty resource, and is audited as one.
			$payload = self::with_request_id(
				array(
					'status'  => 500,
					'code'    => 'ai_site_connector_result_not_encodable',
					'message' => 'Resource error: the content could not be encoded as JSON.',
					'reason'  => function_exists( 'json_last_error_msg' ) ? json_last_error_msg() : '',
				)
			);
			self::audit_resource_error( $uri, $payload );
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INTERNAL, $payload['message'], array_merge( array( 'uri' => $uri ), $payload ) ), 200 );
		}
		AI_Site_Connector_Audit_Log::record(
			'mcp_resource_read',
			array(
				'message' => sprintf(
					'MCP resource %s read.',
					substr( sanitize_text_field( $uri ), 0, 200 )
				),
			)
		);
		return new WP_REST_Response(
			self::jsonrpc_result(
				$id,
				array(
					'contents' => array(
						array(
							'uri'      => $uri,
							'mimeType' => 'application/json',
							'text'     => $text,
						),
					),
				)
			),
			200
		);
	}

	/**
	 * JSON-RPC error code for a resources/read the REST route answered with
	 * an HTTP error (R17API-03). -32603 (internal error) is kept for server
	 * failures, so a client that branches on the code does not read a
	 * refusal as an outage: 401/403 are -32001 (access denied), 429 and 503
	 * are -32003 (retry later), 404 is -32002 (resource not found) and any
	 * other 4xx is -32602 (invalid params). error.data keeps the HTTP
	 * status and the WordPress error code either way.
	 *
	 * @param int $status HTTP status of the REST reply.
	 * @return int
	 */
	public static function resource_error_code( $status ) {
		$status = (int) $status;
		if ( 401 === $status || 403 === $status ) {
			return self::JSONRPC_ACCESS_DENIED;
		}
		if ( 429 === $status || 503 === $status ) {
			return self::JSONRPC_RETRY_LATER;
		}
		if ( 404 === $status ) {
			return self::JSONRPC_RESOURCE_NF;
		}
		if ( $status >= 400 && $status < 500 ) {
			return self::JSONRPC_INVALID_PARM;
		}
		return self::JSONRPC_INTERNAL;
	}

	/**
	 * Audit a resources/read that the REST route refused or failed
	 * (R5API-23), like a failed tools/call (API-31): refusals (401/403) as
	 * mcp_resource_denied, anything else as mcp_resource_error. Only the
	 * URI, error code and HTTP status are kept; for a templated URI the
	 * requested id goes to meta, not the row target (R5SEC-10).
	 *
	 * @param string $uri     Resource URI (matched a resource definition).
	 * @param array  $payload Error payload {status, code, message, ...}.
	 */
	private static function audit_resource_error( $uri, array $payload ) {
		$status = isset( $payload['status'] ) ? (int) $payload['status'] : 0;
		$code   = isset( $payload['code'] ) ? (string) $payload['code'] : 'error';
		$denied = in_array( $status, array( 401, 403 ), true );
		$uri    = substr( sanitize_text_field( $uri ), 0, 200 );
		AI_Site_Connector_Audit_Log::record(
			$denied ? 'mcp_resource_denied' : 'mcp_resource_error',
			array(
				'message' => sprintf(
					'MCP resource %1$s returned an error: %2$s (%3$d).',
					$uri,
					$code,
					$status
				),
				'summary' => isset( $payload['message'] ) ? (string) $payload['message'] : '',
				'status'  => $denied ? AI_Site_Connector_Audit_Log::STATUS_DENIED : AI_Site_Connector_Audit_Log::STATUS_FAILURE,
				'meta'    => array(
					'uri'          => $uri,
					'code'         => $code,
					'http'         => $status,
					'reason'       => isset( $payload['reason'] ) ? (string) $payload['reason'] : '',
					'requested_id' => 1 === preg_match( '#^wp://post/([1-9][0-9]{0,17})\z#', $uri, $m ) ? (int) $m[1] : 0,
				),
			)
		);
	}

	/**
	 * Defence in depth behind permission(), which already answers 503 for
	 * the whole endpoint when the kill switch is on. Should a filter or a
	 * reordering let a call through anyway, it is a JSON-RPC error with
	 * HTTP 200 like every other JSON-RPC reply (API-33).
	 *
	 * @param mixed $id JSON-RPC id.
	 * @return WP_REST_Response
	 */
	private static function disabled_error( $id ) {
		return new WP_REST_Response(
			self::jsonrpc_error(
				$id,
				self::JSONRPC_INTERNAL,
				'AI Site Connector is disabled on this site.',
				array(
					'status' => 503,
					'code'   => 'ai_site_connector_disabled',
				)
			),
			200
		);
	}

	private static function handle_tool_call( $id, $params ) {
		$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		if ( '' === $name ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, 'Missing tool name' ), 200 );
		}
		$tool = self::definition( $name );
		if ( null === $tool ) {
			// Per the MCP spec an unknown tool is a protocol error (-32602).
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, 'Unknown tool: ' . sanitize_text_field( $name ) ), 200 );
		}
		if ( null !== self::$tool_calls['request'] && count( self::$tool_calls['names'] ) < self::MAX_BATCH ) {
			self::$tool_calls['names'][] = $name;
		}

		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return self::disabled_error( $id );
		}

		$args = array();
		try {
			if ( isset( $params['arguments'] ) ) {
				if ( ! is_array( $params['arguments'] ) || ( array() !== $params['arguments'] && self::is_list( $params['arguments'] ) ) ) {
					throw self::invalid_arguments( array( 'arguments must be an object' ) );
				}
				$args = $params['arguments'];
			}
			$errors = self::validate_arguments( $tool['input_schema'], $args );
			if ( $errors ) {
				throw self::invalid_arguments( $errors );
			}
			$content = self::dispatch_tool( $tool, $args );
		} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
			// Tool-level failure (denied, invalid input): per the MCP spec this
			// is a successful JSON-RPC result carrying isError=true. Audited
			// too, so repeated refused attempts are visible (API-31).
			self::audit_tool_error( $name, $args, $e->payload );
			$payload = self::with_request_id( $e->payload );
			return new WP_REST_Response(
				self::jsonrpc_result(
					$id,
					array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ),
							),
						),
						// An object, so it also satisfies every tool's outputSchema.
						'structuredContent' => $payload,
						'isError'           => true,
					)
				),
				200
			);
		} catch ( Throwable $e ) {
			// Throwable, not Exception: a PHP Error (TypeError, ...) in a
			// service must still produce a JSON-RPC response and an audit row.
			// Third-party exceptions (database, filesystem, cache SDKs) can
			// carry paths, SQL or tokens, so neither the client nor the
			// audit message (which webhooks forward) gets the text: only an
			// error id. The detail stays in the local row's meta (SEC2-16).
			$error_id = bin2hex( random_bytes( 6 ) );
			AI_Site_Connector_Audit_Log::record(
				'mcp_tool_failed',
				array(
					'message' => sprintf(
						'MCP tool %1$s failed (error id %2$s).',
						$name,
						$error_id
					),
					'tool'    => $name,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'meta'    => array(
						'error_id' => $error_id,
						'class'    => get_class( $e ),
						'detail'   => substr( (string) $e->getMessage(), 0, 1000 ),
						'where'    => basename( (string) $e->getFile() ) . ':' . (int) $e->getLine(),
					),
				)
			);
			return new WP_REST_Response(
				self::jsonrpc_error(
					$id,
					self::JSONRPC_INTERNAL,
					'Tool error: internal error (error id ' . $error_id . '). An administrator can find the details in the AI Site Connector audit log.',
					array( 'error_id' => $error_id )
				),
				200
			);
		}

		$result = self::tool_result( $content );
		if ( ! empty( $result['isError'] ) ) {
			// The output could not be encoded: audited as a tool error, not
			// as a successful call.
			self::audit_tool_error( $name, $args, (array) $result['structuredContent'] );
			return new WP_REST_Response( self::jsonrpc_result( $id, $result ), 200 );
		}

		$target = self::audit_target( $name, $args, $content );
		AI_Site_Connector_Audit_Log::record(
			'mcp_tool_called',
			array(
				'message'     => sprintf(
					'MCP tool %1$s called with %2$d args.',
					$name,
					count( $args )
				),
				'tool'        => $name,
				'status'      => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'target_type' => $target[0],
				'target_id'   => $target[1],
			)
		);

		return new WP_REST_Response( self::jsonrpc_result( $id, $result ), 200 );
	}

	/**
	 * Audit a tool call that ended in an isError result: refusals
	 * (401/403) as mcp_tool_denied, anything else as mcp_tool_error.
	 * Argument values are not stored, only their names.
	 *
	 * No target_type/target_id (R5SEC-10): the call may have been refused
	 * before or by the access check, so the id is only what the caller
	 * asked for, possibly a post it cannot read. Webhook receivers and
	 * dashboards resolve targets, so the requested id is kept in meta
	 * (requested_id) for the local log instead.
	 *
	 * @param string $name    Tool name.
	 * @param array  $args    Arguments as received.
	 * @param array  $payload Tool error payload {status, code, message, ...}.
	 */
	private static function audit_tool_error( $name, array $args, array $payload ) {
		$status    = isset( $payload['status'] ) ? (int) $payload['status'] : 0;
		$code      = isset( $payload['code'] ) ? (string) $payload['code'] : 'error';
		$denied    = in_array( $status, array( 401, 403 ), true );
		$requested = self::audit_target( $name, $args, null );
		AI_Site_Connector_Audit_Log::record(
			$denied ? 'mcp_tool_denied' : 'mcp_tool_error',
			array(
				'message'     => sprintf(
					'MCP tool %1$s returned an error: %2$s (%3$d).',
					$name,
					$code,
					$status
				),
				'summary'     => isset( $payload['message'] ) ? (string) $payload['message'] : '',
				'tool'        => $name,
				'status'      => $denied ? AI_Site_Connector_Audit_Log::STATUS_DENIED : AI_Site_Connector_Audit_Log::STATUS_FAILURE,
				'meta'        => array(
					'code'         => $code,
					'http'         => $status,
					'reason'       => isset( $payload['reason'] ) ? (string) $payload['reason'] : '',
					'arguments'    => array_map( 'sanitize_key', array_slice( array_map( 'strval', array_keys( $args ) ), 0, 50 ) ),
					'requested_id' => $requested[1],
				),
			)
		);
	}

	/**
	 * The object an MCP call acted on, for the audit row (R18API-02): the id
	 * the result names (AUDIT_RESULT_TARGETS, AUDIT_ITEM_TARGETS), else the
	 * argument that names the tool's target (AUDIT_ARG_TARGETS). Tools in no list
	 * have no target: an id / post_id argument alone does not make one, as
	 * it may be a redirect id or the parent post of an upload.
	 *
	 * @param string $name    Tool name.
	 * @param array  $args    Arguments.
	 * @param mixed  $content Tool result, or null.
	 * @return array{0:string,1:int} target_type, target_id ('' and 0 when none).
	 */
	private static function audit_target( $name, array $args, $content ) {
		if ( is_array( $content ) && isset( self::AUDIT_RESULT_TARGETS[ $name ] ) ) {
			list( $type, $path ) = self::AUDIT_RESULT_TARGETS[ $name ];
			$id                  = $content;
			foreach ( $path as $key ) {
				$id = is_array( $id ) && isset( $id[ $key ] ) ? $id[ $key ] : null;
			}
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				return array( $type, (int) $id );
			}
		}
		if ( is_array( $content ) && isset( self::AUDIT_ITEM_TARGETS[ $name ] ) ) {
			list( $type, $keys ) = self::AUDIT_ITEM_TARGETS[ $name ];
			$items               = isset( $content[ $keys[0] ] ) && is_array( $content[ $keys[0] ] ) ? array_values( $content[ $keys[0] ] ) : array();
			if ( 1 === count( $items ) && is_array( $items[0] ) && isset( $items[0][ $keys[1] ] ) && is_numeric( $items[0][ $keys[1] ] ) && (int) $items[0][ $keys[1] ] > 0
				&& ( ! isset( $items[0]['status'] ) || 'error' !== $items[0]['status'] ) ) {
				return array( $type, (int) $items[0][ $keys[1] ] );
			}
		}
		if ( isset( self::AUDIT_ARG_TARGETS[ $name ] ) ) {
			list( $type, $key ) = self::AUDIT_ARG_TARGETS[ $name ];
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && (int) $args[ $key ] > 0 ) {
				return array( $type, (int) $args[ $key ] );
			}
		}
		return array( '', 0 );
	}

	/**
	 * MCP tools/call result: the JSON text block (unchanged for older
	 * clients; compact, not pretty-printed, to save tokens, R5API-13) plus
	 * structuredContent, which always matches the tool's
	 * outputSchema (an object; lists are wrapped as {items}). Error results
	 * carry their {status, code, message} payload the same way.
	 *
	 * Output JSON cannot encode (INF/NAN, nesting too deep) is an isError
	 * result instead of an empty text block; the unencodable data is left
	 * out of structuredContent too, which the REST reply could not encode.
	 *
	 * @param mixed $content Tool output.
	 * @return array
	 */
	public static function tool_result( $content ) {
		if ( $content instanceof AI_Site_Connector_MCP_Paged_Result ) {
			// Checked one at a time: a later encode resets json_last_error().
			$items = wp_json_encode( $content->items, JSON_UNESCAPED_SLASHES );
			if ( false === $items ) {
				return self::unencodable_result();
			}
			$paging = wp_json_encode( array( 'pagination' => $content->pagination ), JSON_UNESCAPED_SLASHES );
			if ( false === $paging ) {
				return self::unencodable_result();
			}
			// Block 1 stays the bare item array older clients parse; block 2
			// tells text-only clients whether more pages exist.
			return array(
				'content'           => array(
					array(
						'type' => 'text',
						'text' => $items,
					),
					array(
						'type' => 'text',
						'text' => $paging,
					),
				),
				'structuredContent' => array_merge( array( 'items' => $content->items ), $content->pagination ),
				'isError'           => false,
			);
		}
		$text = is_string( $content ) ? $content : wp_json_encode( $content, JSON_UNESCAPED_SLASHES );
		if ( false === $text ) {
			return self::unencodable_result();
		}
		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
			'structuredContent' => self::structured( $content ),
			'isError'           => false,
		);
	}

	/**
	 * isError tools/call result for output wp_json_encode() rejected.
	 *
	 * @return array
	 */
	private static function unencodable_result() {
		$payload = self::with_request_id(
			array(
				'status'  => 500,
				'code'    => 'ai_site_connector_result_not_encodable',
				'message' => 'Tool error: the result could not be encoded as JSON.',
				'reason'  => function_exists( 'json_last_error_msg' ) ? json_last_error_msg() : '',
			)
		);
		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ),
				),
			),
			'structuredContent' => $payload,
			'isError'           => true,
		);
	}

	/**
	 * @param mixed $content Tool output.
	 * @return array|object JSON object.
	 */
	private static function structured( $content ) {
		if ( is_object( $content ) ) {
			return $content;
		}
		if ( is_array( $content ) ) {
			return self::is_list( $content ) ? array( 'items' => $content ) : $content;
		}
		return array( 'value' => $content );
	}

	/**
	 * Declared result shape. Every tool returns a JSON object in
	 * structuredContent; tools whose route returns a list get {items}.
	 * Deliberately loose: clients validate structuredContent against it.
	 *
	 * @param string $output object|list|paged.
	 * @return array
	 */
	private static function output_schema( $output ) {
		switch ( $output ) {
			case 'paged':
				return array(
					'type'       => 'object',
					'properties' => array(
						'items'       => array( 'type' => 'array' ),
						'total'       => array( 'type' => array( 'integer', 'null' ) ),
						'limit'       => array( 'type' => 'integer' ),
						'total_pages' => array( 'type' => 'integer' ),
						'per_page'    => array( 'type' => 'integer' ),
						'page'        => array( 'type' => 'integer' ),
						'offset'      => array( 'type' => 'integer' ),
						'has_more'    => array( 'type' => 'boolean' ),
						'next_page'   => array( 'type' => array( 'integer', 'null' ) ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
					),
				);
			case 'list':
				return array(
					'type'       => 'object',
					'properties' => array(
						'items' => array( 'type' => 'array' ),
					),
				);
		}
		return array( 'type' => 'object' );
	}

	/**
	 * Route a tool to its implementation. Catalog tools call their own
	 * plugin route through rest_do_request(), so capability checks, tool
	 * permissions and argument validation are exactly those of REST.
	 *
	 * @param array $def  Entry of tool_definitions().
	 * @param array $args Validated arguments.
	 * @return mixed Tool result (typically array or string).
	 */
	private static function dispatch_tool( array $def, array $args ) {
		switch ( $def['name'] ) {
			case 'wp_list_posts':
				self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
				return self::list_posts( $args, 'post' );
			case 'wp_list_pages':
				self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
				$args['post_type'] = 'page';
				return self::list_posts( $args, 'page' );
			case 'wp_get_post':
				self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
				$pt = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'post';
				$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
				if ( $id <= 0 ) {
					throw self::invalid_arguments( array( 'id must be a positive integer' ) );
				}
				return self::get_post(
					self::post_type_route( $pt ) . '/' . $id,
					self::list_fields( array( 'fields' => isset( $args['fields'] ) ? $args['fields'] : null ) ),
					! empty( $args['compact'] ) && in_array( $args['compact'], array( true, 'true', '1', 1 ), true ),
					$pt
				);
			case 'wp_create_post':
				self::require_write_content();
				$pt    = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'post';
				$route = self::writable_post_type_route( $pt );
				$body  = self::create_post_body( $args, $pt );
				// A retried call with the same key returns the first post (FEAT-23).
				$created = AI_Site_Connector_Idempotency::run(
					'mcp:wp_create_post',
					isset( $args['idempotency_key'] ) ? (string) $args['idempotency_key'] : '',
					array_merge( $body, array( 'route' => $route ) ),
					function () use ( $route, $body ) {
						return self::dispatch( 'POST', $route, $body );
					},
					function ( array $envelope ) use ( $route ) {
						return self::replay_created_post( $route, $envelope );
					}
				);
				return is_wp_error( $created ) ? self::checked_data( $created ) : self::with_review_links( $created );
			case 'wp_update_post':
				self::require_write_content();
				$pt = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'post';
				$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
				if ( $id <= 0 ) {
					throw self::invalid_arguments( array( 'id must be a positive integer' ) );
				}
				// First: the body checks judge fields of a writable type only.
				$route = self::writable_post_type_route( $pt );
				$body  = self::update_post_body( $args, $id, $pt );
				return self::with_review_links( self::dispatch( 'POST', $route . '/' . $id, $body ) );
		}
		if ( empty( $def['catalog'] ) && class_exists( 'AI_Site_Connector_MCP_Read_Tools' ) && AI_Site_Connector_MCP_Read_Tools::handles( $def['name'] ) ) {
			return AI_Site_Connector_MCP_Read_Tools::call( $def['name'], $args );
		}
		if ( empty( $def['catalog'] ) ) {
			// Unreachable: every core tool is handled above.
			throw new LogicException( 'No dispatcher for tool ' . esc_html( $def['name'] ) );
		}
		$route = (string) $def['catalog']['route'];
		foreach ( $def['path_args'] as $var => $arg ) {
			$value = isset( $args[ $arg ] ) ? (int) $args[ $arg ] : 0;
			if ( $value <= 0 ) {
				throw self::invalid_arguments( array( sanitize_key( $arg ) . ' must be a positive integer' ) );
			}
			$route = str_replace( '<' . $var . '>', (string) $value, $route );
			unset( $args[ $arg ] );
		}
		$props = isset( $def['input_schema']['properties'] ) && is_array( $def['input_schema']['properties'] ) ? array_keys( $def['input_schema']['properties'] ) : array();
		// R28API-01: validate_value() accepts a JSON integer for a string
		// argument, but core REST validation of the catalog route would
		// refuse it, so it is sent as the string the validator checked.
		// R56API-01: null (not provided) arguments are dropped there too.
		$args = self::stringify_numbers( $def['input_schema'], $args );
		return self::dispatch_checked( (string) $def['catalog']['method'], $route, self::pick( $args, $props ) );
	}

	/**
	 * Integer values of string-typed properties, cast to strings the way
	 * validate_value() checks them, recursing into object properties and
	 * array items (R28API-01). validate_value() refuses floats for strings.
	 * Declared object properties that are null are removed (R56API-01):
	 * the validator treats them as not provided, and core REST would run
	 * its type check on a present null and answer 400. Everything else is
	 * returned unchanged.
	 *
	 * @param array $schema Schema of the value.
	 * @param mixed $value  Value.
	 * @return mixed
	 */
	private static function stringify_numbers( array $schema, $value ) {
		$type = isset( $schema['type'] ) ? $schema['type'] : null;
		if ( 'string' === $type ) {
			return is_int( $value ) ? (string) $value : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( 'object' === $type && isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			foreach ( $schema['properties'] as $key => $prop ) {
				if ( array_key_exists( $key, $value ) && null === $value[ $key ] ) {
					// R56API-01: object_errors() counts null as not provided,
					// so it is not sent either; core REST would refuse it.
					unset( $value[ $key ] );
				} elseif ( array_key_exists( $key, $value ) && is_array( $prop ) ) {
					$value[ $key ] = self::stringify_numbers( $prop, $value[ $key ] );
				}
			}
		} elseif ( 'array' === $type && isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			foreach ( $value as $i => $item ) {
				$value[ $i ] = self::stringify_numbers( $schema['items'], $item );
			}
		}
		return $value;
	}

	/**
	 * Replay of a wp_create_post idempotency key (R5SEC-17): the stored
	 * envelope holds only the post id, so the post is re-read through the
	 * core REST route with the current caller's permissions. A caller who
	 * can no longer edit the post gets 403 instead of its content.
	 *
	 * @param string $route    Collection route, e.g. /wp/v2/posts.
	 * @param array  $envelope Envelope from AI_Site_Connector_Idempotency.
	 * @return mixed|WP_Error Post data, or a WP_Error (403 no access, 404 gone).
	 * @throws AI_Site_Connector_MCP_Tool_Error When the REST read fails.
	 */
	public static function replay_created_post( $route, array $envelope ) {
		$id = isset( $envelope['id'] ) ? (int) $envelope['id'] : 0;
		if ( $id <= 0 || ! get_post( $id ) ) {
			return AI_Site_Connector_Idempotency::replay_missing();
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return AI_Site_Connector_Idempotency::replay_forbidden();
		}
		return self::get_post( $route . '/' . $id );
	}

	/**
	 * Core /wp/v2 body for wp_create_post (API-30). The inputSchema already
	 * limits status to CREATE_STATUSES; this adds the checks core would
	 * answer with an opaque error or silently ignore: future needs a future
	 * date (core publishes a past one at once), categories/tags only apply
	 * to post types with that taxonomy, and core drops unknown term ids, an
	 * unusable featured_media (R62API-01) and a title, content or excerpt
	 * the post type does not support (R63API-01) without an error.
	 *
	 * @param array  $args Validated arguments.
	 * @param string $pt   Post type slug.
	 * @return array
	 * @throws AI_Site_Connector_MCP_Tool_Error On an invalid combination.
	 */
	public static function create_post_body( array $args, $pt ) {
		$status = isset( $args['status'] ) ? strtolower( (string) $args['status'] ) : 'draft';
		$errors = array();
		if ( ! in_array( $status, self::CREATE_STATUSES, true ) ) {
			$errors[] = 'status must be one of: ' . implode( ', ', self::CREATE_STATUSES );
		}
		$date = isset( $args['date'] ) ? trim( (string) $args['date'] ) : '';
		if ( 'future' === $status && ! self::is_future_date( $date ) ) {
			$errors[] = 'status future needs a date at least 2 minutes in the future';
		}
		// title and content are required here, so an empty value is not refused.
		$given = array();
		foreach ( array( 'title', 'content', 'excerpt' ) as $arg ) {
			if ( isset( $args[ $arg ] ) && '' !== $args[ $arg ] ) {
				$given[ $arg ] = $args[ $arg ];
			}
		}
		$errors = array_merge( $errors, self::unsupported_fields( $given, (string) $pt ) );
		foreach ( array( 'categories' => 'category', 'tags' => 'post_tag' ) as $arg => $taxonomy ) {
			if ( ! empty( $args[ $arg ] ) && ! is_object_in_taxonomy( 'media' === $pt ? 'attachment' : $pt, $taxonomy ) ) {
				$errors[] = sprintf( '%s cannot be set on post_type %s (it has no %s taxonomy)', $arg, $pt, $taxonomy );
			} elseif ( ! empty( $args[ $arg ] ) && is_array( $args[ $arg ] ) ) {
				$unknown = self::unknown_terms( $args[ $arg ], $taxonomy );
				if ( $unknown ) {
					$errors[] = sprintf( '%s: no %s term with ID %s (see wp_list_terms)', $arg, $taxonomy, implode( ', ', $unknown ) );
				}
			}
		}
		$media = isset( $args['featured_media'] ) ? absint( $args['featured_media'] ) : 0;
		if ( $media > 0 ) {
			$check = AI_Site_Connector_Content_Update::check_featured_image( (string) $pt, $media, 'featured_media' );
			if ( is_wp_error( $check ) ) {
				$errors[] = rtrim( $check->get_error_message(), '.' );
			} elseif ( '' === wp_get_attachment_image( $media, 'thumbnail' ) ) {
				// set_post_thumbnail() stores nothing for such an image.
				$errors[] = 'featured_media has no image file WordPress can display';
			}
		}
		if ( $errors ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::invalid_arguments( $errors );
		}
		$body = array(
			'title'   => isset( $args['title'] ) ? (string) $args['title'] : '',
			'content' => isset( $args['content'] ) ? (string) $args['content'] : '',
			'status'  => $status,
		);
		if ( '' !== $date ) {
			$body['date'] = self::rest_date( $date );
		}
		if ( isset( $args['excerpt'] ) ) {
			$body['excerpt'] = (string) $args['excerpt'];
		}
		foreach ( array( 'categories', 'tags' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
				$body[ $key ] = array_values( array_unique( array_map( 'intval', $args[ $key ] ) ) );
			}
		}
		if ( isset( $args['featured_media'] ) ) {
			$body['featured_media'] = $media;
		}
		return $body;
	}

	/**
	 * Errors for a title, content or excerpt in $args that core's REST
	 * controller would ignore (R63API-01): on a custom post type it offers
	 * each one only with the matching post type support. post and page have
	 * fixed schemas with all three. A type's own REST controller may offer
	 * a field without the support, so its schema is asked too.
	 *
	 * @param array  $args Arguments; null counts as not given.
	 * @param string $pt   Post type slug.
	 * @return string[]
	 */
	private static function unsupported_fields( array $args, $pt ) {
		if ( in_array( $pt, array( 'post', 'page' ), true ) ) {
			return array();
		}
		$errors = array();
		$props  = null;
		foreach ( array( 'title' => 'title', 'content' => 'editor', 'excerpt' => 'excerpt' ) as $arg => $support ) {
			if ( ! isset( $args[ $arg ] ) || post_type_supports( $pt, $support ) ) {
				continue;
			}
			if ( null === $props ) {
				$props      = array();
				$type       = get_post_type_object( $pt );
				$controller = $type && ! empty( $type->rest_controller_class ) ? $type->get_rest_controller() : null;
				if ( $controller ) {
					$schema = $controller->get_item_schema();
					$props  = isset( $schema['properties'] ) ? (array) $schema['properties'] : array();
				}
			}
			if ( ! isset( $props[ $arg ] ) ) {
				$errors[] = sprintf( '%s cannot be set on post_type %s (it has no %s support)', $arg, $pt, $support );
			}
		}
		return $errors;
	}

	/**
	 * The ids in $ids that are not terms of $taxonomy (R62API-01).
	 *
	 * @param array  $ids      Term ids.
	 * @param string $taxonomy Taxonomy slug.
	 * @return int[]
	 */
	private static function unknown_terms( array $ids, $taxonomy ) {
		$unknown = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$term = get_term( $id, $taxonomy );
			if ( ! $term || is_wp_error( $term ) ) {
				$unknown[] = $id;
			}
		}
		return $unknown;
	}

	/**
	 * Core /wp/v2 body for wp_update_post (R15API-01). status future needs
	 * a future date: either the date argument, or a fixed (non-floating)
	 * future date the post already has. Otherwise core resets a draft's
	 * floating date to now and wp_insert_post publishes the post at once,
	 * and this legacy tool keeps no snapshot to undo that. A title or
	 * content the post type does not support is refused, even an empty one:
	 * core would ignore it and answer success (R63API-01).
	 *
	 * @param array  $args Validated arguments.
	 * @param int    $id   Post ID.
	 * @param string $pt   Post type slug, already checked as writable.
	 * @return array
	 * @throws AI_Site_Connector_MCP_Tool_Error On an unsupported field, or status future without a future date.
	 */
	public static function update_post_body( array $args, $id, $pt = 'post' ) {
		$errors = self::unsupported_fields( $args, (string) $pt );
		if ( $errors ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::invalid_arguments( $errors );
		}
		$body = array();
		foreach ( array( 'title', 'content', 'status' ) as $k ) {
			if ( isset( $args[ $k ] ) ) {
				$body[ $k ] = (string) $args[ $k ];
			}
		}
		$date = isset( $args['date'] ) ? trim( (string) $args['date'] ) : '';
		if ( isset( $body['status'] ) && 'future' === strtolower( $body['status'] ) ) {
			$body['status'] = 'future';
			if ( '' !== $date ? ! self::is_future_date( $date ) : ! self::has_future_date( (int) $id ) ) {
				// JSON-encoded into the MCP result, never echoed as HTML.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw self::invalid_arguments( array( 'status future needs a date at least 2 minutes in the future: pass date (site timezone, e.g. 2030-01-31T09:00:00), or use wp_update_content' ) );
			}
		}
		if ( '' !== $date ) {
			// Send date_gmt alone when the date parses. Core's REST route
			// ignores a date equal to the post's current local date, and
			// it reads date_gmt only when date is absent, so a draft with a
			// floating date would still be reset to now (and a future
			// status would publish it at once). date_gmt differs from the
			// draft's zero GMT date and sticks. An unparseable date goes to
			// core as date, which rejects it with a 400.
			$gmt = self::gmt_date( $date );
			if ( '' !== $gmt ) {
				$body['date_gmt'] = $gmt;
			} else {
				$body['date'] = self::rest_date( $date );
			}
		}
		return $body;
	}

	/**
	 * Whether a post has a fixed publish date after now. A draft whose GMT
	 * date is zero has a floating date that core replaces with now.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function has_future_date( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || empty( $post->post_date_gmt ) || '0000-00-00 00:00:00' === $post->post_date_gmt ) {
			return false;
		}
		$when = strtotime( $post->post_date_gmt . ' UTC' );
		return false !== $when && $when > time() + self::FUTURE_MIN_LEAD;
	}

	/**
	 * Add edit_link and, for unpublished posts, preview_link to a core
	 * create/update response, so the agent can hand a human a link to review
	 * the draft it just wrote (FEAT-10).
	 *
	 * @param mixed $data Core REST post response data.
	 * @return mixed
	 */
	private static function with_review_links( $data ) {
		if ( ! is_array( $data ) || empty( $data['id'] ) || ! class_exists( 'AI_Site_Connector_URL_Resolver' ) ) {
			return $data;
		}
		return array_merge( $data, AI_Site_Connector_URL_Resolver::review_links( (int) $data['id'] ) );
	}

	/**
	 * The definition of a tool name, or null when unknown.
	 *
	 * @param string $name Tool name.
	 * @return array|null
	 */
	private static function definition( $name ) {
		$defs = self::tool_definitions();
		return isset( $defs[ $name ] ) ? $defs[ $name ] : null;
	}

	/**
	 * Tool error for arguments that do not match the tool's inputSchema.
	 *
	 * @param string[] $errors Validation messages.
	 * @return AI_Site_Connector_MCP_Tool_Error
	 */
	private static function invalid_arguments( array $errors ) {
		return new AI_Site_Connector_MCP_Tool_Error(
			array(
				'status'  => 400,
				'code'    => 'asc_invalid_arguments',
				'message' => 'Invalid arguments: ' . implode( '; ', $errors ),
				'errors'  => array_values( $errors ),
			)
		);
	}

	/**
	 * Validate tools/call arguments against a tool's inputSchema.
	 *
	 * Implements the JSON Schema subset the descriptors use (type, enum,
	 * required, properties, additionalProperties: false, items, minItems,
	 * maxItems, minLength, maxLength, pattern, minimum, maximum), recursing
	 * into nested objects and array items, identically on every supported
	 * WordPress version and for in-process tools that never reach REST
	 * argument validation (R5API-16). null counts as "not provided".
	 * Integers may arrive as integral floats or digit strings; booleans as
	 * true/false, "true"/"false", 1/0.
	 *
	 * @param array $schema Object schema.
	 * @param array $args   Decoded arguments.
	 * @return string[] Error messages; empty when valid.
	 */
	public static function validate_arguments( array $schema, array $args ) {
		return self::object_errors( $schema, $args, '' );
	}

	/**
	 * Errors for an object value: required, properties and
	 * additionalProperties: false.
	 *
	 * @param array  $schema Object schema.
	 * @param array  $value  Decoded object.
	 * @param string $prefix Label prefix for nested objects ('' at the top).
	 * @return string[]
	 */
	private static function object_errors( array $schema, array $value, $prefix ) {
		$errors = array();
		$props  = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		// A boolean "required" is the draft-03 per-property form WordPress
		// handles itself; only the list form names required keys.
		$required = isset( $schema['required'] ) && is_array( $schema['required'] ) ? $schema['required'] : array();
		foreach ( $required as $key ) {
			if ( is_scalar( $key ) && ! isset( $value[ $key ] ) ) {
				$errors[] = $prefix . $key . ' is required';
			}
		}
		foreach ( $value as $key => $item ) {
			if ( null === $item ) {
				continue;
			}
			if ( ! isset( $props[ $key ] ) || ! is_array( $props[ $key ] ) ) {
				if ( isset( $schema['additionalProperties'] ) && false === $schema['additionalProperties'] ) {
					$errors[] = $prefix . $key . ' is not a known argument';
				}
				continue;
			}
			$error = self::validate_value( $props[ $key ], $item, $prefix . $key );
			if ( null !== $error ) {
				$errors[] = $error;
			}
		}
		return $errors;
	}

	/**
	 * @param array  $schema Property schema.
	 * @param mixed  $value  Value (not null).
	 * @param string $label  Name used in the message.
	 * @return string|null Error message, or null when valid.
	 */
	private static function validate_value( array $schema, $value, $label ) {
		$type = isset( $schema['type'] ) ? $schema['type'] : null;
		switch ( $type ) {
			case 'integer':
				$ok = is_int( $value )
					|| ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < PHP_INT_MAX )
					|| ( is_string( $value ) && 1 === preg_match( '/^-?[0-9]{1,18}$/', $value ) );
				if ( ! $ok ) {
					return $label . ' must be an integer';
				}
				$num = (int) $value;
				if ( isset( $schema['minimum'] ) && $num < $schema['minimum'] ) {
					return $label . ' must be >= ' . $schema['minimum'];
				}
				if ( isset( $schema['maximum'] ) && $num > $schema['maximum'] ) {
					return $label . ' must be <= ' . $schema['maximum'];
				}
				break;
			case 'string':
				// An integer is sent on as its exact string (R28API-01). A
				// float is not: PHP cannot give back the JSON text, so 2.0
				// would become "2" and 1.10 "1.1" (another block path).
				if ( is_float( $value ) ) {
					return $label . ' must be a string (quote numbers with a decimal point)';
				}
				if ( ! is_string( $value ) && ! is_int( $value ) ) {
					return $label . ' must be a string';
				}
				$error = self::string_error( $schema, (string) $value, $label );
				if ( null !== $error ) {
					return $error;
				}
				break;
			case 'boolean':
				if ( ! is_bool( $value ) && ! in_array( $value, array( 'true', 'false', '1', '0', 1, 0 ), true ) ) {
					return $label . ' must be a boolean';
				}
				break;
			case 'object':
				if ( ! is_array( $value ) || ( array() !== $value && self::is_list( $value ) ) ) {
					return $label . ' must be an object';
				}
				$errors = self::object_errors( $schema, $value, $label . '.' );
				if ( $errors ) {
					return $errors[0];
				}
				break;
			case 'array':
				if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
					return $label . ' must be an array';
				}
				if ( isset( $schema['minItems'] ) && count( $value ) < $schema['minItems'] ) {
					return $label . ' must have at least ' . $schema['minItems'] . ' items';
				}
				if ( isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
					return $label . ' must have at most ' . $schema['maxItems'] . ' items';
				}
				if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
					foreach ( $value as $i => $item ) {
						$error = null === $item ? $label . '[' . $i . '] must not be null' : self::validate_value( $schema['items'], $item, $label . '[' . $i . ']' );
						if ( null !== $error ) {
							return $error;
						}
					}
				}
				break;
		}
		// R16API-02: compare the value as the type check accepted it, so
		// "302" or 302.0 matches an integer enum of 302 and "false" a
		// boolean enum of false.
		$enum_value = $value;
		if ( 'integer' === $type ) {
			$enum_value = (int) $value;
		} elseif ( 'boolean' === $type && ! is_bool( $value ) ) {
			$enum_value = in_array( $value, array( 'true', '1', 1 ), true );
		}
		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! in_array( $enum_value, $schema['enum'], true ) ) {
			return $label . ' must be one of: ' . implode( ', ', array_map( 'strval', array_filter( $schema['enum'], 'is_scalar' ) ) );
		}
		return null;
	}

	/**
	 * minLength / maxLength (in characters, as WordPress counts them) and
	 * pattern (an unanchored ECMA-style regex without delimiters, matched the
	 * way rest_validate_json_schema_pattern() does).
	 *
	 * @param array  $schema String schema.
	 * @param string $value  Value.
	 * @param string $label  Name used in the message.
	 * @return string|null
	 */
	private static function string_error( array $schema, $value, $label ) {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		if ( isset( $schema['minLength'] ) && $length < (int) $schema['minLength'] ) {
			return $label . ' must be at least ' . (int) $schema['minLength'] . ' characters long';
		}
		if ( isset( $schema['maxLength'] ) && $length > (int) $schema['maxLength'] ) {
			return $label . ' must be at most ' . (int) $schema['maxLength'] . ' characters long';
		}
		if ( isset( $schema['pattern'] ) && is_string( $schema['pattern'] ) && '' !== $schema['pattern'] ) {
			$regex = '#' . str_replace( '#', '\\#', $schema['pattern'] ) . '#u';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An invalid pattern in a schema must not warn on every call.
			$match = @preg_match( $regex, $value );
			// false with a pattern that compiles means the value is not valid
			// UTF-8: refused. A pattern that does not compile is skipped; the
			// REST route behind the tool still validates.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- See above.
			if ( 0 === $match || ( false === $match && false !== @preg_match( $regex, '' ) ) ) {
				return $label . ' does not match pattern ' . $schema['pattern'];
			}
		}
		return null;
	}

	/**
	 * Whether an array is a JSON list (sequential 0..n-1 keys).
	 *
	 * @param array $value Array.
	 * @return bool
	 */
	private static function is_list( array $value ) {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	private static function pick( array $args, array $keys ) {
		return array_intersect_key( $args, array_flip( $keys ) );
	}

	/**
	 * Dispatch to one of this plugin's routes and surface HTTP errors as an
	 * MCP tool error instead of a "successful" error payload.
	 *
	 * @throws AI_Site_Connector_MCP_Tool_Error When the route returns >= 400.
	 */
	private static function dispatch_checked( $method, $route, array $params = array() ) {
		$req = new WP_REST_Request( $method, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . $route );
		if ( 'GET' === $method ) {
			$req->set_query_params( $params );
		} else {
			$req->set_body_params( $params );
		}
		return self::checked_data( rest_do_request( $req ) );
	}

	/**
	 * Response data, or an MCP tool error when the request failed (#111).
	 *
	 * @param WP_REST_Response|WP_Error $resp Result of rest_do_request().
	 * @return mixed
	 * @throws AI_Site_Connector_MCP_Tool_Error When the route returns >= 400.
	 */
	private static function checked_data( $resp ) {
		if ( is_wp_error( $resp ) ) {
			// WordPress < 5.7 returns rest_pre_dispatch errors unconverted.
			$err_data = $resp->get_error_data();
			$resp     = new WP_REST_Response(
				array(
					'code'    => $resp->get_error_code(),
					'message' => $resp->get_error_message(),
					'data'    => $err_data,
				),
				is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 500
			);
		}
		$data = $resp->get_data();
		if ( $resp->get_status() >= 400 ) {
			$payload = array(
				'status'  => (int) $resp->get_status(),
				'code'    => is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'error',
				'message' => is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'Request failed.',
			);
			$detail  = is_array( $data ) ? self::error_detail( isset( $data['data'] ) ? $data['data'] : null ) : array();
			if ( $detail ) {
				// Which field failed and why (param, params, details, reason, ...),
				// as REST and WP-CLI already show it (QAL-03).
				$payload['data'] = $detail;
			}
			// The payload is JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error( $payload );
			// phpcs:enable
		}
		return $data;
	}

	/**
	 * The detail of a REST error's `data` member, without the status that
	 * the payload already carries.
	 *
	 * @param mixed $data WP_Error data / REST error `data`.
	 * @return array Empty when there is nothing beyond the status.
	 */
	public static function error_detail( $data ) {
		if ( ! is_array( $data ) ) {
			return array();
		}
		unset( $data['status'] );
		return $data;
	}

	/**
	 * Writes through MCP honour the write_content tool permission and
	 * read-only mode, like every other plugin write path.
	 *
	 * @throws AI_Site_Connector_MCP_Tool_Error When writes are not allowed.
	 */
	private static function require_write_content() {
		self::require_tool( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT );
	}

	/**
	 * Apply a tool permission gate to MCP tools that call core /wp/v2
	 * routes directly (plugin routes check their own gate).
	 *
	 * @param string $tool Tool slug from AI_Site_Connector_Permissions::catalog().
	 * @throws AI_Site_Connector_MCP_Tool_Error When the tool is not allowed.
	 */
	private static function require_tool( $tool ) {
		$gate = AI_Site_Connector_Permissions::require_permission( $tool );
		if ( is_wp_error( $gate ) ) {
			$data = $gate->get_error_data();
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error(
				array(
					'status'  => 403,
					'code'    => $gate->get_error_code(),
					'message' => $gate->get_error_message(),
					'reason'  => is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : '',
				)
			);
			// phpcs:enable
		}
	}

	/**
	 * List one page of a post type. Returns the items plus the X-WP-Total /
	 * X-WP-TotalPages counts so agents can page past the first 100 (API-11).
	 *
	 * @return AI_Site_Connector_MCP_Paged_Result
	 */
	private static function list_posts( array $args, $default_pt ) {
		$pt    = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : $default_pt;
		$route = self::post_type_route( $pt );
		foreach ( array( 'categories' => 'category', 'tags' => 'post_tag' ) as $arg => $taxonomy ) {
			if ( ! empty( $args[ $arg ] ) && ! is_object_in_taxonomy( 'media' === $pt ? 'attachment' : $pt, $taxonomy ) ) {
				// JSON-encoded into the MCP result, never echoed as HTML.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw self::invalid_arguments( array( sprintf( '%s cannot filter post_type %s (it has no %s taxonomy)', $arg, $pt, $taxonomy ) ) );
			}
		}
		$query  = self::list_query( $args, $pt );
		$fields = self::list_fields( $args );
		if ( $fields ) {
			// Core then skips preparing (and rendering) every other field.
			$query['_fields'] = self::rest_fields_param( $fields, $pt );
		}
		$req = new WP_REST_Request( 'GET', $route );
		$req->set_query_params( $query );
		$resp  = rest_do_request( $req );
		$items = self::checked_data( $resp );
		$items = is_array( $items ) ? array_values( $items ) : array();
		if ( $fields ) {
			$items = self::project_items( $items, $fields, ! empty( $args['compact'] ) && in_array( $args['compact'], array( true, 'true', '1', 1 ), true ) );
			foreach ( $items as $i => $item ) {
				if ( array() === $item ) {
					// Each item stays a JSON object, not [].
					$items[ $i ] = new stdClass();
				}
			}
		}

		$headers    = $resp instanceof WP_HTTP_Response ? $resp->get_headers() : array();
		$pagination = self::list_pagination(
			$query,
			isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : count( $items ),
			isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1
		);
		return new AI_Site_Connector_MCP_Paged_Result( $items, $pagination );
	}

	/**
	 * Pagination block for one wp_list_posts page.
	 *
	 * Steps by the rows core read, not the items it returned (R25API-01):
	 * WP_REST_Posts_Controller::get_items() takes per_page rows from the
	 * database and drops any the user cannot read (another author's draft
	 * for a contributor), while X-WP-Total still counts every row. Stepping
	 * by count( $items ) then repeats rows, or loops on the same offset when
	 * the whole page was dropped.
	 *
	 * @param array $query       Core query from list_query().
	 * @param int   $total       X-WP-Total.
	 * @param int   $total_pages X-WP-TotalPages.
	 * @return array
	 */
	public static function list_pagination( array $query, $total, $total_pages ) {
		$per_page = (int) $query['per_page'];
		$page     = (int) $query['page'];
		$offset   = isset( $query['offset'] ) ? (int) $query['offset'] : null;
		if ( null === $offset ) {
			$skipped  = ( $page - 1 ) * $per_page;
			$has_more = $page < $total_pages;
		} else {
			$skipped  = $offset;
			$has_more = $offset + $per_page < $total;
		}
		$next = $skipped + $per_page;
		// R5API-17: the shared block (limit, offset, total, has_more,
		// next_offset) plus the per_page / page fields older clients read.
		$pagination = AI_Site_Connector_Paging::block( $per_page, $skipped, $total, $has_more, $has_more ? $next : null ) + array(
			'total_pages' => $total_pages,
			'per_page'    => $per_page,
		);
		if ( null === $offset ) {
			$pagination['page']      = $page;
			$pagination['next_page'] = $has_more ? $page + 1 : null;
		}
		return $pagination;
	}

	/**
	 * Core /wp/v2 collection query for wp_list_posts arguments (already
	 * validated against the inputSchema). Filters core does not know for a
	 * post type are caught by core's own validation or by list_posts().
	 *
	 * Without a status argument the default is publish, except for
	 * attachments: core's media route only accepts inherit, private and
	 * trash, so they default to inherit (R14API-01).
	 *
	 * @param array  $args Tool arguments.
	 * @param string $pt   Resolved post type (default: the post_type argument).
	 * @return array Query params; always has per_page, status and page.
	 */
	public static function list_query( array $args, $pt = '' ) {
		if ( '' === $pt && isset( $args['post_type'] ) ) {
			$pt = sanitize_key( $args['post_type'] );
		}
		$default_status = in_array( $pt, array( 'attachment', 'media' ), true ) ? 'inherit' : 'publish';
		$query          = array(
			// R5API-17: limit is accepted as an alias of per_page.
			'per_page' => AI_Site_Connector_Paging::normalize( $args, 10, self::LIST_MAX_PER_PAGE, 'per_page' )['limit'],
			'status'   => isset( $args['status'] ) ? sanitize_key( $args['status'] ) : $default_status,
			'page'     => isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1,
		);
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$query['search'] = (string) $args['search'];
		}
		if ( isset( $args['offset'] ) ) {
			// R23API-02: offset wins over page (Paging::normalize()). Core's
			// WP_Query falls back to paged when offset is 0, and the posts
			// controller rejects a page past the last one, so send page=1.
			$query['offset'] = max( 0, (int) $args['offset'] );
			$query['page']   = 1;
		}
		foreach ( array( 'categories', 'tags' ) as $key ) {
			if ( ! empty( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
				$query[ $key ] = array_values( array_unique( array_map( 'intval', $args[ $key ] ) ) );
			}
		}
		if ( isset( $args['author'] ) ) {
			$query['author'] = absint( $args['author'] );
		}
		foreach ( array( 'after', 'before' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
				$query[ $key ] = self::rest_date( (string) $args[ $key ] );
			}
		}
		// R58API-04: core reads an empty slug as "no filter", so a slug that
		// sanitizes away is refused.
		$slugs = AI_Site_Connector_Params::slug_filter( 'slug', isset( $args['slug'] ) ? $args['slug'] : '' );
		if ( is_wp_error( $slugs ) ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::invalid_arguments( array( $slugs->get_error_message() ) );
		}
		if ( $slugs ) {
			$query['slug'] = $slugs;
		}
		if ( isset( $args['orderby'] ) ) {
			$query['orderby'] = sanitize_key( $args['orderby'] );
		}
		if ( isset( $args['order'] ) ) {
			$query['order'] = 'asc' === strtolower( (string) $args['order'] ) ? 'asc' : 'desc';
		}
		return $query;
	}

	/**
	 * Whether a site-local date is after now (unparseable: no).
	 *
	 * @param string $value Date argument.
	 * @return bool
	 */
	private static function is_future_date( $value ) {
		$when = self::parse_date( $value );
		return null !== $when && $when->getTimestamp() > time() + self::FUTURE_MIN_LEAD;
	}

	/**
	 * A site-local date as GMT for core's date_gmt (unparseable: '').
	 *
	 * @param string $value Date argument.
	 * @return string
	 */
	private static function gmt_date( $value ) {
		$when = self::parse_date( $value );
		return null === $when ? '' : $when->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s' );
	}

	/**
	 * Parse a date argument, in the site timezone unless it has an offset.
	 * Only complete dates that rest_date() can put in the format core's
	 * rest_parse_date() accepts are dates (R61API-01): PHP alone also reads "2030" as 20:30 today, "2030-01"
	 * and "tomorrow".
	 *
	 * @param string $value Date argument.
	 * @return DateTimeImmutable|null Null when unparseable.
	 */
	private static function parse_date( $value ) {
		$value = self::rest_date( $value );
		if ( false === rest_parse_date( $value ) ) {
			return null;
		}
		try {
			return new DateTimeImmutable( $value, function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Core accepts only YYYY-MM-DDTHH:MM:SS with an optional offset; agents
	 * also send a bare date, no seconds, +0200 or ISO 8601's other forms.
	 * Rewrite a complete date (year, month and day, then an optional time
	 * and timezone) to core's format, a bare date to midnight. Anything else
	 * goes to core as is (core rejects it with a 400 the agent sees), except
	 * a day that is not in the calendar: PHP and core would move 2030-02-31
	 * to 3 March, so it is refused here (R62QA-02).
	 *
	 * @param string $value Date argument.
	 * @return string
	 * @throws AI_Site_Connector_MCP_Tool_Error On a day that does not exist.
	 */
	private static function rest_date( $value ) {
		$value = trim( $value );
		if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})[Tt ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::\d{2})?)?$/', $value, $m ) ) {
			self::require_real_day( $m[1] );
			return $value;
		}
		// Calendar (2030-01-31, 2030/1/31, 20300131), week (2030-W05-4) or ordinal (2030-031) date.
		$date = '(?<date>\d{4}(?<ds>[-\/])\d{1,2}\k<ds>\d{1,2}|\d{8}|\d{4}-?W\d{2}-?[0-7]|\d{4}-\d{3})';
		$time = '(?<h>\d{2}|\d(?=:))(?:(?<ts>:?)(?<m>\d{2})(?:\k<ts>(?<s>\d{2})(?:\.\d+)?)?)?';
		if ( 1 !== preg_match( '/^' . $date . '(?:(?:[Tt]|\s+)' . $time . '(?:\s*(?<zone>[A-Za-z+-]\S*))?)?$/', $value, $m ) ) {
			return $value;
		}
		self::require_real_day( $m['date'] );
		$part = static function ( $key ) use ( $m ) {
			return str_pad( isset( $m[ $key ] ) ? $m[ $key ] : '', 2, '0', STR_PAD_LEFT );
		};
		try {
			// PHP 7.4 reads an ordinal date only with a dot (2030.031).
			$day  = preg_replace( '/^(\d{4})-(\d{3})$/', '$1.$2', $m['date'] );
			$day  = new DateTimeImmutable( $day, new DateTimeZone( 'UTC' ) );
			$full = $day->format( 'Y-m-d' ) . 'T' . $part( 'h' ) . ':' . $part( 'm' ) . ':' . $part( 's' );
			if ( empty( $m['zone'] ) ) {
				return $full;
			}
			// Let the date parser read the timezone: on PHP 7.4 DateTimeZone
			// makes EDT -05:00 and "+1day" +01:00. The parser also reads
			// words (tomorrow, pm), so the suffix must be only a timezone.
			$zone = date_parse( '2000-01-01T00:00:00 ' . $m['zone'] );
			if ( empty( $zone['zone_type'] ) || isset( $zone['relative'] ) || $zone['error_count'] || $zone['warning_count'] ) {
				return $value;
			}
			$when = new DateTimeImmutable( $full . ' ' . $m['zone'] );
			// Core's format has no seconds in the offset (+02:00:30).
			return 0 === $when->getOffset() % 60 ? $when->format( 'Y-m-d\TH:i:sP' ) : $value;
		} catch ( Exception $e ) {
			return $value;
		}
	}

	/**
	 * Refuse a day that is not in the calendar (R62QA-02): month 2 day 31,
	 * day 366 of a common year, week 53 of a year with 52 weeks.
	 *
	 * @param string $date Calendar, week or ordinal date rest_date() matched.
	 * @return void
	 * @throws AI_Site_Connector_MCP_Tool_Error When the day does not exist.
	 */
	private static function require_real_day( $date ) {
		if ( preg_match( '/^(\d{4})-?W(\d{2})-?(\d)$/', $date, $m ) ) {
			$day  = ( new DateTimeImmutable( '2000-01-01', new DateTimeZone( 'UTC' ) ) )->setISODate( (int) $m[1], (int) $m[2], (int) $m[3] );
			$real = $day->format( 'o-W' ) === $m[1] . '-' . $m[2];
		} elseif ( preg_match( '/^(\d{4})-(\d{3})$/', $date, $m ) ) {
			$real = (int) $m[2] >= 1 && (int) $m[2] <= ( checkdate( 2, 29, (int) $m[1] ) ? 366 : 365 );
		} else {
			$real = preg_match( '/^(\d{4})([-\/]?)(\d{1,2})\2(\d{1,2})$/', $date, $m ) && checkdate( (int) $m[3], (int) $m[4], (int) $m[1] );
		}
		if ( ! $real ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::invalid_arguments( array( sprintf( '%s is not a day in the calendar', $date ) ) );
		}
	}

	/**
	 * The _fields query value for $fields. WP_REST_Posts_Controller reads
	 * dotted names (content.raw) and prepares only that part; other
	 * controllers, attachments among them, match top-level names exactly
	 * and would drop the field, so they get the parent (caption for
	 * caption.raw) and project_items() keeps just the sub-field.
	 *
	 * @param string[] $fields Fields from list_fields().
	 * @param string   $pt     Post type (media and attachment are the same).
	 * @return string
	 */
	private static function rest_fields_param( array $fields, $pt ) {
		$pt         = 'media' === $pt ? 'attachment' : (string) $pt;
		$obj        = '' !== $pt && function_exists( 'get_post_type_object' ) ? get_post_type_object( $pt ) : null;
		$controller = $obj instanceof WP_Post_Type ? $obj->get_rest_controller() : null;
		$nested     = $controller instanceof WP_REST_Posts_Controller && ! $controller instanceof WP_REST_Attachments_Controller;
		if ( ! $nested ) {
			$fields = array_values(
				array_unique(
					array_map(
						static function ( $field ) {
							return strtok( $field, '.' );
						},
						$fields
					)
				)
			);
		}
		return implode( ',', $fields );
	}

	/**
	 * Fields to keep per list item: fields=[...] wins, compact=true means
	 * COMPACT_FIELDS, otherwise all (empty array).
	 *
	 * A field is a top-level REST field (lowercased, [a-z0-9_]) optionally
	 * followed by dotted sub-keys, e.g. content.raw or meta.my_key, the
	 * nested _fields syntax core supports since WP 5.3. Any other name is
	 * rejected rather than silently dropped, which used to leave _fields
	 * empty and return the whole object (R26API-01).
	 *
	 * @param array $args Tool arguments.
	 * @return string[]
	 * @throws AI_Site_Connector_MCP_Tool_Error When a field name is not valid.
	 */
	public static function list_fields( array $args ) {
		if ( ! empty( $args['fields'] ) && is_array( $args['fields'] ) ) {
			$fields = array();
			$bad    = array();
			foreach ( $args['fields'] as $field ) {
				$name = self::field_name( $field );
				if ( '' === $name ) {
					$bad[] = is_scalar( $field ) ? substr( (string) $field, 0, 80 ) : gettype( $field );
					continue;
				}
				$fields[] = $name;
			}
			if ( $bad ) {
				// JSON-encoded into the MCP result, never echoed as HTML.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw self::invalid_arguments( array( 'fields: invalid field name(s) ' . wp_json_encode( $bad ) . '; use top-level REST field names such as id or content, or dotted sub-fields such as content.raw' ) );
			}
			return array_values( array_unique( $fields ) );
		}
		if ( ! empty( $args['compact'] ) && in_array( $args['compact'], array( true, 'true', '1', 1 ), true ) ) {
			return self::COMPACT_FIELDS;
		}
		return array();
	}

	/**
	 * Normalised field name, or '' when it is not a valid one. The top-level
	 * part is lowercased (REST field names are); sub-keys keep their case
	 * because meta keys are case-sensitive. At most four parts.
	 *
	 * @param mixed $field Requested field.
	 * @return string
	 */
	private static function field_name( $field ) {
		if ( ! is_string( $field ) && ! is_int( $field ) ) {
			return '';
		}
		$parts = explode( '.', trim( (string) $field ) );
		if ( count( $parts ) > 4 ) {
			return '';
		}
		$parts[0] = strtolower( $parts[0] );
		if ( 1 !== preg_match( '/^[a-z0-9_]{1,64}$/', $parts[0] ) ) {
			return '';
		}
		foreach ( array_slice( $parts, 1 ) as $part ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $part ) ) {
				return '';
			}
		}
		return implode( '.', $parts );
	}

	/**
	 * Keep only $fields of each item, in that order. A dotted field
	 * (content.raw) keeps just that sub-key, nested as core's _fields does.
	 * With $flatten, {rendered: ...} values (title, excerpt, guid) become
	 * plain strings with tags stripped and entities decoded.
	 *
	 * @param array    $items   REST items.
	 * @param string[] $fields  Fields to keep.
	 * @param bool     $flatten Flatten rendered objects.
	 * @return array
	 */
	public static function project_items( array $items, array $fields, $flatten ) {
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$row = array();
			foreach ( $fields as $field ) {
				$path  = explode( '.', $field );
				$value = $item;
				foreach ( $path as $key ) {
					if ( is_object( $value ) ) {
						// register_rest_field() callbacks may return objects.
						$value = get_object_vars( $value );
					}
					if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
						continue 2;
					}
					$value = $value[ $key ];
				}
				if ( 1 === count( $path ) ) {
					$row[ $field ] = $value;
					continue;
				}
				$row = self::set_path( $row, $path, $value );
			}
			if ( $flatten ) {
				// After assembly, so title.rendered flattens like title.
				foreach ( $row as $key => $value ) {
					if ( is_array( $value ) && array_key_exists( 'rendered', $value ) ) {
						$row[ $key ] = html_entity_decode( wp_strip_all_tags( (string) $value['rendered'] ), ENT_QUOTES, 'UTF-8' );
					}
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Set $row[a][b]... = $value. A parent already copied whole (fields
	 * ["content", "content.raw"]) is left as it is.
	 *
	 * @param array    $row   Row being built.
	 * @param string[] $path  Keys, outermost first.
	 * @param mixed    $value Value.
	 * @return array
	 */
	private static function set_path( array $row, array $path, $value ) {
		$key = array_shift( $path );
		if ( ! $path ) {
			$row[ $key ] = $value;
			return $row;
		}
		if ( ! array_key_exists( $key, $row ) ) {
			$row[ $key ] = array();
		} elseif ( ! is_array( $row[ $key ] ) ) {
			return $row;
		}
		$row[ $key ] = self::set_path( $row[ $key ], $path, $value );
		return $row;
	}

	/**
	 * Fetch one post in the edit context, so content/title/excerpt carry
	 * `raw` (block comments, shortcodes) alongside `rendered` and agents can
	 * round-trip them through wp_update_content. Callers who may read but
	 * not edit the post get the view context, as before.
	 *
	 * With $fields only those fields (or dotted sub-fields) are prepared
	 * (_fields) and returned; with $compact {raw, rendered} objects collapse to one
	 * string (R5API-14).
	 *
	 * @param string   $path    Item route, e.g. /wp/v2/posts/5.
	 * @param string[] $fields  Fields to keep (empty: all).
	 * @param bool     $compact Collapse {raw, rendered} objects.
	 * @param string   $pt      Post type, for the _fields syntax its controller reads.
	 * @return mixed
	 */
	private static function get_post( $path, array $fields = array(), $compact = false, $pt = '' ) {
		$query = array( 'context' => 'edit' );
		if ( $fields ) {
			$query['_fields'] = self::rest_fields_param( $fields, $pt );
		}
		$req = new WP_REST_Request( 'GET', $path );
		$req->set_query_params( $query );
		$resp = rest_do_request( $req );
		if ( 'rest_forbidden_context' === self::error_code( $resp ) ) {
			unset( $query['context'] );
			$req = new WP_REST_Request( 'GET', $path );
			$req->set_query_params( $query );
			$resp = rest_do_request( $req );
		}
		$data = self::checked_data( $resp );
		if ( ! is_array( $data ) ) {
			return $data;
		}
		if ( $fields ) {
			$rows = self::project_items( array( $data ), $fields, false );
			$data = isset( $rows[0] ) ? $rows[0] : array();
		}
		$data = $compact ? self::compact_item( $data ) : $data;
		// None of the fields exist: still a JSON object, not {items: []}.
		return array() === $data ? new stdClass() : $data;
	}

	/**
	 * Core fields that are {raw, rendered} objects. Only these collapse, so
	 * meta or plugin fields that happen to have a raw key stay intact.
	 */
	const RENDERED_FIELDS = array( 'title', 'content', 'excerpt', 'guid', 'caption', 'description' );

	/**
	 * Collapse each {raw, rendered} core field (RENDERED_FIELDS) of one REST
	 * item to a single string: raw when present (edit context), else
	 * rendered (R5API-14).
	 *
	 * @param array $item REST item.
	 * @return array
	 */
	public static function compact_item( array $item ) {
		foreach ( self::RENDERED_FIELDS as $key ) {
			$value = isset( $item[ $key ] ) ? $item[ $key ] : null;
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( array_key_exists( 'raw', $value ) && is_string( $value['raw'] ) ) {
				$item[ $key ] = $value['raw'];
			} elseif ( array_key_exists( 'rendered', $value ) && is_string( $value['rendered'] ) ) {
				$item[ $key ] = $value['rendered'];
			}
		}
		return $item;
	}

	/**
	 * Error code of a failed rest_do_request() result, or '' on success.
	 *
	 * @param WP_REST_Response|WP_Error $resp Result.
	 * @return string
	 */
	private static function error_code( $resp ) {
		if ( is_wp_error( $resp ) ) {
			return (string) $resp->get_error_code();
		}
		$data = $resp->get_data();
		return $resp->get_status() >= 400 && is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}

	private static function dispatch( $method, $path, $body = null ) {
		$req = new WP_REST_Request( $method, $path );
		if ( null !== $body ) {
			$req->set_body_params( $body );
		}
		return self::checked_data( rest_do_request( $req ) );
	}

	/**
	 * REST collection route for a post type: only types registered with
	 * show_in_rest, using their own namespace and base. Anything else is
	 * refused instead of silently becoming a blog post (#118).
	 *
	 * A rest_base with a regex group, such as the wp_font_face
	 * "font-families/(?P<font_family_id>[\d]+)/font-faces", names no
	 * route the proxies can call, so that type is refused too (R53QA-02).
	 *
	 * @param string $pt Post type slug; "media" is accepted for attachment.
	 * @return string Route such as /wp/v2/posts.
	 * @throws AI_Site_Connector_MCP_Tool_Error When the type is unknown, not REST-enabled or nested.
	 */
	private static function post_type_route( $pt ) {
		$route = self::post_type_rest_path( $pt );
		if ( self::is_nested_route( $route ) ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error(
				array(
					'status'  => 400,
					'code'    => 'asc_unsupported_post_type',
					'message' => sprintf( 'Unsupported post_type "%1$s": its REST route %2$s is nested under another object, so the post proxies cannot call it. Use a post type with its own collection route, e.g. post, page or attachment.', 'media' === $pt ? 'attachment' : (string) $pt, $route ),
				)
			);
			// phpcs:enable
		}
		return $route;
	}

	/**
	 * REST collection route of a REST-enabled post type exactly as it is
	 * registered, regex groups included (scope building cuts them, see
	 * scope_route()).
	 *
	 * @param string $pt Post type slug; "media" is accepted for attachment.
	 * @return string
	 * @throws AI_Site_Connector_MCP_Tool_Error When the type is unknown or not REST-enabled.
	 */
	private static function post_type_rest_path( $pt ) {
		$pt  = 'media' === $pt ? 'attachment' : (string) $pt;
		$obj = get_post_type_object( $pt );
		if ( ! $obj || empty( $obj->show_in_rest ) ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error(
				array(
					'status'  => 400,
					'code'    => 'asc_unsupported_post_type',
					'message' => sprintf( 'Unsupported post_type "%s": use a post type registered with show_in_rest, e.g. post, page or attachment.', $pt ),
				)
			);
			// phpcs:enable
		}
		return self::registered_rest_path( $obj );
	}

	/**
	 * REST collection route of a registered post type object, regex groups
	 * included.
	 *
	 * @param object $obj Post type object.
	 * @return string
	 */
	private static function registered_rest_path( $obj ) {
		$base      = ! empty( $obj->rest_base ) ? $obj->rest_base : $obj->name;
		$namespace = ! empty( $obj->rest_namespace ) ? $obj->rest_namespace : 'wp/v2';
		return '/' . trim( (string) $namespace, '/' ) . '/' . trim( (string) $base, '/' );
	}

	/**
	 * Whether a post type route holds a regex group, i.e. it is nested under
	 * another object (R53QA-02).
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	private static function is_nested_route( $route ) {
		return strlen( $route ) !== strcspn( $route, '(<' );
	}

	/**
	 * REST collection route of a post type slug taken literally (no "media"
	 * alias), or null when the type is not REST-enabled or its rest_base is
	 * nested: the post_type_route() rule for callers outside the MCP
	 * arguments, so wp_get_blocks, wp_list_revisions, the block outline,
	 * wp_resolve_url and the access preview treat a type as the post
	 * proxies do (R54QA-01).
	 *
	 * @param string $post_type Registered post type slug.
	 * @return string|null Route such as /wp/v2/posts.
	 */
	public static function post_type_own_route( $post_type ) {
		$obj = get_post_type_object( (string) $post_type );
		if ( ! $obj || empty( $obj->show_in_rest ) ) {
			return null;
		}
		$route = self::registered_rest_path( $obj );
		return self::is_nested_route( $route ) ? null : $route;
	}

	/**
	 * Post types the core write proxies (wp_create_post, wp_update_post)
	 * and the MCP scope preset may write: the same public + show_in_rest
	 * rule as wp_update_content (R5SEC-01).
	 *
	 * @return string[]
	 */
	private static function writable_post_types() {
		return class_exists( 'AI_Site_Connector_Content_Inventory' ) ? AI_Site_Connector_Content_Inventory::writable_post_types() : array();
	}

	/**
	 * Collection route for a post type the write proxies may change.
	 * Templates, global styles, fonts, navigation, reusable blocks and
	 * attachments are refused: they have no dry run or snapshot here
	 * (R5SEC-01).
	 *
	 * @param string $pt Post type slug; "media" is accepted for attachment.
	 * @return string Route such as /wp/v2/posts.
	 * @throws AI_Site_Connector_MCP_Tool_Error When the type is not writable.
	 */
	private static function writable_post_type_route( $pt ) {
		$route    = self::post_type_route( $pt );
		$pt       = 'media' === $pt ? 'attachment' : (string) $pt;
		$writable = self::writable_post_types();
		if ( ! in_array( $pt, $writable, true ) ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error(
				array(
					'status'  => 400,
					'code'    => 'asc_unsupported_post_type',
					'message' => sprintf( 'post_type "%s" cannot be written with this tool. Writable types: %s.', $pt, $writable ? implode( ', ', $writable ) : 'none' ),
				)
			);
			// phpcs:enable
		}
		return $route;
	}

	/**
	 * Add the request correlation ID (R5UX-10) to an error payload, so the
	 * client can quote it and an administrator can find the audit row.
	 *
	 * @param array $payload Error payload or JSON-RPC error data.
	 * @return array
	 */
	private static function with_request_id( array $payload ) {
		$request_id = class_exists( 'AI_Site_Connector_Request_Id' ) ? AI_Site_Connector_Request_Id::get() : '';
		if ( '' !== $request_id && ! isset( $payload['request_id'] ) ) {
			$payload['request_id'] = $request_id;
		}
		return $payload;
	}

	private static function jsonrpc_result( $id, $result ) {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	private static function jsonrpc_error( $id, $code, $message, $data = null ) {
		$err = array( 'code' => (int) $code, 'message' => (string) $message );
		$has_data = null !== $data;
		if ( null === $data || is_array( $data ) ) {
			$data = self::with_request_id( (array) $data );
		}
		if ( $has_data || array() !== $data ) {
			$err['data'] = $data;
		}
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => $err,
		);
	}
}

/**
 * Tool-level failure carried back to the client as `isError: true`.
 */
class AI_Site_Connector_MCP_Tool_Error extends Exception {

	/** @var array JSON-safe error payload: { status, code, message }. */
	public $payload;

	public function __construct( array $payload ) {
		parent::__construct( isset( $payload['message'] ) ? (string) $payload['message'] : 'Tool error' );
		if ( isset( $payload['code'] ) && is_string( $payload['code'] ) ) {
			$payload['canonical_code'] = AI_Site_Connector_Errors::canonical_code( $payload['code'] );
		}
		$this->payload = $payload;
	}
}

/**
 * One page of a list tool: the items plus X-WP-Total based pagination.
 */
class AI_Site_Connector_MCP_Paged_Result {

	/** @var array Items on this page. */
	public $items;

	/** @var array total, total_pages, per_page, page|offset, has_more, next_page|next_offset. */
	public $pagination;

	public function __construct( array $items, array $pagination ) {
		$this->items      = $items;
		$this->pagination = $pagination;
	}
}
