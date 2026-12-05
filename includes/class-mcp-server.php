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
 * Supported MCP methods: `initialize`, `tools/list`, `tools/call`, `ping`.
 * Notifications (messages without an id, e.g. notifications/initialized)
 * and client responses are acknowledged with 202 Accepted and no body.
 * The protocol version requested in `initialize` is echoed back when it is
 * in SUPPORTED_PROTOCOL_VERSIONS; later requests may carry an
 * MCP-Protocol-Version header, and an unsupported value gets HTTP 400.
 *
 * Tools exposed (call by name via tools/call):
 *   wp_health        — plugin health check
 *   wp_site_info     — basic site metadata
 *   wp_list_posts    — list posts by status
 *   wp_get_post      — fetch a single post
 *   wp_create_post   — create a draft / published post
 *   wp_update_post   — update an existing post
 *   wp_list_pages    — list pages by status
 *   wp_list_plugins  — list installed plugins
 *   wp_list_themes   — list installed themes
 *   wp_self_test     — MCP-surface pass/warn/fail self-test
 *   wp_rest_routes   — REST route inventory
 *   wp_page_builder  — page builder detection (site + per-post)
 *   wp_redirects     — redirect plugin detection + export
 *   wp_content_inventory — paginated posts/pages/CPT inventory
 *   wp_media_audit       — media SEO/hygiene audit
 *   wp_media_duplicates  — duplicate media by filename and hash
 *   wp_broken_links      — offline broken internal link scan
 *   wp_export_bundle     — deterministic manifest bundle
 *   wp_update_content    — safe content update (dry-run by default)
 *   wp_list_content_snapshots — list a post's rollback snapshots (read-only)
 *   wp_rollback_content  — conflict-aware rollback of an update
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
	const JSONRPC_PARSE_ERROR  = -32700;
	const JSONRPC_INVALID_REQ  = -32600;
	const JSONRPC_METHOD_NF    = -32601;
	const JSONRPC_INVALID_PARM = -32602;
	const JSONRPC_INTERNAL     = -32603;

	public static function register_hooks() {
		if ( defined( 'AI_SITE_CONNECTOR_MCP_DISABLE' ) && AI_SITE_CONNECTOR_MCP_DISABLE ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_accepted' ), 10, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'allow_invalid_json' ), 10, 3 );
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
			)
		);
	}

	public static function permission() {
		// Defence in depth behind the REST gate: several MCP tools dispatch
		// straight to core /wp/v2 routes.
		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return new WP_Error( 'ai_site_connector_disabled', __( 'AI Site Connector is disabled on this site by an administrator.', 'ai-site-connector' ), array( 'status' => 503 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'MCP requires authentication (Basic Auth with an Application Password).', 'ai-site-connector' ), array( 'status' => 401 ) );
		}
		return true;
	}

	public static function handle( WP_REST_Request $request ) {
		$raw = $request->get_body();
		$msg = json_decode( $raw, true );
		if ( ! is_array( $msg ) ) {
			return new WP_REST_Response( self::jsonrpc_error( null, self::JSONRPC_PARSE_ERROR, 'Parse error' ), 200 );
		}

		// Optional: support batch arrays in a future iteration. For now, single objects.
		$has_id = array_key_exists( 'id', $msg );
		$id     = $has_id ? $msg['id'] : null;
		if ( empty( $msg['jsonrpc'] ) || '2.0' !== $msg['jsonrpc'] ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_REQ, 'Invalid Request' ), 200 );
		}
		if ( empty( $msg['method'] ) ) {
			// A client's response to a server request: nothing to answer.
			if ( $has_id && ( array_key_exists( 'result', $msg ) || array_key_exists( 'error', $msg ) ) ) {
				return self::accepted();
			}
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_REQ, 'Invalid Request' ), 200 );
		}

		$method = (string) $msg['method'];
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

		switch ( $method ) {
			case 'initialize':
				return new WP_REST_Response( self::jsonrpc_result( $id, self::initialize( $params ) ), 200 );
			case 'ping':
				return new WP_REST_Response( self::jsonrpc_result( $id, (object) array() ), 200 );
			case 'tools/list':
				return new WP_REST_Response( self::jsonrpc_result( $id, array( 'tools' => self::tools_descriptors() ) ), 200 );
			case 'tools/call':
				return self::handle_tool_call( $id, $params );
			default:
				return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_METHOD_NF, 'Method not found: ' . $method ), 200 );
		}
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
				'tools' => array( 'listChanged' => false ),
			),
			'instructions'    => 'WordPress site exposed via AI Site Connector. Use tools/list to discover available operations.',
		);
	}

	/**
	 * tools/list entries: the base descriptors plus result metadata.
	 *
	 * @return array
	 */
	private static function tools_descriptors() {
		$meta  = self::tool_meta();
		$tools = array();
		foreach ( self::base_descriptors() as $tool ) {
			$name = $tool['name'];
			list( $title, $read_only, $destructive ) = $meta[ $name ];

			$tool['title']        = $title;
			$tool['outputSchema'] = self::output_schema( $name );
			$tool['annotations']  = array(
				'title'           => $title,
				'readOnlyHint'    => $read_only,
				'destructiveHint' => $destructive,
				// Writes snapshot, bump modified dates or create posts: never "safe to repeat".
				'idempotentHint'  => $read_only,
				// Every tool acts on this WordPress site only.
				'openWorldHint'   => false,
			);
			$tools[] = $tool;
		}
		return $tools;
	}

	/**
	 * Title and safety hints per tool: { title, readOnlyHint, destructiveHint }.
	 * Clients use the hints for auto-approval and confirmation prompts, so
	 * anything that can write is not read-only, and anything that can
	 * overwrite existing content is destructive (even when it dry-runs by
	 * default). Mirrors read_only/risk_level in the REST tools catalog.
	 *
	 * @return array
	 */
	private static function tool_meta() {
		return array(
			'wp_health'                 => array( 'Plugin health check', true, false ),
			'wp_site_info'              => array( 'Site info', true, false ),
			'wp_list_posts'             => array( 'List posts', true, false ),
			'wp_get_post'               => array( 'Get post', true, false ),
			'wp_create_post'            => array( 'Create post', false, false ),
			'wp_update_post'            => array( 'Update post (legacy, no rollback)', false, true ),
			'wp_list_pages'             => array( 'List pages', true, false ),
			'wp_list_plugins'           => array( 'List plugins', true, false ),
			'wp_list_themes'            => array( 'List themes', true, false ),
			'wp_self_test'              => array( 'MCP self-test', true, false ),
			'wp_rest_routes'            => array( 'REST route inventory', true, false ),
			'wp_page_builder'           => array( 'Page builder detection', true, false ),
			'wp_content_inventory'      => array( 'Content inventory', true, false ),
			'wp_media_audit'            => array( 'Media SEO audit', true, false ),
			'wp_media_duplicates'       => array( 'Find duplicate media', true, false ),
			'wp_broken_links'           => array( 'Broken internal links', true, false ),
			'wp_export_bundle'          => array( 'Export manifest bundle', true, false ),
			'wp_update_content'         => array( 'Update content (dry run by default)', false, true ),
			'wp_list_content_snapshots' => array( 'List rollback snapshots', true, false ),
			'wp_rollback_content'       => array( 'Roll back content update', false, true ),
			'wp_redirects'              => array( 'Redirects export', true, false ),
		);
	}

	private static function base_descriptors() {
		return array(
			array(
				'name'        => 'wp_health',
				'description' => 'Plugin health check: returns role, HTTPS, REST, and App Passwords status.',
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false ),
			),
			array(
				'name'        => 'wp_site_info',
				'description' => 'Site name, URL, WordPress version, PHP version, active theme.',
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false ),
			),
			array(
				'name'        => 'wp_list_posts',
				'description' => 'List posts. Optional: status (publish/draft/any), per_page (default 10, max 100), page (default 1) or offset, search (string), post_type (default post; any REST-enabled type, e.g. page or attachment; unknown types are rejected). The first text block is the item array; the second gives pagination (total, total_pages, has_more, next_page or next_offset).',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'status'    => array( 'type' => 'string' ),
						'per_page'  => array( 'type' => 'integer' ),
						'page'      => array( 'type' => 'integer', 'minimum' => 1 ),
						'offset'    => array( 'type' => 'integer', 'minimum' => 0 ),
						'search'    => array( 'type' => 'string' ),
						'post_type' => array( 'type' => 'string' ),
					),
				),
			),
			array(
				'name'        => 'wp_get_post',
				'description' => 'Fetch a single post by ID. Required: id. Optional: post_type (default post; any REST-enabled type, e.g. page or attachment; unknown types are rejected). Uses the edit context when you can edit the post, so title/content/excerpt include raw (block markup and shortcodes intact) next to rendered; edit the raw value with wp_update_content.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'        => array( 'type' => 'integer', 'minimum' => 1 ),
						'post_type' => array( 'type' => 'string' ),
					),
					'required' => array( 'id' ),
				),
			),
			array(
				'name'        => 'wp_create_post',
				'description' => 'Create a post. Required: title, content. Optional: status (default draft), post_type (default post; any REST-enabled type; unknown types are rejected). Writes immediately (no dry run). Requires the write_content permission (off by default); blocked in read-only mode. To change an existing post, use wp_update_content instead.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'title'     => array( 'type' => 'string' ),
						'content'   => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string' ),
						'post_type' => array( 'type' => 'string' ),
					),
					'required' => array( 'title', 'content' ),
				),
			),
			array(
				'name'        => 'wp_update_post',
				'description' => 'Update a post by ID. Required: id. Optional: title, content, status, post_type (REST-enabled types only). Legacy: writes immediately with no dry run, no snapshot and no rollback. Requires the write_content permission (off by default); blocked in read-only mode. Prefer wp_update_content, which previews the change first and returns a snapshot_id for wp_rollback_content.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'        => array( 'type' => 'integer', 'minimum' => 1 ),
						'title'     => array( 'type' => 'string' ),
						'content'   => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string' ),
						'post_type' => array( 'type' => 'string' ),
					),
					'required' => array( 'id' ),
				),
			),
			array(
				'name'        => 'wp_list_pages',
				'description' => 'Alias for wp_list_posts with post_type=page (same paging: page or offset, pagination in the second text block).',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string' ),
						'per_page' => array( 'type' => 'integer' ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1 ),
						'offset'   => array( 'type' => 'integer', 'minimum' => 0 ),
						'search'   => array( 'type' => 'string' ),
					),
				),
			),
			array(
				'name'        => 'wp_list_plugins',
				'description' => 'List installed plugins (via the plugin REST endpoint).',
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false ),
			),
			array(
				'name'        => 'wp_list_themes',
				'description' => 'List installed themes (via the plugin REST endpoint).',
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false ),
			),
			array(
				'name'        => 'wp_self_test',
				'description' => 'Structured pass/warn/fail self-test of this MCP surface (REST, MCP route, caller capabilities, writable dirs, SEO/page-builder detection, audit log, SEO dry-run invariant). Read-only; admin only.',
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false ),
			),
			array(
				'name'        => 'wp_rest_routes',
				'description' => 'Inventory of registered REST routes with methods, argument metadata and permission-callback presence. Optional: namespace (exact, e.g. wp/v2). Read-only; admin only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'namespace' => array( 'type' => 'string' ),
					),
				),
			),
			array(
				'name'        => 'wp_page_builder',
				'description' => 'Detect page builders site-wide, plus per-post evidence for up to 100 post_ids. Read-only; admin only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'post_ids' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => 100,
						),
					),
				),
			),
			array(
				'name'        => 'wp_content_inventory',
				'description' => 'Paginated inventory of posts, pages and custom post types with taxonomy terms and SEO fields. Optional: post_type and status (comma-separated), modified_after/modified_before (UTC), limit (1-500, default 100), offset, include_terms, include_seo, format (json|csv). Returns total and next_offset. Read-only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'post_type'       => array( 'type' => 'string' ),
						'status'          => array( 'type' => 'string' ),
						'modified_after'  => array( 'type' => 'string' ),
						'modified_before' => array( 'type' => 'string' ),
						'limit'           => array( 'type' => 'integer' ),
						'offset'          => array( 'type' => 'integer' ),
						'include_terms'   => array( 'type' => 'boolean' ),
						'include_seo'     => array( 'type' => 'boolean' ),
						'format'          => array(
							'type' => 'string',
							'enum' => array( 'json', 'csv' ),
						),
					),
				),
			),
			array(
				'name'        => 'wp_media_audit',
				'description' => 'Audit media for missing alt/title/caption/description, unattached, oversized dimensions or bytes, suspicious filenames, missing files. Optional: limit (1-500), offset, mime (image|all), only_issues (default true), max_dimension, max_bytes. Read-only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'limit'         => array( 'type' => 'integer' ),
						'offset'        => array( 'type' => 'integer' ),
						'mime'          => array(
							'type' => 'string',
							'enum' => array( 'image', 'all' ),
						),
						'only_issues'   => array( 'type' => 'boolean' ),
						'max_dimension' => array( 'type' => 'integer' ),
						'max_bytes'     => array( 'type' => 'integer' ),
					),
				),
			),
			array(
				'name'        => 'wp_media_duplicates',
				'description' => 'Find duplicate media across the whole library by filename and SHA-256 content hash. Resumable and bounded per call: repeat with the returned scan_id until complete is true; groups are reported only when complete. Never deletes. Optional: max_scan (attachments per call, 1-20000, default 5000), scan_id, max_file_bytes. Read-only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'max_scan'       => array( 'type' => 'integer' ),
						'scan_id'        => array( 'type' => 'string' ),
						'max_file_bytes' => array( 'type' => 'integer' ),
					),
				),
			),
			array(
				'name'        => 'wp_broken_links',
				'description' => 'Find broken internal links in post/page/CPT content, resolved offline (no HTTP requests; external links ignored). Optional: post_type, status (default publish), limit (posts, 1-200, default 50), offset, max_links (1-5000), only_broken (default true). Returns next_offset. Read-only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'post_type'   => array( 'type' => 'string' ),
						'status'      => array( 'type' => 'string' ),
						'limit'       => array( 'type' => 'integer' ),
						'offset'      => array( 'type' => 'integer' ),
						'max_links'   => array( 'type' => 'integer' ),
						'only_broken' => array( 'type' => 'boolean' ),
					),
				),
			),
			array(
				'name'        => 'wp_export_bundle',
				'description' => 'Deterministic, GitHub-ready manifest bundle (site-inventory, media-seo-audit, duplicate-media, broken-links, redirects, plugin-builder-detection, rest-routes, mcp-self-test) plus manifest_index with sha256 per file. Optional: max_items (per section, 1-5000, default 1000), sections (comma-separated file names). Commit the files yourself; WordPress never pushes anywhere. Read-only; admin only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'max_items' => array( 'type' => 'integer' ),
						'sections'  => array( 'type' => 'string' ),
					),
				),
			),
			array(
				'name'        => 'wp_update_content',
				'description' => 'Safely update one post: title, excerpt, content, slug, status (draft/pending/publish/private), featured_image (attachment id, 0 removes), terms ({taxonomy: [id|slug]}, existing terms only), seo ({title, description, canonical, og_*}). DRY-RUN BY DEFAULT — returns the before/after diff. Set dry_run=false to write (requires the write_content permission; SEO also update_seo); a rollback snapshot_id is returned. Optional expected_modified_gmt for concurrency; text_diff=true (dry runs) adds a bounded unified diff of the content for human review. Never trashes or deletes.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'post_id', 'changes' ),
					'properties' => array(
						'post_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
						'changes'               => array( 'type' => 'object' ),
						'dry_run'               => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'expected_modified_gmt' => array( 'type' => 'string' ),
						'text_diff'             => array( 'type' => 'boolean' ),
					),
				),
			),
			array(
				'name'        => 'wp_list_content_snapshots',
				'description' => 'List one post\'s rollback snapshots, newest first: snapshot_id, created_gmt, user_id, state (applied, rolled_back, ...) and the fields each update touched. Values are never returned. To undo an update: pick a snapshot_id, call wp_rollback_content (dry run by default) to review, then repeat with dry_run=false. Read-only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					'required'   => array( 'post_id' ),
				),
			),
			array(
				'name'        => 'wp_rollback_content',
				'description' => 'Roll back an update made with wp_update_content using its snapshot_id. Dry-run by default; refuses with reason=conflict if any of those fields changed since, so later edits are never overwritten.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'post_id', 'snapshot_id' ),
					'properties' => array(
						'post_id'     => array( 'type' => 'integer', 'minimum' => 1 ),
						'snapshot_id' => array( 'type' => 'string' ),
						'dry_run'     => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
			),
			array(
				'name'        => 'wp_redirects',
				'description' => 'Detect redirect plugins (Rank Math, Redirection, AIOSEO, Yoast Premium) and export their redirects. Optional: limit (1-1000, default 500), offset. Read-only; admin only.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'limit'  => array( 'type' => 'integer' ),
						'offset' => array( 'type' => 'integer' ),
					),
				),
			),
		);
	}

	private static function handle_tool_call( $id, $params ) {
		$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		if ( '' === $name ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, 'Missing tool name' ), 200 );
		}
		$tool = self::descriptor( $name );
		if ( null === $tool ) {
			// Per the MCP spec an unknown tool is a protocol error (-32602).
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INVALID_PARM, 'Unknown tool: ' . sanitize_text_field( $name ) ), 200 );
		}

		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INTERNAL, 'AI Site Connector is disabled on this site.' ), 503 );
		}

		$args = array();
		try {
			if ( isset( $params['arguments'] ) ) {
				if ( ! is_array( $params['arguments'] ) || ( array() !== $params['arguments'] && self::is_list( $params['arguments'] ) ) ) {
					throw self::invalid_arguments( array( 'arguments must be an object' ) );
				}
				$args = $params['arguments'];
			}
			$errors = self::validate_arguments( $tool['inputSchema'], $args );
			if ( $errors ) {
				throw self::invalid_arguments( $errors );
			}
			$content = self::dispatch_tool( $name, $args );
		} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
			// Tool-level failure (denied, invalid input): per the MCP spec this
			// is a successful JSON-RPC result carrying isError=true.
			return new WP_REST_Response(
				self::jsonrpc_result(
					$id,
					array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => (string) wp_json_encode( $e->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
							),
						),
						// An object, so it also satisfies every tool's outputSchema.
						'structuredContent' => $e->payload,
						'isError'           => true,
					)
				),
				200
			);
		} catch ( Throwable $e ) {
			// Throwable, not Exception: a PHP Error (TypeError, ...) in a
			// service must still produce a JSON-RPC response and an audit row.
			AI_Site_Connector_Audit_Log::record(
				'mcp_tool_failed',
				array( 'message' => sprintf(
					/* translators: 1: tool name, 2: error. */
					__( 'MCP tool %1$s failed: %2$s', 'ai-site-connector' ),
					$name,
					get_class( $e ) . ': ' . $e->getMessage()
				) )
			);
			// PHP Errors can carry paths and internals; only Exceptions keep their message.
			$message = $e instanceof Exception ? $e->getMessage() : 'internal error (' . get_class( $e ) . ')';
			return new WP_REST_Response( self::jsonrpc_error( $id, self::JSONRPC_INTERNAL, 'Tool error: ' . $message ), 200 );
		}

		AI_Site_Connector_Audit_Log::record(
			'mcp_tool_called',
			array( 'message' => sprintf(
				/* translators: 1: tool name, 2: arg count. */
				__( 'MCP tool %1$s called with %2$d args.', 'ai-site-connector' ),
				$name,
				count( $args )
			) )
		);

		return new WP_REST_Response( self::jsonrpc_result( $id, self::tool_result( $content ) ), 200 );
	}

	/**
	 * MCP tools/call result: the JSON text block (unchanged for older
	 * clients) plus structuredContent, which always matches the tool's
	 * outputSchema (an object; lists are wrapped as {items}). Error results
	 * carry their {status, code, message} payload the same way.
	 *
	 * @param mixed $content Tool output.
	 * @return array
	 */
	public static function tool_result( $content ) {
		if ( $content instanceof AI_Site_Connector_MCP_Paged_Result ) {
			// Block 1 stays the bare item array older clients parse; block 2
			// tells text-only clients whether more pages exist.
			return array(
				'content'           => array(
					array(
						'type' => 'text',
						'text' => (string) wp_json_encode( $content->items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
					),
					array(
						'type' => 'text',
						'text' => (string) wp_json_encode( array( 'pagination' => $content->pagination ), JSON_UNESCAPED_SLASHES ),
					),
				),
				'structuredContent' => array_merge( array( 'items' => $content->items ), $content->pagination ),
				'isError'           => false,
			);
		}
		$text = is_string( $content ) ? $content : (string) wp_json_encode( $content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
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
	 * Declared result shape per tool. Every tool returns a JSON object in
	 * structuredContent; tools whose REST route returns a list get {items}.
	 *
	 * @param string $name Tool name.
	 * @return array
	 */
	private static function output_schema( $name ) {
		switch ( $name ) {
			case 'wp_list_posts':
			case 'wp_list_pages':
				return array(
					'type'       => 'object',
					'properties' => array(
						'items'       => array( 'type' => 'array' ),
						'total'       => array( 'type' => 'integer' ),
						'total_pages' => array( 'type' => 'integer' ),
						'per_page'    => array( 'type' => 'integer' ),
						'page'        => array( 'type' => 'integer' ),
						'offset'      => array( 'type' => 'integer' ),
						'has_more'    => array( 'type' => 'boolean' ),
						'next_page'   => array( 'type' => array( 'integer', 'null' ) ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
					),
				);
			case 'wp_list_plugins':
			case 'wp_list_themes':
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
	 * Route a tool name to its underlying implementation.
	 *
	 * Reuses the REST controllers by issuing internal rest_do_request()
	 * calls so we get capability checks and existing schema validation
	 * for free.
	 *
	 * @param string $name
	 * @param array  $args
	 * @return mixed Tool result (typically array or string).
	 */
	private static function dispatch_tool( $name, array $args ) {
		switch ( $name ) {
			case 'wp_health':
				return self::dispatch( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/health' );
			case 'wp_site_info':
				return self::dispatch( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/site-info' );
			case 'wp_list_plugins':
				return self::dispatch( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/plugins' );
			case 'wp_list_themes':
				return self::dispatch( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/themes' );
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
				return self::get_post( self::post_type_route( $pt ) . '/' . $id );
			case 'wp_create_post':
				self::require_write_content();
				$pt = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'post';
				return self::dispatch(
					'POST',
					self::post_type_route( $pt ),
					array(
						'title'   => isset( $args['title'] ) ? (string) $args['title'] : '',
						'content' => isset( $args['content'] ) ? (string) $args['content'] : '',
						'status'  => isset( $args['status'] ) ? sanitize_key( $args['status'] ) : 'draft',
					)
				);
			case 'wp_update_post':
				self::require_write_content();
				$pt = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'post';
				$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
				if ( $id <= 0 ) {
					throw self::invalid_arguments( array( 'id must be a positive integer' ) );
				}
				$body = array();
				foreach ( array( 'title', 'content', 'status' ) as $k ) {
					if ( isset( $args[ $k ] ) ) {
						$body[ $k ] = (string) $args[ $k ];
					}
				}
				return self::dispatch( 'POST', self::post_type_route( $pt ) . '/' . $id, $body );
			case 'wp_self_test':
				return self::dispatch_checked( 'GET', '/diagnostics/self-test' );
			case 'wp_rest_routes':
				return self::dispatch_checked( 'GET', '/diagnostics/rest-routes', self::pick( $args, array( 'namespace' ) ) );
			case 'wp_page_builder':
				return self::dispatch_checked( 'GET', '/diagnostics/page-builder', self::pick( $args, array( 'post_ids' ) ) );
			case 'wp_content_inventory':
				return self::dispatch_checked( 'GET', '/export/content-inventory', self::pick( $args, array( 'post_type', 'status', 'modified_after', 'modified_before', 'limit', 'offset', 'include_terms', 'include_seo', 'format' ) ) );
			case 'wp_media_audit':
				return self::dispatch_checked( 'GET', '/media/audit', self::pick( $args, array( 'limit', 'offset', 'mime', 'only_issues', 'max_dimension', 'max_bytes' ) ) );
			case 'wp_media_duplicates':
				return self::dispatch_checked( 'GET', '/media/duplicates', self::pick( $args, array( 'max_scan', 'scan_id', 'max_file_bytes' ) ) );
			case 'wp_broken_links':
				return self::dispatch_checked( 'GET', '/content/broken-links', self::pick( $args, array( 'post_type', 'status', 'limit', 'offset', 'max_links', 'only_broken' ) ) );
			case 'wp_export_bundle':
				return self::dispatch_checked( 'GET', '/export/bundle', self::pick( $args, array( 'max_items', 'sections' ) ) );
			case 'wp_update_content':
				return self::dispatch_checked( 'POST', '/content/update', self::pick( $args, array( 'post_id', 'changes', 'dry_run', 'expected_modified_gmt', 'text_diff' ) ) );
			case 'wp_list_content_snapshots':
				$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
				if ( $post_id <= 0 ) {
					throw self::invalid_arguments( array( 'post_id must be a positive integer' ) );
				}
				// Same route, permissions and disable switch as REST (#123).
				return self::dispatch_checked( 'GET', '/content/snapshots/' . $post_id );
			case 'wp_rollback_content':
				return self::dispatch_checked( 'POST', '/content/rollback', self::pick( $args, array( 'post_id', 'snapshot_id', 'dry_run' ) ) );
			case 'wp_redirects':
				return self::dispatch_checked( 'GET', '/diagnostics/redirects', self::pick( $args, array( 'limit', 'offset' ) ) );
			default:
				// Unreachable: handle_tool_call() rejects names without a descriptor.
				throw new LogicException( 'No dispatcher for tool ' . esc_html( $name ) );
		}
	}

	/**
	 * The tools/list descriptor for a tool name, or null when unknown.
	 *
	 * @param string $name Tool name.
	 * @return array|null
	 */
	private static function descriptor( $name ) {
		foreach ( self::tools_descriptors() as $tool ) {
			if ( $tool['name'] === $name ) {
				return $tool;
			}
		}
		return null;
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
	 * required, properties, additionalProperties: false, items, maxItems,
	 * minimum, maximum) identically on every supported WordPress version.
	 * null counts as "not provided". Integers may arrive as integral floats
	 * or digit strings; booleans as true/false, "true"/"false", 1/0.
	 *
	 * @param array $schema Object schema.
	 * @param array $args   Decoded arguments.
	 * @return string[] Error messages; empty when valid.
	 */
	public static function validate_arguments( array $schema, array $args ) {
		$errors = array();
		$props  = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		foreach ( isset( $schema['required'] ) ? (array) $schema['required'] : array() as $key ) {
			if ( ! isset( $args[ $key ] ) ) {
				$errors[] = $key . ' is required';
			}
		}
		foreach ( $args as $key => $value ) {
			if ( null === $value ) {
				continue;
			}
			if ( ! isset( $props[ $key ] ) ) {
				if ( isset( $schema['additionalProperties'] ) && false === $schema['additionalProperties'] ) {
					$errors[] = $key . ' is not a known argument';
				}
				continue;
			}
			$error = self::validate_value( $props[ $key ], $value, (string) $key );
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
				if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
					return $label . ' must be a string';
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
				break;
			case 'array':
				if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
					return $label . ' must be an array';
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
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			return $label . ' must be one of: ' . implode( ', ', $schema['enum'] );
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
				),
				is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 500
			);
		}
		$data = $resp->get_data();
		if ( $resp->get_status() >= 400 ) {
			// The payload is JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error(
				array(
					'status'  => (int) $resp->get_status(),
					'code'    => is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'error',
					'message' => is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'Request failed.',
				)
			);
			// phpcs:enable
		}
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
		$pt       = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : $default_pt;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 10;
		$status   = isset( $args['status'] ) ? sanitize_key( $args['status'] ) : 'publish';
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$query    = array(
			'per_page' => $per_page,
			'status'   => $status,
			'page'     => $page,
		);
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$query['search'] = (string) $args['search'];
		}
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : null;
		if ( null !== $offset ) {
			// Core ignores page when offset is set.
			$query['offset'] = $offset;
		}
		$req = new WP_REST_Request( 'GET', self::post_type_route( $pt ) );
		$req->set_query_params( $query );
		$resp  = rest_do_request( $req );
		$items = self::checked_data( $resp );
		$items = is_array( $items ) ? array_values( $items ) : array();

		$headers     = $resp instanceof WP_HTTP_Response ? $resp->get_headers() : array();
		$total       = isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : count( $items );
		$total_pages = isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1;
		$pagination  = array(
			'total'       => $total,
			'total_pages' => $total_pages,
			'per_page'    => $per_page,
		);
		if ( null === $offset ) {
			$pagination['page']      = $page;
			$pagination['has_more']  = $page < $total_pages;
			$pagination['next_page'] = $page < $total_pages ? $page + 1 : null;
		} else {
			$next                      = $offset + count( $items );
			$pagination['offset']      = $offset;
			$pagination['has_more']    = $next < $total;
			$pagination['next_offset'] = $next < $total ? $next : null;
		}
		return new AI_Site_Connector_MCP_Paged_Result( $items, $pagination );
	}

	/**
	 * Fetch one post in the edit context, so content/title/excerpt carry
	 * `raw` (block comments, shortcodes) alongside `rendered` and agents can
	 * round-trip them through wp_update_content. Callers who may read but
	 * not edit the post get the view context, as before.
	 *
	 * @param string $path Item route, e.g. /wp/v2/posts/5.
	 * @return mixed
	 */
	private static function get_post( $path ) {
		$req = new WP_REST_Request( 'GET', $path );
		$req->set_query_params( array( 'context' => 'edit' ) );
		$resp = rest_do_request( $req );
		if ( 'rest_forbidden_context' === self::error_code( $resp ) ) {
			$resp = rest_do_request( new WP_REST_Request( 'GET', $path ) );
		}
		return self::checked_data( $resp );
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
	 * @param string $pt Post type slug; "media" is accepted for attachment.
	 * @return string Route such as /wp/v2/posts.
	 * @throws AI_Site_Connector_MCP_Tool_Error When the type is unknown or not REST-enabled.
	 */
	private static function post_type_route( $pt ) {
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
		$base      = ! empty( $obj->rest_base ) ? $obj->rest_base : $obj->name;
		$namespace = ! empty( $obj->rest_namespace ) ? $obj->rest_namespace : 'wp/v2';
		return '/' . trim( $namespace, '/' ) . '/' . trim( $base, '/' );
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
		if ( null !== $data ) {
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
