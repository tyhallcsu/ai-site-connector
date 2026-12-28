<?php
/**
 * Core read routes: health, the caller's capabilities, site info, plugins,
 * themes, the legacy page/post lists and the tool catalog.
 *
 * Route group of AI_Site_Connector_REST_Controller (QAL-10). The facade registers
 * this group from register_routes() in the original order and keeps a
 * delegating wrapper for every public method; permission callbacks stay
 * on the facade's shared auth_* helpers.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_REST_Read {

	/**
	 * Rate-limiter counter key prefix for the authenticated-health audit
	 * throttle (R5API-22). Counter rows are asc_rl_*, which the limiter's
	 * sweep and uninstall.php already remove.
	 */
	const HEALTH_AUDIT_KEY = 'health-audit|';

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_logged_in' ),
			)
		);

		register_rest_route(
			$ns,
			'/site-info',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_site_info' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
			)
		);

		register_rest_route(
			$ns,
			'/plugins',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_plugins' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/themes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_themes' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/pages',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_pages' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_pages' ),
				'args'                => self::legacy_list_args( 'page', 200 ),
			)
		);

		register_rest_route(
			$ns,
			'/posts',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_posts' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_logged_in' ),
			)
		);
	}

	/**
	 * Core REST route each MCP-only tool mirrors (R5API-25): the /wp/v2
	 * proxies of AI_Site_Connector_MCP_Server::core_tools() dispatch to it,
	 * the in-process read tools of AI_Site_Connector_MCP_Read_Tools check
	 * its route scope instead. Post tools show the default post type's
	 * route; post_type switches to that type's own route. Further entries
	 * are other core routes the tool may read (wp_list_block_parts, one per
	 * type). A unit test fails when an MCP-only tool is missing here.
	 */
	const MCP_ONLY_CORE_ROUTES = array(
		'wp_list_posts'       => array( 'GET', '/wp/v2/posts' ),
		'wp_get_post'         => array( 'GET', '/wp/v2/posts/<id>' ),
		'wp_create_post'      => array( 'POST', '/wp/v2/posts' ),
		'wp_update_post'      => array( 'POST', '/wp/v2/posts/<id>' ),
		'wp_list_pages'       => array( 'GET', '/wp/v2/pages' ),
		'wp_list_menus'       => array( 'GET', '/wp/v2/menus' ),
		'wp_list_revisions'   => array( 'GET', '/wp/v2/posts/<id>/revisions' ),
		'wp_get_blocks'       => array( 'GET', '/wp/v2/posts/<id>' ),
		'wp_list_comments'    => array( 'GET', '/wp/v2/comments' ),
		'wp_list_users'       => array( 'GET', '/wp/v2/users' ),
		'wp_list_block_parts' => array( 'GET', '/wp/v2/block-patterns/patterns', '/wp/v2/blocks', '/wp/v2/template-parts', '/wp/v2/templates' ),
	);

	/**
	 * GET /tools: every catalog tool (surface "both" when it has an MCP
	 * tool and the MCP endpoint is on, else "rest") followed by the MCP-only tools (surface "mcp"):
	 * the core /wp/v2 proxies and the in-process read tools (R5API-25).
	 * Each carries the caller's allowed/reason/dry_run_only verdict, the
	 * same one MCP tools/list shows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|mixed
	 */
	public static function route_tools_list( WP_REST_Request $request ) {
		$catalog = AI_Site_Connector_REST_Controller::tools_catalog();
		// AI_SITE_CONNECTOR_MCP_DISABLE: /mcp is not registered, so no tool
		// is reachable over MCP; every catalog tool is REST-only (R19API-03).
		$mcp_off = self::mcp_disabled();
		// Reflect each tool's current allow state for the calling user.
		foreach ( $catalog as &$tool ) {
			// Same verdict as MCP tools/list (R5API-03): route capability,
			// Application Password scopes and dry-run-only state included.
			$access               = AI_Site_Connector_REST_Controller::tool_access( $tool );
			$tool['allowed']      = (bool) $access['allowed'];
			$tool['reason']       = (string) $access['reason'];
			$tool['dry_run_only'] = (bool) $access['dry_run_only'];
			// The same tool on the other surfaces (API-09).
			$mcp = ! $mcp_off && isset( $tool['mcp']['name'] ) ? (string) $tool['mcp']['name'] : '';
			$cli = isset( $tool['cli'] ) ? (string) $tool['cli'] : '';
			unset( $tool['mcp'], $tool['cli'] );
			$tool['surface'] = '' !== $mcp ? 'both' : 'rest';
			if ( '' !== $mcp ) {
				$tool['mcp_tool'] = $mcp;
			}
			if ( '' !== $cli ) {
				$tool['cli_command'] = 'wp ai-connector ' . $cli;
			}
		}
		unset( $tool );
		$out = array(
			'tools'          => array_merge( $catalog, self::mcp_only_tools() ),
			'read_only_mode' => AI_Site_Connector_Permissions::is_read_only(),
		);
		// R21SEC-03: when the AI client last connected is admin operational
		// data; any signed-in subscriber can call this route.
		if ( current_user_can( 'manage_options' ) ) {
			$out['last_successful_request'] = (string) get_option( AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION, '' );
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Whether AI_SITE_CONNECTOR_MCP_DISABLE turns the /mcp route off.
	 *
	 * @return bool
	 */
	private static function mcp_disabled() {
		return defined( 'AI_SITE_CONNECTOR_MCP_DISABLE' ) && AI_SITE_CONNECTOR_MCP_DISABLE;
	}

	/**
	 * GET /tools entries for the MCP tools with no catalog entry (R5API-25).
	 * None when the MCP endpoint is disabled, since they cannot be called.
	 *
	 * @return array[]
	 */
	private static function mcp_only_tools() {
		if ( self::mcp_disabled() || ! class_exists( 'AI_Site_Connector_MCP_Server' ) ) {
			return array();
		}
		$defs = AI_Site_Connector_MCP_Server::core_tools();
		if ( class_exists( 'AI_Site_Connector_MCP_Read_Tools' ) ) {
			$defs = array_merge( $defs, AI_Site_Connector_MCP_Read_Tools::definitions() );
		}
		$access = self::mcp_access_callback();
		// These tools are reachable only through POST /mcp: a credential
		// whose route scopes leave out the MCP endpoint cannot call them,
		// whatever the core routes allow.
		$endpoint = AI_Site_Connector_REST_Controller::tool_access(
			array(
				'method'     => 'POST',
				'route'      => '/mcp',
				'permission' => '',
			)
		);
		$tools    = array();
		foreach ( $defs as $def ) {
			$name    = (string) $def['name'];
			$mirror  = isset( self::MCP_ONLY_CORE_ROUTES[ $name ] ) ? self::MCP_ONLY_CORE_ROUTES[ $name ] : array( 'GET', '' );
			$verdict = $endpoint['allowed'] ? $access( $def ) : $endpoint;
			if ( $def['read_only'] ) {
				$risk = 'read';
			} else {
				$risk = $def['destructive'] ? 'high' : 'medium';
			}
			$tools[] = array(
				'name'             => $name,
				'surface'          => 'mcp',
				'title'            => (string) $def['title'],
				'permission'       => (string) $def['permission'],
				'method'           => $mirror[0],
				'core_route'       => $mirror[1],
				'core_routes'      => '' !== $mirror[1] ? array_slice( $mirror, 1 ) : array(),
				'description'      => (string) $def['description'],
				'risk_level'       => $risk,
				'read_only'        => (bool) $def['read_only'],
				'supports_dry_run' => false,
				'input_schema'     => $def['input_schema'],
				'output_schema'    => array( 'type' => 'object' ),
				'allowed'          => (bool) $verdict['allowed'],
				'reason'           => (string) $verdict['reason'],
				'dry_run_only'     => (bool) $verdict['dry_run_only'],
				'mcp_tool'         => $name,
			);
		}
		return $tools;
	}

	/**
	 * The verdict MCP tools/list gives an MCP-only tool: the tool permission
	 * plus the route scopes and core-route switches of the core routes it
	 * calls, from AI_Site_Connector_MCP_Server::access() so the two surfaces
	 * cannot disagree. That method is private, so it is reached through a
	 * closure bound to the class.
	 *
	 * @return Closure(array): array{allowed: bool, reason: string, dry_run_only: bool}
	 */
	private static function mcp_access_callback() {
		return Closure::bind(
			static function ( array $def ) {
				return AI_Site_Connector_MCP_Server::access( $def );
			},
			null,
			'AI_Site_Connector_MCP_Server'
		);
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
			$payload['app_passwords'] = AI_Site_Connector_Plugin::app_passwords_available();
			$payload['user']          = array(
				'id'    => (int) $user->ID,
				'login' => $user->user_login,
				'roles' => array_values( (array) $user->roles ),
			);

			// Version and stack details only for content editors and up, as
			// on every other richer read route. A subscriber with an
			// Application Password must not fingerprint the site (R14SEC-03).
			if ( current_user_can( 'edit_posts' ) ) {
				$active_thm  = wp_get_theme();
				$plugins_act = get_option( 'active_plugins', array() );

				$payload['wp_version']          = get_bloginfo( 'version' );
				$payload['php_version']         = PHP_VERSION;
				$payload['is_multisite']        = is_multisite();
				$payload['active_theme']        = $active_thm ? $active_thm->get( 'Name' ) : '';
				$payload['active_plugin_count'] = is_array( $plugins_act ) ? count( $plugins_act ) : 0;
			}

			self::audit_authenticated_health( $user );
		}

		return rest_ensure_response( $payload );
	}

	/**
	 * Record health_accessed_authenticated at most once per actor (user id +
	 * Application Password UUID) per interval window, so monitors that poll /health
	 * do not grow the audit table and webhook queue on every request (R5API-22).
	 *
	 * @param WP_User $user Authenticated caller.
	 * @return bool True when an audit row was recorded.
	 */
	public static function audit_authenticated_health( $user ) {
		$user_id = (int) $user->ID;
		$uuid    = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';

		/**
		 * Filter the throttle window, in seconds: at most one
		 * health_accessed_authenticated audit row per actor (user id +
		 * Application Password UUID) per window. Return 0 to record every
		 * authenticated health request.
		 *
		 * @param int    $interval Seconds. Default one hour.
		 * @param int    $user_id  Authenticated user ID.
		 * @param string $uuid     Application Password UUID ('' for other auth).
		 */
		$interval = (int) apply_filters( 'ai_site_connector_health_audit_interval', HOUR_IN_SECONDS, $user_id, $uuid );

		// Atomic fixed-window counter, so concurrent polls cannot both pass.
		if ( $interval > 0 && class_exists( 'AI_Site_Connector_Rate_Limiter' )
			&& AI_Site_Connector_Rate_Limiter::hit( self::HEALTH_AUDIT_KEY . $user_id . '|' . $uuid, $interval ) > 1 ) {
			return false;
		}

		AI_Site_Connector_Audit_Log::record(
			'health_accessed_authenticated',
			array(
				'message' => sprintf( 'Health endpoint accessed by authenticated user %s (id=%d).', $user->user_login, $user_id ),
			)
		);
		return true;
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
		// Per tool, the verdict MCP tools/list and GET /tools give, which
		// also applies this Application Password's route scopes (R5API-01).
		$access = array();
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $entry ) {
			$access[ (string) $entry['name'] ] = AI_Site_Connector_REST_Controller::tool_access( $entry );
		}
		$scoped = false;
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) && class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			$uuid   = AI_Site_Connector_App_Password_Resolver::current_uuid();
			$scoped = $uuid && array() !== AI_Site_Connector_App_Password_Meta::get_scopes( (int) $user->ID, $uuid );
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
				'route_scoped'         => (bool) $scoped,
				'tools'                => $access,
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
			// R55QA-01 / R55API-01: past this page, (page - 1) * per_page
			// overflows in WP_Query's LIMIT at the largest per_page.
			'page'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => AI_Site_Connector_Paging::max_page( AI_Site_Connector_REST_Controller::LEGACY_LIST_MAX ),
				'default' => 1,
			),
			'per_page'  => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => AI_Site_Connector_REST_Controller::LEGACY_LIST_MAX,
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
		$per_page = max( 1, min( AI_Site_Connector_REST_Controller::LEGACY_LIST_MAX, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		if ( $page > AI_Site_Connector_Paging::max_page( $per_page ) ) {
			// R55QA-01 / R55API-01: WP_Query would wrap (page - 1) * per_page
			// into earlier rows or a broken LIMIT; refuse it instead.
			return new WP_Error(
				'rest_invalid_param',
				sprintf(
					/* translators: 1: largest page number, 2: items per page. */
					__( 'page must be <= %1$d at %2$d items per page.', 'ai-site-connector' ),
					AI_Site_Connector_Paging::max_page( $per_page ),
					$per_page
				),
				array(
					'status' => 400,
					'params' => array( 'page' => __( 'page is too large.', 'ai-site-connector' ) ),
				)
			);
		}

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
