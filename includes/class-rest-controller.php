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

// Route groups (QAL-10). The plugin bootstrap requires them too;
// require_once keeps callers that load only this file working.
require_once __DIR__ . '/rest/class-rest-cache.php';
require_once __DIR__ . '/rest/class-rest-connection.php';
require_once __DIR__ . '/rest/class-rest-media.php';
require_once __DIR__ . '/rest/class-rest-export.php';
require_once __DIR__ . '/rest/class-rest-content.php';
require_once __DIR__ . '/rest/class-rest-diagnostics.php';
require_once __DIR__ . '/rest/class-rest-read.php';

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
		AI_Site_Connector_Request_Id::register_hooks();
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
		// No minting or revoking Application Passwords (R14SEC-01), and no
		// setting a login password, email or roles through /wp/v2/users
		// (R15SEC-01), with an AI or restricted credential.
		$check = AI_Site_Connector_Permissions::require_no_app_password_management(
			(string) $request->get_route(),
			(string) $request->get_method(),
			(array) $request->get_params()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// No author_email filter on core's comment list for AI clients:
		// it would confirm commenter emails they never see (R27SEC-01).
		$check = AI_Site_Connector_Permissions::require_no_comment_pii_query(
			(string) $request->get_route(),
			(string) $request->get_method(),
			(array) $request->get_params()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// No deactivating, updating or deleting this plugin through core's
		// /wp/v2/plugins route for AI clients: that would switch off every
		// control above with it (R34SEC-01).
		$check = AI_Site_Connector_Permissions::require_no_connector_plugin_change(
			(string) $request->get_route(),
			(string) $request->get_method(),
			(array) $request->get_params()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// No repointing the site address or admin email (or any setting
		// outside the allowlist) through core's /wp/v2/settings route for
		// AI clients and restricted credentials (R44SEC-01).
		$check = AI_Site_Connector_Permissions::require_no_site_settings_change(
			(string) $request->get_route(),
			(string) $request->get_method(),
			(array) $request->get_params()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		// No WooCommerce webhooks: their deliveries outlive the credential
		// (R63SEC-01).
		$check = AI_Site_Connector_Permissions::require_no_woocommerce_webhook_change(
			(string) $request->get_route(),
			(string) $request->get_method(),
			(array) $request->get_params()
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return $result;
	}

	/**
	 * Stamp LAST_REQUEST_OPTION after a successful plugin-namespace request.
	 * Failures (WP_Error, HTTP >= 400) never count, and neither do MCP
	 * JSON-RPC errors or tool results with isError, which travel as HTTP 200
	 * (a batch counts when at least one of its messages succeeded).
	 * The stamp is rewritten at most once per LAST_REQUEST_THROTTLE seconds.
	 * Only requests that signed in with an Application Password or an OAuth
	 * Bearer token count (R20UX-01): the admin's own API Explorer Try it, cookie-auth REST calls
	 * from wp-admin and WP-CLI --user runs are not an AI tool connecting.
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
		if ( ! self::authenticated_with_app_password() && ! self::authenticated_with_bearer( $request ) ) {
			return $response;
		}
		$route = (string) $request->get_route();
		// Core matches routes case-insensitively (R19API-04).
		if ( 0 !== stripos( $route, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/' ) ) {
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
		if ( 0 === strcasecmp( '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp', $route )
			&& ! self::mcp_reply_succeeded( $data ) ) {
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
	 * Whether an MCP reply body holds a success: a JSON-RPC response with
	 * neither error nor a tool result flagged isError or, for a batch (a
	 * list of responses), at least one such response (R57API-04).
	 *
	 * @param mixed $data Reply body; null for an accepted notification.
	 * @return bool
	 */
	private static function mcp_reply_succeeded( $data ) {
		if ( ! is_array( $data ) ) {
			return false;
		}
		// A single response has string keys only, so index 0 means a batch.
		$replies = isset( $data[0] ) ? $data : array( $data );
		foreach ( $replies as $reply ) {
			if ( ! is_array( $reply ) || isset( $reply['error'] ) ) {
				continue;
			}
			// ping answers with result {} (a stdClass): only index arrays.
			if ( isset( $reply['result'] ) && is_array( $reply['result'] ) && ! empty( $reply['result']['isError'] ) ) {
				continue;
			}
			return true;
		}
		return false;
	}

	/**
	 * Whether a signed-in request carried an OAuth Bearer token, as an AI
	 * client does on sites that advertise oauth2_bearer: an OAuth server
	 * plugin signs it in through determine_current_user, with no
	 * Application Password. Browsers on wp-admin send no Bearer header.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function authenticated_with_bearer( $request ) {
		$header = $request->get_header( 'authorization' );
		return is_string( $header ) && 1 === preg_match( '/^\s*Bearer\s+\S/i', $header );
	}

	/**
	 * Whether the current request signed in with an Application Password,
	 * as an AI client does. Cookie, admin-ajax and WP-CLI calls do not.
	 *
	 * @return bool
	 */
	private static function authenticated_with_app_password() {
		if ( null !== AI_Site_Connector_App_Password_Resolver::current_uuid() ) {
			return true;
		}
		if ( function_exists( 'rest_get_authenticated_app_password' ) && null !== rest_get_authenticated_app_password() ) {
			return true;
		}
		// WordPress 5.6 has no getter; core records a successful
		// Application Password sign-in as the WP_User in this global.
		return isset( $GLOBALS['wp_rest_application_password_status'] ) && $GLOBALS['wp_rest_application_password_status'] instanceof WP_User;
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
	 *  - dry_permissions: tool permissions a dry run checks because it
	 *    echoes current values (R22SEC-04, R23QA-01): read_content.
	 *  - dry_run_always: every call runs a dry run (batch validation), or
	 *    a real run needs a plan_token only a dry run mints, so
	 *    dry_permissions are needed for real runs too.
	 *  - expensive: true when the route hashes media, crawls links, scans
	 *    or rewrites many posts or builds bundles; it then also counts
	 *    against the rate limiter's expensive bucket (R5SEC-04).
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
				'description'      => 'Plugin health check: plugin version, HTTPS, REST and Application Password status; the calling user when authenticated, and WordPress/PHP versions, theme, plugin count and multisite flag only for callers with edit_posts.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => self::no_arguments_schema(),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_health',
					'title'       => 'Plugin health check',
					'description' => 'Plugin health check: plugin version, site and REST URLs, HTTPS, whether the connector is enabled and the call was authenticated. Any authenticated caller also gets Application Passwords availability and their own user id, login and roles; WordPress and PHP versions, multisite flag, active theme and active plugin count are added only for callers with edit_posts. No arguments. Read-only.',
				),
				'cli'              => 'health',
			),
			array(
				'name'             => 'whoami',
				'permission'       => '',
				'method'           => 'GET',
				'route'            => '/me/capabilities',
				'description'      => 'The calling user only: id, login, roles, a curated WordPress capability map, whether the connector is enabled, whether read-only mode is on, which tool permissions this user may use right now, whether this Application Password is limited to route scopes, and per tool the same allowed/reason/dry_run_only verdict as GET /tools. Call it first to avoid trial-and-error 403s.',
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
						'route_scoped'      => array( 'type' => 'boolean' ),
						'tools'             => array( 'type' => 'object' ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_whoami',
					'title'       => 'Who am I',
					'description' => 'Your own identity and access on this site: user id, login, roles, a WordPress capability map (edit_posts, publish_posts, upload_files, manage_options, ...), connector_enabled, read_only_mode, and tool_permissions (read_content, write_content, upload_media, update_seo, purge_cache, export_manifest, view_diagnostics: true when you may use them now), route_scoped (this Application Password is limited to some routes) and tools (per catalog tool: allowed, reason such as scope_off or wp_cap, dry_run_only; the same verdict tools/list shows). Call this first to plan around what you cannot do. Read-only.',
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
					'description' => 'Site name, URL, language, WordPress and PHP versions, active theme (name, version, parent) and multisite flag; admin_email for administrators only. No arguments. Read-only.',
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
					'description' => 'Installed plugins: file, name, version, author, description and active flag. No arguments. Read-only; admin only.',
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
					'description' => 'Installed themes: stylesheet, name, version, parent stylesheet and active flag. No arguments. Read-only; admin only.',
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
				'description'      => 'Purge supported cache layers and return a structured report. Layers (each on by default): object, WP Rocket, LiteSpeed, W3TC, Elementor, Cloudflare, SiteGround, WP Super Cache, Breeze, Nginx Helper, Kinsta, WP Engine; object_global (a full flush of a shared persistent object cache) is off by default. One purge per 30 seconds per site; sooner calls get 429 with Retry-After.',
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
					// R35API-01: calls third-party purge APIs (Cloudflare, Kinsta and others) when configured.
					'open_world'  => true,
					'description' => 'Purge cache layers after edits so changes show up. Layer flags, each default true (pass false to skip one): object (this site\'s object cache scope; a shared persistent cache keeps its entries), rocket (WP Rocket), litespeed, w3tc (W3 Total Cache), elementor (Elementor CSS), cloudflare (when configured), siteground, super_cache (WP Super Cache), breeze, nginx_helper, kinsta, wp_engine. object_global (default false): set true with object=true to flush the whole persistent object cache, affecting every site that shares it. Returns purged, skipped and warnings. One purge per 30 seconds per site; sooner calls get a 429 error with retry_after. Never changes content. Requires the purge_cache permission (off by default); admin only; blocked in read-only mode.',
				),
			),
			array(
				'name'             => 'upload_media',
				'cli'              => 'media-sideload',
				'permission'       => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
				'method'           => 'POST',
				'route'            => '/media/sideload',
				'expensive'        => true,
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
					// R15API-03: set_featured_image / seo_social_image replace the post's existing images.
					'destructive' => true,
					// R35API-01: downloads from any public host the caller names.
					'open_world'  => true,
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
						'idempotency_key'    => array(
							'type'      => 'string',
							'maxLength' => AI_Site_Connector_Idempotency::MAX_KEY_LENGTH,
						),
					),
				),
				'output_schema'    => array( 'type' => 'object' ),
				'mcp'              => array(
					'name'        => 'wp_upload_media_inline',
					'title'       => 'Upload media from base64',
					// R15API-03: set_featured_image / seo_social_image replace the post's existing images.
					'destructive' => true,
					'description' => 'Upload an image or file you have as bytes but no public URL (e.g. one you generated): send it base64-encoded. Required: data (base64; a data: URI prefix is fine), filename (with extension, e.g. hero.png; the type must match the bytes). Optional: title, alt_text, caption, description, post_id (attach to this post), set_featured_image, seo_social_image, idempotency_key (e.g. a UUID: a retry with the same key and arguments within a day returns the first result instead of uploading a duplicate). Size limit: the site upload limit. Returns the attachment id and URL. Prefer wp_upload_media when the file has a public URL. Requires the upload_media permission (off by default) and upload_files; blocked in read-only mode.',
				),
			),
			array(
				'name'             => 'update_media_metadata',
				'title'            => 'Update media alt text and metadata',
				'permission'       => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
				'dry_permissions'  => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
				'method'           => 'POST',
				'route'            => '/media/metadata',
				'description'      => 'Update alt text, title, caption and/or description of existing attachments (up to 100 per call). DRY-RUN BY DEFAULT: returns the before/after diff per attachment; dry runs need the read_content permission. Real writes need dry_run=false plus the upload_media permission; each attachment needs edit access. Invalid items are reported and skipped. Never touches files.',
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
					// R15API-03: overwrites existing alt text, title, caption or description.
					'destructive' => true,
					'description' => 'Write alt text, title, caption or description on existing media. Either items: [{attachment_id, alt_text?, title?, caption?, description?}] (up to 100, e.g. every missing_alt item from wp_media_audit with include_context=true) or a single attachment_id plus fields. DRY-RUN BY DEFAULT — returns the before/after diff per attachment (dry runs need the read_content permission); repeat with dry_run=false to write (requires the upload_media permission and edit access to each attachment). Invalid items are reported and skipped. An empty alt_text removes the alt text. Never touches files.',
				),
				'cli'              => 'update-media',
			),
			array(
				'name'             => 'export_media_manifest',
				'cli'              => 'media-manifest',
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
				'description'      => 'Return posts/pages modified since the given UTC datetime, with content hash for diffing. Newest first (modified, then ID); returns has_more and next_cursor, pass cursor=next_cursor for the next page.',
				'risk_level'       => 'read',
				'read_only'        => true,
				'supports_dry_run' => false,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => self::paging_args( 50, 500, false, false ) + array(
						'since'      => array( 'type' => 'string' ),
						'cursor'     => self::recent_cursor_arg(),
						'post_types' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'count'             => array( 'type' => 'integer' ),
						'omitted_forbidden' => array( 'type' => 'integer' ),
						'has_more'          => array( 'type' => 'boolean' ),
						'next_cursor'       => array( 'type' => array( 'string', 'null' ) ),
						'items'             => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
					),
				),
				'mcp'              => array(
					'name'        => 'wp_recent_changes',
					'title'       => 'Recently changed content',
					'description' => 'Posts and pages modified since a UTC date/time, newest first, with a content hash for diffing. Optional: since (UTC, e.g. 2026-01-31T00:00:00Z; omit for the most recent changes overall), limit (1-500, default 50), post_types (array, default [post, page]), cursor (the previous page\'s next_cursor). When has_more is true, call again with the same since and post_types and cursor=next_cursor until has_more is false. Only content you can edit is listed. Read-only.',
				),
			),
			array(
				'name'             => 'export_page_content',
				'cli'              => 'export-page',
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
				'cli'              => 'site-manifest',
				'title'            => 'Site manifest overview',
				'permission'       => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'method'           => 'GET',
				'route'            => '/export/site-manifest',
				'expensive'        => true,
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
				'expensive'        => true,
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
				'expensive'        => true,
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
				'expensive'        => true,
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
				'expensive'        => true,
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
				'expensive'         => true,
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
				'dry_permissions'  => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
				'method'           => 'POST',
				'route'            => '/content/update',
				'description'      => 'Safely update title, excerpt, content, slug, status (draft/pending/publish/private/future), publishing date (date_gmt; status future + date_gmt schedules), featured image, taxonomy terms, SEO fields and registered post meta (show_in_rest, single, scalar) of one post. DRY-RUN BY DEFAULT: returns the before/after diff without writing, plus a redirect_suggestion when a published slug changes; dry runs need the read_content permission. Real writes need dry_run=false plus the write_content permission (and update_seo for SEO fields), validate capabilities, transitions, schedules, slug conflicts, taxonomies, meta keys and attachments, take a rollback snapshot first, and restore every written field if any step fails. Never trashes or deletes.',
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
					'description' => 'Safely update one post by post_id (required): title, excerpt, content, slug, status (draft/pending/publish/private/future), date_gmt (UTC, e.g. 2030-01-31 09:00:00; to schedule send status=future with date_gmt at least 2 minutes ahead; publishing a scheduled post without date_gmt publishes it now), featured_image (attachment id, 0 removes), terms ({taxonomy: [id|slug]}, existing terms only), seo ({title, description, canonical, og_*, twitter_*, focus_keyword}), meta ({key: value|null}; only keys registered with show_in_rest, single and scalar; null deletes). DRY-RUN BY DEFAULT — returns the before/after diff (dry runs need the read_content permission), and a redirect_suggestion (301 source/target, ready for wp_create_redirect) when a published post\'s slug changes. Set dry_run=false to write (requires the write_content permission; SEO also update_seo); a rollback snapshot_id is returned, plus edit_link and (while unpublished) preview_link for human review. Optional expected_modified_gmt for concurrency; text_diff=true (dry runs) adds a bounded unified diff of the content for human review. Never trashes or deletes (use wp_trash_content).',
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
					'description'  => 'List one post\'s rollback snapshots (required: post_id), newest first: snapshot_id, created_gmt, user_id, state (applied, rolled_back, ...) and the fields each update touched. Values are never returned. To undo an update: pick a snapshot_id, call wp_rollback_content (dry run by default) to review, then repeat with dry_run=false. Read-only.',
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
				'dry_permissions'  => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
				'method'           => 'POST',
				'route'            => '/content/rollback',
				'description'      => 'Roll a post back to a snapshot taken by update_content. Dry-run by default; dry runs need the read_content permission, real runs need write_content. Refuses (reason=conflict) if any field it would restore was changed after the update, so later edits are never overwritten; only the fields the update touched are restored.',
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
					'description' => 'Roll back an update made with wp_update_content. Required: post_id and the snapshot_id it returned. Dry-run by default (dry_run=true); set dry_run=false to apply. Only the fields that update touched are restored; refuses with reason=conflict if any of them changed since, so later edits are never overwritten.',
				),
				'cli'              => 'rollback-content',
			),
			array(
				'name'              => 'trash_content',
				'permission'        => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
				'extra_permissions' => array( AI_Site_Connector_Permissions::TOOL_DESTRUCTIVE_OPERATION ),
				'dry_permissions'   => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
				'method'            => 'POST',
				'route'             => '/content/trash',
				'description'       => 'Move one post to the trash, or restore it from the trash with its previous status. DRY-RUN BY DEFAULT; dry runs need the read_content permission. Trashing needs dry_run=false plus the write_content and destructive_operations permissions (restoring needs write_content). Never deletes permanently: refused when the site has the trash disabled, and for the front page, posts page and privacy policy page.',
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
					'description' => 'Move one post or page (required: post_id) to the trash (action=trash, default) or bring it back (action=restore, with the status it had before). DRY-RUN BY DEFAULT: returns what would happen plus warnings (published URL goes 404, child pages); dry runs need the read_content permission. Set dry_run=false to apply; trashing needs the write_content and destructive_operations permissions, restoring needs write_content. Never deletes permanently; refused for the front page, posts page and privacy policy page, and when the site has the trash disabled.',
				),
				'cli'               => 'trash-content',
			),
			array(
				'name'             => 'search_replace_content',
				'permission'       => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
				'dry_permissions'  => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
				// Review r2 D2: a real run needs a plan_token only a dry run
				// mints, so read_content is needed for every use.
				'dry_run_always'   => true,
				'method'           => 'POST',
				'route'            => '/content/search-replace',
				'expensive'        => true,
				'description'      => 'Find and replace text in post titles, excerpts and content across the site. DRY-RUN BY DEFAULT and mandatory: the dry run (needs the read_content permission) returns per-post diffs and a plan_token; a real run (dry_run=false) needs that plan_token and the write_content permission, and is refused if any matching post changed since. Each post is changed through update_content, so it gets its own rollback snapshot. Only posts the caller can edit are searched or reported. At most 50 posts per call (page with after_id). Never touches post meta, options or serialized data.',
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
					'description' => 'Find and replace text across post titles, excerpts and content (e.g. a domain move or brand rename). Required: search (3-1000 chars), replace (may be empty). Optional: fields (comma-separated: title,excerpt,content; default all), post_types and statuses (comma-separated; default all editable), case_sensitive (default true), limit (1-50 posts, default 20), after_id (next page: pass next_after_id), text_diff (dry runs: unified diff per post). ALWAYS DRY RUN FIRST (the default): review each post\'s diff, then repeat with the same arguments plus dry_run=false and the returned plan_token; it is refused if anything changed since. Dry runs need the read_content permission; applying needs write_content. Each changed post returns a snapshot_id for wp_rollback_content. Never touches post meta, options or serialized data.',
				),
				'cli'              => 'search-replace',
			),
			array(
				'name'             => 'mcp_self_test',
				'permission'       => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'method'           => 'GET',
				'route'            => '/diagnostics/self-test',
				'expensive'        => true,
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
				'description'      => 'Read the plugin audit log, newest first: who (or which AI credential) did what, when, with which tool. Filters: tool, action, status, actor (user id, login or email), since / until (UTC date, ISO 8601, or 30m / 24h / 7d), search; limit 1-200 (default 50), offset (or per_page / page). Rows never include IPs or user agents. Read-only.',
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
					) + AI_Site_Connector_Paging::alias_args( AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT ),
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
					'description' => 'Read the plugin audit log (newest first) to answer "what did the AI change yesterday?". Optional: tool, action, status, actor (user id/login/email), since/until (UTC date, ISO 8601, or 30m/24h/7d), search, limit (1-200, default 50), offset (or per_page / page). No IPs or user agents. Read-only; admin only.',
				),
				'cli'              => 'audit-log',
			),
		);
		// Batch and block edits, ACF/WooCommerce reads, multisite (FEAT-25/28/27, API-26).
		$catalog = array_merge( $catalog, AI_Site_Connector_Extension_Tools::catalog() );
		// R16API-01: MCP tools/call refuses arguments a schema does not
		// declare. Say so in the catalog itself, so GET /tools, MCP
		// tools/list, the abilities and the parity checks all advertise the
		// same schema.
		foreach ( $catalog as &$entry ) {
			$entry['input_schema'] = self::closed_input_schema( $entry['input_schema'] );
			if ( isset( $entry['mcp']['input_schema'] ) ) {
				$entry['mcp']['input_schema'] = self::closed_input_schema( $entry['mcp']['input_schema'] );
			}
		}
		unset( $entry );
		return $catalog;
	}

	/**
	 * A tool input schema with additionalProperties: false added when it
	 * declares properties and says nothing about others (R16API-01). A
	 * schema that sets additionalProperties itself is left alone.
	 *
	 * @param mixed $schema Input schema.
	 * @return mixed
	 */
	public static function closed_input_schema( $schema ) {
		if ( ! is_array( $schema ) || ! isset( $schema['properties'] ) || array_key_exists( 'additionalProperties', $schema ) ) {
			return $schema;
		}
		// An empty stdClass (API-13) is not empty() in PHP; count its fields.
		$properties = is_object( $schema['properties'] ) ? get_object_vars( $schema['properties'] ) : $schema['properties'];
		if ( ! empty( $properties ) ) {
			$schema['additionalProperties'] = false;
		}
		return $schema;
	}

	/**
	 * Paging contract shared by REST registration and MCP tool input schemas:
	 * limit + offset (and after_id where the service supports keyset
	 * paging), plus the per_page / page aliases every listing tool accepts
	 * (R5API-17; AI_Site_Connector_Paging maps them before the callback).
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
		return $args + AI_Site_Connector_Paging::alias_args( $maximum, $offset );
	}

	/**
	 * The recent-changes keyset cursor argument (R21API-01).
	 *
	 * @return array
	 */
	public static function recent_cursor_arg() {
		return array(
			'type'        => 'string',
			'default'     => '',
			'description' => 'Resume after the previous page: pass its next_cursor unchanged, with the same since and post_types. Results are ordered by modified time, then ID, newest first.',
		);
	}

	/**
	 * Register the plugin's REST routes. Each route group lives in
	 * includes/rest/ (QAL-10); the calls keep the original registration
	 * order, which the namespace index and the route snapshot test reflect.
	 */
	public static function register_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		AI_Site_Connector_REST_Read::register_routes();
		AI_Site_Connector_REST_Diagnostics::register_site_report_route();
		AI_Site_Connector_REST_Cache::register_routes();
		AI_Site_Connector_REST_Media::register_upload_routes();
		AI_Site_Connector_REST_Export::register_manifest_routes();
		AI_Site_Connector_REST_Media::register_audit_routes();
		AI_Site_Connector_REST_Content::register_routes();
		AI_Site_Connector_REST_Export::register_routes();
		AI_Site_Connector_REST_Connection::register_routes();
		AI_Site_Connector_REST_Diagnostics::register_routes();
		AI_Site_Connector_Extension_Tools::register_routes( $ns );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Connection (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Connection::route_pack_token_landing()
	 */
	public static function route_pack_token_landing( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Connection::route_pack_token_landing( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Connection (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Connection::serve_pack_landing_html()
	 */
	public static function serve_pack_landing_html( $served, $result ) {
		return AI_Site_Connector_REST_Connection::serve_pack_landing_html( $served, $result );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Connection (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Connection::route_consume_pack_token()
	 */
	public static function route_consume_pack_token( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Connection::route_consume_pack_token( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Connection (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Connection::route_rotate_password()
	 */
	public static function route_rotate_password( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Connection::route_rotate_password( $request );
	}

	public static function auth_upload() {
		return is_user_logged_in() && current_user_can( 'upload_files' );
	}

	// === MCP tool route handlers ==============================================
	//
	// The handlers live in the includes/rest/ route groups (QAL-10); the
	// methods below delegate to them. Each handler:
	//   1. Calls AI_Site_Connector_Permissions::require_permission()
	//      — short-circuits with a 403 WP_Error if the tool is disabled.
	//   2. Invokes the worker class.
	//   3. Wraps the result in a REST response.
	//
	// Audit logging happens inside the worker classes (cache/media/export)
	// so the same code path covers REST + CLI + admin-post.

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_tools_list()
	 */
	public static function route_tools_list( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_tools_list( $request );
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
		if ( ! empty( $tool['dry_run_always'] ) && isset( $tool['dry_permissions'] ) ) {
			$perms = array_merge( $perms, (array) $tool['dry_permissions'] );
		}
		foreach ( array_filter( $perms ) as $perm ) {
			if ( ! AI_Site_Connector_Permissions::can( $perm ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the current user can use a tool right now, and why not (API-19).
	 * The one access model behind MCP tools/list, resources, wp_whoami,
	 * GET /tools and the Abilities API (R5API-01, R5API-03). Checks, in
	 * order: the kill switch, the Application Password's route scopes
	 * (reason scope_off), the WordPress capability of the tool's route (its
	 * own permission callback), every tool permission it needs, and the
	 * core-route switches for tools that call core routes. A dry-run tool
	 * whose write permission is off is still usable for dry runs, unless a
	 * permission its dry runs need (dry_permissions) is off too; a tool
	 * whose every call runs a dry run (dry_run_always) is refused when one
	 * is off (R23QA-01).
	 *
	 * @param array $tool Catalog entry, or an MCP tool with no route. An
	 *                    entry may carry 'scope' => array( 'method' => ...,
	 *                    'routes' => string[] ): the core REST routes it
	 *                    dispatches to; one of them must be in scope.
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
		$target = self::scope_target( $tool );
		if ( null !== $target && ! self::credential_scope_allows( $target['method'], $target['routes'] ) ) {
			return array_merge( $result, array( 'allowed' => false, 'reason' => 'scope_off' ) );
		}
		if ( ! empty( $tool['route'] ) && ! self::route_permitted( (string) $tool['method'], (string) $tool['route'] ) ) {
			return array_merge( $result, array( 'allowed' => false, 'reason' => 'wp_cap' ) );
		}
		$perms = array_merge( array( isset( $tool['permission'] ) ? (string) $tool['permission'] : '' ), isset( $tool['extra_permissions'] ) ? (array) $tool['extra_permissions'] : array() );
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
			// A refused tool is never dry-run-only, even if an earlier
			// permission was dry-run eligible (same verdict as tools/list).
			return array_merge( $result, array( 'allowed' => false, 'reason' => $perm . ':' . $reason, 'dry_run_only' => false ) );
		}
		// R23QA-01: dry runs that echo current values check these too
		// (R22SEC-04). Off: a tool whose main permission is off (so only dry
		// runs were left), or whose every call runs a dry run, cannot be used
		// at all; otherwise real runs still work. An extra permission alone
		// (trash_content's destructive_operations) does not refuse it: a
		// restore needs only write_content.
		$dry_perms = isset( $tool['dry_permissions'] ) ? array_filter( (array) $tool['dry_permissions'] ) : array();
		$main_off  = ! empty( $tool['permission'] ) && ! AI_Site_Connector_Permissions::can( (string) $tool['permission'] );
		if ( $dry_perms && ( $main_off || ! empty( $tool['dry_run_always'] ) ) ) {
			foreach ( $dry_perms as $perm ) {
				if ( AI_Site_Connector_Permissions::can( $perm ) ) {
					continue;
				}
				$reason = AI_Site_Connector_Permissions::gate_reason( $perm );
				$reason = 'allowed' === $reason ? 'filter_override' : $reason;
				return array_merge( $result, array( 'allowed' => false, 'reason' => $perm . ':' . $reason, 'dry_run_only' => false ) );
			}
		} elseif ( $dry_perms && $result['dry_run_only'] ) {
			// Review D1: an extra permission is off (e.g. trash_content's
			// destructive_operations), so the tool was flagged dry-run-only,
			// but its dry runs are refused too while real runs (a restore)
			// still work: it is not dry-run-only.
			foreach ( $dry_perms as $perm ) {
				if ( ! AI_Site_Connector_Permissions::can( $perm ) ) {
					$result['dry_run_only'] = false;
					break;
				}
			}
		}
		if ( null !== $target ) {
			$switch = self::core_switch_block( $target['method'], $target['routes'] );
			if ( '' !== $switch ) {
				return array_merge( $result, array( 'allowed' => false, 'reason' => $switch, 'dry_run_only' => false ) );
			}
		}
		return $result;
	}

	/**
	 * REST method and concrete routes a tool calls, for the scope and
	 * core-switch checks; null when it has none to check.
	 *
	 * @param array $tool See tool_access().
	 * @return array{method:string, routes:string[]}|null
	 */
	private static function scope_target( array $tool ) {
		if ( ! empty( $tool['route'] ) ) {
			return array(
				'method' => strtoupper( isset( $tool['method'] ) ? (string) $tool['method'] : 'GET' ),
				'routes' => array( self::concrete_path( (string) $tool['route'] ) ),
			);
		}
		if ( ! empty( $tool['scope']['routes'] ) && is_array( $tool['scope']['routes'] ) ) {
			return array(
				'method' => strtoupper( isset( $tool['scope']['method'] ) ? (string) $tool['scope']['method'] : 'GET' ),
				'routes' => array_values( array_map( 'strval', $tool['scope']['routes'] ) ),
			);
		}
		return null;
	}

	/**
	 * Full REST path of a catalog route with each placeholder filled in,
	 * e.g. /content/snapshots/<id> -> /ai-site-connector/v1/content/snapshots/1.
	 *
	 * @param string $route Catalog route.
	 * @return string
	 */
	private static function concrete_path( $route ) {
		return '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . preg_replace( '/<[a-z_]+>/', '1', $route );
	}

	/**
	 * Whether the current Application Password's route scopes allow one of
	 * $routes (same matcher as the rest_pre_dispatch gate, without its
	 * audit entry: this is a preview, not a refused call). True when the
	 * request is not App-Password authenticated or the password is unscoped.
	 *
	 * @param string   $method HTTP method.
	 * @param string[] $routes Candidate REST routes.
	 * @return bool
	 */
	private static function credential_scope_allows( $method, array $routes ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) || ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return true;
		}
		$uuid    = AI_Site_Connector_App_Password_Resolver::current_uuid();
		$user_id = (int) get_current_user_id();
		if ( ! $uuid || ! $user_id ) {
			return true;
		}
		$scopes = AI_Site_Connector_App_Password_Meta::get_scopes( $user_id, $uuid );
		if ( empty( $scopes ) ) {
			return true;
		}
		foreach ( $routes as $route ) {
			if ( AI_Site_Connector_App_Password_Meta::route_matches_scopes( $method, $route, $scopes ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reason the core-route switches (kill switch, read-only mode) refuse
	 * this AI credential on every one of $routes, or '' when they do not
	 * (SEC2-01). Plugin-namespace routes are left to their own gates.
	 *
	 * @param string   $method HTTP method.
	 * @param string[] $routes REST routes.
	 * @return string 'connector_disabled', 'read_only_mode' or ''.
	 */
	private static function core_switch_block( $method, array $routes ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			return '';
		}
		$ns   = '/' . strtolower( AI_SITE_CONNECTOR_REST_NAMESPACE ) . '/';
		$core = false;
		foreach ( $routes as $route ) {
			if ( 0 !== strpos( strtolower( untrailingslashit( (string) $route ) ) . '/', $ns ) ) {
				$core = true;
				break;
			}
		}
		$uuid = AI_Site_Connector_App_Password_Resolver::current_uuid();
		if ( ! $core || ! $uuid ) {
			return '';
		}
		$user = wp_get_current_user();
		if ( ! $user->ID ) {
			return '';
		}
		$reason = AI_Site_Connector_Permissions::core_switch_reason( $user, AI_Site_Connector_App_Password_Resolver::current_app_id(), $method );
		return in_array( $reason, array( 'connector_disabled', 'read_only_mode' ), true ) ? $reason : '';
	}

	/**
	 * Per-request route lookup memo (R5API-02): this plugin's routes, read
	 * once per REST server, and the handler list each concrete path
	 * resolved to. tools/list and resources/list check about 50 tools, so
	 * without it every list rebuilt the full route map (the rest_endpoints
	 * filter runs on each get_routes() call) once per tool.
	 *
	 * @var array{server:string, routes:array<string, mixed>|null, paths:array<string, array>, builds:int}
	 */
	private static $route_memo = array(
		'server' => '',
		'routes' => null,
		'paths'  => array(),
		'builds' => 0,
	);

	/**
	 * Drop the route memo, e.g. after routes are registered on a fresh
	 * server in tests.
	 */
	public static function reset_route_memo() {
		self::$route_memo = array(
			'server' => '',
			'routes' => null,
			'paths'  => array(),
			'builds' => 0,
		);
	}

	/**
	 * How many times the route map was read since the last reset. For tests.
	 *
	 * @return int
	 */
	public static function route_memo_builds() {
		return (int) self::$route_memo['builds'];
	}

	/**
	 * Handlers of every plugin route a concrete path matches (memoized).
	 *
	 * @param string $path Full REST path, e.g. /ai-site-connector/v1/health.
	 * @return array Handlers, empty when no route matches.
	 */
	private static function handlers_for( $path ) {
		$server = rest_get_server();
		$id     = spl_object_hash( $server );
		if ( null === self::$route_memo['routes'] || $id !== self::$route_memo['server'] ) {
			$ns     = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
			$routes = array();
			foreach ( AI_Site_Connector_Params::rest_routes( $server ) as $pattern => $handlers ) {
				$pattern = (string) $pattern;
				if ( $pattern === $ns || 0 === strpos( $pattern, $ns . '/' ) ) {
					$routes[ $pattern ] = $handlers;
				}
			}
			self::$route_memo = array(
				'server' => $id,
				'routes' => $routes,
				'paths'  => array(),
				'builds' => self::$route_memo['builds'] + 1,
			);
		}
		if ( isset( self::$route_memo['paths'][ $path ] ) ) {
			return self::$route_memo['paths'][ $path ];
		}
		// Every matching route, in registration order, as before memoizing.
		$found = array();
		foreach ( self::$route_memo['routes'] as $pattern => $handlers ) {
			if ( preg_match( '@^' . $pattern . '$@i', $path ) ) {
				$found = array_merge( $found, array_values( (array) $handlers ) );
			}
		}
		self::$route_memo['paths'][ $path ] = $found;
		return $found;
	}

	/**
	 * Whether the current user passes the permission callback of one of
	 * this plugin's routes. The route lookup is memoized; the callback runs
	 * every time, so a capability change is seen at once.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Catalog route, e.g. /content/snapshots/<id>.
	 * @return bool
	 */
	private static function route_permitted( $method, $route ) {
		$path = self::concrete_path( $route );
		foreach ( self::handlers_for( $path ) as $handler ) {
			if ( ! is_array( $handler ) || empty( $handler['methods'][ $method ] ) ) {
				continue;
			}
			if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
				return true;
			}
			$ok = call_user_func( $handler['permission_callback'], new WP_REST_Request( $method, $path ) );
			return true === $ok;
		}
		return false;
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_site_report()
	 */
	public static function route_site_report( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_site_report( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Cache (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Cache::route_cache_purge()
	 */
	public static function route_cache_purge( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Cache::route_cache_purge( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Media (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Media::route_media_sideload()
	 */
	public static function route_media_sideload( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Media::route_media_sideload( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Media (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Media::route_media_upload_inline()
	 */
	public static function route_media_upload_inline( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Media::route_media_upload_inline( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Media (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Media::route_media_metadata()
	 */
	public static function route_media_metadata( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Media::route_media_metadata( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Media (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Media::media_metadata_items()
	 */
	public static function media_metadata_items( array $params ) {
		return AI_Site_Connector_REST_Media::media_metadata_items( $params );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Export (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Export::route_export_media_manifest()
	 */
	public static function route_export_media_manifest( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Export::route_export_media_manifest( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Export (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Export::route_export_recent_changes()
	 */
	public static function route_export_recent_changes( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Export::route_export_recent_changes( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Media (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Media::route_media_audit()
	 */
	public static function route_media_audit( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Media::route_media_audit( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Media (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Media::route_media_duplicates()
	 */
	public static function route_media_duplicates( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Media::route_media_duplicates( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_broken_links()
	 */
	public static function route_broken_links( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_broken_links( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_taxonomies()
	 */
	public static function route_taxonomies( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_taxonomies( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_resolve_url()
	 */
	public static function route_resolve_url( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_resolve_url( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_terms()
	 */
	public static function route_terms( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_terms( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_content_update()
	 */
	public static function route_content_update( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_content_update( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_content_rollback()
	 */
	public static function route_content_rollback( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_content_rollback( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_content_trash()
	 */
	public static function route_content_trash( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_content_trash( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_content_search_replace()
	 */
	public static function route_content_search_replace( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_content_search_replace( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Content (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Content::route_content_snapshots()
	 */
	public static function route_content_snapshots( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Content::route_content_snapshots( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Export (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Export::route_export_bundle()
	 */
	public static function route_export_bundle( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Export::route_export_bundle( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Export (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Export::route_export_content_inventory()
	 */
	public static function route_export_content_inventory( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Export::route_export_content_inventory( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Export (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Export::route_export_page_content()
	 */
	public static function route_export_page_content( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Export::route_export_page_content( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Export (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Export::route_export_site_manifest()
	 */
	public static function route_export_site_manifest( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Export::route_export_site_manifest( $request );
	}

	// === Diagnostics tool surface (queue batch) ==============================

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_self_test()
	 */
	public static function route_self_test( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_self_test( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_rest_routes()
	 */
	public static function route_rest_routes( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_rest_routes( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_page_builder()
	 */
	public static function route_page_builder( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_page_builder( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_audit_log()
	 */
	public static function route_audit_log( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_audit_log( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_redirects()
	 */
	public static function route_redirects( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_redirects( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_redirect_create()
	 */
	public static function route_redirect_create( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_redirect_create( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Diagnostics (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Diagnostics::route_redirect_delete()
	 */
	public static function route_redirect_delete( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Diagnostics::route_redirect_delete( $request );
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

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_health()
	 */
	public static function route_health( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_health( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_me_capabilities()
	 */
	public static function route_me_capabilities( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_me_capabilities( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_site_info()
	 */
	public static function route_site_info( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_site_info( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_plugins()
	 */
	public static function route_plugins( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_plugins( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_themes()
	 */
	public static function route_themes( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_themes( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_pages()
	 */
	public static function route_pages( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_pages( $request );
	}

	/**
	 * Moved to AI_Site_Connector_REST_Read (QAL-10); kept for existing callers.
	 *
	 * @see AI_Site_Connector_REST_Read::route_posts()
	 */
	public static function route_posts( WP_REST_Request $request ) {
		return AI_Site_Connector_REST_Read::route_posts( $request );
	}

}
