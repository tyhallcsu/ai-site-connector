<?php
/**
 * REST API endpoints exposed by the plugin.
 *
 * Namespace: ai-site-connector/v1
 *
 * The surface is narrow and permission-gated. Every write path runs through
 * AI_Site_Connector_Permissions::require_permission() AND the underlying WP
 * capability check. There is no file editor, no SQL exec, no plugin installer.
 *
 * Read endpoints
 *  - GET  /health                    (public, MINIMAL summary; richer when authed)
 *  - GET  /me/capabilities           (auth; returns ONLY the calling user's caps)
 *  - GET  /site-info                 (auth, edit_posts + read_content)
 *  - GET  /plugins                   (auth, manage_options + read_content)
 *  - GET  /themes                    (auth, manage_options + read_content)
 *  - GET  /pages                     (auth, edit_pages + read_content; page, per_page, post_type; X-WP-Total)
 *  - GET  /posts                     (auth, edit_posts + read_content; page, per_page, post_type; X-WP-Total)
 *  - GET  /tools                     (auth; MCP tool catalog with per-tool allow state)
 *  - GET  /taxonomies                (auth, edit_posts + read_content)
 *  - GET  /terms                     (auth, edit_posts + read_content)
 *  - GET  /resolve-url               (auth, edit_posts + read_content)
 *  - GET  /diagnostics/site-report   (auth, manage_options)
 *  - GET  /diagnostics/self-test     (auth, manage_options)
 *  - GET  /diagnostics/rest-routes   (auth, manage_options)
 *  - GET  /diagnostics/page-builder  (auth, manage_options)
 *  - GET  /diagnostics/redirects     (auth, manage_options)
 *  - GET  /diagnostics/audit-log     (auth, manage_options)
 *  - GET  /export/media-manifest     (auth, edit_posts)
 *  - GET  /export/recent-changes     (auth, edit_posts)
 *  - GET  /export/page/<id>          (auth, edit_posts)
 *  - GET  /export/site-manifest      (auth, manage_options)
 *  - GET  /export/content-inventory  (auth, edit_posts)
 *  - GET  /export/bundle             (auth, manage_options)
 *  - GET  /media/audit               (auth, upload_files)
 *  - GET  /media/duplicates          (auth, upload_files)
 *  - GET  /content/broken-links      (auth, edit_posts)
 *
 * Write endpoints (added in v0.4.0; each requires its own permission slug)
 *  - POST /cache/purge               (auth, manage_options + purge_cache)
 *  - POST /media/sideload            (auth, upload_files + upload_media)
 *  - POST /media/upload              (auth, upload_files + upload_media; inline base64)
 *  - POST /media/metadata            (auth, upload_files; real writes need upload_media
 *                                     and edit access per attachment; dry-run by default)
 *  - POST /credentials/rotate-password (auth, manage_options + edit_user on target; refused for App Password auth and in read-only mode)
 *  - POST /content/update            (auth, edit_posts; real writes need write_content,
 *                                     SEO fields also update_seo; dry-run by default)
 *  - POST /content/rollback          (as above; dry-run by default)
 *  - POST /content/trash             (auth; dry-run by default; trashing needs write_content +
 *                                     destructive_operations, restoring needs write_content)
 *  - POST /content/search-replace    (auth, write_content; dry run mandatory, real run needs plan_token)
 *  - GET  /content/snapshots/<id>    (auth, edit_post + read_content)
 *  - POST /redirects                (auth, manage_options; real writes need manage_redirects; dry-run by default)
 *  - POST /redirects/delete         (as above; deletes one Redirection or Rank Math redirect by id)
 *
 * Extension endpoints (class-extension-tools.php)
 *  - POST /content/batch-update      (auth, edit_posts; dry run mandatory, real run needs plan_token + write_content)
 *  - GET  /content/blocks/<id>       (auth, edit_post + read_content; block outline by path)
 *  - POST /content/block-edit        (auth, edit_posts; one block by path via update_content; dry-run by default)
 *  - GET  /integrations/acf/<id>     (auth, edit_post + read_content; only while ACF is active)
 *  - GET  /integrations/woocommerce/products (auth, edit_posts + read_content; only while WooCommerce is active)
 *  - GET  /network/sites             (auth, read_content; sites the caller can reach and their endpoints)
 *  - GET  /network/sites/<id>        (auth, read_content; one site by blog_id)
 *
 * One-time-token endpoint
 *  - GET  /connection-pack/<token>   (landing page only; never consumes the token)
 *  - POST /connection-pack/<token>   (token IS the credential; 5-min single-use)
 *
 * Sibling controllers register more routes in the same namespace:
 *  - POST /mcp                       (class-mcp-server.php; JSON-RPC 2.0 MCP transport)
 *  - GET  /mcp                       (class-mcp-server.php; auth; 405, Allow: POST; no SSE stream)
 *  - DELETE /mcp                     (class-mcp-server.php; auth; 405, Allow: POST; no sessions)
 *  - GET  /openapi.json              (class-openapi.php; public OpenAPI 3 spec)
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_REST_Controller {

	const LAST_REQUEST_OPTION = 'ai_site_connector_last_request_at';

	/** Largest per_page of the legacy GET /posts and /pages lists (API-32). */
	const LEGACY_LIST_MAX = 200;

	/**
	 * Minimum age (seconds) of the stored last-request stamp before it is
	 * rewritten, so a busy agent does not cost one options-table write (and
	 * object-cache invalidation) per call.
	 */
	const LAST_REQUEST_THROTTLE = 60;

	public static function register_hooks() {
		AI_Site_Connector_Errors::register_hooks();
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// Enforce per-Application-Password scopes + IP allowlist + expiry on
		// EVERY REST route (plugin namespace and core /wp/v2/*).
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'maybe_enforce_app_password_extras' ), 9, 3 );
		// Record the most recent successful authenticated plugin-namespace
		// request for the Connection Test page. Runs after permission
		// checks and the route callback, so only real successes count (#121).
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'maybe_stamp_last_request' ), 10, 3 );
		// Serve the one-time pack link's GET landing page as HTML (SEC-05).
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_pack_landing_html' ), 10, 2 );
	}

	/**
	 * Per-Application-Password enforcement filter. If the request is authed
	 * via App Password and the password has extras (scopes / IP allowlist /
	 * expiry), short-circuit with a WP_Error when checks fail.
	 *
	 * @param mixed           $result  Default null (continue dispatch).
	 * @param WP_REST_Server  $server
	 * @param WP_REST_Request $request
	 * @return mixed
	 */
	public static function maybe_enforce_app_password_extras( $result, $server, $request ) {
		unset( $server );
		// If an earlier filter already returned a WP_Error, don't override it.
		if ( is_wp_error( $result ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $result;
		}
		// Cheap bail: only meaningful once the user is resolved. Returns null
		// for guest / cookie / nonce auth (which doesn't have a UUID anyway).
		if ( ! class_exists( 'AI_Site_Connector_Permissions' ) ) {
			return $result;
		}
		$check = AI_Site_Connector_Permissions::require_route_scope(
			(string) $request->get_route(),
			(string) $request->get_method()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// Kill switch / read-only mode for AI credentials on core routes (SEC2-01).
		$check = AI_Site_Connector_Permissions::require_core_switches(
			(string) $request->get_route(),
			(string) $request->get_method()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return $result;
	}

	/**
	 * Stamp LAST_REQUEST_OPTION after a successful plugin-namespace request.
	 * Failures (WP_Error, HTTP >= 400) never count, and neither do MCP
	 * JSON-RPC errors or tool results with isError, which travel as HTTP 200.
	 * The stamp is rewritten at most once per LAST_REQUEST_THROTTLE seconds.
	 *
	 * @param mixed           $response Callback result: WP_REST_Response, WP_Error or raw data.
	 * @param array           $handler  Route handler (unused).
	 * @param WP_REST_Request $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function maybe_stamp_last_request( $response, $handler, $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) || ! is_user_logged_in() || ! ( $request instanceof WP_REST_Request ) ) {
			return $response;
		}
		$route = (string) $request->get_route();
		if ( 0 !== strpos( $route, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/' ) ) {
			return $response;
		}
		if ( $response instanceof WP_HTTP_Response ) {
			if ( $response->get_status() >= 400 ) {
				return $response;
			}
			$data = $response->get_data();
		} else {
			$data = $response;
		}
		if ( '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' === $route
			// ping answers with result {} (a stdClass): only index arrays.
			&& ( ! is_array( $data ) || isset( $data['error'] ) || ( isset( $data['result'] ) && is_array( $data['result'] ) && ! empty( $data['result']['isError'] ) ) ) ) {
			return $response;
		}
		$previous = strtotime( (string) get_option( self::LAST_REQUEST_OPTION, '' ) );
		$now      = time();
		if ( false !== $previous && $previous <= $now && $now - $previous < self::LAST_REQUEST_THROTTLE ) {
			return $response;
		}
		update_option( self::LAST_REQUEST_OPTION, gmdate( 'c', $now ), false );
		return $response;
	}

	/**
	 * Input schema of a tool that takes no arguments. An empty PHP array
	 * would encode as JSON [], which is not a JSON Schema object (API-13).
	 *
	 * @return array
	 */
	public static function no_arguments_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => new stdClass(),
			'additionalProperties' => false,
		);
	}

	/**
	 * The single source of truth for every tool this plugin exposes (API-09).
	 * Drives GET /tools, MCP tools/list and tools/call (each entry with an
	 * `mcp` key becomes an MCP tool), the access preview, the OpenAPI
	 * operation metadata and the REST/MCP/WP-CLI parity test.
	 *
	 * Each entry: name, permission (tool-permission slug; '' when only
	 * sign-in is needed), method, route (relative to the plugin namespace;
	 * <id> is a path variable), description, risk_level ∈ {read, low,
	 * medium, high, destructive}, read_only, supports_dry_run, input_schema,
	 * output_schema. Optional:
	 *  - extra_permissions: further tool permissions the route also checks.
	 *  - title: short summary (OpenAPI); defaults to mcp.title.
 *  - mcp: { name, title, description (default: description),
	 *          input_schema (default: input_schema), path_args
	 *          ({ path variable: MCP argument }) }.
	 *  - cli: the `wp ai-connector` subcommand backed by the same service.
	 *
	 * @return array[]
	 */
	public static function tools_catalog() {
		$catalog = array(
			array(
				'name'             => 'health',
				'permission'       => '',
				'method'           => 'GET',
				'route'            => '/health',
				'description'      => 'Plugin health check: plugin version, HTTPS, REST and Application Password status; WordPress/PHP versions and the calling user when authenticated.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_health',
					'title'       => 'Plugin health check',
					'description' => 'Plugin health check: returns role, HTTPS, REST, and App Passwords status.',
				),
				'cli'              => 'health',
			),
			array(
				'name'             => 'whoami',
				'permission'       => '',
				'method'           => 'GET',
				'route'            => '/me/capabilities',
				'description'      => 'The calling user only: id, login, roles, a curated WordPress capability map, whether the connector is enabled, whether read-only mode is on, and which tool permissions this user may use right now. Call it first to avoid trial-and-error 403s.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'user_id'           => array( 'type' => 'integer' ),
						'roles'             => array( 'type' => 'array' ),
						'capabilities'      => array( 'type' => 'object' ),
						'connector_enabled' => array( 'type' => 'boolean' ),
						'read_only_mode'    => array( 'type' => 'boolean' ),
						'tool_permissions'  => array( 'type' => 'object' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_whoami',
					'title'       => 'Who am I',
					'description' => 'Your own identity and access on this site: user id, login, roles, a WordPress capability map (edit_posts, publish_posts, upload_files, manage_options, ...), connector_enabled, read_only_mode, and tool_permissions (read_content, write_content, upload_media, update_seo, purge_cache, export_manifest, view_diagnostics: true when you may use them now). Call this first to plan around what you cannot do. Read-only.',
				),
			),
			array(
				'name'             => 'site_info',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/site-info',
				'description'      => 'Site name, URL, language, WordPress and PHP versions, active theme and multisite flag. admin_email is included for administrators only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_site_info',
					'title'       => 'Site info',
					'description' => 'Site name, URL, WordPress version, PHP version, active theme.',
				),
			),
			array(
				'name'             => 'list_plugins',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/plugins',
				'description'      => 'Installed plugins with name, version, author, description and active flag. Admin only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'mcp'              => array(
					'name'        => 'wp_list_plugins',
					'title'       => 'List plugins',
					'description' => 'List installed plugins (via the plugin REST endpoint).',
				),
			),
			array(
				'name'             => 'list_themes',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/themes',
				'description'      => 'Installed themes with stylesheet, name, version, parent and active flag. Admin only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'mcp'              => array(
					'name'        => 'wp_list_themes',
					'title'       => 'List themes',
					'description' => 'List installed themes (via the plugin REST endpoint).',
				),
			),
			array(
				'name'             => 'site_capability_report',
				'cli'              => 'site-report',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/site-report',
				'description'      => 'Return a structured capability report: WP/PHP versions, plugins, builders, SEO/cache detection, REST status, user caps, env limits, cron.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_site_report',
					'title'       => 'Site capability report',
					'description' => 'Structured capability report: WordPress/PHP versions, active plugins and theme, page builders, SEO and cache plugins detected, REST/MCP status, your capabilities, PHP limits (memory, max execution time, upload size) and cron. Read-only; admin only (view_diagnostics).',
				),
			),
			array(
				'name'             => 'purge_cache',
				'cli'              => 'cache-purge',
				'permission'       => AI_Site_Connector_Permissions::TOOL_PURGE_CACHE,
				'method'           => 'POST',
				'route'            => '/cache/purge',
				'description'      => 'Purge supported cache layers and return a structured report. Layers: object, WP Rocket, LiteSpeed, W3TC, Elementor, Cloudflare, SiteGround, WP Super Cache, Breeze, Nginx Helper, Kinsta, WP Engine. One purge per 30 seconds per site; sooner calls get 429 with Retry-After.',
				'risk_level'       => 'medium',
				'read_only'        => false,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'object'         => array( 'type' => 'boolean' ),
						'object_global'  => array( 'type' => 'boolean', 'default' => false, 'description' => 'Explicitly allow a full object-cache flush, affecting every site sharing the backend.' ),
						'rocket'         => array( 'type' => 'boolean' ),
						'litespeed'      => array( 'type' => 'boolean' ),
						'w3tc'           => array( 'type' => 'boolean' ),
						'elementor'      => array( 'type' => 'boolean' ),
						'cloudflare'     => array( 'type' => 'boolean' ),
						'siteground'     => array( 'type' => 'boolean', 'default' => true ),
						'super_cache'    => array( 'type' => 'boolean', 'default' => true ),
						'breeze'         => array( 'type' => 'boolean', 'default' => true ),
						'nginx_helper'   => array( 'type' => 'boolean', 'default' => true ),
						'kinsta'         => array( 'type' => 'boolean', 'default' => true ),
						'wp_engine'      => array( 'type' => 'boolean', 'default' => true ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_purge_cache',
					'title'       => 'Purge caches',
					'description' => 'Purge cache layers after edits so changes show up: object cache, WP Rocket, LiteSpeed, W3 Total Cache, Elementor CSS and Cloudflare (when configured). Each layer defaults to true; pass false to skip one. Returns purged, skipped and warnings. One purge per 30 seconds per site; sooner calls get a 429 error with retry_after. Never changes content. Requires the purge_cache permission (off by default); admin only; blocked in read-only mode.',
				),
			),
			array(
				'name'             => 'upload_media',
				'cli'              => 'media-sideload',
				'permission'       => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
				'method'           => 'POST',
				'route'            => '/media/sideload',
				'description'      => 'Sideload a URL into the Media Library with title/alt/caption/description; optionally set featured image and social-image SEO meta.',
				'risk_level'       => 'medium',
				'read_only'        => false,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'url' ),
					'properties' => array(
						'url'                => array( 'type' => 'string' ),
						'title'              => array( 'type' => 'string' ),
						'alt_text'           => array( 'type' => 'string' ),
						'caption'            => array( 'type' => 'string' ),
						'description'        => array( 'type' => 'string' ),
						'post_id'            => array( 'type' => 'integer' ),
						'set_featured_image' => array( 'type' => 'boolean' ),
						'seo_social_image'   => array( 'type' => 'boolean' ),
						'filename_override'  => array( 'type' => 'string' ),
						'idempotency_key'    => array(
							'type'      => 'string',
							'maxLength' => AI_Site_Connector_Idempotency::MAX_KEY_LENGTH,
						),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_upload_media',
					'title'       => 'Upload media from URL',
					'description' => 'Download a public http(s) URL into the Media Library (private, internal and metadata addresses are refused; size and type limits apply). Required: url. Optional: title, alt_text, caption, description, post_id (attach to this post), set_featured_image (with post_id), seo_social_image (also set it as the SEO social image), filename_override, idempotency_key (e.g. a UUID: a retry with the same key and arguments within a day returns the first result instead of downloading a duplicate). Returns the attachment id and URL. Requires the upload_media permission (off by default) and upload_files; blocked in read-only mode.',
				),
			),
			array(
				'name'             => 'upload_media_inline',
				'title'            => 'Upload media from base64',
				'permission'       => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
				'method'           => 'POST',
				'route'            => '/media/upload',
				'description'      => 'Upload a file sent inline as base64 (for images with no public URL, e.g. generated in a chat) into the Media Library with title/alt/caption/description; optionally attach it to a post and set it as featured or social image. Same type, size and permission checks as /media/sideload.',
				'risk_level'       => 'medium',
				'read_only'        => false,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'data', 'filename' ),
					'properties' => array(
						'data'               => array( 'type' => 'string' ),
						'filename'           => array( 'type' => 'string' ),
						'title'              => array( 'type' => 'string' ),
						'alt_text'           => array( 'type' => 'string' ),
						'caption'            => array( 'type' => 'string' ),
						'description'        => array( 'type' => 'string' ),
						'post_id'            => array( 'type' => 'integer', 'minimum' => 0 ),
						'set_featured_image' => array( 'type' => 'boolean' ),
						'seo_social_image'   => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_upload_media_inline',
					'title'       => 'Upload media from base64',
					'description' => 'Upload an image or file you have as bytes but no public URL (e.g. one you generated): send it base64-encoded. Required: data (base64; a data: URI prefix is fine), filename (with extension, e.g. hero.png; the type must match the bytes). Optional: title, alt_text, caption, description, post_id (attach to this post), set_featured_image, seo_social_image. Size limit: the site upload limit. Returns the attachment id and URL. Prefer wp_upload_media when the file has a public URL. Requires the upload_media permission (off by default) and upload_files; blocked in read-only mode.',
				),
			),
			array(
				'name'             => 'update_media_metadata',
				'title'            => 'Update media alt text and metadata',
				'permission'       => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
				'method'           => 'POST',
				'route'            => '/media/metadata',
				'description'      => 'Update alt text, title, caption and/or description of existing attachments (up to 100 per call). DRY-RUN BY DEFAULT: returns the before/after diff per attachment. Real writes need dry_run=false plus the upload_media permission; each attachment needs edit access. Invalid items are reported and skipped. Never touches files.',
				'risk_level'       => 'medium',
				'read_only'        => false,
				'supports_dry_run' => true,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'items'         => array(
							'type'     => 'array',
							'maxItems' => AI_Site_Connector_Media::METADATA_MAX_ITEMS,
							'items'    => array(
								'type'       => 'object',
								'required'   => array( 'attachment_id' ),
								'properties' => array(
									'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
									'alt_text'      => array( 'type' => 'string' ),
									'title'         => array( 'type' => 'string' ),
									'caption'       => array( 'type' => 'string' ),
									'description'   => array( 'type' => 'string' ),
								),
							),
						),
						'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'alt_text'      => array( 'type' => 'string' ),
						'title'         => array( 'type' => 'string' ),
						'caption'       => array( 'type' => 'string' ),
						'description'   => array( 'type' => 'string' ),
						'dry_run'       => array( 'type' => 'boolean', 'default' => true ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'dry_run' => array( 'type' => 'boolean' ),
						'applied' => array( 'type' => 'boolean' ),
						'reason'  => array( 'type' => 'string' ),
						'summary' => array( 'type' => 'object' ),
						'items'   => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_update_media_metadata',
					'title'       => 'Update media alt text (dry run by default)',
					'description' => 'Write alt text, title, caption or description on existing media. Either items: [{attachment_id, alt_text?, title?, caption?, description?}] (up to 100, e.g. every missing_alt item from wp_media_audit with include_context=true) or a single attachment_id plus fields. DRY-RUN BY DEFAULT — returns the before/after diff per attachment; repeat with dry_run=false to write (requires the upload_media permission and edit access to each attachment). Invalid items are reported and skipped. An empty alt_text removes the alt text. Never touches files.',
				),
				'cli'              => 'update-media',
			),
			array(
				'name'             => 'export_media_manifest',
				'title'            => 'Media manifest',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/export/media-manifest',
				'description'      => 'Return a JSON manifest of all attachments with metadata (id, url, alt, caption, sha256, etc.) for downstream repo sync.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( 1000, 5000 ) + array(
						'include_sha256' => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_media_manifest',
					'title'       => 'Media manifest',
					'description' => 'JSON manifest of Media Library attachments (attachment_id, url, filename, title, alt, caption, mime_type, size_bytes, attached_to, modified_gmt, optional sha256) for syncing to a repository. Optional: limit (default 1000), after_id (keyset paging: pass the previous page\'s next_after_id), offset, include_sha256 (slower). Requires the export_manifest permission. Read-only.',
				),
			),
			array(
				'name'             => 'export_recent_changes',
				'cli'              => 'recent-changes',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/export/recent-changes',
				'description'      => 'Return posts/pages modified since the given UTC datetime, with content hash for diffing.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( 50, 500, false, false ) + array(
						'since'      => array( 'type' => 'string' ),
						'post_types' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_recent_changes',
					'title'       => 'Recently changed content',
					'description' => 'Posts and pages modified since a UTC date/time, newest first, with a content hash for diffing. Optional: since (UTC, e.g. 2026-01-31T00:00:00Z; omit for the most recent changes overall), limit (1-500, default 50), post_types (array, default [post, page]). Only content you can edit is listed. Read-only.',
				),
			),
			array(
				'name'             => 'export_page_content',
				'title'            => 'Export one post or page',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/export/page/<id>',
				'description'      => 'Return a single page/post body, status, slug, modified timestamp, and featured image reference.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array( 'type' => 'integer' ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_export_page',
					'title'       => 'Export one post or page',
					'description' => 'Export one post or page you can edit: raw content (block markup intact), excerpt, status, slug, permalink, author, created/modified GMT dates, featured image and public meta keys. Required: id. Requires the export_manifest permission. Read-only.',
					'path_args'   => array( 'id' => 'id' ),
				),
			),
			array(
				'name'             => 'export_site_manifest',
				'title'            => 'Site manifest overview',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/export/site-manifest',
				'description'      => 'Aggregate manifest: counts + recent changes + detected plugins for a one-call overview.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_site_manifest',
					'title'       => 'Site manifest overview',
					'description' => 'One-call site overview: published post/page/attachment counts, the 20 most recent changes and detected page builders, SEO and cache plugins. Requires the export_manifest permission; admin only. Read-only.',
				),
			),
			array(
				'name'             => 'content_inventory',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/export/content-inventory',
				'description'      => 'Paginated inventory of posts, pages and CPTs: ids, slugs, status, dates, permalink, excerpt, featured image, parent, menu order, taxonomy terms and SEO title/description/canonical. Filters: post_type, status, modified_after/before. JSON or CSV. Only posts the caller can edit are listed. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( AI_Site_Connector_Content_Inventory::DEFAULT_LIMIT, AI_Site_Connector_Content_Inventory::MAX_LIMIT ) + array(
						'post_type'       => array( 'type' => 'string' ),
						'status'          => array( 'type' => 'string' ),
						'modified_after'  => array( 'type' => 'string' ),
						'modified_before' => array( 'type' => 'string' ),
						'include_terms'   => array( 'type' => 'boolean' ),
						'include_seo'     => array( 'type' => 'boolean' ),
						'format'          => array( 'type' => 'string', 'enum' => array( 'json', 'csv' ) ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'total'       => array( 'type' => 'integer' ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
						'items'       => array( 'type' => 'array' ),
						'csv'         => array( 'type' => 'string' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_content_inventory',
					'title'       => 'Content inventory',
					'description' => 'Paginated inventory of posts, pages and custom post types with taxonomy terms and SEO fields. Optional: post_type and status (comma-separated), modified_after/modified_before (UTC), limit (1-500, default 100), offset or after_id (faster keyset paging: pass the previous next_after_id), include_terms, include_seo, format (json|csv). Returns total, next_offset and next_after_id. Read-only.',
				),
				'cli'              => 'content-inventory',
			),
			array(
				'name'             => 'media_seo_audit',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/media/audit',
				'description'      => 'Audit attachments for missing alt/title/caption/description, unattached media, oversized dimensions or file size, suspicious filenames and missing files. Paginated; only media the caller can access. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( AI_Site_Connector_Media_Audit::DEFAULT_LIMIT, AI_Site_Connector_Media_Audit::MAX_LIMIT ) + array(
						'mime'          => array( 'type' => 'string', 'enum' => array( 'image', 'all' ) ),
						'only_issues'   => array( 'type' => 'boolean' ),
						'max_dimension'   => array( 'type' => 'integer', 'minimum' => 0 ),
						'max_bytes'       => array( 'type' => 'integer', 'minimum' => 0 ),
						'issue'           => array( 'type' => 'string', 'enum' => AI_Site_Connector_Media_Audit::ISSUES ),
						'include_context' => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'summary'     => array( 'type' => 'object' ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
						'items'       => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_media_audit',
					'title'       => 'Media SEO audit',
					'description' => 'Audit media for missing alt/title/caption/description, unattached, oversized dimensions or bytes, suspicious filenames, missing files (offloaded S3/CDN media is storage=offloaded, not missing). Optional: limit (1-500), offset or after_id (keyset: the previous next_after_id), mime (image|all), only_issues (default true), max_dimension, max_bytes, issue (only items with this code, e.g. missing_alt), include_context (adds alt_context to missing_alt items: image_url to look at, parent post title/permalink and the page text before/after the image). To fix alt text in bulk: issue=missing_alt + include_context=true, write alt text for each image, then wp_update_media_metadata with items. Read-only.',
				),
				'cli'              => 'media-audit',
			),
			array(
				'name'             => 'duplicate_media',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/media/duplicates',
				'description'      => 'Find duplicate media across the whole library by filename (exact and WordPress -1/-scaled re-uploads) and SHA-256 of locally readable files, hashing only size collisions. Resumable: repeat with the returned scan_id until complete is true (groups are only reported when complete). Reports missing/unreadable files. Never deletes anything. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'max_scan'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Media_Audit::DUP_MAX_SCAN ),
						'scan_id'        => array( 'type' => 'string' ),
						'max_file_bytes' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Media_Audit::DUP_MAX_FILE_BYTES ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'by_filename'   => array( 'type' => 'array' ),
						'by_hash'       => array( 'type' => 'array' ),
						'unreadable'    => array( 'type' => 'array' ),
						'next_after_id' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_media_duplicates',
					'title'       => 'Find duplicate media',
					'description' => 'Find duplicate media across the whole library by filename and SHA-256 content hash. Resumable and bounded per call: repeat with the returned scan_id until complete is true; groups are reported only when complete. Never deletes. Optional: max_scan (attachments per call, 1-20000, default 5000), scan_id, max_file_bytes. Read-only.',
				),
				'cli'              => 'media-duplicates',
			),
			array(
				'name'             => 'broken_internal_links',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/content/broken-links',
				'description'      => 'Scan post/page/CPT content for internal links and flag broken ones (missing, trashed or unpublished targets, unknown paths, missing uploads, malformed URLs). Resolved offline against the database and uploads directory — never makes HTTP requests; external links are ignored. Paginated by post. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( AI_Site_Connector_Link_Scanner::DEFAULT_LIMIT, AI_Site_Connector_Link_Scanner::MAX_LIMIT ) + array(
						'post_type'   => array( 'type' => 'string' ),
						'status'      => array( 'type' => 'string' ),
						'max_links'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Link_Scanner::MAX_LINKS ),
						'only_broken' => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'summary'     => array( 'type' => 'object' ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
						'items'       => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_broken_links',
					'title'       => 'Broken internal links',
					'description' => 'Find broken internal links in post/page/CPT content, resolved offline (no HTTP requests; external links ignored). Optional: post_type, status (default publish), limit (posts, 1-200, default 50), offset or after_id (keyset: the previous next_after_id), max_links (1-5000), only_broken (default true). Returns next_offset and next_after_id. Read-only.',
				),
				'cli'              => 'broken-links',
			),
			array(
				'name'              => 'export_bundle',
				'permission'        => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'extra_permissions' => array( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS ),
				'method'            => 'GET',
				'route'             => '/export/bundle',
				'description'       => 'Bundle of deterministic, GitHub-ready manifests: site-inventory, media-seo-audit, duplicate-media, broken-links, redirects, plugin-builder-detection, rest-routes, mcp-self-test (+ manifest_index with sha256 per file). No timestamps inside manifests; per-section item caps; a failing section is reported, not fatal. Resumable: sections not started within time_budget seconds (default 45) are listed in pending with complete=false; call again with sections=<pending>. No secrets. Admin only; also requires view_diagnostics. Read-only.',
				'risk_level'        => 'read',
				'read_only'         => true,
				'supports_dry_run'  => false,
				'input_schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'max_items'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Export_Bundle::MAX_ITEMS ),
						'sections'    => array( 'type' => 'string' ),
						'time_budget' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => AI_Site_Connector_Export_Bundle::MAX_TIME_BUDGET ),
					),
				),
				'output_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'index'          => array( 'type' => 'object' ),
						'manifest_index' => array( 'type' => 'object' ),
						'files'          => array( 'type' => 'object' ),
						'complete'       => array( 'type' => 'boolean' ),
						'pending'        => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
				'mcp'               => array(
					'name'        => 'wp_export_bundle',
					'title'       => 'Export manifest bundle',
					'description' => 'Deterministic, GitHub-ready manifest bundle (site-inventory, media-seo-audit, duplicate-media, broken-links, redirects, plugin-builder-detection, rest-routes, mcp-self-test) plus manifest_index with sha256 per file. Optional: max_items (per section, 1-5000, default 1000), sections (comma-separated file names), time_budget (seconds, 0-600, default 45). When complete is false, call again with sections set to the returned pending list. Commit the files yourself; WordPress never pushes anywhere. Read-only; admin only.',
				),
				'cli'               => 'export',
			),
			array(
				'name'             => 'list_taxonomies',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/taxonomies',
				'description'      => 'Public and admin-visible taxonomies: name, label, hierarchical, object types, REST base, term count and whether the caller may assign terms. Optional post_type filter. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'post_type' => array( 'type' => 'string' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'count' => array( 'type' => 'integer' ),
						'items' => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_list_taxonomies',
					'title'       => 'List taxonomies',
					'description' => 'List taxonomies (category, post_tag, custom ones) with label, hierarchical, the post types they apply to, term_count and can_assign (whether you may set them via wp_update_content). Optional: post_type (e.g. post) to list only its taxonomies. Next: wp_list_terms to get term ids/slugs. Read-only.',
				),
				'cli'              => 'taxonomies',
			),
			array(
				'name'             => 'list_terms',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/terms',
				'description'      => 'Terms of one taxonomy ordered by ID, or a lookup by search, slug or ID: id, name, slug, parent, count, description. Paginated with limit/offset. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'taxonomy' ),
					'properties' => self::paging_args( AI_Site_Connector_Taxonomies::DEFAULT_LIMIT, AI_Site_Connector_Taxonomies::MAX_LIMIT, false ) + array(
						'taxonomy'   => array( 'type' => 'string' ),
						'search'     => array( 'type' => 'string' ),
						'slug'       => array( 'type' => 'string' ),
						'include'    => array( 'type' => 'string' ),
						'parent'     => array( 'type' => 'integer', 'minimum' => -1 ),
						'hide_empty' => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'total'       => array( 'type' => 'integer' ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
						'items'       => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_list_terms',
					'title'       => 'List or find terms',
					'description' => 'List or look up existing terms of one taxonomy so you can pass real ids/slugs to wp_update_content terms. Required: taxonomy (e.g. category, post_tag). Optional: search (name/slug substring), slug (comma-separated exact slugs), include (comma-separated term ids), parent (direct children of a term id), hide_empty (default false), limit (1-500, default 100), offset. Returns total and next_offset. Read-only.',
				),
				'cli'              => 'terms',
			),
			array(
				'name'             => 'resolve_url',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/resolve-url',
				'description'      => 'Resolve a URL on this site, a path, a slug or a post ID to the post it shows: id, post type, status, slug, title, permalink, whether the caller can edit it, its core REST route and, for editors, edit and preview links. Never fetches the URL. Posts the caller may not read are reported as not found. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'url' ),
					'properties' => array(
						'url' => array(
							'type'        => 'string',
							'description' => 'A URL on this site, a path such as /about/team/, a slug or a post ID.',
						),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'found'      => array( 'type' => 'boolean' ),
						'id'         => array( 'type' => 'integer' ),
						'post_type'  => array( 'type' => 'string' ),
						'status'     => array( 'type' => 'string' ),
						'can_edit'   => array( 'type' => 'boolean' ),
						'matched_by' => array( 'type' => 'string' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_resolve_url',
					'title'       => 'Resolve URL to post',
					'description' => 'Turn a URL the user gave you (or a path like /about/team/, a slug, or ?p=123 / preview links) into the post behind it: found, id, post_type, status, slug, title, link, can_edit, rest_route, matched_by and, when you can edit it, edit_link and preview_link. Works for drafts you can edit. Only this site\'s URLs; the URL is never fetched. A slug shared by several posts returns ambiguous=true with candidates. Required: url. Next: wp_get_post with the id and post_type. Read-only.',
				),
				'cli'              => 'resolve-url',
			),
			array(
				'name'             => 'update_content',
				'permission'       => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
				'method'           => 'POST',
				'route'            => '/content/update',
				'description'      => 'Safely update title, excerpt, content, slug, status (draft/pending/publish/private/future), publishing date (date_gmt; status future + date_gmt schedules), featured image, taxonomy terms, SEO fields and registered post meta (show_in_rest, single, scalar) of one post. DRY-RUN BY DEFAULT: returns the before/after diff without writing, plus a redirect_suggestion when a published slug changes. Real writes need dry_run=false plus the write_content permission (and update_seo for SEO fields), validate capabilities, transitions, schedules, slug conflicts, taxonomies, meta keys and attachments, take a rollback snapshot first, and restore every written field if any step fails. Never trashes or deletes.',
				'risk_level'       => 'high',
				'read_only'        => false,
				'supports_dry_run' => true,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'post_id', 'changes' ),
					'properties' => array(
						'post_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
						'changes'               => array( 'type' => 'object' ),
						'dry_run'               => array( 'type' => 'boolean', 'default' => true ),
						'expected_modified_gmt' => array( 'type' => 'string' ),
						'text_diff'             => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'applied'     => array( 'type' => 'boolean' ),
						'reason'      => array( 'type' => 'string' ),
						'diff'        => array( 'type' => 'object' ),
						'snapshot_id' => array( 'type' => 'string' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_update_content',
					'title'       => 'Update content (dry run by default)',
					'description' => 'Safely update one post: title, excerpt, content, slug, status (draft/pending/publish/private/future), date_gmt (UTC, e.g. 2030-01-31 09:00:00; to schedule send status=future with date_gmt at least 2 minutes ahead; publishing a scheduled post without date_gmt publishes it now), featured_image (attachment id, 0 removes), terms ({taxonomy: [id|slug]}, existing terms only), seo ({title, description, canonical, og_*, twitter_*, focus_keyword}), meta ({key: value|null}; only keys registered with show_in_rest, single and scalar; null deletes). DRY-RUN BY DEFAULT — returns the before/after diff, and a redirect_suggestion (301 source/target, ready for wp_create_redirect) when a published post\'s slug changes. Set dry_run=false to write (requires the write_content permission; SEO also update_seo); a rollback snapshot_id is returned, plus edit_link and (while unpublished) preview_link for human review. Optional expected_modified_gmt for concurrency; text_diff=true (dry runs) adds a bounded unified diff of the content for human review. Never trashes or deletes (use wp_trash_content).',
				),
				'cli'              => 'update-content',
			),
			array(
				'name'             => 'list_content_snapshots',
				'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
				'method'           => 'GET',
				'route'            => '/content/snapshots/<id>',
				'description'      => 'List one post\'s rollback snapshots, newest first: snapshot_id, created_gmt, user_id, state and the fields each update touched. Values are never returned. Requires edit access to the post. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'         => 'wp_list_content_snapshots',
					'title'        => 'List rollback snapshots',
					'description'  => 'List one post\'s rollback snapshots, newest first: snapshot_id, created_gmt, user_id, state (applied, rolled_back, ...) and the fields each update touched. Values are never returned. To undo an update: pick a snapshot_id, call wp_rollback_content (dry run by default) to review, then repeat with dry_run=false. Read-only.',
					'input_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						),
						'required'   => array( 'post_id' ),
					),
					'path_args'    => array( 'id' => 'post_id' ),
				),
				'cli'              => 'list-snapshots',
			),
			array(
				'name'             => 'rollback_content',
				'permission'       => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
				'method'           => 'POST',
				'route'            => '/content/rollback',
				'description'      => 'Roll a post back to a snapshot taken by update_content. Dry-run by default. Refuses (reason=conflict) if any field it would restore was changed after the update, so later edits are never overwritten; only the fields the update touched are restored.',
				'risk_level'       => 'high',
				'read_only'        => false,
				'supports_dry_run' => true,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'post_id', 'snapshot_id' ),
					'properties' => array(
						'post_id'     => array( 'type' => 'integer', 'minimum' => 1 ),
						'snapshot_id' => array( 'type' => 'string' ),
						'dry_run'     => array( 'type' => 'boolean', 'default' => true ),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_rollback_content',
					'title'       => 'Roll back content update',
					'description' => 'Roll back an update made with wp_update_content using its snapshot_id. Dry-run by default; refuses with reason=conflict if any of those fields changed since, so later edits are never overwritten.',
				),
				'cli'              => 'rollback-content',
			),
			array(
				'name'              => 'trash_content',
				'permission'        => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
				'extra_permissions' => array( AI_Site_Connector_Permissions::TOOL_DESTRUCTIVE_OPERATION ),
				'method'            => 'POST',
				'route'             => '/content/trash',
				'description'       => 'Move one post to the trash, or restore it from the trash with its previous status. DRY-RUN BY DEFAULT. Trashing needs dry_run=false plus the write_content and destructive_operations permissions (restoring needs write_content). Never deletes permanently: refused when the site has the trash disabled, and for the front page, posts page and privacy policy page.',
				'risk_level'        => 'destructive',
				'read_only'         => false,
				'supports_dry_run'  => true,
				'input_schema'      => array(
					'type'       => 'object',
					'required'   => array( 'post_id' ),
					'properties' => array(
						'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'action'  => array(
							'type'    => 'string',
							'enum'    => AI_Site_Connector_Content_Trash::ACTIONS,
							'default' => 'trash',
						),
						'dry_run' => array( 'type' => 'boolean', 'default' => true ),
					),
				),
				'output_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'applied'      => array( 'type' => 'boolean' ),
						'reason'       => array( 'type' => 'string' ),
						'status_after' => array( 'type' => 'string' ),
						'warnings'     => array( 'type' => 'array' ),
					),
				),
				'mcp'               => array(
					'name'        => 'wp_trash_content',
					'title'       => 'Trash or restore content (dry run by default)',
					'description' => 'Move one post or page to the trash (action=trash, default) or bring it back (action=restore, with the status it had before). DRY-RUN BY DEFAULT: returns what would happen plus warnings (published URL goes 404, child pages). Set dry_run=false to apply; trashing needs the write_content and destructive_operations permissions, restoring needs write_content. Never deletes permanently; refused for the front page, posts page and privacy policy page, and when the site has the trash disabled.',
				),
				'cli'               => 'trash-content',
			),
			array(
				'name'             => 'search_replace_content',
				'permission'       => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
				'method'           => 'POST',
				'route'            => '/content/search-replace',
				'description'      => 'Find and replace text in post titles, excerpts and content across the site. DRY-RUN BY DEFAULT and mandatory: the dry run returns per-post diffs and a plan_token; a real run (dry_run=false) needs that plan_token and the write_content permission, and is refused if any matching post changed since. Each post is changed through update_content, so it gets its own rollback snapshot. Only posts the caller can edit are searched or reported. At most 50 posts per call (page with after_id). Never touches post meta, options or serialized data.',
				'risk_level'       => 'high',
				'read_only'        => false,
				'supports_dry_run' => true,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'search', 'replace' ),
					'properties' => array(
						'search'         => array( 'type' => 'string', 'minLength' => AI_Site_Connector_Content_Search_Replace::MIN_SEARCH, 'maxLength' => AI_Site_Connector_Content_Search_Replace::MAX_STRING ),
						'replace'        => array( 'type' => 'string', 'maxLength' => AI_Site_Connector_Content_Search_Replace::MAX_STRING ),
						'fields'         => array( 'type' => 'string' ),
						'post_types'     => array( 'type' => 'string' ),
						'statuses'       => array( 'type' => 'string' ),
						'case_sensitive' => array( 'type' => 'boolean', 'default' => true ),
						'limit'          => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Content_Search_Replace::MAX_LIMIT ),
						'after_id'       => array( 'type' => 'integer', 'minimum' => 0 ),
						'dry_run'        => array( 'type' => 'boolean', 'default' => true ),
						'plan_token'     => array( 'type' => 'string' ),
						'text_diff'      => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'applied'       => array( 'type' => 'boolean' ),
						'matched'       => array( 'type' => 'integer' ),
						'items'         => array( 'type' => 'array' ),
						'plan_token'    => array( 'type' => 'string' ),
						'next_after_id' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_search_replace_content',
					'title'       => 'Search and replace content (dry run first)',
					'description' => 'Find and replace text across post titles, excerpts and content (e.g. a domain move or brand rename). Required: search (3-1000 chars), replace (may be empty). Optional: fields (comma-separated: title,excerpt,content; default all), post_types and statuses (comma-separated; default all editable), case_sensitive (default true), limit (1-50 posts, default 20), after_id (next page: pass next_after_id), text_diff (dry runs: unified diff per post). ALWAYS DRY RUN FIRST (the default): review each post\'s diff, then repeat with the same arguments plus dry_run=false and the returned plan_token; it is refused if anything changed since. Needs the write_content permission to apply. Each changed post returns a snapshot_id for wp_rollback_content. Never touches post meta, options or serialized data.',
				),
				'cli'              => 'search-replace',
			),
			array(
				'name'             => 'mcp_self_test',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/self-test',
				'description'      => 'Structured pass/warn/fail self-test of the MCP surface — plugin loaded, REST reachable, MCP route registered, caller capabilities, uploads/export/temp dirs writable, SEO/page-builder detected, audit log present, SEO dry-run invariant. Site content is not modified; each call records one audit-log row.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'overall' => array( 'type' => 'string', 'enum' => array( 'pass', 'warn', 'fail' ) ),
						'checks'  => array( 'type' => 'array' ),
						'summary' => array( 'type' => 'object' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_self_test',
					'title'       => 'MCP self-test',
					'description' => 'Structured pass/warn/fail self-test of this MCP surface (REST, MCP route, caller capabilities, writable dirs, SEO/page-builder detection, audit log, SEO dry-run invariant). Read-only; admin only.',
				),
				'cli'              => 'mcp-self-test',
			),
			array(
				'name'             => 'rest_route_inventory',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/rest-routes',
				'description'      => 'Live REST route inventory: namespace, route, methods, args (type/required/enum/description) and whether every endpoint declares a permission callback. Never serialises callables or defaults. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'namespace' => array( 'type' => 'string' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'route_count' => array( 'type' => 'integer' ),
						'namespaces'  => array( 'type' => 'array' ),
						'routes'      => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_rest_routes',
					'title'       => 'REST route inventory',
					'description' => 'Inventory of registered REST routes with methods, argument metadata and permission-callback presence. Optional: namespace (exact, e.g. wp/v2). Read-only; admin only.',
				),
				'cli'              => 'routes',
			),
			array(
				'name'             => 'page_builder_detect',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/page-builder',
				'description'      => 'Page builder detection (Elementor, Beaver Builder, Divi, Avada/Fusion, WPBakery, Oxygen, Bricks, block editor): site-level always, per-post evidence for up to 100 ?post_ids=. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'post_ids' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => AI_Site_Connector_Diagnostics::PAGE_BUILDER_MAX_POSTS,
						),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'site'     => array( 'type' => 'object' ),
						'per_post' => array( 'type' => 'object' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_page_builder',
					'title'       => 'Page builder detection',
					'description' => 'Detect page builders site-wide, plus per-post evidence for up to 100 post_ids. Read-only; admin only.',
				),
				'cli'              => 'page-builder',
			),
			array(
				'name'             => 'redirect_export',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/redirects',
				'description'      => 'Detect redirect plugins (Rank Math, Redirection, AIOSEO, Yoast Premium) and export existing redirects. Read-only; falls back to plugin_detected="none" gracefully.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( 500, AI_Site_Connector_Diagnostics::REDIRECTS_MAX_LIMIT, false ) + array(
						// Presence-detected keyset cursor: no default, or every call would switch to keyset mode.
						'after_id' => array( 'type' => 'integer', 'minimum' => 0 ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'plugin_detected' => array( 'type' => 'string' ),
						'plugins_present' => array( 'type' => 'array' ),
						'total'           => array( 'type' => array( 'integer', 'null' ) ),
						'next_after_id'   => array( 'type' => array( 'integer', 'null' ) ),
						'count'           => array( 'type' => 'integer' ),
						'redirects'       => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_redirects',
					'title'       => 'Redirects export',
					'description' => 'Detect redirect plugins (Rank Math, Redirection, AIOSEO, Yoast Premium) and export their redirects. Optional: limit (1-1000, default 500), offset or after_id. For large tables start with after_id=0, then pass next_after_id; this skips total counts and returns total=null. Read-only; admin only.',
				),
				'cli'              => 'redirects',
			),
			array(
				'name'             => 'create_redirect',
				'permission'       => AI_Site_Connector_Permissions::TOOL_MANAGE_REDIRECTS,
				'method'           => 'POST',
				'route'            => '/redirects',
				'description'      => 'Create an exact-match redirect in Redirection or Rank Math. DRY-RUN BY DEFAULT. Source is a path on this site (not /, wp-admin, wp-login.php or REST paths); target is a path or http(s) URL; status_code 301 (default), 302, 307 or 308. Refuses a source that already has a redirect. Real writes need dry_run=false plus the manage_redirects permission (off by default). Admin only.',
				'risk_level'       => 'high',
				'read_only'        => false,
				'supports_dry_run' => true,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'source', 'target' ),
					'properties' => array(
						'source'      => array( 'type' => 'string' ),
						'target'      => array( 'type' => 'string' ),
						'status_code' => array(
							'type' => 'integer',
							'enum' => AI_Site_Connector_Redirects::CODES,
						),
						'plugin'      => array(
							'type' => 'string',
							'enum' => AI_Site_Connector_Redirects::WRITABLE,
						),
						'dry_run'     => array( 'type' => 'boolean', 'default' => true ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'applied'  => array( 'type' => 'boolean' ),
						'dry_run'  => array( 'type' => 'boolean' ),
						'reason'   => array( 'type' => 'string' ),
						'plugin'   => array( 'type' => 'string' ),
						'redirect' => array( 'type' => 'object' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_create_redirect',
					'title'       => 'Create redirect (dry run by default)',
					'description' => 'Create an exact-match redirect in the Redirection or Rank Math plugin, e.g. after changing a slug (wp_update_content returns a redirect_suggestion you can pass straight in). Required: source (path on this site, e.g. /old-page), target (path or http(s) URL). Optional: status_code (301 default, 302, 307, 308), plugin (redirection|rankmath; default the one wp_redirects lists). DRY-RUN BY DEFAULT; dry_run=false writes and needs the manage_redirects permission (off by default). Refuses /, wp-admin, wp-login.php, REST paths and sources that already redirect. Admin only.',
				),
				'cli'              => 'redirect-create',
			),
			array(
				'name'             => 'delete_redirect',
				'permission'       => AI_Site_Connector_Permissions::TOOL_MANAGE_REDIRECTS,
				'method'           => 'POST',
				'route'            => '/redirects/delete',
				'description'      => 'Delete one Redirection or Rank Math redirect by id (ids from GET /diagnostics/redirects). DRY-RUN BY DEFAULT: returns the redirect that would be removed. Real deletes need dry_run=false plus the manage_redirects permission (off by default). Admin only.',
				'risk_level'       => 'destructive',
				'read_only'        => false,
				'supports_dry_run' => true,
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id'      => array( 'type' => 'integer', 'minimum' => 1 ),
						'plugin'  => array(
							'type' => 'string',
							'enum' => AI_Site_Connector_Redirects::WRITABLE,
						),
						'dry_run' => array( 'type' => 'boolean', 'default' => true ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'applied'  => array( 'type' => 'boolean' ),
						'dry_run'  => array( 'type' => 'boolean' ),
						'reason'   => array( 'type' => 'string' ),
						'plugin'   => array( 'type' => 'string' ),
						'redirect' => array( 'type' => 'object' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_delete_redirect',
					'title'       => 'Delete redirect (dry run by default)',
					'description' => 'Delete one redirect from the Redirection or Rank Math plugin by id (ids from wp_redirects). Required: id. Optional: plugin (redirection|rankmath; default the one wp_redirects lists). DRY-RUN BY DEFAULT: returns the redirect that would be removed; dry_run=false deletes and needs the manage_redirects permission (off by default). Admin only.',
				),
				'cli'              => 'redirect-delete',
			),
			array(
				'name'             => 'audit_log_read',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/audit-log',
				'description'      => 'Read the plugin audit log, newest first: who (or which AI credential) did what, when, with which tool. Filters: tool, action, status, actor (user id, login or email), since / until (UTC date, ISO 8601, or 30m / 24h / 7d), search; limit 1-200 (default 50), offset. Rows never include IPs or user agents. Read-only.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'tool'   => array( 'type' => 'string', 'description' => 'Exact tool slug, e.g. content_update.' ),
						'action' => array( 'type' => 'string', 'description' => 'Exact action slug, e.g. route_scope_denied.' ),
						'status' => array( 'type' => 'string', 'enum' => array( 'success', 'failure', 'denied', 'info' ) ),
						'actor'  => array( 'type' => 'string', 'description' => 'User id, login or email.' ),
						'since'  => array( 'type' => 'string', 'description' => 'UTC lower bound: Y-m-d, Y-m-d H:i:s, ISO 8601, or 30m / 24h / 7d ago.' ),
						'until'  => array( 'type' => 'string', 'description' => 'UTC upper bound, same formats as since.' ),
						'search' => array( 'type' => 'string', 'description' => 'Substring of message, summary, tool or action.' ),
						'limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT ),
						'offset' => array( 'type' => 'integer', 'minimum' => 0 ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'total'       => array( 'type' => 'integer' ),
						'count'       => array( 'type' => 'integer' ),
						'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
						'rows'        => array( 'type' => 'array' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_audit_log',
					'title'       => 'Audit log',
					'description' => 'Read the plugin audit log (newest first) to answer "what did the AI change yesterday?". Optional: tool, action, status, actor (user id/login/email), since/until (UTC date, ISO 8601, or 30m/24h/7d), search, limit (1-200, default 50), offset. No IPs or user agents. Read-only; admin only.',
				),
				'cli'              => 'audit-log',
			),
		);
		// Batch and block edits, ACF/WooCommerce reads, multisite (FEAT-25/28/27, API-26).
		return array_merge( $catalog, AI_Site_Connector_Extension_Tools::catalog() );
	}

	/**
	 * Paging contract shared by REST registration and MCP tool input schemas.
	 *
	 * @param int  $default Default page size.
	 * @param int  $maximum Maximum page size accepted by the service.
	 * @param bool $keyset Whether the service supports after_id.
	 * @param bool $offset Whether the service supports offset.
	 * @return array<string, array<string, int|string>>
	 */
	public static function paging_args( $default, $maximum, $keyset = true, $offset = true ) {
		$args = array(
			'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => $maximum, 'default' => $default ),
		);
		if ( $offset ) {
			$args['offset'] = array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 );
		}
		if ( $keyset ) {
			$args['after_id'] = array(
				'type'        => 'integer',
				'minimum'     => 0,
				'default'     => 0,
				'description' => 'Return items with an ID above this cursor (the previous next_after_id), ordered by ID. Do not combine with a nonzero offset.',
			);
		}
		return $args;
	}

	public static function register_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_health' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$ns,
			'/me/capabilities',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_me_capabilities' ),
				'permission_callback' => array( __CLASS__, 'auth_logged_in' ),
			)
		);

		register_rest_route(
			$ns,
			'/site-info',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_site_info' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
			)
		);

		register_rest_route(
			$ns,
			'/plugins',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_plugins' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/themes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_themes' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/pages',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_pages' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_pages' ),
				'args'                => self::legacy_list_args( 'page', 200 ),
			)
		);

		register_rest_route(
			$ns,
			'/posts',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_posts' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => self::legacy_list_args( 'post', 50 ),
			)
		);

		// === MCP tool surface (v0.2.0) ============================================

		register_rest_route(
			$ns,
			'/tools',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_tools_list' ),
				'permission_callback' => array( __CLASS__, 'auth_logged_in' ),
			)
		);

		register_rest_route(
			$ns,
			'/diagnostics/site-report',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_site_report' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/cache/purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_cache_purge' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'object'         => array( 'type' => 'boolean', 'default' => true ),
					'object_global'  => array( 'type' => 'boolean', 'default' => false ),
					'rocket'         => array( 'type' => 'boolean', 'default' => true ),
					'litespeed'      => array( 'type' => 'boolean', 'default' => true ),
					'w3tc'           => array( 'type' => 'boolean', 'default' => true ),
					'elementor'      => array( 'type' => 'boolean', 'default' => true ),
					'cloudflare'     => array( 'type' => 'boolean', 'default' => true ),
					'siteground'     => array( 'type' => 'boolean', 'default' => true ),
					'super_cache'    => array( 'type' => 'boolean', 'default' => true ),
					'breeze'         => array( 'type' => 'boolean', 'default' => true ),
					'nginx_helper'   => array( 'type' => 'boolean', 'default' => true ),
					'kinsta'         => array( 'type' => 'boolean', 'default' => true ),
					'wp_engine'      => array( 'type' => 'boolean', 'default' => true ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/sideload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_media_sideload' ),
				'permission_callback' => array( __CLASS__, 'auth_upload' ),
				'args'                => array(
					'url'                => array( 'type' => 'string', 'required' => true, 'sanitize_callback' => 'esc_url_raw' ),
					'title'              => array( 'type' => 'string' ),
					'alt_text'           => array( 'type' => 'string' ),
					'caption'            => array( 'type' => 'string' ),
					'description'        => array( 'type' => 'string' ),
					'post_id'            => array( 'type' => 'integer', 'default' => 0 ),
					'set_featured_image' => array( 'type' => 'boolean', 'default' => false ),
					'seo_social_image'   => array( 'type' => 'boolean', 'default' => false ),
					'filename_override'  => array( 'type' => 'string' ),
					'idempotency_key'    => array(
						'type'        => 'string',
						'maxLength'   => AI_Site_Connector_Idempotency::MAX_KEY_LENGTH,
						'description' => 'Retry-safe key (e.g. a UUID); also accepted as the Idempotency-Key header. A repeat with the same key and arguments within a day returns the first result.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_media_upload_inline' ),
				'permission_callback' => array( __CLASS__, 'auth_upload' ),
				'args'                => array(
					'data'               => array( 'type' => 'string', 'required' => true ),
					'filename'           => array( 'type' => 'string', 'required' => true ),
					'title'              => array( 'type' => 'string' ),
					'alt_text'           => array( 'type' => 'string' ),
					'caption'            => array( 'type' => 'string' ),
					'description'        => array( 'type' => 'string' ),
					'post_id'            => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
					'set_featured_image' => array( 'type' => 'boolean', 'default' => false ),
					'seo_social_image'   => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/metadata',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_media_metadata' ),
				'permission_callback' => array( __CLASS__, 'auth_upload' ),
				'args'                => array(
					'items'         => array(
						'type'        => 'array',
						'maxItems'    => AI_Site_Connector_Media::METADATA_MAX_ITEMS,
						'items'       => array( 'type' => 'object' ),
						'description' => 'Attachments to update: [{attachment_id, alt_text?, title?, caption?, description?}].',
					),
					'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'alt_text'      => array( 'type' => 'string' ),
					'title'         => array( 'type' => 'string' ),
					'caption'       => array( 'type' => 'string' ),
					'description'   => array( 'type' => 'string' ),
					'dry_run'       => array( 'type' => 'boolean', 'default' => true ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/export/media-manifest',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_media_manifest' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => self::paging_args( 1000, 5000 ) + array(
					'include_sha256' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/export/recent-changes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_recent_changes' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => self::paging_args( 50, 500, false, false ) + array(
					'since'      => array( 'type' => 'string' ),
					'post_types' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'string' ),
						'default' => array( 'post', 'page' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/audit',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_media_audit' ),
				'permission_callback' => array( __CLASS__, 'auth_upload' ),
				'args'                => self::paging_args( AI_Site_Connector_Media_Audit::DEFAULT_LIMIT, AI_Site_Connector_Media_Audit::MAX_LIMIT ) + array(
					'mime'          => array(
						'type'    => 'string',
						'enum'    => array( 'image', 'all' ),
						'default' => 'image',
					),
					'only_issues'   => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'max_dimension' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Flag images wider or taller than this (px). Default: the big_image_size_threshold (2560). 0 disables.',
					),
					'max_bytes'     => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Flag images larger than this many bytes. Default 1048576. 0 disables.',
					),
					'issue'           => array(
						'type'        => 'string',
						'enum'        => array_merge( array( '' ), AI_Site_Connector_Media_Audit::ISSUES ),
						'default'     => '',
						'description' => 'Only return items with this issue code (summary still counts every issue).',
					),
					'include_context' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Add alt_context (image URLs, parent post, text around the image) to missing_alt items, for writing alt text.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/duplicates',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_media_duplicates' ),
				'permission_callback' => array( __CLASS__, 'auth_upload' ),
				'args'                => array(
					'max_scan'       => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Media_Audit::DUP_MAX_SCAN,
						'default' => AI_Site_Connector_Media_Audit::DUP_DEFAULT_SCAN,
					),
					'scan_id'        => array(
						'type'        => 'string',
						'pattern'     => '^([0-9]{14}-[A-Za-z0-9]{8}-u[0-9]+)?$',
						'default'     => '',
						'description' => 'Continue a scan; omit to start one. Repeat until complete is true.',
					),
					'after_id'       => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'default'     => 0,
						'description' => 'No longer supported (scans are library-wide); use scan_id.',
					),
					'max_file_bytes' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Media_Audit::DUP_MAX_FILE_BYTES,
						'default' => AI_Site_Connector_Media_Audit::DUP_MAX_FILE_BYTES,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/broken-links',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_broken_links' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => self::paging_args( AI_Site_Connector_Link_Scanner::DEFAULT_LIMIT, AI_Site_Connector_Link_Scanner::MAX_LIMIT ) + array(
					'post_type'   => array(
						'type'        => 'string',
						'description' => 'Comma-separated post types. Default: all content-inventory types.',
						'default'     => '',
					),
					'status'      => array(
						'type'        => 'string',
						'description' => 'Comma-separated statuses of the posts to scan, or "any". Default: publish.',
						'default'     => 'publish',
					),
					'max_links'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Link_Scanner::MAX_LINKS,
						'default' => AI_Site_Connector_Link_Scanner::MAX_LINKS,
					),
					'only_broken' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/taxonomies',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_taxonomies' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'post_type' => array(
						'type'        => 'string',
						'description' => 'Only taxonomies registered for this post type.',
						'default'     => '',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/terms',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_terms' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => self::paging_args( AI_Site_Connector_Taxonomies::DEFAULT_LIMIT, AI_Site_Connector_Taxonomies::MAX_LIMIT, false ) + array(
					'taxonomy'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'search'     => array(
						'type'        => 'string',
						'description' => 'Name or slug substring.',
						'default'     => '',
					),
					'slug'       => array(
						'type'        => 'string',
						'description' => 'Comma-separated exact slugs.',
						'default'     => '',
					),
					'include'    => array(
						'type'        => 'string',
						'description' => 'Comma-separated term IDs.',
						'default'     => '',
					),
					'parent'     => array(
						'type'        => 'integer',
						'minimum'     => -1,
						'default'     => -1,
						'description' => 'Direct children of this term ID; -1 for any.',
					),
					'hide_empty' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/resolve-url',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_resolve_url' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'url' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'A URL on this site, a path such as /about/team/, a slug or a post ID.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_content_update' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'post_id'               => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'changes'               => array(
						'type'     => 'object',
						'required' => true,
					),
					'dry_run'               => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'expected_modified_gmt' => array(
						'type'    => 'string',
						'default' => '',
					),
					'text_diff'             => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Dry runs only: add a bounded unified diff of the content change.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/rollback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_content_rollback' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'post_id'     => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'snapshot_id' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[0-9]{14}-[A-Za-z0-9]{6}$',
					),
					'dry_run'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/trash',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_content_trash' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'post_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'action'  => array(
						'type'    => 'string',
						'enum'    => AI_Site_Connector_Content_Trash::ACTIONS,
						'default' => 'trash',
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/search-replace',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_content_search_replace' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'search'         => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => AI_Site_Connector_Content_Search_Replace::MIN_SEARCH,
						'maxLength' => AI_Site_Connector_Content_Search_Replace::MAX_STRING,
					),
					'replace'        => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => AI_Site_Connector_Content_Search_Replace::MAX_STRING,
					),
					'fields'         => array(
						'type'    => 'string',
						'default' => '',
					),
					'post_types'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'statuses'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'case_sensitive' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'limit'          => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Content_Search_Replace::MAX_LIMIT,
						'default' => AI_Site_Connector_Content_Search_Replace::DEFAULT_LIMIT,
					),
					'after_id'       => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'dry_run'        => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'plan_token'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'text_diff'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/snapshots/(?P<id>\\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_content_snapshots' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'id' => array(
						'type'        => 'integer',
						'required'    => true,
						'description' => 'Post ID.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/export/bundle',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_bundle' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'max_items' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Export_Bundle::MAX_ITEMS,
						'default' => AI_Site_Connector_Export_Bundle::DEFAULT_MAX_ITEMS,
					),
					'sections'    => array(
						'type'        => 'string',
						'description' => 'Comma-separated manifest file names to include. Default: all.',
						'default'     => '',
					),
					'time_budget' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => AI_Site_Connector_Export_Bundle::MAX_TIME_BUDGET,
						'default'     => AI_Site_Connector_Export_Bundle::REST_TIME_BUDGET,
						'description' => 'Seconds after which no further section starts; the rest are returned in pending (complete=false). Call again with sections=<pending>. 0 = no budget.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/export/content-inventory',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_content_inventory' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => self::paging_args( AI_Site_Connector_Content_Inventory::DEFAULT_LIMIT, AI_Site_Connector_Content_Inventory::MAX_LIMIT ) + array(
					'post_type'       => array(
						'type'        => 'string',
						'description' => 'Comma-separated post types. Default: all admin-visible types except attachments.',
						'default'     => '',
					),
					'status'          => array(
						'type'        => 'string',
						'description' => 'Comma-separated statuses, or "any" (excludes trash and auto-draft).',
						'default'     => 'any',
					),
					'modified_after'  => array(
						'type'        => 'string',
						'description' => 'UTC date/time, exclusive.',
						'default'     => '',
					),
					'modified_before' => array(
						'type'        => 'string',
						'description' => 'UTC date/time, exclusive.',
						'default'     => '',
					),
					'include_terms'   => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'include_seo'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'format'          => array(
						'type'    => 'string',
						'enum'    => array( 'json', 'csv' ),
						'default' => 'json',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/export/page/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_page_content' ),
				'permission_callback' => array( __CLASS__, 'auth_edit_posts' ),
				'args'                => array(
					'id' => array( 'type' => 'integer', 'required' => true ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/export/site-manifest',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_site_manifest' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/credentials/rotate-password',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_rotate_password' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'user_id' => array( 'type' => 'integer', 'required' => true ),
					'uuid'    => array( 'type' => 'string',  'required' => true ),
					'name'    => array( 'type' => 'string',  'required' => false ),
				),
			)
		);

		// One-time-token connection-pack download. Public on purpose: the
		// token IS the credential. 5-minute single-use TTL enforced by the
		// transient. GET only shows a landing page (link-preview bots fetch
		// DMed URLs); POST consumes the token and returns the pack (SEC-05).
		// Captured tokens that have already been consumed get 410.
		register_rest_route(
			$ns,
			'/connection-pack/(?P<token>[A-Za-z0-9]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'route_pack_token_landing' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'token' => array( 'type' => 'string', 'required' => true ),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'route_consume_pack_token' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'token' => array( 'type' => 'string', 'required' => true ),
					),
				),
			)
		);

		// === Diagnostics tool surface (queue batch) ==============================

		register_rest_route(
			$ns,
			'/diagnostics/self-test',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_self_test' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/diagnostics/rest-routes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_rest_routes' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'namespace' => array(
						'type'        => 'string',
						'description' => 'Only return routes in this exact namespace, e.g. wp/v2.',
						'default'     => '',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/diagnostics/page-builder',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_page_builder' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'post_ids' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'maxItems'    => AI_Site_Connector_Diagnostics::PAGE_BUILDER_MAX_POSTS,
						'description' => 'Optional post IDs to probe for per-post builder evidence (comma-separated or array).',
						'default'     => array(),
					),
				),
			)
		);

		$audit_string = array( 'type' => 'string', 'maxLength' => 200 );
		register_rest_route(
			$ns,
			'/diagnostics/audit-log',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_audit_log' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'tool'   => $audit_string + array( 'description' => 'Exact tool slug.' ),
					'action' => $audit_string + array( 'description' => 'Exact action slug.' ),
					'status' => array(
						'type' => 'string',
						'enum' => array( 'success', 'failure', 'denied', 'info' ),
					),
					'actor'  => $audit_string + array( 'description' => 'User id, login or email.' ),
					'since'  => $audit_string + array( 'description' => 'UTC lower bound: Y-m-d, Y-m-d H:i:s, ISO 8601, or 30m / 24h / 7d.' ),
					'until'  => $audit_string + array( 'description' => 'UTC upper bound, same formats as since.' ),
					'search' => $audit_string + array( 'description' => 'Substring of message, summary, tool or action.' ),
					'limit'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT,
						'default' => AI_Site_Connector_Audit_Log::TOOL_DEFAULT_LIMIT,
					),
					'offset' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/redirects',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_redirect_create' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'source'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'target'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'status_code' => array(
						'type'    => 'integer',
						'enum'    => AI_Site_Connector_Redirects::CODES,
						'default' => 301,
					),
					'plugin'      => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), AI_Site_Connector_Redirects::WRITABLE ),
						'default' => '',
					),
					'dry_run'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/redirects/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_redirect_delete' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => array(
					'id'      => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'plugin'  => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), AI_Site_Connector_Redirects::WRITABLE ),
						'default' => '',
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/diagnostics/redirects',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_redirects' ),
				'permission_callback' => array( __CLASS__, 'auth_admin' ),
				'args'                => self::paging_args( 500, AI_Site_Connector_Diagnostics::REDIRECTS_MAX_LIMIT, false ) + array(
					// Presence-detected keyset cursor: no default, or every call would switch to keyset mode.
					'after_id' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Keyset paging: start at 0, then pass next_after_id. Skips total counts. Do not combine with offset.',
					),
				),
			)
		);

		AI_Site_Connector_Extension_Tools::register_routes( $ns );
	}

	/**
	 * GET /connection-pack/<token>: a landing page with a Download button.
	 * Never consumes the token, so a chat app's link preview can't burn it.
	 */
	public static function route_pack_token_landing( WP_REST_Request $request ) {
		$token   = (string) $request->get_param( 'token' );
		$pending = AI_Site_Connector_Connection_Pack_Token::is_pending( $token );
		$data    = array(
			'status' => $pending ? 'ready' : 'expired',
			'method' => 'POST',
			'html'   => AI_Site_Connector_Connection_Pack_Token::landing_html( $token, $pending ),
		);
		$response = new WP_REST_Response( $data, $pending ? 200 : 410 );
		$response->header( AI_Site_Connector_Connection_Pack_Token::LANDING_HEADER, '1' );
		$response->header( 'Content-Type', 'text/html; charset=utf-8' );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		return $response;
	}

	/**
	 * Print the connection-pack landing page as HTML instead of JSON.
	 * Hooked on rest_pre_serve_request; only acts on responses marked by
	 * route_pack_token_landing() (the headers, incl. Content-Type, are
	 * already sent by the time this filter runs).
	 *
	 * @param bool  $served
	 * @param mixed $result Usually a WP_HTTP_Response; other filters may pass anything.
	 * @return bool
	 */
	public static function serve_pack_landing_html( $served, $result ) {
		if ( $served || ! ( $result instanceof WP_HTTP_Response ) ) {
			return $served;
		}
		$headers = $result->get_headers();
		$data    = $result->get_data();
		if ( empty( $headers[ AI_Site_Connector_Connection_Pack_Token::LANDING_HEADER ] ) || ! is_array( $data ) || ! isset( $data['html'] ) ) {
			return $served;
		}
		echo $data['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in landing_html().
		return true;
	}

	/**
	 * POST /connection-pack/<token>: consume the token and return the pack.
	 */
	public static function route_consume_pack_token( WP_REST_Request $request ) {
		$token = (string) $request->get_param( 'token' );
		$pack  = AI_Site_Connector_Connection_Pack_Token::consume( $token );
		if ( is_wp_error( $pack ) ) {
			return $pack;
		}
		// Force download — this is JSON containing a plaintext password.
		$response = new WP_REST_Response( $pack, 200 );
		$response->header( 'Content-Disposition', 'attachment; filename="ai-site-connector-pack.json"' );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	public static function route_rotate_password( WP_REST_Request $request ) {
		$guard = self::rotate_password_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$user_id = (int) $request->get_param( 'user_id' );
		$uuid    = (string) $request->get_param( 'uuid' );
		$name    = $request->get_param( 'name' );
		$allowed = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$res = AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid, $name );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( $res );
	}

	/**
	 * Request-level gate for POST /credentials/rotate-password (SEC-08).
	 *
	 * Rotation mints a new credential, so it is refused when:
	 *  - the request authenticated with an Application Password. A leaked
	 *    agent credential must not rotate the user's other passwords (lockout)
	 *    or mint a replacement that outlives revocation of the original.
	 *    Rotate from wp-admin or WP-CLI instead.
	 *  - read-only mode is on.
	 *
	 * @return true|WP_Error
	 */
	private static function rotate_password_guard() {
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) && AI_Site_Connector_App_Password_Resolver::current_uuid() ) {
			AI_Site_Connector_Audit_Log::record(
				'application_password_rotation_refused',
				array(
					'status'  => 'denied',
					'message' => 'REST rotate-password refused: the request authenticated with an Application Password.',
				)
			);
			return new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot rotate credentials. Rotate from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array( 'status' => 403, 'reason' => 'app_password_auth' )
			);
		}
		if ( AI_Site_Connector_Permissions::is_read_only() ) {
			return new WP_Error(
				'rest_forbidden_read_only',
				AI_Site_Connector_Permissions::gate_message( 'read_only_mode' ),
				array( 'status' => 403, 'reason' => 'read_only_mode' )
			);
		}
		return true;
	}

	public static function auth_upload() {
		return is_user_logged_in() && current_user_can( 'upload_files' );
	}

	// === MCP tool route handlers ==============================================
	//
	// Each handler:
	//   1. Calls AI_Site_Connector_Permissions::require_permission()
	//      — short-circuits with a 403 WP_Error if the tool is disabled.
	//   2. Invokes the worker class.
	//   3. Wraps the result in a REST response.
	//
	// Audit logging happens inside the worker classes (cache/media/export)
	// so the same code path covers REST + CLI + admin-post.

	public static function route_tools_list( WP_REST_Request $request ) {
		$catalog = self::tools_catalog();
		// Reflect each tool's current allow state for the calling user.
		foreach ( $catalog as &$tool ) {
			$tool['allowed'] = self::tool_permitted( $tool );
			// The same tool on the other surfaces (API-09).
			$mcp = isset( $tool['mcp']['name'] ) ? (string) $tool['mcp']['name'] : '';
			$cli = isset( $tool['cli'] ) ? (string) $tool['cli'] : '';
			unset( $tool['mcp'], $tool['cli'] );
			if ( '' !== $mcp ) {
				$tool['mcp_tool'] = $mcp;
			}
			if ( '' !== $cli ) {
				$tool['cli_command'] = 'wp ai-connector ' . $cli;
			}
		}
		unset( $tool );
		return rest_ensure_response(
			array(
				'tools'                  => $catalog,
				'read_only_mode'         => AI_Site_Connector_Permissions::is_read_only(),
				'last_successful_request' => (string) get_option( self::LAST_REQUEST_OPTION, '' ),
			)
		);
	}

	/**
	 * Whether the current user passes a catalog tool's permission gates:
	 * its tool permission plus any extra_permissions. Tools with no
	 * permission only need the connector to be enabled.
	 *
	 * @param array $tool Catalog entry.
	 * @return bool
	 */
	public static function tool_permitted( array $tool ) {
		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return false;
		}
		$perms = array_merge( array( (string) $tool['permission'] ), isset( $tool['extra_permissions'] ) ? (array) $tool['extra_permissions'] : array() );
		foreach ( array_filter( $perms ) as $perm ) {
			if ( ! AI_Site_Connector_Permissions::can( $perm ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the current user can use a tool right now, and why not (API-19).
	 * Checks the WordPress capability of the tool's route (its own
	 * permission callback) and every tool permission it needs. A dry-run
	 * tool whose write permission is off is still usable for dry runs.
	 *
	 * @param array $tool       Catalog entry, or an MCP core tool (no route).
	 * @return array { allowed: bool, reason: string ('' when allowed), dry_run_only: bool }
	 */
	public static function tool_access( array $tool ) {
		$result = array(
			'allowed'      => true,
			'reason'       => '',
			'dry_run_only' => false,
		);
		if ( AI_Site_Connector_Permissions::is_disabled() ) {
			return array_merge( $result, array( 'allowed' => false, 'reason' => 'connector_disabled' ) );
		}
		if ( ! empty( $tool['route'] ) && ! self::route_permitted( (string) $tool['method'], (string) $tool['route'] ) ) {
			return array_merge( $result, array( 'allowed' => false, 'reason' => 'wp_cap' ) );
		}
		$perms = array_merge( array( (string) $tool['permission'] ), isset( $tool['extra_permissions'] ) ? (array) $tool['extra_permissions'] : array() );
		foreach ( array_filter( $perms ) as $perm ) {
			if ( AI_Site_Connector_Permissions::can( $perm ) ) {
				continue;
			}
			$reason = AI_Site_Connector_Permissions::gate_reason( $perm );
			$reason = 'allowed' === $reason ? 'filter_override' : $reason;
			if ( ! empty( $tool['supports_dry_run'] ) && 'wp_cap' !== $reason ) {
				// Dry runs never need the write permission (see route_content_update).
				$result['dry_run_only'] = true;
				$result['reason']       = $perm . ':' . $reason;
				continue;
			}
			return array_merge( $result, array( 'allowed' => false, 'reason' => $perm . ':' . $reason ) );
		}
		return $result;
	}

	/**
	 * Whether the current user passes the permission callback of one of
	 * this plugin's routes.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Catalog route, e.g. /content/snapshots/<id>.
	 * @return bool
	 */
	private static function route_permitted( $method, $route ) {
		$path = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . preg_replace( '/<[a-z_]+>/', '1', $route );
		foreach ( rest_get_server()->get_routes() as $pattern => $handlers ) {
			if ( ! preg_match( '@^' . $pattern . '$@i', $path ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				if ( empty( $handler['methods'][ $method ] ) ) {
					continue;
				}
				if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
					return true;
				}
				$ok = call_user_func( $handler['permission_callback'], new WP_REST_Request( $method, $path ) );
				return true === $ok;
			}
		}
		return false;
	}

	public static function route_site_report( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$report = AI_Site_Connector_Diagnostics::generate();
		AI_Site_Connector_Audit_Log::record(
			'diagnostics_report',
			array(
				'tool'    => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'status'  => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'summary' => 'Site capability report generated via REST.',
			)
		);
		return rest_ensure_response( $report );
	}

	public static function route_cache_purge( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$slot = AI_Site_Connector_Cache::claim_purge_slot();
		if ( is_wp_error( $slot ) ) {
			// Build the 429 response here so Retry-After is a real HTTP header:
			// core never turns WP_Error data into headers, and rest_post_dispatch
			// does not run for internal rest_do_request() calls (SEC2-17).
			$err_data = $slot->get_error_data();
			$response = new WP_REST_Response(
				array(
					'code'    => $slot->get_error_code(),
					'message' => $slot->get_error_message(),
					'data'    => $err_data,
				),
				429
			);
			$retry    = is_array( $err_data ) && isset( $err_data['retry_after'] ) ? (int) $err_data['retry_after'] : 1;
			$response->header( 'Retry-After', (string) max( 1, $retry ) );
			return $response;
		}
		$opts = array(
			'object'         => (bool) $request->get_param( 'object' ),
			'object_global'  => (bool) $request->get_param( 'object_global' ),
			'rocket'         => (bool) $request->get_param( 'rocket' ),
			'litespeed'      => (bool) $request->get_param( 'litespeed' ),
			'w3tc'           => (bool) $request->get_param( 'w3tc' ),
			'elementor'      => (bool) $request->get_param( 'elementor' ),
			'cloudflare'     => (bool) $request->get_param( 'cloudflare' ),
			'siteground'     => (bool) $request->get_param( 'siteground' ),
			'super_cache'    => (bool) $request->get_param( 'super_cache' ),
			'breeze'         => (bool) $request->get_param( 'breeze' ),
			'nginx_helper'   => (bool) $request->get_param( 'nginx_helper' ),
			'kinsta'         => (bool) $request->get_param( 'kinsta' ),
			'wp_engine'      => (bool) $request->get_param( 'wp_engine' ),
		);
		return rest_ensure_response( AI_Site_Connector_Cache::purge( $opts ) );
	}

	public static function route_media_sideload( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'url'                => (string) $request->get_param( 'url' ),
			'title'              => (string) $request->get_param( 'title' ),
			'alt_text'           => (string) $request->get_param( 'alt_text' ),
			'caption'            => (string) $request->get_param( 'caption' ),
			'description'        => (string) $request->get_param( 'description' ),
			'post_id'            => (int) $request->get_param( 'post_id' ),
			'set_featured_image' => (bool) $request->get_param( 'set_featured_image' ),
			'seo_social_image'   => (bool) $request->get_param( 'seo_social_image' ),
			'filename_override'  => (string) $request->get_param( 'filename_override' ),
		);
		// Client retries must not download the file twice (FEAT-23).
		$key = (string) $request->get_header( 'idempotency_key' );
		if ( '' === $key && null !== $request->get_param( 'idempotency_key' ) ) {
			$key = (string) $request->get_param( 'idempotency_key' );
		}
		$res = AI_Site_Connector_Idempotency::run(
			'rest:media_sideload',
			$key,
			$args,
			function () use ( $args ) {
				return AI_Site_Connector_Media::sideload( $args );
			}
		);
		if ( is_wp_error( $res ) && in_array( $res->get_error_code(), array( 'asc_invalid_idempotency_key', 'asc_idempotency_key_reused', 'asc_idempotency_in_progress' ), true ) ) {
			// Nothing was attempted: not a failed upload.
			return $res;
		}
		if ( is_wp_error( $res ) ) {
			AI_Site_Connector_Audit_Log::record(
				'media_upload_failed',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'summary' => 'Media sideload failed: ' . $res->get_error_message(),
					'meta'    => array( 'source_host' => (string) wp_parse_url( $args['url'], PHP_URL_HOST ) ),
				)
			);
			return $res;
		}
		$response = rest_ensure_response( $res );
		if ( AI_Site_Connector_Idempotency::last_replayed() ) {
			$response->header( 'Idempotent-Replayed', 'true' );
		}
		return $response;
	}

	public static function route_media_upload_inline( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Media::upload_inline(
			array(
				'data'               => (string) $request->get_param( 'data' ),
				'filename'           => (string) $request->get_param( 'filename' ),
				'title'              => (string) $request->get_param( 'title' ),
				'alt_text'           => (string) $request->get_param( 'alt_text' ),
				'caption'            => (string) $request->get_param( 'caption' ),
				'description'        => (string) $request->get_param( 'description' ),
				'post_id'            => (int) $request->get_param( 'post_id' ),
				'set_featured_image' => (bool) $request->get_param( 'set_featured_image' ),
				'seo_social_image'   => (bool) $request->get_param( 'seo_social_image' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			AI_Site_Connector_Audit_Log::record(
				'media_upload_failed',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'summary' => 'Inline media upload failed: ' . $res->get_error_message(),
					'meta'    => array( 'source' => 'inline' ),
				)
			);
			return $res;
		}
		return rest_ensure_response( $res );
	}

	public static function route_media_metadata( WP_REST_Request $request ) {
		// The tool permission for real writes is enforced inside the service,
		// so dry runs stay available to anyone who can upload files.
		$res = AI_Site_Connector_Media::update_metadata(
			array(
				'items'   => self::media_metadata_items( $request->get_params() ),
				'dry_run' => (bool) $request->get_param( 'dry_run' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/**
	 * The items of a media metadata update: the items list, or one item
	 * built from attachment_id plus top-level fields.
	 *
	 * @param array $params Request parameters.
	 * @return array
	 */
	public static function media_metadata_items( array $params ) {
		if ( ! empty( $params['items'] ) && is_array( $params['items'] ) ) {
			return array_values( $params['items'] );
		}
		if ( empty( $params['attachment_id'] ) ) {
			return array();
		}
		$item = array( 'attachment_id' => (int) $params['attachment_id'] );
		foreach ( AI_Site_Connector_Media::METADATA_FIELDS as $field ) {
			if ( isset( $params[ $field ] ) ) {
				$item[ $field ] = $params[ $field ];
			}
		}
		return array( $item );
	}

	public static function route_export_media_manifest( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'limit'          => (int) $request->get_param( 'limit' ),
			'offset'         => (int) $request->get_param( 'offset' ),
			'after_id'       => (int) $request->get_param( 'after_id' ),
			'include_sha256' => (bool) $request->get_param( 'include_sha256' ),
		);
		$res = AI_Site_Connector_Export::media_manifest( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_export_recent_changes( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'limit'      => (int) $request->get_param( 'limit' ),
			'since'      => (string) $request->get_param( 'since' ),
			'post_types' => (array) $request->get_param( 'post_types' ),
		);
		$res = AI_Site_Connector_Export::recent_changes( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_media_audit( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'limit'       => (int) $request->get_param( 'limit' ),
			'offset'      => (int) $request->get_param( 'offset' ),
			'after_id'    => (int) $request->get_param( 'after_id' ),
			'mime'        => (string) $request->get_param( 'mime' ),
			'only_issues'     => (bool) $request->get_param( 'only_issues' ),
			'issue'           => (string) $request->get_param( 'issue' ),
			'include_context' => (bool) $request->get_param( 'include_context' ),
		);
		foreach ( array( 'max_dimension', 'max_bytes' ) as $k ) {
			if ( null !== $request->get_param( $k ) ) {
				$args[ $k ] = (int) $request->get_param( $k );
			}
		}
		$res = AI_Site_Connector_Media_Audit::audit( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_media_duplicates( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Media_Audit::duplicates(
			array(
				'scan_id'        => (string) $request->get_param( 'scan_id' ),
				'max_scan'       => (int) $request->get_param( 'max_scan' ),
				'after_id'       => (int) $request->get_param( 'after_id' ),
				'max_file_bytes' => (int) $request->get_param( 'max_file_bytes' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_broken_links( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Link_Scanner::scan(
			array(
				'post_type'   => (string) $request->get_param( 'post_type' ),
				'status'      => (string) $request->get_param( 'status' ),
				'limit'       => (int) $request->get_param( 'limit' ),
				'offset'      => (int) $request->get_param( 'offset' ),
				'after_id'    => (int) $request->get_param( 'after_id' ),
				'max_links'   => (int) $request->get_param( 'max_links' ),
				'only_broken' => (bool) $request->get_param( 'only_broken' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_taxonomies( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Taxonomies::list_taxonomies( array( 'post_type' => (string) $request->get_param( 'post_type' ) ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_resolve_url( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_URL_Resolver::resolve( (string) $request->get_param( 'url' ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_terms( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Taxonomies::list_terms(
			array(
				'taxonomy'   => (string) $request->get_param( 'taxonomy' ),
				'search'     => (string) $request->get_param( 'search' ),
				'slug'       => (string) $request->get_param( 'slug' ),
				'include'    => (string) $request->get_param( 'include' ),
				'parent'     => (int) $request->get_param( 'parent' ),
				'hide_empty' => (bool) $request->get_param( 'hide_empty' ),
				'limit'      => (int) $request->get_param( 'limit' ),
				'offset'     => (int) $request->get_param( 'offset' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_content_update( WP_REST_Request $request ) {
		// The tool permission for real writes is enforced inside the service
		// (after validation), so dry runs stay available to editors.
		$res = AI_Site_Connector_Content_Update::update(
			(int) $request->get_param( 'post_id' ),
			(array) $request->get_param( 'changes' ),
			array(
				'dry_run'               => (bool) $request->get_param( 'dry_run' ),
				'expected_modified_gmt' => (string) $request->get_param( 'expected_modified_gmt' ),
				'text_diff'             => (bool) $request->get_param( 'text_diff' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_content_rollback( WP_REST_Request $request ) {
		$res = AI_Site_Connector_Content_Update::rollback(
			(int) $request->get_param( 'post_id' ),
			(string) $request->get_param( 'snapshot_id' ),
			(bool) $request->get_param( 'dry_run' )
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_content_trash( WP_REST_Request $request ) {
		// Tool permissions for real changes are enforced inside the service,
		// so dry runs stay available to editors.
		$res = AI_Site_Connector_Content_Trash::run(
			(int) $request->get_param( 'post_id' ),
			(string) $request->get_param( 'action' ),
			(bool) $request->get_param( 'dry_run' )
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_content_search_replace( WP_REST_Request $request ) {
		$args = array();
		foreach ( array( 'search', 'replace', 'fields', 'post_types', 'statuses', 'plan_token' ) as $key ) {
			$args[ $key ] = (string) $request->get_param( $key );
		}
		foreach ( array( 'limit', 'after_id' ) as $key ) {
			$args[ $key ] = (int) $request->get_param( $key );
		}
		foreach ( array( 'case_sensitive', 'dry_run', 'text_diff' ) as $key ) {
			$args[ $key ] = (bool) $request->get_param( $key );
		}
		$res = AI_Site_Connector_Content_Search_Replace::run( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_content_snapshots( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Content_Update::snapshots( (int) $request->get_param( 'id' ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_export_bundle( WP_REST_Request $request ) {
		// The bundle includes admin diagnostics, so both gates apply.
		foreach ( array( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST, AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS ) as $tool ) {
			$check = AI_Site_Connector_Permissions::require_permission( $tool );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		$res = AI_Site_Connector_Export_Bundle::build(
			array(
				'max_items'   => (int) $request->get_param( 'max_items' ),
				'sections'    => (string) $request->get_param( 'sections' ),
				'time_budget' => null === $request->get_param( 'time_budget' ) ? AI_Site_Connector_Export_Bundle::REST_TIME_BUDGET : (int) $request->get_param( 'time_budget' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res['manifest_index'] = AI_Site_Connector_Export_Bundle::index_document( $res );
		return rest_ensure_response( $res );
	}

	public static function route_export_content_inventory( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Content_Inventory::query(
			array(
				'post_type'       => (string) $request->get_param( 'post_type' ),
				'status'          => (string) $request->get_param( 'status' ),
				'modified_after'  => (string) $request->get_param( 'modified_after' ),
				'modified_before' => (string) $request->get_param( 'modified_before' ),
				'limit'           => (int) $request->get_param( 'limit' ),
				'offset'          => (int) $request->get_param( 'offset' ),
				'after_id'        => (int) $request->get_param( 'after_id' ),
				'include_terms'   => (bool) $request->get_param( 'include_terms' ),
				'include_seo'     => (bool) $request->get_param( 'include_seo' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'csv' === $request->get_param( 'format' ) ) {
			// JSON envelope keeps pagination metadata alongside the CSV text.
			$res['format'] = 'csv';
			$res['csv']    = AI_Site_Connector_Content_Inventory::to_csv( $res['items'], $res['seo_plugin'] );
			unset( $res['items'] );
		}
		return rest_ensure_response( $res );
	}

	public static function route_export_page_content( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$id  = (int) $request->get_param( 'id' );
		$res = AI_Site_Connector_Export::page_content( $id );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( $res );
	}

	public static function route_export_site_manifest( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return rest_ensure_response( AI_Site_Connector_Export::site_manifest() );
	}

	// === Diagnostics tool surface (queue batch) ==============================

	public static function route_self_test( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$result = AI_Site_Connector_Diagnostics::self_test();
		AI_Site_Connector_Audit_Log::record(
			'mcp_self_test',
			array(
				'tool'    => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'status'  => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'summary' => sprintf(
					'MCP self-test: %d pass / %d warn / %d fail.',
					isset( $result['summary']['pass'] ) ? (int) $result['summary']['pass'] : 0,
					isset( $result['summary']['warn'] ) ? (int) $result['summary']['warn'] : 0,
					isset( $result['summary']['fail'] ) ? (int) $result['summary']['fail'] : 0
				),
			)
		);
		return rest_ensure_response( $result );
	}

	public static function route_rest_routes( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return rest_ensure_response( AI_Site_Connector_Diagnostics::rest_routes( array( 'namespace' => (string) $request->get_param( 'namespace' ) ) ) );
	}

	public static function route_page_builder( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Diagnostics::page_builder( array( 'post_ids' => (array) $request->get_param( 'post_ids' ) ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_audit_log( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array();
		foreach ( array( 'tool', 'action', 'status', 'actor', 'since', 'until', 'search', 'limit', 'offset' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$args[ $key ] = $value;
			}
		}
		$res = AI_Site_Connector_Audit_Log::tool_query( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_redirects( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'limit'  => (int) $request->get_param( 'limit' ),
			'offset' => (int) $request->get_param( 'offset' ),
		);
		if ( null !== $request->get_param( 'after_id' ) ) {
			$args['after_id'] = (int) $request->get_param( 'after_id' );
		}
		$result = AI_Site_Connector_Diagnostics::redirects( $args );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public static function route_redirect_create( WP_REST_Request $request ) {
		// The manage_redirects permission is enforced inside the service for
		// real writes, so dry runs stay available to administrators.
		$res = AI_Site_Connector_Redirects::create(
			array(
				'source'      => (string) $request->get_param( 'source' ),
				'target'      => (string) $request->get_param( 'target' ),
				'status_code' => (int) $request->get_param( 'status_code' ),
				'plugin'      => (string) $request->get_param( 'plugin' ),
				'dry_run'     => (bool) $request->get_param( 'dry_run' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_redirect_delete( WP_REST_Request $request ) {
		$res = AI_Site_Connector_Redirects::delete(
			array(
				'id'      => (int) $request->get_param( 'id' ),
				'plugin'  => (string) $request->get_param( 'plugin' ),
				'dry_run' => (bool) $request->get_param( 'dry_run' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function auth_admin() {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	public static function auth_logged_in() {
		return is_user_logged_in();
	}

	public static function auth_edit_posts() {
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	public static function auth_edit_pages() {
		return is_user_logged_in() && current_user_can( 'edit_pages' );
	}

	public static function route_health( WP_REST_Request $request ) {
		$user    = wp_get_current_user();
		$is_auth = $user && $user->ID > 0;

		// Minimal payload for unauthenticated callers — does NOT leak WP/PHP versions,
		// theme, plugin counts, multisite status, or current user details.
		$payload = array(
			'plugin'         => 'ai-site-connector',
			'plugin_version' => AI_SITE_CONNECTOR_VERSION,
			'site_url'       => home_url(),
			'rest_url'       => rest_url(),
			'https'          => AI_Site_Connector_Plugin::is_https(),
			'authenticated'  => (bool) $is_auth,
			'enabled'        => ! AI_Site_Connector_Permissions::is_disabled(),
			'timestamp'      => gmdate( 'c' ),
		);

		if ( $is_auth ) {
			$active_thm  = wp_get_theme();
			$plugins_act = get_option( 'active_plugins', array() );

			$payload['wp_version']          = get_bloginfo( 'version' );
			$payload['php_version']         = PHP_VERSION;
			$payload['is_multisite']        = is_multisite();
			$payload['app_passwords']       = AI_Site_Connector_Plugin::app_passwords_available();
			$payload['active_theme']        = $active_thm ? $active_thm->get( 'Name' ) : '';
			$payload['active_plugin_count'] = is_array( $plugins_act ) ? count( $plugins_act ) : 0;
			$payload['user']                = array(
				'id'    => (int) $user->ID,
				'login' => $user->user_login,
				'roles' => array_values( (array) $user->roles ),
			);

			AI_Site_Connector_Audit_Log::record(
				'health_accessed_authenticated',
				array(
					'message' => sprintf( 'Health endpoint accessed by authenticated user %s (id=%d).', $user->user_login, $user->ID ),
				)
			);
		}

		return rest_ensure_response( $payload );
	}

	/**
	 * Return ONLY the calling user's roles + a curated capability map.
	 *
	 * Lets an AI agent (or any authenticated client) introspect what it can
	 * actually do on this site without making 5 speculative requests and
	 * observing 403s. The endpoint never reveals another user's permissions
	 * — current_user_can() is keyed to the authenticated user, period.
	 *
	 * The capability list is curated rather than comprehensive: it covers
	 * the WP core caps that matter for content/site automation. Sites that
	 * need additional caps reported can extend via:
	 *
	 *   add_filter( 'ai_site_connector_introspection_caps', function ( $caps ) {
	 *       $caps[] = 'gf_full_access'; // e.g. a plugin's custom cap
	 *       return $caps;
	 *   } );
	 */
	public static function route_me_capabilities( WP_REST_Request $request ) {
		$user = wp_get_current_user();

		$caps = array(
			// Reading.
			'read',
			// Posts and pages — own.
			'edit_posts',
			'edit_pages',
			'edit_published_posts',
			'edit_published_pages',
			'publish_posts',
			'publish_pages',
			// Posts and pages — others.
			'edit_others_posts',
			'edit_others_pages',
			// Deletes.
			'delete_posts',
			'delete_pages',
			'delete_published_posts',
			'delete_published_pages',
			'delete_others_posts',
			'delete_others_pages',
			// Media.
			'upload_files',
			// Comments.
			'moderate_comments',
			// Users.
			'list_users',
			'edit_users',
			'create_users',
			'delete_users',
			// Site administration — explicitly listed so AIs can confirm
			// they do NOT have these (the common case).
			'manage_options',
			'manage_categories',
			'install_plugins',
			'activate_plugins',
			'edit_plugins',
			'install_themes',
			'switch_themes',
			'edit_themes',
			'edit_files',
			'export',
			'import',
			'unfiltered_html',
		);

		/**
		 * Filter the capability list reported by /me/capabilities.
		 *
		 * Only adds keys to the introspection response — does not grant or
		 * revoke any capability. Pure introspection extension.
		 *
		 * @param string[] $caps Capability slugs.
		 */
		$caps = (array) apply_filters( 'ai_site_connector_introspection_caps', $caps );
		$caps = array_values( array_unique( array_filter( array_map( 'strval', $caps ) ) ) );

		$capabilities = array();
		foreach ( $caps as $cap ) {
			$capabilities[ $cap ] = (bool) user_can( $user, $cap );
		}

		// Which tool permissions this user may use right now, so an agent
		// can plan before calling (API-21). Same check as every route gate.
		$tools = array();
		foreach ( array_keys( AI_Site_Connector_Permissions::catalog() ) as $tool ) {
			$tools[ $tool ] = AI_Site_Connector_Permissions::can( $tool );
		}

		return rest_ensure_response(
			array(
				'user_id'              => (int) $user->ID,
				'login'                => $user->user_login,
				'roles'                => array_values( (array) $user->roles ),
				'capabilities'         => $capabilities,
				'operator_role_active' => in_array( AI_SITE_CONNECTOR_OPERATOR_ROLE, (array) $user->roles, true ),
				'connector_enabled'    => ! AI_Site_Connector_Permissions::is_disabled(),
				'read_only_mode'       => AI_Site_Connector_Permissions::is_read_only(),
				'tool_permissions'     => $tools,
			)
		);
	}

	public static function route_site_info( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$theme = wp_get_theme();
		$info  = array(
			'site_name'    => get_bloginfo( 'name' ),
			'site_url'     => home_url(),
			'language'     => get_bloginfo( 'language' ),
			'wp_version'   => get_bloginfo( 'version' ),
			'php_version'  => PHP_VERSION,
			'active_theme' => array(
				'name'    => $theme ? $theme->get( 'Name' ) : '',
				'version' => $theme ? $theme->get( 'Version' ) : '',
				'parent'  => $theme && $theme->parent() ? $theme->parent()->get( 'Name' ) : '',
			),
			'is_multisite' => is_multisite(),
		);
		// The administrator's contact address is for administrators only:
		// any edit_posts credential (e.g. a Contributor) can call this route.
		if ( current_user_can( 'manage_options' ) ) {
			$info['admin_email'] = get_bloginfo( 'admin_email' );
		}
		return rest_ensure_response( $info );
	}

	public static function route_plugins( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = array_flip( (array) get_option( 'active_plugins', array() ) );

		$out = array();
		foreach ( $all as $file => $data ) {
			$out[] = array(
				'file'        => $file,
				'name'        => isset( $data['Name'] ) ? $data['Name'] : '',
				'version'     => isset( $data['Version'] ) ? $data['Version'] : '',
				'author'      => isset( $data['Author'] ) ? wp_strip_all_tags( $data['Author'] ) : '',
				'description' => isset( $data['Description'] ) ? wp_strip_all_tags( $data['Description'] ) : '',
				'active'      => isset( $active[ $file ] ),
			);
		}
		return rest_ensure_response( $out );
	}

	public static function route_themes( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$themes = wp_get_themes();
		$active = wp_get_theme();
		$out    = array();
		foreach ( $themes as $stylesheet => $theme ) {
			$out[] = array(
				'stylesheet' => $stylesheet,
				'name'       => $theme->get( 'Name' ),
				'version'    => $theme->get( 'Version' ),
				'parent'     => $theme->parent() ? $theme->parent()->get_stylesheet() : '',
				'active'     => $active && $active->get_stylesheet() === $stylesheet,
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Arguments of the legacy GET /posts and /pages lists (API-32).
	 *
	 * @param string $post_type Default post type.
	 * @param int    $per_page  Default page size (the old fixed limit).
	 * @return array
	 */
	private static function legacy_list_args( $post_type, $per_page ) {
		return array(
			'page'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'  => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => self::LEGACY_LIST_MAX,
				'default' => $per_page,
			),
			'post_type' => array(
				'type'        => 'string',
				'default'     => $post_type,
				'description' => 'Post type to list; must be one you can edit. Totals are in the X-WP-Total and X-WP-TotalPages headers.',
			),
		);
	}

	public static function route_pages( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// Published only, by title: what get_pages() returned before API-32.
		return self::legacy_list(
			$request,
			'page',
			array( 'publish' ),
			array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			static function ( WP_Post $p ) {
				return array(
					'id'     => (int) $p->ID,
					'title'  => $p->post_title,
					'slug'   => $p->post_name,
					'status' => $p->post_status,
					'parent' => (int) $p->post_parent,
					'link'   => get_permalink( $p->ID ),
				);
			}
		);
	}

	public static function route_posts( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return self::legacy_list(
			$request,
			'post',
			array( 'publish', 'draft', 'pending', 'private' ),
			// ID breaks ties between posts saved in the same second, so pages never overlap.
			array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			static function ( WP_Post $p ) {
				return array(
					'id'     => (int) $p->ID,
					'title'  => $p->post_title,
					'slug'   => $p->post_name,
					'status' => $p->post_status,
					'date'   => $p->post_date_gmt,
					'link'   => get_permalink( $p->ID ),
				);
			}
		);
	}

	/**
	 * One page of a post type for GET /posts and /pages, with X-WP-Total
	 * and X-WP-TotalPages headers (API-32). The body stays a bare array.
	 *
	 * Unpublished posts are listed only to users who may edit them, so a
	 * Contributor cannot enumerate other authors' drafts and private posts
	 * (same rule as the export routes). That rule is applied in the query,
	 * not after it, so the totals match what the caller can page through.
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param string          $default_pt Default post type.
	 * @param string[]        $statuses   Statuses to list.
	 * @param array           $orderby    WP_Query orderby.
	 * @param callable        $row        Maps a WP_Post to an item.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function legacy_list( WP_REST_Request $request, $default_pt, array $statuses, array $orderby, $row ) {
		$pt  = sanitize_key( (string) ( null !== $request->get_param( 'post_type' ) ? $request->get_param( 'post_type' ) : $default_pt ) );
		$obj = get_post_type_object( $pt );
		if ( ! $obj || 'attachment' === $pt || ( empty( $obj->public ) && empty( $obj->show_ui ) ) ) {
			return new WP_Error( 'rest_invalid_param', sprintf( 'Unsupported post_type "%s": use a public or admin-visible post type such as post or page.', $pt ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( $obj->cap->edit_posts ) ) {
			return new WP_Error( 'rest_forbidden', sprintf( 'You cannot list %s.', $pt ), array( 'status' => 403 ) );
		}
		$per_page = max( 1, min( self::LEGACY_LIST_MAX, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		$unpublished = array_values( array_diff( $statuses, array( 'publish' ) ) );
		$where       = null;
		if ( $unpublished && ! current_user_can( $obj->cap->edit_others_posts ) ) {
			global $wpdb;
			$user  = get_current_user_id();
			$where = static function ( $sql ) use ( $wpdb, $user ) {
				return $sql . $wpdb->prepare( " AND ( {$wpdb->posts}.post_status = 'publish' OR {$wpdb->posts}.post_author = %d )", $user );
			};
			add_filter( 'posts_where', $where );
		}
		try {
			$query = new WP_Query(
				array(
					'post_type'           => $pt,
					'post_status'         => $statuses,
					'posts_per_page'      => $per_page,
					'paged'               => $page,
					'orderby'             => $orderby,
					'ignore_sticky_posts' => true,
					'suppress_filters'    => false,
				)
			);
		} finally {
			if ( $where ) {
				remove_filter( 'posts_where', $where );
			}
		}

		$out = array();
		foreach ( $query->posts as $p ) {
			// Belt and braces: map_meta_cap filters may deny more than the query does.
			if ( 'publish' !== $p->post_status && ! current_user_can( 'edit_post', $p->ID ) ) {
				continue;
			}
			$out[] = $row( $p );
		}
		$total    = (int) $query->found_posts;
		$response = rest_ensure_response( $out );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $total > 0 ? (int) ceil( $total / $per_page ) : 0 ) );
		return $response;
	}
}
