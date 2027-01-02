<?php
/**
 * Tool whitelist / permission guard.
 *
 * Centralised gate that every MCP / AI tool consults BEFORE executing. Sits
 * on top of WP capability checks — even if the authenticated user has the
 * WP cap, the tool is refused when its permission key is disabled here.
 *
 * Defaults are deliberately conservative: only read-only introspection
 * tools are enabled out of the box. Operators opt in to write/destructive
 * tools explicitly via the admin UI.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Permissions {

	const OPTION_KEY       = 'ai_site_connector_tool_permissions';
	const READ_ONLY_OPTION = 'ai_site_connector_read_only_mode';
	const DISABLED_OPTION  = 'ai_site_connector_disabled';

	/**
	 * Apply the kill switch and read-only mode to AI credentials on core
	 * REST routes and XML-RPC too (SEC2-01). Default on.
	 */
	const CORE_SWITCHES_OPTION = 'ai_site_connector_switches_cover_core';

	/** app_id stored on Application Passwords this plugin mints. */
	const PLUGIN_APP_ID = 'ai-site-connector';

	/**
	 * Fields of core's comment schema (edit context) and of its XML-RPC
	 * comment struct that hold a commenter's personal data, which AI clients
	 * never see (R27SEC-01, R28SEC-01).
	 */
	const COMMENT_PII_FIELDS = array( 'author_email', 'author_ip', 'author_user_agent' );

	/**
	 * Fields of core's REST comment schema stripped for AI clients: the
	 * COMMENT_PII_FIELDS plus author_avatar_urls (view, edit and embed
	 * context), Gravatar URLs keyed on a hash of the commenter's email,
	 * which would let a client confirm a guessed address (R29SEC-01).
	 */
	const REST_COMMENT_PII_FIELDS = array( 'author_email', 'author_ip', 'author_user_agent', 'author_avatar_urls' );

	/**
	 * Fields of WooCommerce's product review schemas stripped for AI
	 * clients (R61SEC-01): reviewer_email and the Gravatar
	 * reviewer_avatar_urls (a hash of the email) in /wc/v3 and
	 * /wc-analytics, and email in /wc/v1 and /wc/v2.
	 */
	const WC_REVIEW_PII_FIELDS = array( 'reviewer_email', 'reviewer_avatar_urls', 'email' );

	/**
	 * Fields of core's REST user schema stripped for AI clients from every
	 * user but their own (R30SEC-01): the login name, email, real name,
	 * nickname (which defaults to the login name), registration date and
	 * the Gravatar avatar_urls (a hash of the email). The plugin's own
	 * wp_list_users tool returns none of them either.
	 */
	const REST_USER_PII_FIELDS = array( 'username', 'email', 'first_name', 'last_name', 'nickname', 'registered_date', 'avatar_urls' );

	/**
	 * Fields of WooCommerce's customer schema (/wc/v1 to v3 customers)
	 * stripped for AI clients from every customer but their own user
	 * (R57SEC-01): the same data as REST_USER_PII_FIELDS, the billing and
	 * shipping name, address, email and phone, and the raw user meta.
	 */
	const WC_CUSTOMER_PII_FIELDS = array( 'username', 'email', 'first_name', 'last_name', 'avatar_url', 'date_created', 'date_created_gmt', 'billing', 'shipping', 'meta_data' );

	/**
	 * The same fields as XML-RPC's wp_xmlrpc_server::_prepare_user() names
	 * them (wp.getUsers, wp.getUser), stripped for AI clients (R30SEC-01).
	 */
	const XMLRPC_USER_PII_FIELDS = array( 'username', 'email', 'first_name', 'last_name', 'nickname', 'registered' );

	/**
	 * WP_User_Query search columns an AI client's core user search may use
	 * (R30SEC-01): never user_email or user_login, which it cannot see, so a
	 * hit cannot confirm an address or login name. Core's own set for a
	 * user without list_users.
	 */
	const AI_USER_SEARCH_COLUMNS = array( 'ID', 'user_nicename', 'display_name' );

	/**
	 * The search columns for an AI client with list_users (R33SEC-02): its
	 * search reaches users who are not public authors, whose slug
	 * (user_nicename, sanitize_title() of the login name by default) is not
	 * public, so it never matches the slug either.
	 */
	const AI_LIST_USERS_SEARCH_COLUMNS = array( 'ID', 'display_name' );

	/**
	 * WP_User_Query var (R56SEC-01) that has mask_login_name_query() match
	 * and order an AI client's list_users query by the display name it may
	 * see: empty where hides_user_name_from_ai() hides it (core's default,
	 * the login name, of a user who is not a public author). Its value is
	 * the search moved out of core's 'search' var (array with 'search' and
	 * 'columns'), or an empty array for ordering only.
	 */
	const AI_MASKED_NAME_QUERY_VAR = 'ai_site_connector_mask_login_names';

	const TOOL_READ_CONTENT          = 'read_content';
	const TOOL_WRITE_CONTENT         = 'write_content';
	const TOOL_UPLOAD_MEDIA          = 'upload_media';
	const TOOL_UPDATE_SEO            = 'update_seo';
	const TOOL_PURGE_CACHE           = 'purge_cache';
	const TOOL_EXPORT_MANIFEST       = 'export_manifest';
	const TOOL_VIEW_DIAGNOSTICS      = 'view_diagnostics';
	const TOOL_UPDATE_OPTIONS        = 'update_options';
	const TOOL_MANAGE_REDIRECTS      = 'manage_redirects';
	const TOOL_DESTRUCTIVE_OPERATION = 'destructive_operations';

	public static function register_hooks() {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'block_when_disabled' ), 5, 3 );
		// Application Passwords also sign in over XML-RPC (core accepts them
		// whenever XMLRPC_REQUEST or REST_REQUEST is set), where
		// rest_pre_dispatch never runs. Enforce the per-password extras there.
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'enforce_app_password_extras_outside_rest' ), 10, 4 );
		// Core's batch route (POST /batch/v1) runs rest_pre_dispatch once per
		// sub-request but hands a WP_Error from it to rest_post_dispatch
		// unconverted, where core's own rest_send_allow_header() calls a
		// response method on it and fatals. Convert first so a denied
		// sub-request comes back as its own 4xx envelope (SEC-31).
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'error_to_rest_response' ), PHP_INT_MIN, 1 );
		// Commenter emails, IPs and user agents stay out of AI clients'
		// reach on core's comments routes too (R27SEC-01): stripped from
		// every comment core prepares, and not matchable through search.
		add_filter( 'rest_prepare_comment', array( __CLASS__, 'strip_comment_pii' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_comment_query', array( __CLASS__, 'restrict_core_comment_search' ), 10, 2 );
		// WooCommerce product reviews are comments too, which its own
		// routes return with the reviewer's email and search by it
		// (R61SEC-01).
		add_filter( 'woocommerce_rest_prepare_product_review', array( __CLASS__, 'strip_wc_review_pii' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_rest_product_review_query', array( __CLASS__, 'restrict_core_comment_search' ), PHP_INT_MAX, 2 );
		// The same fields leave XML-RPC wp.getComment / wp.getComments,
		// where an AI credential signs in too (R28QA-01, R28SEC-01).
		add_filter( 'xmlrpc_prepare_comment', array( __CLASS__, 'strip_xmlrpc_comment_pii' ), PHP_INT_MAX, 2 );
		// Other users' emails, login names and real names stay out of AI
		// clients' reach on core's users route and XML-RPC wp.getUsers,
		// and core's user search cannot match an email or login name for
		// them (R30SEC-01).
		add_filter( 'rest_prepare_user', array( __CLASS__, 'strip_user_pii' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_user_query', array( __CLASS__, 'restrict_core_user_search' ), PHP_INT_MAX, 2 );
		add_filter( 'xmlrpc_prepare_user', array( __CLASS__, 'strip_xmlrpc_user_pii' ), PHP_INT_MAX, 3 );
		// WooCommerce's customers routes list any user (role=all) with the
		// same data, and search and filter by email (R57SEC-01).
		add_filter( 'woocommerce_rest_prepare_customer', array( __CLASS__, 'strip_wc_customer_pii' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_rest_customer_query', array( __CLASS__, 'restrict_core_user_search' ), PHP_INT_MAX, 2 );
		// Whether a user is a public author is memoized per request
		// (R34QA-02); a post written, published or deleted in the same
		// request (an MCP or /batch/v1 batch) may change it.
		add_action( 'clean_post_cache', array( __CLASS__, 'reset_public_author_memo' ), 10, 0 );
		// wp.getAuthors reads user_login straight from get_users(), never
		// through _prepare_user(), so the filter above misses it: blank the
		// column in that one query for an AI client (R30SEC-01). That
		// query, and wp.getUsers' one, never sorts by login name or email
		// for an AI client either (R31QA-01).
		add_action( 'xmlrpc_call', array( __CLASS__, 'watch_xmlrpc_get_authors' ), PHP_INT_MAX, 1 );
		add_action( 'pre_user_query', array( __CLASS__, 'hide_xmlrpc_author_logins' ), PHP_INT_MAX, 1 );
		// A list_users search or display-name sort cannot confirm a login
		// through a name the AI client sees blanked (R56SEC-01).
		add_action( 'pre_user_query', array( __CLASS__, 'mask_login_name_query' ), PHP_INT_MAX, 1 );
		// Core's wp.getPage / wp.getPages and metaWeblog.getPost /
		// metaWeblog.getRecentPosts return the post author's display name
		// (core's default is the login name): blank it for an AI client
		// where the users routes would hide it (R33SEC-01 review).
		add_filter( 'xmlrpc_prepare_page', array( __CLASS__, 'strip_xmlrpc_page_author_name' ), PHP_INT_MAX, 2 );
		add_action( 'xmlrpc_call', array( __CLASS__, 'mask_xmlrpc_author_names' ), PHP_INT_MAX, 2 );
		add_action( 'shutdown', array( __CLASS__, 'unmask_xmlrpc_author_names' ), 0, 0 );
		// XML-RPC wp.setOptions writes users_can_register, image sizes and
		// the site title with nothing but manage_options: an AI client or
		// restricted Application Password may set only what the REST
		// settings allowlist allows (R45SEC-01).
		add_filter( 'xmlrpc_methods', array( __CLASS__, 'wrap_xmlrpc_set_options' ), PHP_INT_MAX, 1 );
		// Core's templates and template-parts routes (and their autosaves)
		// add author_text, the creator's display name, with no rest_prepare
		// filter of their own: blank it there too (R33SEC-01 review).
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'strip_template_author_text' ), PHP_INT_MAX, 3 );
		// Core's block renderer draws any user's avatar (core/avatar with a
		// userId, core/post-author for a post's author) for any edit_posts
		// caller, so refuse those blocks for another user's data to an AI
		// client without list_users, and give AI clients a hash-free
		// default for every avatar but their own (R32SEC-01).
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'refuse_block_renderer_user_pii' ), 10, 3 );
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'hash_free_avatar_data' ), PHP_INT_MAX, 2 );
		// The same blocks nested in any other one (core/post-content of the
		// client's own draft, a pattern, a template part) or in a post's
		// rendered content render empty for that client (R32SEC-01 review).
		add_filter( 'render_block', array( __CLASS__, 'hide_nested_user_blocks' ), PHP_INT_MAX, 3 );
		// An AI client keeps no unfiltered_html or unfiltered_upload, even
		// on an Administrator (R38SEC-01): kses then strips scripts and
		// event handlers from whatever it saves through core's routes,
		// XML-RPC and this plugin's own tools, so a draft it writes cannot
		// run script in a human admin's browser. core's kses_init() asks
		// for unfiltered_html when the user is set, which the
		// Application Password or Bearer sign-in has already resolved.
		add_filter( 'map_meta_cap', array( __CLASS__, 'drop_unfiltered_caps_for_ai' ), PHP_INT_MAX, 4 );
		// A client another authentication plugin signs in at init, before
		// REST_REQUEST is defined, is only known as an AI client once the
		// REST request runs, after kses_init() already ran for it: refresh
		// kses before each dispatch (R38SEC-01 review).
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'refresh_kses_for_ai' ), 0, 1 );
		// Core re-saves every field of a post on update, so kses would
		// strip a human admin's embeds from content the AI client did not
		// send (a title-only update): keep the stored value of any field
		// it left unchanged (R38SEC-01 review).
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'keep_unchanged_fields_for_ai' ), PHP_INT_MAX, 4 );
		// Core runs this one instead of wp_insert_post_data for attachments,
		// so a media title or alt-text update (wp_update_media_metadata,
		// POST /wp/v2/media/<id>) must not strip markup from the unchanged
		// caption or description either (R40QA-01, R40SEC-01).
		add_filter( 'wp_insert_attachment_data', array( __CLASS__, 'keep_unchanged_fields_for_ai' ), PHP_INT_MAX, 4 );
		// Block widgets are options, not posts: core never strips block
		// custom CSS from them (R58SEC-02).
		add_filter( 'widget_update_callback', array( __CLASS__, 'limit_widget_css_for_ai' ), PHP_INT_MAX, 3 );
		add_action( 'admin_post_ai_site_connector_save_permissions', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_ai_site_connector_reset_permissions', array( __CLASS__, 'handle_reset' ) );
	}

	/**
	 * Catalog of supported tool-permission keys with default state.
	 *
	 * Conservative defaults: read-only introspection on, everything that
	 * mutates the site off until an operator opts in.
	 *
	 * 'reserved' => true marks a key no tool checks yet (FEAT-01). The admin
	 * screen shows it read-only so the switch does not look like it does
	 * something, and saving the form keeps its stored value.
	 */
	public static function catalog() {
		return array(
			self::TOOL_READ_CONTENT          => array(
				'label'       => __( 'Read content', 'ai-site-connector' ),
				'description' => __( 'Read posts, pages, plugin and theme metadata via /posts, /pages, /plugins, /themes, /site-info and the matching MCP read tools.', 'ai-site-connector' ),
				'default'     => true,
				'category'    => 'read',
				'wp_cap'      => 'edit_posts',
			),
			self::TOOL_VIEW_DIAGNOSTICS      => array(
				'label'       => __( 'View diagnostics', 'ai-site-connector' ),
				'description' => __( 'Run site capability reports and health probes.', 'ai-site-connector' ),
				'default'     => true,
				'category'    => 'read',
				'wp_cap'      => 'manage_options',
			),
			self::TOOL_EXPORT_MANIFEST       => array(
				'label'       => __( 'Export manifest', 'ai-site-connector' ),
				'description' => __( 'Export media manifest, recent changes, page content, or full site manifest for repo sync.', 'ai-site-connector' ),
				'default'     => true,
				'category'    => 'read',
				'wp_cap'      => 'edit_posts',
			),
			self::TOOL_WRITE_CONTENT         => array(
				'label'       => __( 'Write content', 'ai-site-connector' ),
				'description' => __( 'Create or update posts and pages. Does not include deletion (see destructive_operations).', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'write',
				'wp_cap'      => 'edit_posts',
			),
			self::TOOL_UPLOAD_MEDIA          => array(
				'label'       => __( 'Upload media', 'ai-site-connector' ),
				'description' => __( 'Upload files to the Media Library and set basic metadata (title, alt, caption, description).', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'write',
				'wp_cap'      => 'upload_files',
			),
			self::TOOL_UPDATE_SEO            => array(
				'label'       => __( 'Update SEO metadata', 'ai-site-connector' ),
				'description' => __( 'Write Rank Math / Yoast / AIOSEO meta keys (title, description, canonical, social images) when those plugins are active.', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'write',
				'wp_cap'      => 'edit_posts',
			),
			self::TOOL_PURGE_CACHE           => array(
				'label'       => __( 'Purge cache', 'ai-site-connector' ),
				'description' => __( 'Flush WP object cache and any supported cache plugin (WP Rocket, LiteSpeed, W3TC, Elementor, Cloudflare).', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'write',
				'wp_cap'      => 'manage_options',
			),
			self::TOOL_MANAGE_REDIRECTS      => array(
				'label'       => __( 'Manage redirects', 'ai-site-connector' ),
				'description' => __( 'Create and delete redirects in the Redirection or Rank Math plugin (exact-match sources only). Dry runs do not need this permission.', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'admin',
				'wp_cap'      => 'manage_options',
			),
			self::TOOL_UPDATE_OPTIONS        => array(
				'label'       => __( 'Update site options', 'ai-site-connector' ),
				'description' => __( 'Reserved: no tool checks this permission yet, so this switch currently changes nothing. Future tools that change wp_options values will require it.', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'admin',
				'wp_cap'      => 'manage_options',
				'reserved'    => true,
			),
			self::TOOL_DESTRUCTIVE_OPERATION => array(
				'label'       => __( 'Destructive operations', 'ai-site-connector' ),
				'description' => __( 'Move posts and pages to the trash (wp_trash_content), in addition to write_content. Never deletes permanently; restoring from the trash needs only write_content.', 'ai-site-connector' ),
				'default'     => false,
				'category'    => 'destructive',
				'wp_cap'      => 'manage_options',
			),
		);
	}

	/**
	 * Translated display names for the catalog's category slugs (R37UX-03).
	 *
	 * The slugs ('read', 'write', 'admin', 'destructive') stay the stored and
	 * machine-readable value; this map is only for showing them to people.
	 * Read-only mode allows exactly the 'read' category.
	 *
	 * @return array<string,string> Slug => translated name.
	 */
	public static function category_labels() {
		return array(
			'read'        => __( 'Read', 'ai-site-connector' ),
			'write'       => __( 'Write', 'ai-site-connector' ),
			'admin'       => __( 'Admin', 'ai-site-connector' ),
			'destructive' => __( 'Destructive', 'ai-site-connector' ),
		);
	}

	/**
	 * Translated display name of one category slug. An unknown slug is
	 * returned unchanged so a filtered-in category still shows something.
	 *
	 * @param string $slug Category slug from catalog().
	 * @return string
	 */
	public static function category_label( $slug ) {
		$labels = self::category_labels();
		return isset( $labels[ $slug ] ) ? $labels[ $slug ] : (string) $slug;
	}

	/**
	 * Get the persisted permission map merged with defaults.
	 *
	 * Unknown keys in the option are ignored. Missing keys fall back to
	 * their catalog default. This makes adding a new tool permission key
	 * forward-compatible — old stored options keep working.
	 */
	public static function get_all() {
		$catalog = self::catalog();
		$stored  = (array) get_option( self::OPTION_KEY, array() );
		$out     = array();
		foreach ( $catalog as $key => $meta ) {
			$enabled = array_key_exists( $key, $stored ) ? (bool) $stored[ $key ] : (bool) $meta['default'];
			$out[ $key ] = array(
				'label'       => $meta['label'],
				'description' => $meta['description'],
				'category'    => $meta['category'],
				'wp_cap'      => $meta['wp_cap'],
				'enabled'     => $enabled,
				'default'     => (bool) $meta['default'],
				'reserved'    => ! empty( $meta['reserved'] ),
			);
		}
		return $out;
	}

	/**
	 * Is global read-only mode on? When true, every non-read tool is
	 * implicitly denied regardless of its individual setting.
	 */
	/**
	 * Site-wide switch (`wp ai-connector disable|enable`). When disabled,
	 * every route in this plugin's REST namespace except /health — including
	 * the MCP endpoint — returns 503, and every tool check denies. AI
	 * credentials are also refused on core REST routes and XML-RPC while
	 * switches_cover_core() is on (see check_core_switches()).
	 * Application Passwords themselves are not revoked.
	 */
	public static function is_disabled() {
		return (bool) get_option( self::DISABLED_OPTION, false );
	}

	/**
	 * Turn the switch on or off and audit who did it.
	 *
	 * @param bool $disabled New state.
	 * @param string $via    Short label for the audit log (e.g. 'wp-cli').
	 * @return bool True when the state changed.
	 */
	public static function set_disabled( $disabled, $via = '' ) {
		$disabled = (bool) $disabled;
		if ( self::is_disabled() === $disabled ) {
			return false;
		}
		update_option( self::DISABLED_OPTION, $disabled ? 1 : 0, false );
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				$disabled ? 'connector_disabled' : 'connector_enabled',
				array(
					'message' => sprintf(
						'AI Site Connector %1$s by user %2$d%3$s.',
						$disabled ? 'disabled' : 'enabled',
						get_current_user_id(),
						'' !== $via ? ' via ' . $via : ''
					),
				)
			);
		}
		return true;
	}

	/**
	 * rest_pre_dispatch gate for the plugin namespace while disabled.
	 *
	 * @param mixed           $result  Short-circuit value.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function block_when_disabled( $result, $server, $request ) {
		if ( null !== $result || ! self::is_disabled() ) {
			return $result;
		}
		// WordPress matches routes case-insensitively, so compare that way
		// too or /AI-Site-Connector/v1/mcp would slip past the gate.
		$route  = strtolower( untrailingslashit( (string) $request->get_route() ) );
		$prefix = '/' . strtolower( AI_SITE_CONNECTOR_REST_NAMESPACE );
		if ( 0 !== strpos( $route . '/', $prefix . '/' ) || $route === $prefix . '/health' ) {
			return $result;
		}
		return new WP_Error(
			'ai_site_connector_disabled',
			__( 'AI Site Connector is disabled on this site by an administrator.', 'ai-site-connector' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * rest_post_dispatch filter: turn a WP_Error into the WP_REST_Response
	 * core's dispatch() would have built from it. Outside the batch route
	 * the value is always a response already, so this changes nothing.
	 *
	 * @param mixed $result Response, or a WP_Error from a batch sub-request's rest_pre_dispatch.
	 * @return mixed
	 */
	public static function error_to_rest_response( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		if ( function_exists( 'rest_convert_error_to_response' ) ) {
			return rest_convert_error_to_response( $result );
		}
		// WordPress 5.6 has no public converter; mirror its error envelope.
		$data   = $result->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		return new WP_REST_Response(
			array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
				'data'    => $data,
			),
			$status
		);
	}

	public static function is_read_only() {
		return (bool) get_option( self::READ_ONLY_OPTION, false );
	}

	/**
	 * Can the current (authenticated) user execute the named tool?
	 *
	 * Order of evaluation:
	 *   1. Tool exists in catalog — unknown tools always denied.
	 *   2. Read-only mode — non-read tools denied.
	 *   3. WP capability check — uses the catalog's wp_cap.
	 *   4. Tool whitelist setting — must be enabled.
	 *   5. Filter override — site owners can extend.
	 *
	 * @param string $tool    Tool slug from the catalog.
	 * @param array  $context Optional context (object_id, etc.) passed to filter.
	 * @return bool
	 */
	public static function can( $tool, $context = array() ) {
		$catalog = self::catalog();
		if ( ! isset( $catalog[ $tool ] ) ) {
			return false;
		}

		$meta    = $catalog[ $tool ];
		$is_read = 'read' === $meta['category'];

		if ( self::is_disabled() ) {
			// Not filterable: the switch must not be overridable by a snippet.
			return false;
		}

		if ( self::is_read_only() && ! $is_read ) {
			return self::apply_filter( $tool, false, $context, 'read_only_mode' );
		}

		if ( ! empty( $meta['wp_cap'] ) && ! current_user_can( $meta['wp_cap'] ) ) {
			return self::apply_filter( $tool, false, $context, 'wp_cap' );
		}

		$enabled = self::get_all();
		$allowed = ! empty( $enabled[ $tool ]['enabled'] );

		return self::apply_filter( $tool, $allowed, $context, $allowed ? 'allowed' : 'whitelist_off' );
	}

	/**
	 * Hard guard for REST/CLI callers. Returns true when allowed; returns a
	 * WP_Error 403 (rest_forbidden_tool) when denied. The reason code in
	 * the error data is machine-parseable.
	 *
	 * @param string $tool
	 * @param array  $context
	 * @return true|WP_Error
	 */
	public static function require_permission( $tool, $context = array() ) {
		$catalog = self::catalog();
		if ( ! isset( $catalog[ $tool ] ) ) {
			return new WP_Error(
				'rest_forbidden_tool',
				/* translators: %s: tool slug */
				sprintf( __( 'Unknown tool: %s', 'ai-site-connector' ), $tool ),
				array( 'status' => 400, 'reason' => 'unknown_tool' )
			);
		}

		$reason = self::gate_reason( $tool );
		if ( 'allowed' !== $reason ) {
			return self::denied( $tool, $reason, self::gate_message( $reason ) );
		}

		/** This filter mirrors the one in can() so a programmatic deny still wins. */
		$ok = (bool) apply_filters( 'ai_site_connector_can_execute_tool', true, $tool, $context );
		if ( ! $ok ) {
			return self::denied( $tool, 'filter_override', __( 'Tool refused by ai_site_connector_can_execute_tool filter.', 'ai-site-connector' ) );
		}

		return true;
	}

	/**
	 * Why the tool gate allows or refuses a user, before the
	 * ai_site_connector_can_execute_tool filter. Writes nothing, so the
	 * access preview (#124) can ask on behalf of another user.
	 *
	 * @param string       $tool Tool slug from the catalog (must exist).
	 * @param WP_User|null $user User to evaluate; null means the current user.
	 * @return string allowed, connector_disabled, read_only_mode, wp_cap or whitelist_off.
	 */
	public static function gate_reason( $tool, $user = null ) {
		$catalog = self::catalog();
		$meta    = $catalog[ $tool ];

		if ( self::is_disabled() ) {
			return 'connector_disabled';
		}
		if ( self::is_read_only() && 'read' !== $meta['category'] ) {
			return 'read_only_mode';
		}
		if ( ! empty( $meta['wp_cap'] ) ) {
			$has_cap = null === $user ? current_user_can( $meta['wp_cap'] ) : user_can( $user, $meta['wp_cap'] );
			if ( ! $has_cap ) {
				return 'wp_cap';
			}
		}
		$enabled = self::get_all();
		return empty( $enabled[ $tool ]['enabled'] ) ? 'whitelist_off' : 'allowed';
	}

	/**
	 * Message for a gate_reason() denial.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function gate_message( $reason ) {
		switch ( $reason ) {
			case 'connector_disabled':
				return __( 'AI Site Connector is disabled on this site by an administrator.', 'ai-site-connector' );
			case 'read_only_mode':
				return __( 'Site is in read-only mode for AI tools.', 'ai-site-connector' );
			case 'wp_cap':
				return __( 'Authenticated user lacks the WordPress capability for this tool.', 'ai-site-connector' );
			case 'whitelist_off':
				return __( 'This tool is disabled in the AI Site Connector permission settings.', 'ai-site-connector' );
		}
		return '';
	}

	/**
	 * Do the kill switch and read-only mode also cover AI credentials on
	 * WordPress core routes and XML-RPC? Default on; the Permissions tab
	 * turns it off.
	 *
	 * @return bool
	 */
	public static function switches_cover_core() {
		return (bool) get_option( self::CORE_SWITCHES_OPTION, 1 );
	}

	/**
	 * Is this Application Password an "AI credential": minted by this plugin
	 * (app_id ai-site-connector) or belonging to an AI Site Operator user?
	 *
	 * @param WP_User|int $user   User the password belongs to.
	 * @param string      $app_id The password's app_id ('' when none).
	 * @return bool
	 */
	public static function is_ai_credential( $user, $app_id ) {
		if ( ! ( $user instanceof WP_User ) ) {
			$user = get_userdata( (int) $user );
		}
		$is_ai = self::PLUGIN_APP_ID === (string) $app_id
			|| ( $user instanceof WP_User && in_array( AI_SITE_CONNECTOR_OPERATOR_ROLE, (array) $user->roles, true ) );
		/**
		 * Filter whether an Application Password counts as an AI credential,
		 * which the kill switch and read-only mode also apply to on core
		 * REST routes and XML-RPC.
		 *
		 * @param bool         $is_ai  Default decision.
		 * @param WP_User|false $user  User the password belongs to.
		 * @param string       $app_id The password's app_id.
		 */
		return (bool) apply_filters( 'ai_site_connector_is_ai_credential', $is_ai, $user, (string) $app_id );
	}

	/**
	 * app_id of one stored Application Password ('' when unknown).
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Password UUID.
	 * @return string
	 */
	public static function credential_app_id( $user_id, $uuid ) {
		if ( '' === (string) $uuid || ! class_exists( 'WP_Application_Passwords' ) ) {
			return '';
		}
		$item = WP_Application_Passwords::get_user_application_password( (int) $user_id, (string) $uuid );
		return is_array( $item ) ? (string) $item['app_id'] : '';
	}

	/**
	 * Does the kill switch or read-only mode refuse this AI credential on a
	 * route outside the plugin namespace? Writes nothing.
	 *
	 * @param WP_User|int $user   User the password belongs to.
	 * @param string      $app_id The password's app_id.
	 * @param string      $method HTTP method (XML-RPC is always POST).
	 * @param bool|null   $is_ai  Whether the caller is an AI client; null to decide from the password (is_ai_credential()).
	 * @return string allowed, not_covered, connector_disabled or read_only_mode.
	 */
	public static function core_switch_reason( $user, $app_id, $method, $is_ai = null ) {
		$disabled  = self::is_disabled();
		$read_only = self::is_read_only();
		if ( ! $disabled && ! $read_only ) {
			return 'allowed';
		}
		if ( ! self::switches_cover_core() || ! ( null === $is_ai ? self::is_ai_credential( $user, $app_id ) : $is_ai ) ) {
			return 'not_covered';
		}
		if ( $disabled ) {
			return 'connector_disabled';
		}
		return in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ? 'allowed' : 'read_only_mode';
	}

	/**
	 * Refuse an AI credential on a core REST route or over XML-RPC while the
	 * connector is disabled, or on a non-read method while read-only mode is
	 * on (SEC2-01). Plugin-namespace routes are left to their own gates.
	 *
	 * @param WP_User|int $user    User the password belongs to.
	 * @param string      $uuid    Password UUID.
	 * @param string      $app_id  The password's app_id.
	 * @param string      $route   Route ('/xmlrpc.php' outside REST).
	 * @param string      $method  HTTP method.
	 * @param string      $channel Audit label: 'rest' or 'xmlrpc'.
	 * @param bool|null   $is_ai   Whether the caller is an AI client; null to decide from the password.
	 * @return true|WP_Error
	 */
	public static function check_core_switches( $user, $uuid, $app_id, $route, $method, $channel = 'rest', $is_ai = null ) {
		$route = (string) $route;
		$ns    = '/' . strtolower( AI_SITE_CONNECTOR_REST_NAMESPACE );
		if ( 'rest' === $channel && 0 === strpos( strtolower( untrailingslashit( $route ) ) . '/', $ns . '/' ) ) {
			return true;
		}
		$reason = self::core_switch_reason( $user, $app_id, $method, $is_ai );
		if ( 'connector_disabled' !== $reason && 'read_only_mode' !== $reason ) {
			return true;
		}
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'ai_credential_blocked',
				array(
					'tool'    => $channel,
					'status'  => 'denied',
					'summary' => sprintf( 'AI credential refused (%s): method=%s route=%s.', $reason, strtoupper( (string) $method ), $route ),
					'meta'    => array(
						'reason' => $reason,
						'route'  => $route,
						'method' => strtoupper( (string) $method ),
						'uuid'   => (string) $uuid,
						'auth'   => '' === (string) $uuid ? 'oauth2_bearer' : 'application_password',
					),
				)
			);
		}
		if ( 'connector_disabled' === $reason ) {
			return new WP_Error(
				'ai_site_connector_disabled',
				__( 'AI Site Connector is disabled on this site by an administrator, which also blocks this AI credential on WordPress core routes and XML-RPC.', 'ai-site-connector' ),
				array( 'status' => 503, 'reason' => $reason )
			);
		}
		return new WP_Error(
			'ai_site_connector_read_only',
			__( 'Site is in read-only mode for AI tools, which also blocks this AI credential from changing content through WordPress core routes and XML-RPC.', 'ai-site-connector' ),
			array( 'status' => 403, 'reason' => $reason )
		);
	}

	/**
	 * REST side of check_core_switches() for the current request.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * An OAuth Bearer AI client (is_bearer_ai_request()) counts as an AI
	 * credential here too (R21SEC-01).
	 *
	 * @return true|null|WP_Error Null when the request is neither App-Password nor OAuth Bearer AI authenticated.
	 */
	public static function require_core_switches( $route, $method ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			return null;
		}
		$uuid = AI_Site_Connector_App_Password_Resolver::current_uuid();
		$user = wp_get_current_user();
		if ( ! $user->ID ) {
			return null;
		}
		if ( ! $uuid ) {
			return self::is_bearer_ai_request() ? self::check_core_switches( $user, '', '', $route, $method, 'rest', true ) : null;
		}
		$app_id = AI_Site_Connector_App_Password_Resolver::current_app_id();
		return self::check_core_switches( $user, $uuid, $app_id, $route, $method, 'rest' );
	}

	/**
	 * Capabilities an AI client never holds (R38SEC-01) unless the
	 * ai_site_connector_allow_ai_unfiltered_html filter allows them. Core
	 * maps edit_css (custom CSS in global styles and the custom_css post
	 * type) to unfiltered_html, but this filter sees the name that was
	 * asked for, so it is listed too (R58SEC-02).
	 */
	const AI_FILTERED_CAPS = array( 'unfiltered_html', 'unfiltered_upload', 'edit_css' );

	/**
	 * Re-entry guard for drop_unfiltered_caps_for_ai(): deciding whether
	 * this is an AI client runs filters that may check capabilities too.
	 *
	 * @var bool
	 */
	private static $checking_unfiltered_caps = false;

	/**
	 * map_meta_cap filter (R38SEC-01): an AI client (is_ai_request(): an AI
	 * credential or an OAuth Bearer AI client) does not get unfiltered_html,
	 * unfiltered_upload or edit_css for its own user, even on an
	 * Administrator or a super admin. Without unfiltered_html core's kses filters run on
	 * every post, block, widget and comment it saves (REST, XML-RPC and
	 * this plugin's tools alike), so it cannot store a script that runs
	 * with a human admin's cookies and nonces when they preview or edit
	 * the content, and from there switch the connector off or mint
	 * credentials. Without edit_css it cannot store site-wide custom CSS
	 * that restyles, hides or overlays content (R58SEC-02). Only the signed-in user's own checks are changed, and
	 * only once that user is resolved, so asking never resolves it early.
	 *
	 * @param mixed    $caps    Primitive capabilities core requires (string[]).
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param array    $args    Extra arguments.
	 * @return mixed The capabilities, or array( 'do_not_allow' ).
	 */
	public static function drop_unfiltered_caps_for_ai( $caps, $cap = '', $user_id = 0, $args = array() ) {
		unset( $args );
		if ( self::$checking_unfiltered_caps || ! is_array( $caps ) || ! in_array( (string) $cap, self::AI_FILTERED_CAPS, true ) ) {
			return $caps;
		}
		$current = isset( $GLOBALS['current_user'] ) && $GLOBALS['current_user'] instanceof WP_User ? (int) $GLOBALS['current_user']->ID : 0;
		if ( 0 === $current || (int) $user_id !== $current ) {
			return $caps;
		}
		self::$checking_unfiltered_caps = true;
		try {
			$is_ai = self::is_ai_request();
			/**
			 * Filters whether an AI client (an AI credential or an OAuth
			 * Bearer AI client) keeps unfiltered_html, unfiltered_upload or
			 * edit_css when its user has it (R38SEC-01, R58SEC-02). Default false: kses runs
			 * on what AI clients save, so they cannot store scripts that
			 * run in a human admin's browser.
			 *
			 * @param bool   $allow   Whether to keep the capability.
			 * @param string $cap     unfiltered_html, unfiltered_upload or edit_css.
			 * @param int    $user_id Signed-in user.
			 */
			$allow = $is_ai && true === apply_filters( 'ai_site_connector_allow_ai_unfiltered_html', false, (string) $cap, (int) $user_id );
		} finally {
			self::$checking_unfiltered_caps = false;
		}
		return ( $is_ai && ! $allow ) ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * rest_pre_dispatch filter (R38SEC-01 review): turn kses on for an AI
	 * client whose user was set before it could be recognised as one (an
	 * OAuth or JWT plugin that signs it in at init, before REST_REQUEST is
	 * defined), where core's kses_init() on set_current_user found
	 * unfiltered_html. The same goes for the filters that strip block custom
	 * CSS without edit_css (R58SEC-02). Runs once per request and per batch
	 * sub-request; does nothing when both are already on or the client is
	 * not AI.
	 *
	 * @param mixed $result Response to short-circuit with, or null.
	 * @return mixed Unchanged.
	 */
	public static function refresh_kses_for_ai( $result ) {
		$kses_off = function_exists( 'kses_init' ) && false === has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		// Core strips block custom CSS with filters of its own, set up apart
		// from kses_init() (WordPress 7.0+, R58SEC-02).
		$css_off = function_exists( 'wp_custom_css_kses_init' ) && false === has_filter( 'content_save_pre', 'wp_strip_custom_css_from_blocks' );
		if ( ( ! $kses_off && ! $css_off ) || ! self::is_ai_request() ) {
			return $result;
		}
		if ( $kses_off && ! current_user_can( 'unfiltered_html' ) ) {
			kses_init();
			if ( function_exists( '_wp_footnotes_kses_init' ) ) {
				_wp_footnotes_kses_init();
			}
		}
		if ( $css_off && ! current_user_can( 'edit_css' ) ) {
			wp_custom_css_kses_init();
		}
		return $result;
	}

	/**
	 * Post fields core's kses filters run on when a post is saved.
	 */
	const AI_KSES_POST_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' );

	/**
	 * wp_insert_post_data and wp_insert_attachment_data filter (R38SEC-01
	 * review, R40QA-01): when an AI client updates a post or attachment,
	 * wp_update_post() merges the stored post into the update and re-saves
	 * every field through kses, so a title-only (or status, or excerpt)
	 * change would strip a human admin's iframes and scripts from content
	 * (or a media caption or description) the client never sent. A field whose submitted
	 * value equals the stored one keeps the stored value as it is; any
	 * field the client changed is still filtered.
	 *
	 * Core then saves a revision of that post (R42QA-01):
	 * _wp_put_post_revision() inserts a new 'revision' post with no ID, so
	 * kses filters it as a fresh insert and the revision row would lose the
	 * markup the post row just kept. For an AI insert of a revision, a
	 * field equal to the parent's stored value keeps that value as it is
	 * (and post_content keeps the parent's unchanged blocks); anything else,
	 * such as an autosave of new content, is still filtered.
	 *
	 * @param mixed $data                Slashed, sanitized post data.
	 * @param mixed $postarr             Slashed, sanitized post array.
	 * @param mixed $unsanitized_postarr Slashed post array before sanitizing.
	 * @param bool  $update              Whether this updates an existing post
	 *                                   (passed by core since 6.0 only).
	 * @return mixed The post data.
	 */
	public static function keep_unchanged_fields_for_ai( $data, $postarr = array(), $unsanitized_postarr = array(), $update = false ) {
		unset( $postarr );
		// Core passes $update only since WordPress 6.0; on 5.6-5.9 the filter
		// gets three arguments, so an update is told by the post ID instead.
		$is_update = func_num_args() >= 4 ? (bool) $update : ( is_array( $unsanitized_postarr ) && ! empty( $unsanitized_postarr['ID'] ) );
		if ( ! is_array( $data ) || ! is_array( $unsanitized_postarr ) ) {
			return $data;
		}
		$is_revision = ! $is_update && empty( $unsanitized_postarr['ID'] )
			&& isset( $data['post_type'] ) && 'revision' === $data['post_type']
			&& ! empty( $data['post_parent'] );
		if ( ! self::is_ai_request() ) {
			return $data;
		}
		if ( ! $is_revision && ( ! $is_update || empty( $unsanitized_postarr['ID'] ) ) ) {
			return self::limit_new_post_css( $data, $unsanitized_postarr );
		}
		$stored = get_post( $is_revision ? (int) $data['post_parent'] : (int) $unsanitized_postarr['ID'] );
		if ( ! $stored instanceof WP_Post ) {
			return self::limit_new_post_css( $data, $unsanitized_postarr );
		}
		foreach ( self::AI_KSES_POST_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $data ) || ! isset( $unsanitized_postarr[ $field ] ) || ! is_string( $unsanitized_postarr[ $field ] ) ) {
				continue;
			}
			$old = (string) $stored->$field;
			$new = wp_unslash( $unsanitized_postarr[ $field ] );
			if ( $new === $old ) {
				$data[ $field ] = wp_slash( $old );
			} elseif ( 'post_content' === $field ) {
				// Global styles are JSON that core sanitizes by key; the
				// markup rules would rebuild it from the unsanitized
				// submission (R58SEC-02).
				$filtered = (string) wp_unslash( $data[ $field ] );
				$kept     = 'wp_global_styles' === $stored->post_type
					? self::keep_unchanged_css_for_ai( $old, $new, $filtered )
					: self::filter_content_for_ai( $old, $new, $filtered );
				if ( null !== $kept && $kept !== $filtered ) {
					$data[ $field ] = wp_slash( $kept );
				}
			} elseif ( 'post_content_filtered' === $field && self::strips_block_css() ) {
				$data[ $field ] = wp_slash( self::limit_block_css( (string) wp_unslash( $data[ $field ] ), self::stored_block_css( $old ) ) );
			}
		}
		return $data;
	}

	/**
	 * Block custom CSS in a post an AI client creates (R58SEC-02): none is
	 * stored yet, so none is kept, except what the theme's own file holds
	 * for a template or template part the client customizes for the first
	 * time.
	 *
	 * @param array $data                Slashed, sanitized post data.
	 * @param array $unsanitized_postarr Slashed post array before sanitizing.
	 * @return array The post data.
	 */
	private static function limit_new_post_css( array $data, array $unsanitized_postarr ) {
		if ( ! self::strips_block_css() ) {
			return $data;
		}
		foreach ( array( 'post_content', 'post_content_filtered' ) as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] ) || '' === $data[ $field ] ) {
				continue;
			}
			$filtered = (string) wp_unslash( $data[ $field ] );
			$old      = '';
			$type     = isset( $data['post_type'] ) ? $data['post_type'] : '';
			if ( 'post_content' === $field && in_array( $type, array( 'wp_template', 'wp_template_part' ), true ) && ! empty( $data['post_name'] ) && function_exists( 'get_block_file_template' ) ) {
				$template = get_block_file_template( get_stylesheet() . '//' . $data['post_name'], $type );
				$old      = $template instanceof WP_Block_Template ? (string) $template->content : '';
			}
			$new = isset( $unsanitized_postarr[ $field ] ) && is_string( $unsanitized_postarr[ $field ] ) ? (string) wp_unslash( $unsanitized_postarr[ $field ] ) : $filtered;
			$out = self::keep_unchanged_block_css( $old, $new, $filtered );
			if ( $out !== $filtered ) {
				$data[ $field ] = wp_slash( $out );
			}
		}
		return $data;
	}

	/**
	 * widget_update_callback filter (R58SEC-02): the block custom CSS rule
	 * for the content of a block widget an AI client saves.
	 *
	 * @param mixed $instance     Settings about to be saved, or false.
	 * @param mixed $new_instance Submitted settings.
	 * @param mixed $old_instance Stored settings.
	 * @return mixed The settings.
	 */
	public static function limit_widget_css_for_ai( $instance, $new_instance = array(), $old_instance = array() ) {
		unset( $new_instance );
		if ( ! is_array( $instance ) || ! isset( $instance['content'] ) || ! is_string( $instance['content'] ) || ! self::is_ai_request() || ! self::strips_block_css() ) {
			return $instance;
		}
		$old                 = is_array( $old_instance ) && isset( $old_instance['content'] ) && is_string( $old_instance['content'] ) ? $old_instance['content'] : '';
		$instance['content'] = self::limit_block_css( $instance['content'], self::stored_block_css( $old ) );
		return $instance;
	}

	/**
	 * What is stored when an AI client changes post_content: unchanged
	 * markup as it was (keep_unchanged_blocks_for_ai()), then the block
	 * custom CSS rule on the result, whichever way it was built. Every path
	 * that computes the stored value goes through here (R58SEC-02).
	 *
	 * The result comes back unchanged when it is saved again over the same
	 * stored content: the content tools save the value they planned, and
	 * revert the write when something else was stored. One pass is not
	 * always enough for that: a script-only block that kses empties is
	 * written in its self-closing form by the next pass.
	 *
	 * @param string $old      Stored post_content (raw).
	 * @param string $new      Submitted post_content (unslashed).
	 * @param string $filtered What core's save filters left of it (unslashed).
	 * @return string Content to store.
	 */
	public static function filter_content_for_ai( $old, $new, $filtered ) {
		$strips = self::strips_block_css();
		$kept   = self::keep_unchanged_blocks_for_ai( $old, $new );
		if ( null === $kept ) {
			return $strips ? self::keep_unchanged_block_css( $old, $new, $filtered ) : $filtered;
		}
		$stored = $strips ? self::stored_block_css( $old ) : array();
		$out    = $strips ? self::limit_block_css( $kept, $stored ) : $kept;
		for ( $pass = 1; $pass < self::MAX_FILTER_PASSES && $out !== $new && $out !== $old; ++$pass ) {
			$new = $out;
			$out = (string) self::keep_unchanged_blocks_for_ai( $old, $new );
			$out = $strips ? self::limit_block_css( $out, $stored ) : $out;
		}
		return $out;
	}

	/**
	 * Most passes filter_content_for_ai() makes over one submission. Two or
	 * three settle it; the cap only bounds the work.
	 */
	const MAX_FILTER_PASSES = 10;

	/**
	 * Is block custom CSS (the style.css block attribute, WordPress 7.0+)
	 * withheld from the current user?
	 *
	 * @return bool
	 */
	private static function strips_block_css() {
		return function_exists( 'wp_strip_custom_css_from_blocks' ) && class_exists( 'WP_Block_Parser' ) && ! current_user_can( 'edit_css' );
	}

	/**
	 * Core's filters already dropped all block custom CSS from $filtered:
	 * when the submission still holds stored CSS, start again from the
	 * submission and drop only the rest.
	 *
	 * @param string $old      Stored content.
	 * @param string $new      Submitted content.
	 * @param string $filtered What core's save filters left of it.
	 * @return string
	 */
	private static function keep_unchanged_block_css( $old, $new, $filtered ) {
		$stored = self::stored_block_css( $old );
		if ( array() !== $stored['css'] ) {
			$out = false === has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ? $new : self::kses_fragment( $new );
			$out = self::limit_block_css( $out, $stored );
			if ( array() !== self::blocks_with_css( $out ) ) {
				return $out;
			}
		}
		return self::limit_block_css( $filtered, array( 'css' => array(), 'alias' => array(), 'exact' => array() ) );
	}

	/**
	 * The block custom CSS stored content holds.
	 *
	 * @param string $content Stored content.
	 * @return array{css:array<string,array{left:int,css:array<string,array{0:array<int,int|string>,1:mixed}>}>,alias:array<string,string>,exact:array<string,bool>} Per block name and CSS: how many blocks hold it; the same after kses rewrote the CSS (it escapes & and >); and the delimiters with the markup that follows them.
	 */
	private static function stored_block_css( $content ) {
		$stored = array( 'css' => array(), 'alias' => array(), 'exact' => array() );
		foreach ( self::blocks_with_css( (string) $content ) as $block ) {
			$key = $block['key'];
			if ( ! isset( $stored['css'][ $key ] ) ) {
				$stored['css'][ $key ]   = array( 'left' => 0, 'css' => $block['css'] );
				$stored['alias'][ $key ] = $key;
				foreach ( self::blocks_with_css( self::kses_fragment( $block['token'] ) ) as $after ) {
					if ( ! isset( $stored['alias'][ $after['key'] ] ) ) {
						$stored['alias'][ $after['key'] ] = $key;
					}
				}
			}
			++$stored['css'][ $key ]['left'];
			$stored['exact'][ $block['exact'] ] = true;
		}
		return $stored;
	}

	/**
	 * The one block custom CSS rule for AI clients (R58SEC-02): a block
	 * keeps its CSS only when a stored block of the same type holds exactly
	 * that CSS, for at most as many blocks as hold it. Blocks the client
	 * left as they were come first, so a new block never takes the CSS of
	 * one that is still there. All other CSS is removed. Runs on the final
	 * content, after kses, so no rebuild step can put CSS back or join
	 * pieces into a block delimiter unseen.
	 *
	 * @param string $content Content about to be stored (unslashed).
	 * @param array  $stored  From stored_block_css().
	 * @return string
	 */
	private static function limit_block_css( $content, array $stored ) {
		$blocks = self::blocks_with_css( $content );
		$keep   = array();
		foreach ( array( true, false ) as $exact ) {
			foreach ( $blocks as $i => $block ) {
				if ( isset( $keep[ $i ] ) || ! isset( $stored['alias'][ $block['key'] ] ) || ( $exact && ! isset( $stored['exact'][ $block['exact'] ] ) ) ) {
					continue;
				}
				$key = $stored['alias'][ $block['key'] ];
				if ( $stored['css'][ $key ]['left'] > 0 ) {
					--$stored['css'][ $key ]['left'];
					$keep[ $i ] = $key;
				}
			}
		}
		$out = '';
		$at  = 0;
		foreach ( $blocks as $i => $block ) {
			if ( isset( $keep[ $i ] ) && $keep[ $i ] === $block['key'] ) {
				continue;
			}
			$attrs = $block['attrs'];
			$style = $block['style'];
			if ( isset( $keep[ $i ] ) ) {
				// kses escaped the stored CSS: put it back as stored.
				foreach ( $stored['css'][ $keep[ $i ] ]['css'] as $entry ) {
					$style = self::set_nested( $style, $entry[0], $entry[1] );
				}
			}
			if ( array() === $style ) {
				unset( $attrs['style'] );
			} else {
				$attrs['style'] = $style;
			}
			// The attributes run from the first { to the last } of the
			// delimiter, as in core's wp_strip_custom_css_from_blocks().
			$from = strcspn( $block['token'], '{' );
			$to   = (int) strrpos( $block['token'], '}' ) + 1;
			$json = array() === $attrs ? '' : serialize_block_attributes( $attrs );
			$out .= substr( $content, $at, $block['start'] - $at ) . substr( $block['token'], 0, $from ) . $json . ( '' === $json ? ltrim( substr( $block['token'], $to ) ) : substr( $block['token'], $to ) );
			$at   = $block['start'] + strlen( $block['token'] );
		}
		return $out . substr( $content, $at );
	}

	/**
	 * Every block delimiter in $content whose style attribute holds custom
	 * CSS, in one pass over core's own block tokens.
	 *
	 * @param string $content Unslashed content.
	 * @return array<int,array{key:string,css:array<string,array{0:array<int,int|string>,1:mixed}>,exact:string,token:string,start:int,attrs:array,style:array}>
	 */
	private static function blocks_with_css( $content ) {
		$found = array();
		if ( false === strpos( $content, '<!--' ) ) {
			return $found;
		}
		$parser           = new WP_Block_Parser();
		$parser->document = $content;
		$parser->offset   = 0;
		$length           = strlen( $content );
		$last             = -1;
		while ( $parser->offset < $length ) {
			list( $type, $name, $attrs, $start, $size ) = $parser->next_token();
			$end = 'no-more-tokens' === $type ? $length : (int) $start;
			if ( $last >= 0 ) {
				// The delimiter and the markup up to the next one.
				$found[ $last ]['exact'] = substr( $content, $found[ $last ]['start'], $end - $found[ $last ]['start'] );
				$last                    = -1;
			}
			if ( 'no-more-tokens' === $type ) {
				break;
			}
			$parser->offset = (int) $start + (int) $size;
			if ( 'block-closer' === $type || ! is_array( $attrs ) || ! isset( $attrs['style'] ) || ! is_array( $attrs['style'] ) ) {
				continue;
			}
			$css   = array();
			$style = self::split_style_css( $attrs['style'], $css );
			if ( array() === $css ) {
				continue;
			}
			ksort( $css );
			$token   = substr( $content, (int) $start, (int) $size );
			$last    = count( $found );
			$found[] = array(
				'key'   => $name . ' ' . wp_json_encode( $css ),
				'css'   => $css,
				'exact' => $token,
				'token' => $token,
				'start' => (int) $start,
				'attrs' => $attrs,
				'style' => $style,
			);
		}
		return $found;
	}

	/**
	 * Take the css values out of a style attribute, at any depth (core nests
	 * them under states such as :hover and breakpoints).
	 *
	 * @param array $style Style attribute, or a node of it.
	 * @param array $css   Path and value of each css found, by reference.
	 * @param array $path  Keys that lead to $style.
	 * @return array The style without css, and without nodes that held only css.
	 */
	private static function split_style_css( array $style, array &$css, array $path = array() ) {
		foreach ( $style as $key => $value ) {
			$here = array_merge( $path, array( $key ) );
			if ( 'css' === $key ) {
				$css[ (string) wp_json_encode( $here ) ] = array( $here, $value );
				unset( $style[ $key ] );
			} elseif ( is_array( $value ) && array() !== $value ) {
				$style[ $key ] = self::split_style_css( $value, $css, $here );
				if ( array() === $style[ $key ] ) {
					unset( $style[ $key ] );
				}
			}
		}
		return $style;
	}

	/**
	 * Set a value at a path of nested array keys.
	 *
	 * @param array             $node  Array.
	 * @param array<int,int|string> $path  Keys.
	 * @param mixed             $value Value.
	 * @return array
	 */
	private static function set_nested( array $node, array $path, $value ) {
		$key = array_shift( $path );
		if ( array() === $path ) {
			$node[ $key ] = $value;
		} else {
			$node[ $key ] = self::set_nested( isset( $node[ $key ] ) && is_array( $node[ $key ] ) ? $node[ $key ] : array(), $path, $value );
		}
		return $node;
	}

	/**
	 * Global styles edits (R58SEC-02): core's global-styles route saves
	 * settings and styles as one JSON document, and without edit_css core
	 * drops every custom CSS string from it, so an AI client that changes a
	 * color would delete a human admin's CSS. A css value equal to the one
	 * stored at the same place is put back; one the client added or changed
	 * stays removed.
	 *
	 * @param string $old      Stored post_content (raw JSON).
	 * @param string $new      Submitted post_content (unslashed JSON).
	 * @param string $filtered What core's filters left of it (unslashed JSON).
	 * @return string|null Rebuilt JSON, or null to leave core's result alone.
	 */
	private static function keep_unchanged_css_for_ai( $old, $new, $filtered ) {
		$old = json_decode( $old, true );
		$new = json_decode( $new, true );
		$out = json_decode( $filtered, true );
		if ( ! is_array( $out ) || ! isset( $old['styles'], $new['styles'] ) || ! is_array( $old['styles'] ) || ! is_array( $new['styles'] ) ) {
			return null;
		}
		$before = isset( $out['styles'] ) && is_array( $out['styles'] ) ? $out['styles'] : array();
		$styles = self::restore_unchanged_css( $old['styles'], $new['styles'], $before );
		if ( $styles === $before ) {
			return null;
		}
		$out['styles'] = $styles;
		// Core's own flags for this document: no raw <, > or &.
		$json = wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
		return is_string( $json ) ? $json : null;
	}

	/**
	 * Copy into $out each css string that $old and $new hold at the same
	 * place and $out lost.
	 *
	 * @param array $old Stored styles node.
	 * @param array $new Submitted styles node.
	 * @param array $out Filtered styles node.
	 * @return array The filtered node with unchanged css put back.
	 */
	private static function restore_unchanged_css( array $old, array $new, array $out ) {
		foreach ( $new as $key => $value ) {
			if ( ! isset( $old[ $key ] ) ) {
				continue;
			}
			if ( 'css' === $key && is_string( $value ) && $value === $old[ $key ] ) {
				$out[ $key ] = $value;
			} elseif ( is_array( $value ) && is_array( $old[ $key ] ) ) {
				$child = self::restore_unchanged_css( $old[ $key ], $value, isset( $out[ $key ] ) && is_array( $out[ $key ] ) ? $out[ $key ] : array() );
				if ( array() !== $child ) {
					$out[ $key ] = $child;
				}
			}
		}
		return $out;
	}

	/**
	 * Partial content edits (R38SEC-01 review D3): an AI client that changes
	 * one block (wp_edit_block and the other partial content tools) sends
	 * the whole post_content back, so kses would strip a human admin's
	 * iframes and scripts from every block the client never touched. A
	 * block whose serialized form is identical to a block already stored
	 * in the post keeps its stored markup as it is; every other block, and
	 * any markup around inner blocks of a changed block, still runs
	 * through kses. Callers use filter_content_for_ai(), which also applies
	 * the block custom CSS rule to the result (R58SEC-02).
	 *
	 * Classic (non-block) content (R38SEC-01 review D4) is handled by
	 * keep_unchanged_markup_for_ai() instead.
	 *
	 * Returns null (leave core's kses result alone) when kses is off or
	 * when the stored content holds nothing kses would strip.
	 *
	 * @param string $old Stored post_content (raw).
	 * @param string $new Submitted post_content (unslashed).
	 * @return string|null Rebuilt content, or null.
	 */
	public static function keep_unchanged_blocks_for_ai( $old, $new ) {
		if ( false === has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
			return null;
		}
		$old = (string) $old;
		$new = (string) $new;
		if ( self::kses_fragment( $old ) === $old ) {
			return null;
		}
		if ( ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_block' ) || ! has_blocks( $old ) || ! has_blocks( $new ) ) {
			return self::keep_unchanged_markup_for_ai( $old, $new );
		}
		$known = array();
		self::collect_serialized_blocks( parse_blocks( $old ), $known );
		$out = '';
		foreach ( parse_blocks( $new ) as $block ) {
			$out .= self::filter_block_for_ai( $block, $known );
		}
		return $out;
	}

	/**
	 * Same split as core's wp_kses_split(): comments, tags and stray '>'
	 * are delimiters, text between them is left alone by kses.
	 */
	const KSES_TOKEN_PATTERN = '%(<!--.*?(?:-->|$)|<[^>]*(?:>|$)|>)%';

	/**
	 * Elements whose body a browser reads as text (code, not markup) up to
	 * the matching end tag: a stored one is kept or filtered as a whole, so
	 * an AI client cannot keep an admin's <script> tags and put its own
	 * code between them. A <plaintext> body never ends.
	 */
	const RAW_TEXT_ELEMENTS = 'script|style|iframe|noscript|noembed|noframes|xmp|textarea|title|plaintext';

	/**
	 * Classic content (R38SEC-01 review D4): an AI client that changes a
	 * word in a classic (non-block) post sends the whole post_content back,
	 * so kses would strip a human admin's iframes and scripts it never
	 * touched. The submitted content is split the way kses splits it; a
	 * run of tokens that kses would alter in the stored content (a whole
	 * <script>...</script> or <iframe>...</iframe> element, or one tag
	 * such as <p onclick="...">) is kept as stored when the submission
	 * holds it byte for byte at a token boundary, at most as many times as
	 * it is stored. Everything else, including any tag the client added or
	 * changed and the body of an element whose tags it kept, runs through
	 * kses.
	 *
	 * @param string $old Stored post_content (raw).
	 * @param string $new Submitted post_content (unslashed).
	 * @return string Rebuilt content.
	 */
	public static function keep_unchanged_markup_for_ai( $old, $new ) {
		$atoms  = self::unfiltered_atoms( self::kses_tokens( (string) $old ) );
		$tokens = self::kses_tokens( (string) $new );
		$count  = count( $tokens );
		$html   = implode( '', $tokens );
		// Byte offset of each token's start, and of the end of the content.
		$offset = array();
		$at     = 0;
		foreach ( $tokens as $k => $token ) {
			$offset[ $k ] = $at;
			$at          += strlen( $token );
		}
		$offset[ $count ] = $at;
		$out              = '';
		$run              = '';
		for ( $i = 0; $i < $count; ) {
			$found = 0;
			if ( isset( $atoms[ $tokens[ $i ] ] ) ) {
				// R41QA-01: one hash lookup per distinct stored run length
				// under this first token (longest first), not a scan of
				// every stored run. The key is only built when a stored run
				// with this many tokens and this many bytes is still left,
				// so a long run that is used up or changed does not copy a
				// long span at every later token. $group is a reference: a
				// copy would be separated, all of it, on every decrement.
				$group = &$atoms[ $tokens[ $i ] ];
				foreach ( $group['lens'] as $len ) {
					if ( $i + $len > $count ) {
						continue;
					}
					$bytes = $offset[ $i + $len ] - $offset[ $i ];
					if ( empty( $group['sizes'][ $len ][ $bytes ] ) ) {
						continue;
					}
					$key = substr( $html, $offset[ $i ], $bytes );
					if ( isset( $group['runs'][ $key ] ) && $group['runs'][ $key ]['left'] > 0
						&& array_slice( $tokens, $i, $len ) === $group['runs'][ $key ]['tokens'] ) {
						--$group['runs'][ $key ]['left'];
						--$group['sizes'][ $len ][ $bytes ];
						$found = $len;
						break;
					}
				}
				unset( $group );
			}
			if ( $found > 0 ) {
				// No kses call for the empty gap between two kept runs.
				$out .= ( '' === $run ? '' : self::kses_fragment( $run ) ) . substr( $html, $offset[ $i ], $offset[ $i + $found ] - $offset[ $i ] );
				$run  = '';
				$i   += $found;
			} else {
				$run .= $tokens[ $i ];
				++$i;
			}
		}
		return $out . self::kses_fragment( $run );
	}

	/**
	 * Split content into kses tokens (delimiters and the text between).
	 *
	 * @param string $html Unslashed markup.
	 * @return string[]
	 */
	private static function kses_tokens( $html ) {
		$parts = preg_split( self::KSES_TOKEN_PATTERN, $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? array_map( 'strval', $parts ) : array( $html );
	}

	/**
	 * Token runs of stored content that kses would alter, grouped by their
	 * first token. A run starts at a token kses alters and ends at the
	 * first token boundary where a browser, parsing the run from plain
	 * text, is back in plain text: kses splits a tag at its first '>', so
	 * a tag whose quoted attribute holds a '>' spans several tokens
	 * (R38SEC-01 review r5 D1), and a raw-text element such as <script>
	 * runs to its end tag. A run that never gets back to plain text is not
	 * kept at all, since anything after it would continue it.
	 *
	 * @param string[] $tokens Stored content tokens.
	 * @return array<string,array{lens:int[],sizes:array<int,array<int,int>>,runs:array<string,array{tokens:string[],left:int}>}> Per first token: the distinct run lengths in tokens, longest first; how many runs of each length in tokens and in bytes are left; and the runs keyed by their bytes.
	 */
	private static function unfiltered_atoms( $tokens ) {
		$atoms = array();
		$count = count( $tokens );
		$html  = implode( '', $tokens );
		// Offset of each token's end, and the token that ends there.
		$ends   = array();
		$starts = array();
		$at     = 0;
		foreach ( $tokens as $k => $token ) {
			$starts[ $k ] = $at;
			$at          += strlen( $token );
			$ends[ $at ]  = $k;
		}
		$clean = array();
		for ( $i = 0; $i < $count; ++$i ) {
			// R39QA-01: one kses call per distinct token, not per token.
			if ( ! isset( $clean[ $tokens[ $i ] ] ) ) {
				$clean[ $tokens[ $i ] ] = self::kses_fragment( $tokens[ $i ] ) === $tokens[ $i ];
			}
			if ( $clean[ $tokens[ $i ] ] ) {
				continue;
			}
			// R39QA-01: one scan from the run's start to the first token
			// boundary back in plain text, not a rescan of the growing run
			// for every token added to it.
			$stop = self::html_text_end( $html, $starts[ $i ], $ends );
			if ( $stop < 0 ) {
				break;
			}
			$end   = $ends[ $stop ];
			$first = $tokens[ $i ];
			// R41QA-01: runs keyed by their bytes, so a repeat is one hash
			// lookup, not a scan of every run under the same first token.
			// Both ends sit on token boundaries, and kses splits the same
			// bytes from a boundary the same way, so the bytes fix the
			// tokens.
			$bytes = $stop - $starts[ $i ];
			$len   = $end - $i + 1;
			$key   = substr( $html, $starts[ $i ], $bytes );
			if ( isset( $atoms[ $first ]['runs'][ $key ] ) ) {
				++$atoms[ $first ]['runs'][ $key ]['left'];
			} else {
				$atoms[ $first ]['runs'][ $key ] = array(
					'tokens' => array_slice( $tokens, $i, $len ),
					'left'   => 1,
				);
				$atoms[ $first ]['lens'][ $len ] = $len;
			}
			if ( ! isset( $atoms[ $first ]['sizes'][ $len ][ $bytes ] ) ) {
				$atoms[ $first ]['sizes'][ $len ][ $bytes ] = 0;
			}
			++$atoms[ $first ]['sizes'][ $len ][ $bytes ];
			$i = $end;
		}
		// Longest first, so a whole element wins over a shorter run.
		foreach ( $atoms as $first => $group ) {
			rsort( $group['lens'] );
			$atoms[ $first ]['lens'] = $group['lens'];
		}
		return $atoms;
	}

	/**
	 * The first token boundary in $ends, after $from, where a browser that
	 * parses $html from plain text (the HTML tokenizer's data state) at
	 * $from is back in plain text: not inside a tag, an attribute value, a
	 * comment, or a raw-text element body. A single forward scan (R39QA-01):
	 * the state at a boundary is the same as parsing only the markup up to
	 * it, since every look-ahead below that reaches past a boundary leaves
	 * the tokenizer outside plain text there.
	 *
	 * @param string          $html Markup.
	 * @param int             $from Offset to start parsing at.
	 * @param array<int,mixed> $ends Token end offsets, as keys.
	 * @return int Boundary offset, or -1 if the markup never gets back to plain text.
	 */
	private static function html_text_end( $html, $from, $ends ) {
		$len   = strlen( $html );
		$state = 'data';
		$name  = '';
		$end   = false;
		$raw   = '';
		$ws    = " \t\n\f\r";
		for ( $p = $from; $p < $len; ++$p ) {
			$c    = $html[ $p ];
			$back = false;
			switch ( $state ) {
				case 'data':
					if ( '<' === $c ) {
						$state = 'tag_open';
					}
					break;
				case 'raw':
					$close = 'script' === $raw ? self::script_end_tag( $html, $p ) : stripos( $html, '</' . $raw, $p );
					if ( false === $close ) {
						return -1;
					}
					$after = $close + 2 + strlen( $raw );
					if ( $after >= $len ) {
						return -1;
					}
					if ( false !== strpos( $ws . '/>', $html[ $after ] ) ) {
						$name  = $raw;
						$end   = true;
						$state = 'tag_name';
						$p     = $after - 1;
					} else {
						$p = $close + 1;
					}
					break;
				case 'tag_open':
					if ( '!' === $c ) {
						if ( '--' === substr( $html, $p + 1, 2 ) ) {
							$p    += 3;
							$close = false;
							if ( $p < $len && '>' === $html[ $p ] ) {
								$close = $p;
							} elseif ( '->' === substr( $html, $p, 2 ) ) {
								$close = $p + 1;
							} elseif ( preg_match( '/--!?>/', $html, $m, PREG_OFFSET_CAPTURE, $p ) ) {
								// The first "-->" or "--!>": searching for each one to the end of
								// the content would rescan it once per comment (R39QA-01).
								$close = $m[0][1] + strlen( $m[0][0] ) - 1;
							}
							if ( false === $close ) {
								return -1;
							}
							$p     = $close;
							$state = 'data';
						} else {
							$state = 'bogus';
						}
					} elseif ( '/' === $c ) {
						$state = 'end_tag_open';
					} elseif ( ctype_alpha( $c ) ) {
						$name  = strtolower( $c );
						$end   = false;
						$state = 'tag_name';
					} elseif ( '?' === $c ) {
						$state = 'bogus';
					} else {
						// Reprocess $c in plain text: the '<' alone is not.
						$state = 'data';
						$back  = true;
						--$p;
					}
					break;
				case 'end_tag_open':
					if ( ctype_alpha( $c ) ) {
						$name  = strtolower( $c );
						$end   = true;
						$state = 'tag_name';
					} elseif ( '>' === $c ) {
						$state = 'data';
					} else {
						$state = 'bogus';
					}
					break;
				case 'bogus':
					if ( '>' === $c ) {
						$state = 'data';
					}
					break;
				case 'tag_name':
					if ( false !== strpos( $ws, $c ) ) {
						$state = 'before_attr_name';
					} elseif ( '/' === $c ) {
						$state = 'self_closing';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					} else {
						$name .= strtolower( $c );
					}
					break;
				case 'before_attr_name':
					if ( false !== strpos( $ws, $c ) ) {
						break;
					}
					if ( '/' === $c ) {
						$state = 'self_closing';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					} else {
						$state = 'attr_name';
					}
					break;
				case 'attr_name':
					if ( false !== strpos( $ws, $c ) ) {
						$state = 'after_attr_name';
					} elseif ( '/' === $c ) {
						$state = 'self_closing';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					} elseif ( '=' === $c ) {
						$state = 'before_attr_value';
					}
					break;
				case 'after_attr_name':
					if ( false !== strpos( $ws, $c ) ) {
						break;
					}
					if ( '/' === $c ) {
						$state = 'self_closing';
					} elseif ( '=' === $c ) {
						$state = 'before_attr_value';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					} else {
						$state = 'attr_name';
					}
					break;
				case 'before_attr_value':
					if ( false !== strpos( $ws, $c ) ) {
						break;
					}
					if ( '"' === $c ) {
						$state = 'attr_dq';
					} elseif ( "'" === $c ) {
						$state = 'attr_sq';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					} else {
						$state = 'attr_unquoted';
					}
					break;
				case 'attr_dq':
					if ( '"' === $c ) {
						$state = 'after_attr_quoted';
					}
					break;
				case 'attr_sq':
					if ( "'" === $c ) {
						$state = 'after_attr_quoted';
					}
					break;
				case 'attr_unquoted':
					if ( false !== strpos( $ws, $c ) ) {
						$state = 'before_attr_name';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					}
					break;
				case 'after_attr_quoted':
					if ( false !== strpos( $ws, $c ) ) {
						$state = 'before_attr_name';
					} elseif ( '/' === $c ) {
						$state = 'self_closing';
					} elseif ( '>' === $c ) {
						$state = 'emit';
					} else {
						$state = 'before_attr_name';
						--$p;
					}
					break;
				case 'self_closing':
					if ( '>' === $c ) {
						$state = 'emit';
					} else {
						$state = 'before_attr_name';
						--$p;
					}
					break;
			}
			if ( 'emit' === $state ) {
				$state = 'data';
				if ( ! $end && 'plaintext' === $name ) {
					return -1;
				}
				if ( ! $end && in_array( $name, explode( '|', self::RAW_TEXT_ELEMENTS ), true ) ) {
					$raw   = $name;
					$state = 'raw';
				}
			}
			if ( ! $back && 'data' === $state && isset( $ends[ $p + 1 ] ) ) {
				return $p + 1;
			}
		}
		return -1;
	}

	/**
	 * Offset of the "</script" that a browser reads as the end of a script
	 * body starting at $from, or false if the body does not end in $html.
	 * Follows the HTML tokenizer's script data states, so a "</script>"
	 * inside "<!-- ... <script ... -->" (the double-escaped state of the
	 * legacy document.write embed) does not end the script (R38SEC-01
	 * review r6 D1).
	 *
	 * @param string $html Markup.
	 * @param int    $from Offset just after the script start tag.
	 * @return int|false
	 */
	private static function script_end_tag( $html, $from ) {
		$len   = strlen( $html );
		$state = 'data';
		$buf   = '';
		$lt    = 0;
		$stop  = " \t\n\f\r/>";
		for ( $p = $from; $p < $len; ++$p ) {
			$c     = $html[ $p ];
			$alpha = ctype_alpha( $c );
			switch ( $state ) {
				case 'data':
					if ( '<' === $c ) {
						$lt    = $p;
						$state = 'lt';
					}
					break;
				case 'lt':
					if ( '/' === $c ) {
						$buf   = '';
						$state = 'end_open';
					} elseif ( '!' === $c ) {
						$state = 'escape_start';
					} else {
						$state = 'data';
						--$p;
					}
					break;
				case 'end_open':
				case 'esc_end_open':
					if ( $alpha ) {
						$buf   = '';
						$state = 'end_open' === $state ? 'end_name' : 'esc_end_name';
						--$p;
					} else {
						$state = 'end_open' === $state ? 'data' : 'escaped';
						--$p;
					}
					break;
				case 'end_name':
				case 'esc_end_name':
					if ( $alpha ) {
						$buf .= strtolower( $c );
					} elseif ( false !== strpos( $stop, $c ) && 'script' === $buf ) {
						return $lt;
					} else {
						$state = 'end_name' === $state ? 'data' : 'escaped';
						--$p;
					}
					break;
				case 'escape_start':
					if ( '-' === $c ) {
						$state = 'escape_start_dash';
					} else {
						$state = 'data';
						--$p;
					}
					break;
				case 'escape_start_dash':
					if ( '-' === $c ) {
						$state = 'escaped_dash_dash';
					} else {
						$state = 'data';
						--$p;
					}
					break;
				case 'escaped':
				case 'escaped_dash':
				case 'escaped_dash_dash':
					if ( '-' === $c ) {
						$state = 'escaped' === $state ? 'escaped_dash' : 'escaped_dash_dash';
					} elseif ( '<' === $c ) {
						$lt    = $p;
						$state = 'escaped_lt';
					} elseif ( '>' === $c && 'escaped_dash_dash' === $state ) {
						$state = 'data';
					} else {
						$state = 'escaped';
					}
					break;
				case 'escaped_lt':
					if ( '/' === $c ) {
						$state = 'esc_end_open';
					} elseif ( $alpha ) {
						$buf   = '';
						$state = 'double_start';
						--$p;
					} else {
						$state = 'escaped';
						--$p;
					}
					break;
				case 'double_start':
				case 'double_end':
					if ( $alpha ) {
						$buf .= strtolower( $c );
					} elseif ( false !== strpos( $stop, $c ) ) {
						if ( 'double_start' === $state ) {
							$state = 'script' === $buf ? 'double' : 'escaped';
						} else {
							$state = 'script' === $buf ? 'escaped' : 'double';
						}
					} else {
						$state = 'double_start' === $state ? 'escaped' : 'double';
						--$p;
					}
					break;
				case 'double':
				case 'double_dash':
				case 'double_dash_dash':
					if ( '-' === $c ) {
						$state = 'double' === $state ? 'double_dash' : 'double_dash_dash';
					} elseif ( '<' === $c ) {
						$state = 'double_lt';
					} elseif ( '>' === $c && 'double_dash_dash' === $state ) {
						$state = 'data';
					} else {
						$state = 'double';
					}
					break;
				case 'double_lt':
					if ( '/' === $c ) {
						$buf   = '';
						$state = 'double_end';
					} else {
						$state = 'double';
						--$p;
					}
					break;
			}
		}
		return false;
	}

	/**
	 * What identifies a block when a submission is compared with the stored
	 * content: its serialized form, without the custom CSS that
	 * limit_block_css() may remove afterwards. Comparing the CSS too would
	 * lose the match as soon as a copy's CSS is gone, so saving the filtered
	 * content again would strip markup the first pass kept (R58SEC-02).
	 *
	 * @param string $serialized Serialized block.
	 * @return string
	 */
	private static function block_match_key( $serialized ) {
		if ( false === strpos( $serialized, '"css":' ) || ! self::strips_block_css() ) {
			return $serialized;
		}
		return self::limit_block_css( $serialized, array( 'css' => array(), 'alias' => array(), 'exact' => array() ) );
	}

	/**
	 * Index every block (at any depth) by its block_match_key().
	 *
	 * @param array<int,mixed>   $blocks Parsed blocks.
	 * @param array<string,bool> $known  Match keys, by reference.
	 * @return void
	 */
	private static function collect_serialized_blocks( $blocks, &$known ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$known[ self::block_match_key( serialize_block( $block ) ) ] = true;
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_serialized_blocks( $block['innerBlocks'], $known );
			}
		}
	}

	/**
	 * Serialize one submitted block: stored markup for a block that is
	 * already in the post, kses-filtered markup otherwise. A changed block
	 * with inner blocks is rebuilt piece by piece so unchanged inner blocks
	 * are kept too.
	 *
	 * @param mixed              $block Parsed block.
	 * @param array<string,bool> $known Match keys of the stored blocks.
	 * @return string
	 */
	private static function filter_block_for_ai( $block, $known ) {
		if ( ! is_array( $block ) ) {
			return '';
		}
		$serialized = serialize_block( $block );
		if ( isset( $known[ self::block_match_key( $serialized ) ] ) ) {
			return $serialized;
		}
		if ( empty( $block['innerBlocks'] ) || empty( $block['blockName'] ) || ! is_array( $block['innerContent'] ) ) {
			return self::kses_fragment( $serialized );
		}
		$inner = '';
		$index = 0;
		foreach ( $block['innerContent'] as $chunk ) {
			if ( is_string( $chunk ) ) {
				$inner .= self::kses_fragment( $chunk );
			} elseif ( isset( $block['innerBlocks'][ $index ] ) ) {
				$inner .= self::filter_block_for_ai( $block['innerBlocks'][ $index ], $known );
				++$index;
			}
		}
		$attrs = is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$name  = strip_core_block_namespace( (string) $block['blockName'] );
		// Run the delimiters through kses too, by wrapping an empty body.
		$marker  = 'ascinner' . wp_generate_password( 24, false, false );
		$wrapped = self::kses_fragment( get_comment_delimited_block_content( $name, $attrs, $marker ) );
		$parts   = explode( $marker, $wrapped, 2 );
		if ( 2 !== count( $parts ) ) {
			return self::kses_fragment( $serialized );
		}
		return $parts[0] . $inner . $parts[1];
	}

	/**
	 * Run a piece of post content through kses as core does on save.
	 *
	 * @param string $html Unslashed markup.
	 * @return string Unslashed, filtered markup.
	 */
	private static function kses_fragment( $html ) {
		return (string) wp_unslash( wp_filter_post_kses( wp_slash( (string) $html ) ) );
	}

	/**
	 * Is the current request an AI client: an AI credential's Application
	 * Password (is_ai_credential()), or an OAuth Bearer AI client
	 * (is_bearer_ai_request())? Cookie sessions, WP-CLI and ordinary
	 * Application Passwords are not.
	 *
	 * @return bool
	 */
	public static function is_ai_request() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) && null !== AI_Site_Connector_App_Password_Resolver::current_uuid() ) {
			return self::is_ai_credential( $user_id, AI_Site_Connector_App_Password_Resolver::current_app_id() );
		}
		return self::is_bearer_ai_request();
	}

	/**
	 * Is the current request an AI client signed in with an OAuth Bearer
	 * token (R21SEC-01)? True for a signed-in request with no Application
	 * Password and no cookie session that carries a Bearer access token, on
	 * a site that advertises oauth2_bearer (an OAuth authorization server is
	 * configured). An OAuth server plugin signs such a request in through
	 * determine_current_user, so it has no Application Password for the kill
	 * switch, read-only mode, rate limits and credential guards to key on;
	 * this predicate lets them apply anyway.
	 *
	 * The token counts in every form RFC 6750 allows (R25SEC-01): an
	 * Authorization: Bearer header, an access_token form-body parameter or
	 * an access_token query parameter. It is read from the server
	 * environment, not the dispatched WP_REST_Request, so core /batch/v1
	 * sub-requests (which carry no headers of their own) are covered too.
	 *
	 * The ai_site_connector_is_bearer_ai_request filter also runs for a
	 * signed-in REST request that carries no recognised token (an OAuth or
	 * JWT plugin that reads its own header or cookie), so a site owner can
	 * opt those clients in as well; it defaults to false there.
	 *
	 * @return bool
	 */
	public static function is_bearer_ai_request() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) && null !== AI_Site_Connector_App_Password_Resolver::current_uuid() ) {
			return false;
		}
		// A cookie session that survived rest_cookie_check_errors() carried
		// a valid REST nonce: a browser in wp-admin, not an AI client.
		if ( isset( $GLOBALS['wp_rest_auth_cookie'] ) && true === $GLOBALS['wp_rest_auth_cookie'] ) {
			return false;
		}
		$has_token = self::request_has_bearer_token();
		// Without a token only a REST request can be an AI client: a REST
		// request that is signed in with no Application Password and no
		// nonce-checked cookie was signed in by another authentication
		// plugin. wp-admin pages, admin-ajax, WP-CLI and cron are not.
		if ( ! $has_token && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		$is_ai = $has_token && class_exists( 'AI_Site_Connector_Discovery' ) && array() !== AI_Site_Connector_Discovery::oauth_authorization_servers();
		/**
		 * Filter whether a signed-in request with no Application Password
		 * or nonce-checked cookie session is an AI client, which the kill
		 * switch, read-only mode, rate limits and the Application Password
		 * and account credential guards then apply to as to an AI
		 * credential. Runs for any such request that carries a Bearer
		 * access token (Authorization header, access_token query or form
		 * body parameter), defaulting to true when an OAuth authorization
		 * server is configured, and for any such REST request without one,
		 * defaulting to false. Return true when an OAuth or JWT plugin
		 * signs AI clients in without an authorization server configured
		 * here, or reads its token from somewhere else.
		 *
		 * @param bool $is_ai     Default decision.
		 * @param int  $user_id   Signed-in user.
		 * @param bool $has_token Whether the request carries a Bearer access token.
		 */
		return (bool) apply_filters( 'ai_site_connector_is_bearer_ai_request', $is_ai, $user_id, $has_token );
	}

	/**
	 * Does the current HTTP request carry an OAuth Bearer access token in
	 * any form RFC 6750 defines? Checks the Authorization: Bearer header
	 * (HTTP_AUTHORIZATION, REDIRECT_HTTP_AUTHORIZATION after a rewrite, and
	 * getallheaders()), then a non-empty access_token form-body (on any
	 * method, see form_body_params()) or query parameter (RFC 6750 2.2 and
	 * 2.3), which some OAuth server plugins accept too.
	 *
	 * @return bool
	 */
	private static function request_has_bearer_token() {
		$values = array();
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$values[] = wp_unslash( $_SERVER[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against a pattern, never stored or output.
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) && 0 === strcasecmp( $name, 'authorization' ) ) {
					$values[] = $value;
				}
			}
		}
		foreach ( $values as $value ) {
			if ( 1 === preg_match( '/^\s*Bearer\s+\S/i', (string) $value ) ) {
				return true;
			}
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Presence check only, never stored or output.
		foreach ( array( $_POST, $_GET, self::form_body_params() ) as $params ) {
			if ( isset( $params['access_token'] ) && is_string( $params['access_token'] ) && '' !== trim( $params['access_token'] ) ) {
				return true;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		return false;
	}

	/**
	 * Form-encoded body params of a non-POST request (PUT, PATCH, DELETE).
	 * PHP fills $_POST for POST only, but WordPress REST and RFC 6750 2.2
	 * accept an application/x-www-form-urlencoded body on any method. The
	 * raw body is read through WP_REST_Server::get_raw_data(), which caches
	 * it, so it stays readable for core afterwards.
	 *
	 * @return array<string|int, mixed>
	 */
	private static function form_body_params() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$type   = isset( $_SERVER['CONTENT_TYPE'] ) && is_string( $_SERVER['CONTENT_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : '';
		if ( in_array( $method, array( '', 'GET', 'HEAD', 'OPTIONS', 'POST' ), true ) || 1 !== preg_match( '#^\s*application/x-www-form-urlencoded\b#i', $type ) ) {
			return array();
		}
		$raw = class_exists( 'WP_REST_Server' ) ? WP_REST_Server::get_raw_data() : file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the request body, not a file.
		$raw = is_string( $raw ) ? $raw : '';
		$params = array();
		parse_str( $raw, $params );
		return $params;
	}

	/**
	 * Is this a request that creates, changes or deletes Application
	 * Passwords through core's /wp/v2/users/<id>/application-passwords
	 * routes? Reads (GET, HEAD, OPTIONS) are not.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	public static function is_app_password_management_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		// Core matches routes case-insensitively, so do the same here.
		return (bool) preg_match( '#^/wp/v2/users/[^/]+/application-passwords(?:/|$)#i', '/' . ltrim( (string) $route, '/' ) );
	}

	/**
	 * Account credential fields that core's /wp/v2/users routes accept and
	 * this guard refuses for AI and restricted Application Passwords.
	 */
	const ACCOUNT_CREDENTIAL_FIELDS = array( 'password', 'email', 'roles' );

	/**
	 * The same for WooCommerce's customers routes (R57SEC-01). meta_data
	 * writes raw user meta, which in WooCommerce releases before it filtered
	 * the keys includes the roles, the Application Passwords and this
	 * plugin's limits on them.
	 */
	const WC_CUSTOMER_CREDENTIAL_FIELDS = array( 'password', 'email', 'meta_data' );

	/**
	 * What a non-read request to WooCommerce's /wc/v<n>/customers routes
	 * does to user accounts (R57SEC-01). These routes update and delete any
	 * user the caller may edit, not only shop customers. The batch route
	 * runs its create, update and delete items without another
	 * rest_pre_dispatch, so its items are read here. Any case, and the route
	 * as given and URL-decoded.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * @return array{fields:string[], delete_ids:array} Credential fields set
	 *               (WC_CUSTOMER_CREDENTIAL_FIELDS order) and the user IDs to delete, as sent.
	 */
	public static function wc_customer_changes( $route, $method, $params ) {
		$out    = array(
			'fields'     => array(),
			'delete_ids' => array(),
		);
		$method = strtoupper( trim( (string) $method ) );
		$params = (array) $params;
		if ( in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $out;
		}
		$route  = '/' . ltrim( (string) $route, '/' );
		$target = null;
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/wc/v\d+/customers(?:/([^/]+))?/?$#i', $candidate, $m ) ) {
				$target = isset( $m[1] ) ? trim( $m[1] ) : '';
			}
		}
		if ( null === $target ) {
			return $out;
		}
		$writes = array();
		if ( 0 === strcasecmp( $target, 'batch' ) ) {
			foreach ( array( 'create', 'update' ) as $action ) {
				foreach ( isset( $params[ $action ] ) && is_array( $params[ $action ] ) ? $params[ $action ] : array() as $item ) {
					// WooCommerce adds the batch request's query params to each created item.
					$writes[] = 'create' === $action ? (array) $item + $params : (array) $item;
				}
			}
			foreach ( isset( $params['delete'] ) && is_array( $params['delete'] ) ? $params['delete'] : array() as $item ) {
				// Kept as sent: an object is never a self-delete, because WooCommerce
				// before 10.x casts each item with (int), and (int) of a non-empty array is user 1.
				$out['delete_ids'][] = $item;
			}
		} elseif ( 'DELETE' === $method ) {
			if ( '' !== $target ) {
				$out['delete_ids'][] = $target;
				// WooCommerce deletes $request['id']: a JSON, body or query id outranks the route's.
				if ( array_key_exists( 'id', $params ) ) {
					$out['delete_ids'][] = $params['id'];
				}
			}
		} else {
			$writes[] = $params;
		}
		foreach ( self::WC_CUSTOMER_CREDENTIAL_FIELDS as $field ) {
			foreach ( $writes as $write ) {
				if ( array_key_exists( $field, $write ) ) {
					$out['fields'][] = $field;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a user ID sent with a delete request is anything but the
	 * caller's own ID.
	 *
	 * @param mixed $id      ID as sent.
	 * @param int   $user_id The caller's user ID.
	 * @return bool
	 */
	private static function is_other_user_id( $id, $user_id ) {
		return ! is_scalar( $id ) || 1 !== preg_match( '/^\d+$/D', trim( (string) $id ) ) || (int) $user_id <= 0 || (int) trim( (string) $id ) !== (int) $user_id;
	}

	/**
	 * Which account credential fields (login password, email, roles) does a
	 * non-read request to core's /wp/v2/users, /wp/v2/users/me or
	 * /wp/v2/users/<id> route set? Core reads these from the merged query
	 * and body params, so $params should be WP_REST_Request::get_params().
	 * WooCommerce's customers routes count too (wc_customer_changes()).
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params.
	 * @return string[] Field names set, in ACCOUNT_CREDENTIAL_FIELDS (or WC_CUSTOMER_CREDENTIAL_FIELDS) order; empty when none.
	 */
	public static function account_credential_fields( $route, $method, $params ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return array();
		}
		// Core matches routes case-insensitively, so do the same here.
		if ( ! preg_match( '#^/wp/v2/users(?:/[^/]+)?/?$#i', '/' . ltrim( (string) $route, '/' ) ) ) {
			return self::wc_customer_changes( $route, $method, $params )['fields'];
		}
		$fields = array();
		foreach ( self::ACCOUNT_CREDENTIAL_FIELDS as $field ) {
			// Present at all, as core's WP_REST_Request::offsetExists() sees it (null too).
			if ( array_key_exists( $field, $params ) ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}

	/**
	 * Is this a DELETE of another user's account through core's
	 * /wp/v2/users/<id> route (R49SEC-01)? Core deletes the user and, with
	 * reassign, moves their content to any account the caller names, so an
	 * AI credential on an Administrator could delete every human admin.
	 * Any case, with or without slashes, URL-decoded, and a trailing line
	 * break (core's route regex ends with $) all count; the caller's own
	 * account (/wp/v2/users/me or its own ID) does not. Core deletes
	 * $request['id'], where a JSON, body or query "id" outranks the ID in
	 * the route, so /wp/v2/users/<own id> with id=<other> counts too
	 * (/wp/v2/users/me always deletes the current user). So does deleting
	 * another user through WooCommerce's customers routes, the batch route's
	 * delete list included (wc_customer_changes(), R57SEC-01).
	 *
	 * @param string $route   REST route.
	 * @param string $method  HTTP method.
	 * @param int    $user_id The caller's user ID.
	 * @param array  $params  Request params (WP_REST_Request::get_params()).
	 * @return bool
	 */
	public static function is_foreign_user_delete_request( $route, $method, $user_id, $params = array() ) {
		foreach ( self::wc_customer_changes( $route, $method, $params )['delete_ids'] as $id ) {
			if ( self::is_other_user_id( $id, $user_id ) ) {
				return true;
			}
		}
		if ( 'DELETE' !== strtoupper( trim( (string) $method ) ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 !== preg_match( '#^/wp/v2/users/([^/]+)/?$#i', $candidate, $m ) ) {
				continue;
			}
			$target = trim( $m[1] );
			if ( 0 === strcasecmp( $target, 'me' ) ) {
				continue;
			}
			$targets = array( $target );
			if ( array_key_exists( 'id', (array) $params ) ) {
				$targets[] = $params['id'];
			}
			foreach ( $targets as $id ) {
				if ( self::is_other_user_id( $id, $user_id ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Does this Application Password carry any restriction (expiry, route
	 * scopes, IP allowlist or site allowlist)?
	 *
	 * @param int    $user_id User the password belongs to.
	 * @param string $uuid    Password UUID.
	 * @return bool
	 */
	public static function app_password_has_extras( $user_id, $uuid ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return false;
		}
		return null !== AI_Site_Connector_App_Password_Meta::get_expires_at( $user_id, $uuid )
			|| array() !== AI_Site_Connector_App_Password_Meta::get_scopes( $user_id, $uuid )
			|| array() !== AI_Site_Connector_App_Password_Meta::get_ip_allowlist( $user_id, $uuid )
			|| array() !== AI_Site_Connector_App_Password_Meta::get_site_allowlist( $user_id, $uuid );
	}

	/**
	 * Refuse an AI credential, or any Application Password with restrictions,
	 * that tries to create, change or delete Application Passwords through
	 * core's REST routes (R14SEC-01). A new password minted that way would
	 * carry none of the original's expiry, scopes or allowlists and could
	 * pick an app_id that escapes the kill switch, so a leaked or time-boxed
	 * credential could outlive its own revocation. DELETE would let it lock
	 * the user out of their other passwords. Same rule as the plugin's own
	 * rotate route (SEC-08). Manage passwords from wp-admin or WP-CLI.
	 *
	 * The same credentials also cannot set a login password, email or roles
	 * through core's /wp/v2/users routes (R15SEC-01): a new login password
	 * or email (then a reset link) is a sign-in that no expiry, allowlist or
	 * revocation of the Application Password undoes. Nor can they delete
	 * another user through DELETE /wp/v2/users/<id> (R49SEC-01): with
	 * force and reassign that removes every human administrator and hands
	 * their content to the AI account. WooCommerce's /wc/v<n>/customers
	 * routes do the same to any user, so both refusals cover them (R57SEC-01).
	 *
	 * @param WP_User|int $user    User the password belongs to.
	 * @param string      $uuid    Password UUID.
	 * @param string      $app_id  The password's app_id.
	 * @param string      $route   REST route.
	 * @param string      $method  HTTP method.
	 * @param array       $params  Request params (WP_REST_Request::get_params()).
	 * @param bool|null   $is_ai   Whether the caller is an AI client; null to decide from the password.
	 * @return true|WP_Error
	 */
	public static function check_app_password_management( $user, $uuid, $app_id, $route, $method, $params = array(), $is_ai = null ) {
		$user_id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		$fields  = self::account_credential_fields( $route, $method, $params );
		$delete  = self::is_foreign_user_delete_request( $route, $method, $user_id, $params );
		if ( array() === $fields && ! $delete && ! self::is_app_password_management_request( $route, $method ) ) {
			return true;
		}
		$block   = ( null === $is_ai ? self::is_ai_credential( $user, $app_id ) : $is_ai ) || self::app_password_has_extras( $user_id, (string) $uuid );
		/**
		 * Filter whether an Application Password may not manage Application
		 * Passwords, set a login password, email or roles, or delete another user, through core's
		 * REST routes. Return true to refuse every Application Password, not
		 * only AI credentials and restricted ones; false to allow.
		 *
		 * @param bool   $block   Default decision.
		 * @param int    $user_id User the password belongs to.
		 * @param string $uuid    Password UUID.
		 * @param string $app_id  The password's app_id.
		 */
		if ( ! apply_filters( 'ai_site_connector_block_app_password_management', $block, $user_id, (string) $uuid, (string) $app_id ) ) {
			return true;
		}
		if ( $delete ) {
			if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
				AI_Site_Connector_Audit_Log::record(
					'application_password_management_refused',
					array(
						'tool'              => 'rest',
						'status'            => 'denied',
						'message'           => sprintf( 'Core user deletion refused for an Application Password: method=%s route=%s uuid=%s.', strtoupper( (string) $method ), (string) $route, (string) $uuid ),
						'meta'              => array(
							'route'  => (string) $route,
							'method' => strtoupper( (string) $method ),
							'uuid'   => (string) $uuid,
							'action' => 'delete_user',
						),
						'app_password_uuid' => (string) $uuid,
					)
				);
			}
			return new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot delete another user. Delete users from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array(
					'status' => 403,
					'reason' => 'app_password_auth',
				)
			);
		}
		if ( array() !== $fields ) {
			if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
				AI_Site_Connector_Audit_Log::record(
					'application_password_management_refused',
					array(
						'tool'              => 'rest',
						'status'            => 'denied',
						'message'           => sprintf( 'Core user account change refused for an Application Password: method=%s route=%s fields=%s uuid=%s.', strtoupper( (string) $method ), (string) $route, implode( ',', $fields ), (string) $uuid ),
						'meta'              => array(
							'route'  => (string) $route,
							'method' => strtoupper( (string) $method ),
							'uuid'   => (string) $uuid,
							'fields' => $fields,
						),
						'app_password_uuid' => (string) $uuid,
					)
				);
			}
			return new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot change a login password, email address or roles. Make these changes from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array(
					'status' => 403,
					'reason' => 'app_password_auth',
					'fields' => $fields,
				)
			);
		}
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'application_password_management_refused',
				array(
					'tool'              => 'rest',
					'status'            => 'denied',
					'message'           => sprintf( 'Core Application Password route refused for an Application Password: method=%s route=%s uuid=%s.', strtoupper( (string) $method ), (string) $route, (string) $uuid ),
					'meta'              => array(
						'route'  => (string) $route,
						'method' => strtoupper( (string) $method ),
						'uuid'   => (string) $uuid,
					),
					'app_password_uuid' => (string) $uuid,
				)
			);
		}
		return new WP_Error(
			'rest_forbidden_app_password_auth',
			__( 'Application Passwords cannot create, change or delete Application Passwords. Manage them from wp-admin or WP-CLI.', 'ai-site-connector' ),
			array( 'status' => 403, 'reason' => 'app_password_auth' )
		);
	}

	/**
	 * REST side of check_app_password_management() for the current request.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * An OAuth Bearer AI client (is_bearer_ai_request()) is refused the same
	 * way (R21SEC-01): a password or login it set would outlive revoking
	 * its OAuth token.
	 *
	 * @return true|null|WP_Error Null when the request is neither App-Password nor OAuth Bearer AI authenticated.
	 */
	public static function require_no_app_password_management( $route, $method, $params = array() ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			return null;
		}
		$uuid = AI_Site_Connector_App_Password_Resolver::current_uuid();
		$user = wp_get_current_user();
		if ( ! $user->ID ) {
			return null;
		}
		if ( ! $uuid ) {
			return self::is_bearer_ai_request() ? self::check_app_password_management( $user, '', '', $route, $method, $params, true ) : null;
		}
		$app_id = AI_Site_Connector_App_Password_Resolver::current_app_id();
		return self::check_app_password_management( $user, $uuid, $app_id, $route, $method, $params );
	}

	/**
	 * rest_prepare_comment filter (R27SEC-01): drop the commenter's email,
	 * IP and user agent from every comment core's comments controller
	 * returns to an AI client (is_ai_request()). Core adds them for
	 * context=edit, which any moderate_comments user (the AI Site Operator
	 * role by default) may ask for, on GET /wp/v2/comments, a single
	 * comment and the comment a POST or PUT returns. The Gravatar
	 * author_avatar_urls (every context, a hash of the email) go too
	 * (R29SEC-01). The plugin's own wp_list_comments tool never returns
	 * any of them either.
	 *
	 * @param mixed $response WP_REST_Response (filter input, so unchecked).
	 * @param mixed $comment  WP_Comment (unused).
	 * @param mixed $request  WP_REST_Request (unused).
	 * @return mixed The response, without the commenter's personal data for an AI client.
	 */
	public static function strip_comment_pii( $response, $comment = null, $request = null ) {
		unset( $comment, $request );
		return self::strip_response_fields( $response, self::REST_COMMENT_PII_FIELDS );
	}

	/**
	 * woocommerce_rest_prepare_product_review filter (R61SEC-01): the
	 * WooCommerce side of strip_comment_pii(). Its product review routes
	 * (/wc/v1 to v3 and /wc-analytics) need only moderate_comments to read
	 * and return the reviewer's email in every context; all of them, batch
	 * and write responses included, prepare a review through this filter.
	 *
	 * @param mixed $response WP_REST_Response (filter input, so unchecked).
	 * @return mixed The response, without the reviewer's personal data for an AI client.
	 */
	public static function strip_wc_review_pii( $response ) {
		return self::strip_response_fields( $response, self::WC_REVIEW_PII_FIELDS );
	}

	/**
	 * Drop top-level fields from a REST response for an AI client
	 * (is_ai_request()).
	 *
	 * @param mixed    $response WP_REST_Response (filter input, so unchecked).
	 * @param string[] $fields   Field names to drop.
	 * @return mixed The response, unchanged for any other caller.
	 */
	private static function strip_response_fields( $response, array $fields ) {
		if ( ! ( $response instanceof WP_HTTP_Response ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || array() === array_intersect_key( $data, array_flip( $fields ) ) ) {
			return $response;
		}
		if ( ! self::is_ai_request() ) {
			return $response;
		}
		foreach ( $fields as $field ) {
			unset( $data[ $field ] );
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * xmlrpc_prepare_comment filter (R28QA-01, R28SEC-01): the XML-RPC side
	 * of strip_comment_pii(). Core's wp.getComment and wp.getComments
	 * (edit_posts / edit_comment) return each commenter's author_email and
	 * author_ip through wp_xmlrpc_server::_prepare_comment(), and an AI
	 * credential signs in to XML-RPC with its Application Password, so drop
	 * them (and a user agent, should a plugin add one) for an AI client.
	 *
	 * @param mixed $comment_data Prepared comment array (filter input, so unchecked).
	 * @param mixed $comment      WP_Comment (unused).
	 * @return mixed The array, without the commenter's personal data for an AI client.
	 */
	public static function strip_xmlrpc_comment_pii( $comment_data, $comment = null ) {
		unset( $comment );
		if ( ! is_array( $comment_data ) || array() === array_intersect_key( $comment_data, array_flip( self::COMMENT_PII_FIELDS ) ) ) {
			return $comment_data;
		}
		if ( ! self::is_ai_request() ) {
			return $comment_data;
		}
		foreach ( self::COMMENT_PII_FIELDS as $field ) {
			unset( $comment_data[ $field ] );
		}
		return $comment_data;
	}

	/**
	 * Refuse an AI client (is_ai_request()) the author_email filter of
	 * GET /wp/v2/comments (R27SEC-01): core matches it exactly, so the
	 * result count would confirm whether an email address commented,
	 * which strip_comment_pii() keeps out of every response. The same for
	 * the reviewer_email filter of WooCommerce's review list,
	 * GET /wc/v3/products/reviews and its /wc-analytics copy (R61SEC-01);
	 * the per-product lists of /wc/v1 and /wc/v2 take no such filter.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request parameters.
	 * @return WP_Error|null
	 */
	public static function require_no_comment_pii_query( $route, $method, $params = array() ) {
		if ( ! in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD' ), true ) ) {
			return null;
		}
		if ( 1 === preg_match( '#^/wp/v2/comments/?$#i', (string) $route ) ) {
			$param = 'author_email';
		} elseif ( 1 === preg_match( '#^/wc(?:/v\d+|-analytics)/products/reviews/?$#i', (string) $route ) ) {
			$param = 'reviewer_email';
		} else {
			return null;
		}
		if ( ! isset( $params[ $param ] ) || '' === $params[ $param ] || array() === $params[ $param ] ) {
			return null;
		}
		if ( ! self::is_ai_request() ) {
			return null;
		}
		return new WP_Error(
			'ai_site_connector_comment_pii_filter',
			__( 'AI clients cannot filter comments by author email: commenter emails are not available to them.', 'ai-site-connector' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Is this a request that changes or deletes this plugin through core's
	 * /wp/v2/plugins/<plugin> route (R34SEC-01)? Core's plugin parameter is
	 * the basename without ".php" (ai-site-connector/ai-site-connector).
	 * A plugin query or body parameter outranks the one in the path
	 * (WP_REST_Request::get_parameter_order()), so it counts too. Reads
	 * (GET, HEAD, OPTIONS) are not. Core matches routes case-insensitively,
	 * so this does too.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * @return bool
	 */
	public static function is_connector_plugin_change_request( $route, $method, $params = array() ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route  = '/' . ltrim( (string) $route, '/' );
		$prefix = '/wp/v2/plugins/';
		if ( 0 !== stripos( $route, $prefix ) || strlen( $route ) <= strlen( $prefix ) ) {
			return false;
		}
		// The path segment as given (core's sanitize_text_field() strips
		// octets like %41 and line breaks) and URL-decoded.
		$segment    = (string) substr( $route, strlen( $prefix ) );
		$candidates = array( $segment, rawurldecode( $segment ) );
		if ( isset( $params['plugin'] ) && is_scalar( $params['plugin'] ) ) {
			$candidates[] = (string) $params['plugin'];
		}
		foreach ( $candidates as $candidate ) {
			if ( self::is_connector_plugin( $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a /wp/v2/plugins plugin parameter names this plugin
	 * (R34SEC-01): as written (any case, ".php" suffix and surrounding
	 * slashes ignored), or as core's WP_REST_Plugins_Controller turns it
	 * into a plugin file, plugin_basename( sanitize_text_field( $p . '.php' ) ),
	 * which strips tags, octets and line breaks that its unanchored
	 * validation pattern lets through.
	 *
	 * @param string $plugin Plugin parameter.
	 * @return bool
	 */
	private static function is_connector_plugin( $plugin ) {
		$basename = defined( 'AI_SITE_CONNECTOR_BASENAME' ) ? (string) AI_SITE_CONNECTOR_BASENAME : 'ai-site-connector/ai-site-connector.php';
		$own      = (string) preg_replace( '/\.php$/i', '', $basename );
		if ( '' === $own ) {
			return false;
		}
		$forms = array( (string) $plugin );
		if ( function_exists( 'sanitize_text_field' ) && function_exists( 'plugin_basename' ) ) {
			$forms[] = (string) plugin_basename( sanitize_text_field( (string) $plugin . '.php' ) );
		}
		foreach ( $forms as $form ) {
			$form = (string) preg_replace( '/\.php$/i', '', trim( str_replace( '\\', '/', $form ), " \t\n\r\0\x0B/" ) );
			if ( 0 === strcasecmp( $form, $own ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Routes that install, activate, deactivate or delete plugins or themes:
	 * core's /wp/v2/plugins (R35SEC-01) and WooCommerce's own (R62SEC-02).
	 * /wc-admin/plugins/install and /wc-admin/onboarding/plugins/install-and-activate
	 * take any wordpress.org slug; /wc-admin/plugins/activate,
	 * /wc-admin/marketing/overview/activate-plugin and
	 * /wc/v3/marketplace/subscriptions/activate(-plugin) activate what is
	 * installed (a theme too), and .../auto-update turns its updates on or off.
	 * A theme is code as well: /wc-admin/themes unpacks an uploaded zip and
	 * /wc-admin/onboarding/themes installs or switches to any theme.
	 * /wccom-site/v<n>/installer installs and activates WooCommerce.com
	 * products for any signed-in user with install_plugins and install_themes,
	 * and /wc-analytics/admin/notes/<id>/action/<id> can install Jetpack and
	 * WooCommerce Shipping & Tax. The Blueprint importers are in
	 * is_option_write_request(). Mirrored in mu-plugin/site-guard.php.
	 */
	const PLUGIN_MANAGEMENT_ROUTES = '#^/(?:wp/v2/plugins|wc-admin/(?:onboarding/)?(?:plugins|themes)|wc-admin/marketing/overview/activate-plugin|wc/v\d+/marketplace/subscriptions/(?:activate(?:-plugin)?|auto-update)|wccom-site/v\d+/installer|wc-analytics/admin/notes/[^/]+/action)(?:/|$)#i';

	/**
	 * Is this a write to any of core's /wp/v2/plugins routes (R35SEC-01) or
	 * WooCommerce's plugin and theme routes (R62SEC-02, PLUGIN_MANAGEMENT_ROUTES)?
	 * POST /wp/v2/plugins installs a plugin from wordpress.org (and with
	 * status=active activates it); PUT, POST, PATCH and DELETE on
	 * /wp/v2/plugins/<plugin> activate, deactivate or delete one. Reads
	 * (GET, HEAD, OPTIONS) are not. Core matches routes case-insensitively
	 * and its $ also matches before a trailing line break, so this does too.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	public static function is_plugin_management_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( self::PLUGIN_MANAGEMENT_ROUTES, $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse an AI client (is_ai_request(): an AI credential or an OAuth
	 * Bearer AI client), or a restricted Application Password, that tries
	 * to change plugins through core's /wp/v2/plugins routes or
	 * WooCommerce's plugin and theme routes (PLUGIN_MANAGEMENT_ROUTES, R62SEC-02).
	 *
	 * R34SEC-01: deactivating, updating or deleting this plugin is always
	 * refused. An AI client on an Administrator has activate_plugins, and
	 * once the connector is inactive its kill switch, read-only mode, tool
	 * permissions, rate limits and personal-data filters stop loading
	 * with it.
	 *
	 * R35SEC-01: installing a plugin (POST /wp/v2/plugins) and activating,
	 * deactivating or deleting any other plugin are refused too by default.
	 * An installed and activated plugin runs code the AI client chooses
	 * (a snippets plugin takes PHP over REST), which can deactivate or
	 * unhook the connector just the same. Filter
	 * ai_site_connector_allow_ai_plugin_management (return true) to let AI
	 * clients manage other plugins under core's own capability checks.
	 *
	 * R48SEC-01: an Application Password with restrictions (expiry, route
	 * scopes, IP allowlist or site allowlist, see app_password_has_extras())
	 * is refused the same way, whatever its app_id, as the site guard
	 * mu-plugin and require_no_site_settings_change() do. Otherwise a leaked
	 * time-boxed or IP-pinned admin password could install a code-running
	 * plugin and mint a credential with no limits.
	 *
	 * Batch sub-requests run rest_pre_dispatch too, and is_ai_request()
	 * reads the server environment, so they are covered. Manage plugins
	 * from wp-admin or WP-CLI.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * @return WP_Error|null
	 */
	public static function require_no_connector_plugin_change( $route, $method, $params = array() ) {
		if ( ! self::is_plugin_management_request( $route, $method ) ) {
			return null;
		}
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		if ( ! self::is_ai_request() && ( '' === $uuid || ! self::app_password_has_extras( get_current_user_id(), $uuid ) ) ) {
			return null;
		}
		if ( self::is_connector_plugin_change_request( $route, $method, $params ) ) {
			$reason  = 'connector_plugin_change';
			$message = __( 'AI clients and restricted Application Passwords cannot deactivate, update or delete AI Site Connector. Manage this plugin from wp-admin or WP-CLI.', 'ai-site-connector' );
		} else {
			/**
			 * Filters whether an AI client or restricted Application Password may install,
			 * activate, deactivate or delete plugins other than AI Site Connector through core's
			 * /wp/v2/plugins routes (R35SEC-01) or WooCommerce's plugin
			 * and theme routes (R62SEC-02). Default false: an
			 * installed plugin can run code that switches the connector's
			 * controls off. AI Site Connector itself stays protected either
			 * way.
			 *
			 * @param bool   $allow  Whether to allow the request.
			 * @param string $route  REST route.
			 * @param string $method HTTP method.
			 * @param array  $params Request params.
			 */
			if ( true === apply_filters( 'ai_site_connector_allow_ai_plugin_management', false, (string) $route, strtoupper( (string) $method ), (array) $params ) ) {
				return null;
			}
			$reason  = 'plugin_management';
			$message = __( 'AI clients and restricted Application Passwords cannot install, activate, deactivate or delete plugins or themes. Manage them from wp-admin or WP-CLI.', 'ai-site-connector' );
		}
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'ai_credential_blocked',
				array(
					'tool'              => 'rest',
					'status'            => 'denied',
					'summary'           => sprintf( 'AI client refused (%s): method=%s route=%s.', $reason, strtoupper( (string) $method ), (string) $route ),
					'meta'              => array(
						'reason' => $reason,
						'route'  => (string) $route,
						'method' => strtoupper( (string) $method ),
						'uuid'   => $uuid,
						'auth'   => '' === $uuid ? 'oauth2_bearer' : 'application_password',
					),
					'app_password_uuid' => $uuid,
				)
			);
		}
		return new WP_Error(
			'ai_site_connector_plugin_protected',
			$message,
			array( 'status' => 403, 'reason' => $reason )
		);
	}

	/**
	 * Core /wp/v2/settings names an AI client may set by default
	 * (R44SEC-01): reading, writing and discussion choices that cannot move
	 * the site or reach a human admin's login. Filter
	 * ai_site_connector_ai_settings_allowlist to change the list.
	 */
	const AI_SETTINGS_ALLOWLIST = array( 'title', 'description', 'timezone', 'date_format', 'time_format', 'start_of_week', 'language', 'use_smilies', 'default_category', 'default_post_format', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts', 'default_ping_status', 'default_comment_status', 'site_logo', 'site_icon' );

	/**
	 * Settings an AI client may never set through /wp/v2/settings, whatever
	 * the allowlist filter answers: url (siteurl, where the login form and
	 * wp-admin redirects post) and email (admin_email, which REST changes
	 * without the confirmation email wp-admin sends).
	 */
	const AI_SETTINGS_DENIED = array( 'url', 'email' );

	/**
	 * Which settings does a non-read request to core's /wp/v2/settings route
	 * set? Core reads every registered REST setting from the merged query
	 * and body params, so $params should be WP_REST_Request::get_params().
	 * Core matches routes case-insensitively and its $ also matches before a
	 * trailing line break; the route is checked as given and URL-decoded.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params.
	 * @return string[] REST setting names set; empty when none or not a settings write.
	 */
	public static function site_settings_fields( $route, $method, $params ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return array();
		}
		$route = '/' . ltrim( (string) $route, '/' );
		$match = false;
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/wp/v2/settings/?$#i', $candidate ) ) {
				$match = true;
			}
		}
		if ( ! $match ) {
			return array();
		}
		$names = null;
		if ( function_exists( 'get_registered_settings' ) ) {
			$names = array();
			foreach ( (array) get_registered_settings() as $option => $args ) {
				if ( empty( $args['show_in_rest'] ) ) {
					continue;
				}
				$names[] = is_array( $args['show_in_rest'] ) && ! empty( $args['show_in_rest']['name'] ) ? (string) $args['show_in_rest']['name'] : (string) $option;
			}
		}
		$fields = array();
		foreach ( array_keys( (array) $params ) as $key ) {
			$key = (string) $key;
			if ( in_array( $key, self::AI_SETTINGS_DENIED, true ) || ( null === $names ? ( '' !== $key && '_' !== $key[0] && ! in_array( $key, array( 'access_token', 'rest_route' ), true ) ) : in_array( $key, $names, true ) ) ) {
				$fields[] = $key;
			}
		}
		return $fields;
	}

	/**
	 * Is this a write to a WooCommerce route that stores options by name
	 * (R62SEC-01)? /wc-admin/options passes each body key to
	 * update_option(): any option before WooCommerce 11.1.1, a fixed list
	 * of store options since. /wc-admin/blueprint/import-step sets options,
	 * installs plugins and themes and runs SQL; before WooCommerce 9.8 that
	 * was /blueprint/import, then /wc-admin/blueprint/import, queue and
	 * process. Matched like the settings route: any
	 * case, as given and URL-decoded, trailing slash or line break.
	 * Mirrored in mu-plugin/site-guard.php.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	public static function is_option_write_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/(?:wc-admin/options|(?:wc-admin/)?blueprint/(?:import(?:-step)?|queue|process))(?:/|$)#i', $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is this a write to WooCommerce's webhooks routes (R63SEC-01)?
	 * /wc/v1 to /wc/v3 webhooks, webhooks/<id> and webhooks/batch store a
	 * caller-chosen delivery_url and topic for any user with
	 * manage_woocommerce. Matched like the settings route: any case, as
	 * given and URL-decoded, trailing slash or line break.
	 * Mirrored in mu-plugin/site-guard.php.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	public static function is_woocommerce_webhook_write_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/wc/v\d+/webhooks(?:/|$)#i', $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse an AI client (is_ai_request()) or a restricted Application
	 * Password (app_password_has_extras()) that creates, changes or deletes
	 * a WooCommerce webhook (R63SEC-01). The site itself sends a webhook's
	 * deliveries, with order and customer data read as the webhook's stored
	 * user, so they go on after the credential is revoked or expires or the
	 * connector is disabled, and skip the customer data filter (R57SEC-01).
	 * Batch sub-requests run rest_pre_dispatch too. Manage webhooks from
	 * wp-admin or WP-CLI.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * @return WP_Error|null
	 */
	public static function require_no_woocommerce_webhook_change( $route, $method, $params = array() ) {
		if ( ! self::is_woocommerce_webhook_write_request( $route, $method ) ) {
			return null;
		}
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		if ( ! self::is_ai_request() && ( '' === $uuid || ! self::app_password_has_extras( get_current_user_id(), $uuid ) ) ) {
			return null;
		}
		/**
		 * Filters whether an AI client or restricted Application Password may
		 * create, change or delete WooCommerce webhooks (R63SEC-01). Default
		 * false: a webhook keeps sending order and customer data to its
		 * delivery URL after the credential is revoked.
		 *
		 * @param bool   $allow  Whether to allow the request.
		 * @param string $route  REST route.
		 * @param string $method HTTP method.
		 * @param array  $params Request params.
		 */
		if ( true === apply_filters( 'ai_site_connector_allow_ai_woocommerce_webhooks', false, (string) $route, strtoupper( (string) $method ), (array) $params ) ) {
			return null;
		}
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'ai_credential_blocked',
				array(
					'tool'              => 'rest',
					'status'            => 'denied',
					'summary'           => sprintf( 'AI client refused (woocommerce_webhook): method=%s route=%s.', strtoupper( (string) $method ), (string) $route ),
					'meta'              => array(
						'reason' => 'woocommerce_webhook',
						'route'  => (string) $route,
						'method' => strtoupper( (string) $method ),
						'uuid'   => $uuid,
						'auth'   => '' === $uuid ? 'oauth2_bearer' : 'application_password',
					),
					'app_password_uuid' => $uuid,
				)
			);
		}
		return new WP_Error(
			'ai_site_connector_webhook_protected',
			__( 'AI clients and restricted Application Passwords cannot create, change or delete WooCommerce webhooks. Manage them from wp-admin or WP-CLI.', 'ai-site-connector' ),
			array( 'status' => 403, 'reason' => 'woocommerce_webhook' )
		);
	}

	/**
	 * Refuse an AI client (is_ai_request()) or a restricted Application
	 * Password (expiry, scopes, IP or site allowlist) that sets url, email
	 * or any setting outside the allowlist through core's /wp/v2/settings
	 * route (R44SEC-01). Core's settings controller calls update_option()
	 * directly, so an Administrator credential could point siteurl at
	 * another host, where the login form then sends human admins'
	 * passwords, or change admin_email without the confirmation email.
	 * Batch sub-requests run rest_pre_dispatch too. Change these from
	 * wp-admin or WP-CLI.
	 *
	 * R62SEC-01: every write to WooCommerce's routes that store options by
	 * name (is_option_write_request()) is refused too, whatever the
	 * allowlist filter returns: its entries are REST setting names, and
	 * those routes also reach siteurl, default_role and this plugin's own
	 * options.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * @return WP_Error|null
	 */
	public static function require_no_site_settings_change( $route, $method, $params = array() ) {
		$option_write = self::is_option_write_request( $route, $method );
		$fields       = $option_write ? array() : self::site_settings_fields( $route, $method, $params );
		if ( ! $option_write && array() === $fields ) {
			return null;
		}
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		if ( ! self::is_ai_request() && ( '' === $uuid || ! self::app_password_has_extras( get_current_user_id(), $uuid ) ) ) {
			return null;
		}
		$blocked = array();
		if ( $option_write ) {
			// Names as sent, capped for the response and the audit row.
			foreach ( array_slice( array_keys( (array) $params ), 0, 20 ) as $name ) {
				$blocked[] = substr( (string) $name, 0, 191 );
			}
		} else {
			/**
			 * Filters the core /wp/v2/settings names (REST names, such as title
			 * or posts_per_page) an AI client or restricted Application Password
			 * may set (R44SEC-01). url and email stay refused whatever this
			 * returns.
			 *
			 * @param string[] $allowed Allowed REST setting names.
			 */
			$allowed = apply_filters( 'ai_site_connector_ai_settings_allowlist', self::AI_SETTINGS_ALLOWLIST );
			$allowed = array_map( 'strval', (array) $allowed );
			foreach ( $fields as $field ) {
				if ( in_array( $field, self::AI_SETTINGS_DENIED, true ) || ! in_array( $field, $allowed, true ) ) {
					$blocked[] = $field;
				}
			}
		}
		if ( ! $option_write && array() === $blocked ) {
			return null;
		}
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'ai_credential_blocked',
				array(
					'tool'              => 'rest',
					'status'            => 'denied',
					'summary'           => sprintf( 'AI client refused (site_settings): method=%s route=%s fields=%s.', strtoupper( (string) $method ), (string) $route, implode( ',', $blocked ) ),
					'meta'              => array(
						'reason' => 'site_settings',
						'route'  => (string) $route,
						'method' => strtoupper( (string) $method ),
						'fields' => $blocked,
						'uuid'   => $uuid,
						'auth'   => '' === $uuid ? 'oauth2_bearer' : 'application_password',
					),
					'app_password_uuid' => $uuid,
				)
			);
		}
		return new WP_Error(
			'ai_site_connector_settings_protected',
			__( 'AI clients cannot change the site address, the admin email or this setting. Change it from wp-admin or WP-CLI.', 'ai-site-connector' ),
			array(
				'status' => 403,
				'reason' => 'site_settings',
				'fields' => $blocked,
			)
		);
	}

	/**
	 * XML-RPC wp.setOptions names (core's initialise_blog_option_info())
	 * that match a /wp/v2/settings name of ai_site_connector_ai_settings_allowlist
	 * (R45SEC-01). time_zone (gmt_offset) counts as timezone. Names not
	 * listed (users_can_register, the image sizes, any a plugin adds through
	 * xmlrpc_blog_options) have no REST setting, so an AI client cannot set
	 * them.
	 */
	const XMLRPC_OPTION_REST_NAMES = array(
		'blog_title'             => 'title',
		'blog_tagline'           => 'description',
		'time_zone'              => 'timezone',
		'date_format'            => 'date_format',
		'time_format'            => 'time_format',
		'default_comment_status' => 'default_comment_status',
		'default_ping_status'    => 'default_ping_status',
	);

	/**
	 * wp.setOptions names an AI client may never set, whatever the
	 * allowlist filter answers: users_can_register opens public sign-up,
	 * so accounts outlive the credential (R45SEC-01).
	 */
	const XMLRPC_OPTIONS_DENIED = array( 'users_can_register' );

	/**
	 * The wp.setOptions callback wrap_xmlrpc_set_options() replaced.
	 *
	 * @var mixed
	 */
	private static $xmlrpc_set_options_callback = null;

	/**
	 * The running wp.setOptions call while xmlrpc_set_options() watches it
	 * (null otherwise): its options struct, the server's blog_options and
	 * the option names (wp_options) it writes.
	 *
	 * @var array{options: array, blog_options: array, targets: string[]}|null
	 */
	private static $xmlrpc_set_options_call = null;

	/**
	 * The names the running wp.setOptions call is refused for: null until
	 * its first write decides, empty when allowed.
	 *
	 * @var string[]|null
	 */
	private static $xmlrpc_set_options_refused = null;

	/**
	 * Which wp.setOptions names may an AI client not set (R45SEC-01)? Names
	 * core would skip (unknown or read-only in $blog_options) write nothing
	 * and are left out; the rest must map to an allowed REST setting name
	 * (XMLRPC_OPTION_REST_NAMES), and users_can_register never does.
	 *
	 * @param mixed      $options      The method's options struct (name => value).
	 * @param array|null $blog_options The server's blog_options, or null when unknown.
	 * @return string[] Refused names; empty when none.
	 */
	public static function xmlrpc_settings_refused( $options, $blog_options = null ) {
		if ( ! is_array( $options ) ) {
			return array();
		}
		/** This filter is documented in includes/class-permissions.php */
		$allowed = apply_filters( 'ai_site_connector_ai_settings_allowlist', self::AI_SETTINGS_ALLOWLIST );
		$allowed = array_map( 'strval', (array) $allowed );
		$refused = array();
		foreach ( array_keys( $options ) as $name ) {
			$name = (string) $name;
			if ( is_array( $blog_options ) && ( ! isset( $blog_options[ $name ] ) || ! is_array( $blog_options[ $name ] ) || ! empty( $blog_options[ $name ]['readonly'] ) || ! isset( $blog_options[ $name ]['option'] ) ) ) {
				continue;
			}
			if ( in_array( $name, self::XMLRPC_OPTIONS_DENIED, true ) || ! isset( self::XMLRPC_OPTION_REST_NAMES[ $name ] ) || ! in_array( self::XMLRPC_OPTION_REST_NAMES[ $name ], $allowed, true ) ) {
				$refused[] = $name;
			}
		}
		return $refused;
	}

	/**
	 * xmlrpc_methods filter (R45SEC-01): route wp.setOptions through
	 * xmlrpc_set_options(), which checks the settings an AI client sets.
	 *
	 * @param mixed $methods XML-RPC methods, keyed by method name.
	 * @return mixed The methods.
	 */
	public static function wrap_xmlrpc_set_options( $methods ) {
		$own = array( __CLASS__, 'xmlrpc_set_options' );
		if ( is_array( $methods ) && isset( $methods['wp.setOptions'] ) && $own !== $methods['wp.setOptions'] ) {
			self::$xmlrpc_set_options_callback = $methods['wp.setOptions'];
			$methods['wp.setOptions']          = $own;
		}
		return $methods;
	}

	/**
	 * XML-RPC wp.setOptions for every caller (R45SEC-01). Core's method
	 * needs only manage_options and writes every option its blog_options
	 * does not mark read-only, users_can_register included, which
	 * /wp/v2/settings does not even offer: an Administrator's AI credential
	 * could open public registration, and accounts made then outlive the
	 * credential. Core's method runs as usual; at its first write (after
	 * core signed the caller in, so the allowlist filter sees the real
	 * caller) an AI client or restricted Application Password that sets a
	 * name xmlrpc_settings_refused() refuses has every write held back and
	 * gets IXR 403 and an ai_credential_blocked audit row. Others are
	 * unchanged.
	 *
	 * @param mixed $args Method arguments: blog ID, username, password, options.
	 * @return mixed Core's result, or an IXR_Error.
	 */
	public static function xmlrpc_set_options( $args ) {
		$server   = isset( $GLOBALS['wp_xmlrpc_server'] ) && $GLOBALS['wp_xmlrpc_server'] instanceof wp_xmlrpc_server ? $GLOBALS['wp_xmlrpc_server'] : null;
		$callback = self::$xmlrpc_set_options_callback;
		if ( null === $server || null === $callback ) {
			return new IXR_Error( 500, __( 'XML-RPC wp.setOptions is not available.', 'ai-site-connector' ) );
		}
		$options      = is_array( $args ) && isset( $args[3] ) && is_array( $args[3] ) ? $args[3] : array();
		$blog_options = (array) $server->blog_options;
		$targets      = array();
		foreach ( array_keys( $options ) as $name ) {
			if ( isset( $blog_options[ $name ]['option'] ) && empty( $blog_options[ $name ]['readonly'] ) ) {
				$targets[] = (string) $blog_options[ $name ]['option'];
			}
		}
		if ( array() === $targets ) {
			return self::call_xmlrpc_callback( $server, $callback, $args );
		}
		self::$xmlrpc_set_options_call    = array(
			'options'      => $options,
			'blog_options' => $blog_options,
			'targets'      => $targets,
		);
		self::$xmlrpc_set_options_refused = null;
		add_filter( 'pre_update_option', array( __CLASS__, 'hold_xmlrpc_option_write' ), PHP_INT_MAX, 3 );
		try {
			$result = self::call_xmlrpc_callback( $server, $callback, $args );
		} finally {
			remove_filter( 'pre_update_option', array( __CLASS__, 'hold_xmlrpc_option_write' ), PHP_INT_MAX );
			$refused = self::end_xmlrpc_set_options_watch();
		}
		if ( array() === $refused ) {
			return $result;
		}
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'ai_credential_blocked',
				array(
					'tool'              => 'xmlrpc',
					'status'            => 'denied',
					'summary'           => sprintf( 'AI client refused (site_settings): method=wp.setOptions route=/xmlrpc.php fields=%s.', implode( ',', $refused ) ),
					'meta'              => array(
						'reason' => 'site_settings',
						'route'  => '/xmlrpc.php',
						'method' => 'wp.setOptions',
						'fields' => $refused,
						'uuid'   => $uuid,
						'auth'   => '' === $uuid ? 'oauth2_bearer' : 'application_password',
					),
					'app_password_uuid' => $uuid,
				)
			);
		}
		return new IXR_Error( 403, __( 'AI clients cannot change user registration or this setting over XML-RPC. Change it from wp-admin or WP-CLI.', 'ai-site-connector' ) );
	}

	/**
	 * Stop watching the wp.setOptions call xmlrpc_set_options() runs.
	 *
	 * @return string[] The names the call was refused for; empty when allowed.
	 */
	private static function end_xmlrpc_set_options_watch() {
		$refused                          = (array) self::$xmlrpc_set_options_refused;
		self::$xmlrpc_set_options_call    = null;
		self::$xmlrpc_set_options_refused = null;
		return $refused;
	}

	/**
	 * Run the wp.setOptions callback wrap_xmlrpc_set_options() replaced, as
	 * IXR_Server::call() would.
	 *
	 * @param wp_xmlrpc_server $server   The XML-RPC server.
	 * @param mixed            $callback Core's 'this:wp_setOptions', or a plugin's callable.
	 * @param mixed            $args     Method arguments.
	 * @return mixed
	 */
	private static function call_xmlrpc_callback( $server, $callback, $args ) {
		if ( is_string( $callback ) && 0 === strpos( $callback, 'this:' ) ) {
			$method = substr( $callback, 5 );
			return method_exists( $server, $method ) ? $server->$method( $args ) : new IXR_Error( -32601, 'server error. requested class method "' . $method . '" does not exist.' );
		}
		return is_callable( $callback ) ? call_user_func( $callback, $args ) : new IXR_Error( -32601, 'server error. requested method wp.setOptions does not exist.' );
	}

	/**
	 * pre_update_option filter while xmlrpc_set_options() runs a call
	 * (R45SEC-01): at the first write of an option the call names, decide
	 * whether the caller (signed in by core by then) is an AI client or
	 * restricted Application Password that sets a name
	 * xmlrpc_settings_refused() refuses; for one, keep every option the call
	 * names unchanged. Writes of other options (made while signing in, for
	 * example) pass and decide nothing.
	 *
	 * @param mixed  $value     New value.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Current value.
	 * @return mixed $old_value to keep the option, else $value.
	 */
	public static function hold_xmlrpc_option_write( $value, $option = '', $old_value = null ) {
		$call = self::$xmlrpc_set_options_call;
		if ( null === $call || ! in_array( (string) $option, $call['targets'], true ) ) {
			return $value;
		}
		if ( null === self::$xmlrpc_set_options_refused ) {
			$uuid       = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
			$restricted = self::is_ai_request() || ( '' !== $uuid && self::app_password_has_extras( get_current_user_id(), $uuid ) );
			// The allowlist filter runs now, after sign-in, so a filter that
			// answers per user or credential sees the real caller.
			self::$xmlrpc_set_options_refused = $restricted ? self::xmlrpc_settings_refused( $call['options'], $call['blog_options'] ) : array();
		}
		return array() === self::$xmlrpc_set_options_refused ? $value : $old_value;
	}

	/**
	 * rest_comment_query filter (R27SEC-01), and WooCommerce's
	 * woocommerce_rest_product_review_query, whose arguments go to
	 * WP_Comment_Query too (R61SEC-01): core's comment search also
	 * matches the author email, URL and IP, so for an AI client the hit
	 * count would confirm an email or IP it never sees. Tag the query so
	 * the wp_list_comments tool's comments_clauses restriction (R5SEC-15)
	 * also requires a match in the content or author name.
	 *
	 * @param mixed $args    WP_Comment_Query arguments (filter input, so unchecked).
	 * @param mixed $request WP_REST_Request (unused).
	 * @return mixed The arguments, tagged for an AI client's search.
	 */
	public static function restrict_core_comment_search( $args, $request = null ) {
		unset( $request );
		if ( ! is_array( $args ) || ! isset( $args['search'] ) || '' === trim( (string) $args['search'] )
			|| ! class_exists( 'AI_Site_Connector_MCP_Read_Tools' ) || ! self::is_ai_request() ) {
			return $args;
		}
		$args[ AI_Site_Connector_MCP_Read_Tools::COMMENT_SEARCH_VAR ] = (string) $args['search'];
		// Keep these results apart from the cache entries of unrestricted
		// queries: the cache key covers only core's query vars, and a cache
		// hit skips comments_clauses. cache_domain is one of them, and no
		// REST parameter sets it.
		$args['cache_domain'] = 'ai_site_connector_restricted_search';
		// Only acts on tagged queries, so it can stay hooked.
		add_filter( 'comments_clauses', array( 'AI_Site_Connector_MCP_Read_Tools', 'restrict_comment_search' ), 10, 2 );
		return $args;
	}

	/**
	 * rest_prepare_user filter (R30SEC-01): drop the REST_USER_PII_FIELDS
	 * from every user core's users routes return to an AI client
	 * (is_ai_request()), except the client's own user. Core adds most of
	 * them for context=edit, which any list_users user (an Administrator's
	 * AI credential, or the AI Site Operator role given list_users) may ask
	 * for on GET /wp/v2/users, and avatar_urls in every context.
	 *
	 * @param mixed $response WP_REST_Response (filter input, so unchecked).
	 * @param mixed $user     WP_User the response describes.
	 * @param mixed $request  WP_REST_Request (unused).
	 * @return mixed The response, without the user's personal data for an AI client.
	 */
	public static function strip_user_pii( $response, $user = null, $request = null ) {
		unset( $request );
		if ( ! ( $response instanceof WP_HTTP_Response ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || array() === array_intersect_key( $data, array_flip( array_merge( self::REST_USER_PII_FIELDS, array( 'name', 'slug', 'link' ) ) ) ) ) {
			return $response;
		}
		$user_id = $user instanceof WP_User ? (int) $user->ID : ( isset( $data['id'] ) ? (int) $data['id'] : 0 );
		if ( ( $user_id > 0 && get_current_user_id() === $user_id ) || ! self::is_ai_request() ) {
			return $response;
		}
		foreach ( self::REST_USER_PII_FIELDS as $field ) {
			unset( $data[ $field ] );
		}
		// R33SEC-02: the name and slug (and the author link built from it)
		// carry the login name too, for users who are not public authors.
		$user = $user instanceof WP_User ? $user : ( $user_id > 0 ? get_userdata( $user_id ) : false );
		if ( $user instanceof WP_User ) {
			$is_author = self::is_public_author( $user->ID );
			if ( self::hides_user_name_from_ai( $user, $is_author ) ) {
				unset( $data['name'] );
			}
			if ( self::hides_user_slug_from_ai( $user, $is_author ) ) {
				unset( $data['slug'], $data['link'] );
			}
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * woocommerce_rest_prepare_customer filter (R57SEC-01): the WooCommerce
	 * side of strip_user_pii(). GET /wc/v3/customers?role=all lists every
	 * user to a client with list_users, so drop the WC_CUSTOMER_PII_FIELDS
	 * from every customer an AI client gets but its own user.
	 *
	 * @param mixed $response WP_REST_Response (filter input, so unchecked).
	 * @param mixed $user     WP_User the response describes.
	 * @return mixed The response, without the customer's personal data for an AI client.
	 */
	public static function strip_wc_customer_pii( $response, $user = null ) {
		if ( ! ( $response instanceof WP_HTTP_Response ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$user_id = $user instanceof WP_User ? (int) $user->ID : ( isset( $data['id'] ) ? (int) $data['id'] : 0 );
		if ( ( $user_id > 0 && get_current_user_id() === $user_id ) || ! self::is_ai_request() ) {
			return $response;
		}
		$response->set_data( array_diff_key( $data, array_flip( self::WC_CUSTOMER_PII_FIELDS ) ) );
		return $response;
	}

	/**
	 * Whether $name is the user's login name, as core's default display name
	 * and nickname are (R33SEC-01, R33SEC-02). Case-insensitive, as MySQL
	 * compares them.
	 *
	 * @param mixed          $user WP_User, or a row with its fields.
	 * @param mixed          $name Name shown for the user.
	 * @return bool
	 */
	public static function is_login_name( $user, $name ) {
		$login = is_object( $user ) && isset( $user->user_login ) ? trim( (string) $user->user_login ) : '';
		return '' !== $login && is_scalar( $name ) && 0 === strcasecmp( trim( (string) $name ), $login );
	}

	/**
	 * is_public_author() results of this request, by user ID (R34QA-02).
	 *
	 * @var array<int, bool>
	 */
	private static $public_author_memo = array();

	/**
	 * Whether the user has published posts of a REST-visible type, so core
	 * already shows their name and slug to anyone (the author archive, the
	 * view context of /wp/v2/users) (R33SEC-01, R33SEC-02).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_public_author( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}
		// R34QA-02: one count_user_posts() query per user per request, not
		// one per helper call (strip_user_pii() asks for the name and the
		// slug of every user it prepares, revision_rows() for every row).
		if ( ! isset( self::$public_author_memo[ $user_id ] ) ) {
			$types = array_values( (array) get_post_types( array( 'show_in_rest' => true ), 'names' ) );
			self::$public_author_memo[ $user_id ] = array() !== $types && (int) count_user_posts( $user_id, $types, true ) > 0;
		}
		return self::$public_author_memo[ $user_id ];
	}

	/**
	 * Forget the is_public_author() results of this request. Runs on
	 * clean_post_cache, which core fires whenever a post is inserted,
	 * updated or deleted, so a batch that publishes and then lists users
	 * sees the change.
	 *
	 * @return void
	 */
	public static function reset_public_author_memo() {
		self::$public_author_memo = array();
	}

	/**
	 * Whether an AI client must not see this user's display name (R33SEC-01,
	 * R33SEC-02): never for its own user or a public author (core shows
	 * those to anyone). Otherwise, without list_users the client sees no
	 * other user's name at all, as core's /wp/v2/users; with list_users it
	 * sees every name but one that is the user's login name (core's default
	 * display name). The caller decides whether the request is an AI one.
	 *
	 * @param mixed          $user      WP_User, or a row with its fields.
	 * @param bool|null      $is_author Whether the user is a public author, when known.
	 * @return bool
	 */
	public static function hides_user_name_from_ai( $user, $is_author = null ) {
		$user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
		if ( $user_id <= 0 || get_current_user_id() === $user_id ) {
			return false;
		}
		if ( current_user_can( 'list_users' ) && ! self::is_login_name( $user, isset( $user->display_name ) ? $user->display_name : '' ) ) {
			return false;
		}
		return ! ( null === $is_author ? self::is_public_author( $user_id ) : (bool) $is_author );
	}

	/**
	 * Whether an AI client must not see this user's slug (user_nicename, by
	 * default sanitize_title() of the login name) or the author URL built
	 * from it (R33SEC-02): for every user but its own and public authors.
	 *
	 * @param mixed          $user      WP_User, or a row with its fields.
	 * @param bool|null      $is_author Whether the user is a public author, when known.
	 * @return bool
	 */
	public static function hides_user_slug_from_ai( $user, $is_author = null ) {
		$user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
		if ( $user_id <= 0 || get_current_user_id() === $user_id ) {
			return false;
		}
		return ! ( null === $is_author ? self::is_public_author( $user_id ) : (bool) $is_author );
	}

	/**
	 * The user search columns for an AI client: AI_USER_SEARCH_COLUMNS, or
	 * AI_LIST_USERS_SEARCH_COLUMNS when it has list_users (R33SEC-02).
	 *
	 * @return string[]
	 */
	public static function ai_user_search_columns() {
		return current_user_can( 'list_users' ) ? self::AI_LIST_USERS_SEARCH_COLUMNS : self::AI_USER_SEARCH_COLUMNS;
	}

	/**
	 * WP_User_Query arguments of an AI client with list_users (R56SEC-01),
	 * for core's GET /wp/v2/users and wp_list_users: a display-name search
	 * moves out of core's 'search' var into AI_MASKED_NAME_QUERY_VAR, so
	 * mask_login_name_query() runs it on masked_display_name_sql() (and on
	 * the ID, when searched) instead of the raw column, and any display-name
	 * ordering uses that expression too. Without it a wildcard search (or
	 * the row order) would match a hidden name, which is the login name,
	 * and so rebuild the login of every user who kept core's default.
	 * search_columns stays as given.
	 *
	 * @param array<string, mixed> $args WP_User_Query arguments.
	 * @return array<string, mixed>
	 */
	public static function mask_login_name_query_args( array $args ) {
		$mask    = array();
		$columns = isset( $args['search_columns'] ) ? array_values( (array) $args['search_columns'] ) : array();
		if ( isset( $args['search'] ) && is_scalar( $args['search'] ) && '' !== (string) $args['search'] && in_array( 'display_name', $columns, true ) ) {
			$mask = array(
				'search'  => (string) $args['search'],
				'columns' => array_values( array_intersect( $columns, self::AI_LIST_USERS_SEARCH_COLUMNS ) ),
			);
			unset( $args['search'] );
		}
		$args[ self::AI_MASKED_NAME_QUERY_VAR ] = $mask;
		// The masked SQL reads posts, which core's user-query cache does
		// not watch for such a query: never serve it from that cache.
		$args['cache_results'] = false;
		return $args;
	}

	/**
	 * SQL for the display name an AI client with list_users sees in a
	 * WP_User_Query row (R56SEC-01), as hides_user_name_from_ai(): empty
	 * where it is the login name (case-insensitive, trimmed, as
	 * is_login_name()) of a user who is neither the caller nor a public
	 * author (published posts of a REST-visible type, as
	 * is_public_author()); the display_name column otherwise. Built from
	 * table names, the caller's ID and core's posts-by-author SQL only.
	 *
	 * @return string
	 */
	public static function masked_display_name_sql() {
		global $wpdb;
		$users  = $wpdb->users;
		$own    = (int) get_current_user_id();
		$types  = array_values( (array) get_post_types( array( 'show_in_rest' => true ), 'names' ) );
		$author = array() === $types ? '' : " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} " . get_posts_by_author_sql( $types, true, null, true ) . " AND {$wpdb->posts}.post_author = {$users}.ID )";
		// Compared as bytes (after LOWER), as strcasecmp() does: an
		// accent-insensitive collation would call "José" the login "jose"
		// and mask a name the response shows.
		return "( CASE WHEN {$users}.ID <> {$own} AND CAST( LOWER( TRIM( {$users}.display_name ) ) AS BINARY ) = CAST( LOWER( TRIM( {$users}.user_login ) ) AS BINARY ){$author} THEN '' ELSE {$users}.display_name END )";
	}

	/**
	 * Replace every display_name column in an ORDER BY clause with
	 * masked_display_name_sql() (R56SEC-01), keeping each direction.
	 *
	 * @param string $orderby ORDER BY clause.
	 * @return string
	 */
	public static function mask_display_name_order( $orderby ) {
		global $wpdb;
		$orderby = (string) $orderby;
		$column  = '/(?<![\\w.])(?:' . preg_quote( $wpdb->users, '/' ) . '\\.)?display_name(?!\\w)/i';
		if ( ! preg_match( $column, $orderby ) ) {
			return $orderby;
		}
		$name = self::masked_display_name_sql();
		return (string) preg_replace_callback(
			$column,
			static function () use ( $name ) {
				return $name;
			},
			$orderby
		);
	}

	/**
	 * pre_user_query action (R56SEC-01) for a query mask_login_name_query_args()
	 * prepared: add its search, run on the ID and masked_display_name_sql()
	 * with core's wildcard rules (a leading or trailing "*"; neither means
	 * an exact match), and order by the masked name wherever the query
	 * orders by display_name.
	 *
	 * @param mixed $query WP_User_Query (action input, so unchecked).
	 * @return void
	 */
	public static function mask_login_name_query( $query ) {
		if ( ! ( $query instanceof WP_User_Query ) || ! isset( $query->query_vars[ self::AI_MASKED_NAME_QUERY_VAR ] ) || ! is_array( $query->query_vars[ self::AI_MASKED_NAME_QUERY_VAR ] ) ) {
			return;
		}
		global $wpdb;
		$mask                               = $query->query_vars[ self::AI_MASKED_NAME_QUERY_VAR ];
		$query->query_vars['cache_results'] = false;
		if ( isset( $mask['search'] ) && is_scalar( $mask['search'] ) ) {
			$search   = trim( (string) $mask['search'] );
			$leading  = ltrim( $search, '*' ) !== $search;
			$trailing = rtrim( $search, '*' ) !== $search;
			if ( $leading || $trailing ) {
				$search = trim( $search, '*' );
			}
			$like  = ( $leading ? '%' : '' ) . $wpdb->esc_like( $search ) . ( $trailing ? '%' : '' );
			$parts = array();
			foreach ( isset( $mask['columns'] ) ? (array) $mask['columns'] : array() as $column ) {
				if ( 'ID' === $column ) {
					// Digits only: MySQL casts a string such as '1abc' to
					// the integer 1, so "ID = '1abc'" would match user 1
					// on a term that is no ID at all.
					if ( '' !== $search && ctype_digit( $search ) ) {
						$parts[] = "{$wpdb->users}.ID" . $wpdb->prepare( ' = %s', $search );
					}
				} elseif ( 'display_name' === $column ) {
					$parts[] = self::masked_display_name_sql() . $wpdb->prepare( ' LIKE %s', $like );
				}
			}
			// No column left: match nothing rather than everything.
			$query->query_where = ( is_string( $query->query_where ) ? $query->query_where : '' ) . ( array() === $parts ? ' AND 1 = 0' : ' AND (' . implode( ' OR ', $parts ) . ')' );
		}
		if ( is_string( $query->query_orderby ) && '' !== $query->query_orderby ) {
			$query->query_orderby = self::mask_display_name_order( $query->query_orderby );
		}
	}

	/**
	 * xmlrpc_prepare_user filter (R30SEC-01): the XML-RPC side of
	 * strip_user_pii(). Core's wp.getUsers and wp.getUser (list_users /
	 * edit_user) return each user's email and login name through
	 * wp_xmlrpc_server::_prepare_user(), and an AI credential signs in to
	 * XML-RPC with its Application Password, so drop them for an AI
	 * client, except on its own user (wp.getProfile).
	 *
	 * @param mixed $user_data Prepared user array (filter input, so unchecked).
	 * @param mixed $user      WP_User.
	 * @param mixed $fields    Requested fields (unused).
	 * @return mixed The array, without the user's personal data for an AI client.
	 */
	public static function strip_xmlrpc_user_pii( $user_data, $user = null, $fields = null ) {
		unset( $fields );
		if ( ! is_array( $user_data ) || array() === array_intersect_key( $user_data, array_flip( array_merge( self::XMLRPC_USER_PII_FIELDS, array( 'display_name', 'nicename' ) ) ) ) ) {
			return $user_data;
		}
		$user_id = $user instanceof WP_User ? (int) $user->ID : ( isset( $user_data['user_id'] ) ? (int) $user_data['user_id'] : 0 );
		if ( ( $user_id > 0 && get_current_user_id() === $user_id ) || ! self::is_ai_request() ) {
			return $user_data;
		}
		foreach ( self::XMLRPC_USER_PII_FIELDS as $field ) {
			unset( $user_data[ $field ] );
		}
		// R33SEC-02: as strip_user_pii(), the display name and nicename.
		$user = $user instanceof WP_User ? $user : ( $user_id > 0 ? get_userdata( $user_id ) : false );
		if ( $user instanceof WP_User ) {
			$is_author = self::is_public_author( $user->ID );
			if ( self::hides_user_name_from_ai( $user, $is_author ) ) {
				unset( $user_data['display_name'] );
			}
			if ( self::hides_user_slug_from_ai( $user, $is_author ) ) {
				unset( $user_data['nicename'] );
			}
		}
		return $user_data;
	}

	/**
	 * The XML-RPC user-listing method (wp.getAuthors or wp.getUsers) an AI
	 * client is about to run its get_users() query for, or '' (R30SEC-01,
	 * R31QA-01).
	 *
	 * @var string
	 */
	private static $xmlrpc_user_query_method = '';

	/**
	 * xmlrpc_call action (R30SEC-01, R31QA-01): core fires it after sign-in
	 * and before each method body runs (once per method inside
	 * system.multicall). Note whether this one is wp.getAuthors or
	 * wp.getUsers for an AI client, so the get_users() query it runs next
	 * neither returns nor sorts by another user's login name or email.
	 *
	 * @param mixed $method XML-RPC method name.
	 * @return void
	 */
	public static function watch_xmlrpc_get_authors( $method ) {
		self::$xmlrpc_user_query_method = in_array( $method, array( 'wp.getAuthors', 'wp.getUsers' ), true ) && self::is_ai_request() ? (string) $method : '';
	}

	/**
	 * pre_user_query action (R30SEC-01, R31QA-01), for the get_users() query
	 * an AI client's XML-RPC wp.getAuthors or wp.getUsers runs next.
	 *
	 * wp_xmlrpc_server::wp_getAuthors() returns every user's user_login
	 * straight from get_users(), with no filter on the rows, so for that
	 * query select an empty user_login for every user but the caller.
	 * wp_getUsers() strips the login and email from each row
	 * (strip_xmlrpc_user_pii()) but passes the caller's orderby to
	 * get_users(), whose default is the login name. For both, order by
	 * display name wherever the query would order by login name, email or
	 * nicename (slug, hidden for users who are not public authors),
	 * so the row order gives neither away either. One query only: the flag
	 * clears here.
	 *
	 * @param mixed $query WP_User_Query (action input, so unchecked).
	 * @return void
	 */
	public static function hide_xmlrpc_author_logins( $query ) {
		$method = self::$xmlrpc_user_query_method;
		if ( '' === $method || ! ( $query instanceof WP_User_Query ) ) {
			return;
		}
		global $wpdb;
		$users = $wpdb->users;
		if ( 'wp.getAuthors' === $method ) {
			$fields = is_string( $query->query_fields ) ? $query->query_fields : '';
			$column = '/(?<![\\w.])' . preg_quote( $users . '.user_login', '/' ) . '(?!\\w)/';
			if ( ! preg_match( $column, $fields ) ) {
				return;
			}
			$own    = (int) get_current_user_id();
			$fields = (string) preg_replace(
				$column,
				"CASE WHEN {$users}.ID = {$own} THEN {$users}.user_login ELSE '' END AS user_login",
				$fields
			);
			// R33SEC-01: core's default display name is the login name, so
			// blank another user's display name where it still is.
			$query->query_fields = (string) preg_replace(
				'/(?<![\\w.])' . preg_quote( $users . '.display_name', '/' ) . '(?!\\w)/',
				"CASE WHEN {$users}.ID <> {$own} AND LOWER( TRIM( {$users}.display_name ) ) = LOWER( TRIM( {$users}.user_login ) ) THEN '' ELSE {$users}.display_name END AS display_name",
				$fields
			);
		} elseif ( ! isset( $query->query_vars['fields'] ) || 'all_with_meta' !== $query->query_vars['fields'] ) {
			// Not wp_getUsers()' own query (it always asks for all_with_meta).
			return;
		}
		self::$xmlrpc_user_query_method = '';
		if ( is_string( $query->query_orderby ) ) {
			// WP_User_Query orders by user_login / user_email / user_nicename,
			// with or without the table name; keep each clause's direction.
			// R33SEC-02: the nicename (slug) is hidden for users who are not
			// public authors, so never order by it either, as on REST.
			// R33SEC-01 (round 8): for wp.getAuthors the raw display_name
			// column (core's default is the login name, blanked above only
			// in the SELECT list) is hidden too, so order by ID there, as
			// REST who=authors does.
			$is_authors           = 'wp.getAuthors' === $method;
			$query->query_orderby = (string) preg_replace(
				$is_authors
					? '/(?<![\\w.])(?:' . preg_quote( $users, '/' ) . '\\.)?(?:user_(?:login|email|nicename)|display_name)(?!\\w)/i'
					: '/(?<![\\w.])(?:' . preg_quote( $users, '/' ) . '\\.)?user_(?:login|email|nicename)(?!\\w)/i',
				$is_authors ? "{$users}.ID" : "{$users}.display_name",
				$query->query_orderby
			);
			if ( ! $is_authors && current_user_can( 'list_users' ) ) {
				// R56SEC-01: a display name wp.getUsers blanks (the login
				// of a user who is not a public author) must not place the
				// row either. Core refuses wp.getUsers without list_users.
				$masked = self::mask_display_name_order( $query->query_orderby );
				if ( $masked !== $query->query_orderby ) {
					// The masked order reads posts: no user-query cache.
					$query->query_vars['cache_results'] = false;
					$query->query_orderby               = $masked;
				}
			}
		}
	}

	/**
	 * xmlrpc_prepare_page filter (R33SEC-01 review): wp.getPage and
	 * wp.getPages return the page author's display name as wp_author and
	 * wp_author_display_name. Blank both for an AI client where
	 * hides_user_name_from_ai() hides the name.
	 *
	 * @param mixed $page_data Prepared page array (filter input, so unchecked).
	 * @param mixed $page      WP_Post.
	 * @return mixed The array, without the author's name where hidden.
	 */
	public static function strip_xmlrpc_page_author_name( $page_data, $page = null ) {
		if ( ! is_array( $page_data ) || ! ( isset( $page_data['wp_author'] ) || isset( $page_data['wp_author_display_name'] ) ) ) {
			return $page_data;
		}
		$author_id = $page instanceof WP_Post ? (int) $page->post_author : ( isset( $page_data['wp_author_id'] ) && is_numeric( $page_data['wp_author_id'] ) ? (int) $page_data['wp_author_id'] : 0 );
		$author    = $author_id > 0 ? get_userdata( $author_id ) : false;
		if ( ! ( $author instanceof WP_User ) || ! self::is_ai_request() || ! self::hides_user_name_from_ai( $author ) ) {
			return $page_data;
		}
		foreach ( array( 'wp_author', 'wp_author_display_name' ) as $field ) {
			if ( isset( $page_data[ $field ] ) ) {
				$page_data[ $field ] = '';
			}
		}
		return $page_data;
	}

	/**
	 * rest_request_after_callbacks filter (R33SEC-01 review): core's
	 * WP_REST_Templates_Controller (GET /wp/v2/templates, /wp/v2/template-parts,
	 * their single items and autosaves) returns author_text, the creating
	 * user's display name (core's default is the login name), with no
	 * rest_prepare filter. For an AI client, blank it on every item whose
	 * author hides_user_name_from_ai() hides, where it is that user's name.
	 * _fields can drop author (and id) from an item while keeping
	 * author_text, so the author is resolved without them too: from the
	 * template itself, looked up by its id or the route's, and failing that
	 * from the name shown (R33SEC-01 review, round 7).
	 *
	 * @param mixed $response Response (filter input, so unchecked).
	 * @param mixed $handler  Route handler (unused).
	 * @param mixed $request  WP_REST_Request.
	 * @return mixed The response, without hidden author names.
	 */
	public static function strip_template_author_text( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( ! ( $response instanceof WP_HTTP_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $response;
		}
		if ( ! preg_match( '#^/wp/v2/(?:templates|template-parts)(?:/|$)#i', (string) $request->get_route() ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! self::is_ai_request() ) {
			return $response;
		}
		$is_list = array_key_exists( 0, $data ) && ! array_key_exists( 'author_text', $data );
		$items   = $is_list ? $data : array( $data );
		$changed = false;
		$type    = preg_match( '#^/wp/v2/template-parts(?:/|$)#i', (string) $request->get_route() ) ? 'wp_template_part' : 'wp_template';
		foreach ( $items as $key => $item ) {
			if ( ! is_array( $item ) || ! isset( $item['author_text'] ) || '' === $item['author_text'] ) {
				continue;
			}
			$shown = trim( (string) $item['author_text'] );
			if ( array_key_exists( 'author', $item ) ) {
				$author_id = is_numeric( $item['author'] ) ? (int) $item['author'] : 0;
				$hidden    = $author_id > 0 && self::hides_template_author_text( get_userdata( $author_id ), $shown );
			} else {
				// _fields omitted author: look the template up instead.
				$author_id = self::template_author_id( $item, $request, $type, $is_list );
				$hidden    = ( $author_id > 0 && self::hides_template_author_text( get_userdata( $author_id ), $shown ) )
					|| self::hides_template_author_name( $shown );
			}
			if ( ! $hidden ) {
				continue;
			}
			$items[ $key ]['author_text'] = '';
			$changed                      = true;
		}
		if ( $changed ) {
			$response->set_data( $is_list ? $items : $items[0] );
		}
		return $response;
	}

	/**
	 * Whether author_text $shown is $author's own name (not a theme's,
	 * plugin's or the site's, core's other original_source values) and
	 * hides_user_name_from_ai() hides it (R33SEC-01 review).
	 *
	 * @param mixed  $author WP_User, or false.
	 * @param string $shown  author_text shown.
	 * @return bool
	 */
	private static function hides_template_author_text( $author, $shown ) {
		if ( ! ( $author instanceof WP_User ) || ! self::hides_user_name_from_ai( $author ) ) {
			return false;
		}
		return 0 === strcasecmp( $shown, trim( (string) $author->display_name ) ) || self::is_login_name( $author, $shown );
	}

	/**
	 * The author ID of a templates-route item whose response omits author
	 * (_fields), from the template itself: looked up by the item's id, or
	 * on a single-item route by the route's (R33SEC-01 review, round 7).
	 * get_block_template() is WordPress 5.8+, as the routes are.
	 *
	 * @param array           $item    Response item.
	 * @param WP_REST_Request $request Request.
	 * @param string          $type    wp_template or wp_template_part.
	 * @param bool            $is_list Whether the response is a list.
	 * @return int 0 when unknown.
	 */
	private static function template_author_id( $item, $request, $type, $is_list ) {
		$id = isset( $item['id'] ) && is_string( $item['id'] ) ? $item['id'] : '';
		if ( '' === $id && ! $is_list ) {
			// An autosave or revision is not the template the route names.
			$route = (string) $request->get_route();
			if ( preg_match( '#^/wp/v2/(?:templates|template-parts)/(.+)$#i', $route, $m ) && ! preg_match( '#/(?:autosaves|revisions)(?:/|$)#i', $route ) ) {
				$id = rawurldecode( $m[1] );
			}
		}
		if ( '' === $id || ! function_exists( 'get_block_template' ) ) {
			return 0;
		}
		$template = get_block_template( $id, $type );
		return null !== $template && is_numeric( $template->author ) ? (int) $template->author : 0;
	}

	/**
	 * Whether author_text $shown, on an item whose author is not otherwise
	 * known, is the login name or display name of a user whose name
	 * hides_user_name_from_ai() hides: the fallback when _fields drops both
	 * author and id, and for autosaves and revisions, whose author the
	 * template lookup does not give (R33SEC-01 review, round 7).
	 *
	 * @param string $shown author_text shown.
	 * @return bool
	 */
	private static function hides_template_author_name( $shown ) {
		if ( '' === $shown ) {
			return false;
		}
		$by_login = get_user_by( 'login', $shown );
		if ( $by_login instanceof WP_User && self::hides_template_author_text( $by_login, $shown ) ) {
			return true;
		}
		$named = get_users(
			array(
				'search'         => $shown,
				'search_columns' => array( 'display_name' ),
				'number'         => 20,
				'count_total'    => false,
			)
		);
		foreach ( $named as $user ) {
			if ( self::hides_template_author_text( $user, $shown ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Users whose cached row mask_xmlrpc_author_names() replaced, by ID.
	 *
	 * @var array<int,true>
	 */
	private static $masked_xmlrpc_authors = array();

	/**
	 * xmlrpc_call action (R33SEC-01 review): core's metaWeblog.getPost and
	 * metaWeblog.getRecentPosts read each post author's display name
	 * (wp_author_display_name) straight from get_userdata(), with no filter
	 * on the result. For an AI client, before the method body runs, put a
	 * copy of each such author's user row with an empty display name in
	 * the object cache, for every author hides_user_name_from_ai() hides;
	 * get_userdata() reads it from there. The copy never leaves this
	 * request: with a persistent object cache the users group turns
	 * request-local first. It is dropped at the next XML-RPC method (inside
	 * system.multicall) and at shutdown.
	 *
	 * @param mixed $method XML-RPC method name.
	 * @param mixed $args   Method arguments (escaped by core).
	 * @return void
	 */
	public static function mask_xmlrpc_author_names( $method, $args = null ) {
		self::unmask_xmlrpc_author_names();
		if ( ! in_array( $method, array( 'metaWeblog.getPost', 'metaWeblog.getRecentPosts' ), true ) ) {
			return;
		}
		if ( is_array( $args ) ) {
			$arg_sets = array( $args );
		} else {
			// WordPress < 5.7 fires xmlrpc_call with the method name alone.
			// Read the arguments of the core method running it (its frame on
			// the call stack), which covers a server built outside
			// xmlrpc.php and each inner call of system.multicall; else the
			// request core's global server is handling (inside
			// system.multicall: every inner call of this method).
			$stack_args = self::running_xmlrpc_method_args( $method );
			$arg_sets   = null !== $stack_args ? array( $stack_args ) : self::current_xmlrpc_params( $method );
		}
		if ( array() === $arg_sets || ! self::is_ai_request() ) {
			return;
		}
		$author_ids = array();
		foreach ( $arg_sets as $set ) {
			if ( 'metaWeblog.getPost' === $method ) {
				$post = isset( $set[0] ) && is_scalar( $set[0] ) ? get_post( (int) $set[0] ) : null;
				if ( $post instanceof WP_Post ) {
					$author_ids[] = (int) $post->post_author;
				}
				continue;
			}
			// The query core's mw_getRecentPosts() runs next.
			$query = isset( $set[3] ) && is_scalar( $set[3] ) ? array( 'numberposts' => absint( $set[3] ) ) : array();
			foreach ( (array) wp_get_recent_posts( $query ) as $entry ) {
				if ( isset( $entry['post_author'] ) ) {
					$author_ids[] = (int) $entry['post_author'];
				}
			}
		}
		foreach ( array_unique( $author_ids ) as $author_id ) {
			$author = $author_id > 0 ? get_userdata( $author_id ) : false;
			if ( ! ( $author instanceof WP_User ) || ! self::hides_user_name_from_ai( $author ) ) {
				continue;
			}
			if ( array() === self::$masked_xmlrpc_authors && wp_using_ext_object_cache() ) {
				wp_cache_add_non_persistent_groups( array( 'users' ) );
			}
			$row               = clone $author->data;
			$row->display_name = '';
			wp_cache_set( $author_id, $row, 'users' );
			self::$masked_xmlrpc_authors[ $author_id ] = true;
		}
	}

	/**
	 * The arguments of the wp_xmlrpc_server method behind $method that is
	 * running now (R33SEC-01 review, WordPress < 5.7, where xmlrpc_call
	 * does not pass them): read from that method's frame on the call stack.
	 * Null when no such frame is found.
	 *
	 * @param string $method metaWeblog.getPost or metaWeblog.getRecentPosts.
	 * @return array|null
	 */
	private static function running_xmlrpc_method_args( $method ) {
		$functions = array(
			'metaWeblog.getPost'        => 'mw_getPost',
			'metaWeblog.getRecentPosts' => 'mw_getRecentPosts',
		);
		if ( ! isset( $functions[ $method ] ) || ! class_exists( 'wp_xmlrpc_server', false ) ) {
			return null;
		}
		// Only reached on WordPress < 5.7, for these two methods.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace, PHPCompatibility.FunctionUse.ArgumentFunctionsReportCurrentValue.NeedsInspection -- reads core's method arguments, which xmlrpc_call does not pass before WordPress 5.7.
			if ( isset( $frame['object'], $frame['args'][0] ) && $functions[ $method ] === $frame['function'] && $frame['object'] instanceof wp_xmlrpc_server && is_array( $frame['args'][0] ) ) {
				return $frame['args'][0];
			}
		}
		return null;
	}

	/**
	 * The parameter lists of the XML-RPC calls to $method in the request
	 * core's server is running (R33SEC-01 review, WordPress < 5.7): the
	 * request itself when its method is $method, or each inner call to
	 * $method when it is system.multicall. Empty when there is none.
	 *
	 * @param string $method XML-RPC method name.
	 * @return array<int,array>
	 */
	private static function current_xmlrpc_params( $method ) {
		$server  = isset( $GLOBALS['wp_xmlrpc_server'] ) && is_object( $GLOBALS['wp_xmlrpc_server'] ) ? $GLOBALS['wp_xmlrpc_server'] : null;
		$message = null !== $server && isset( $server->message ) && is_object( $server->message ) ? $server->message : null;
		if ( null === $message || ! isset( $message->methodName, $message->params ) || ! is_array( $message->params ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- core's IXR_Message property.
			return array();
		}
		$outer = $message->methodName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- core's IXR_Message property.
		if ( $method === $outer ) {
			return array( $message->params );
		}
		if ( 'system.multicall' !== $outer || ! isset( $message->params[0] ) || ! is_array( $message->params[0] ) ) {
			return array();
		}
		$sets = array();
		foreach ( $message->params[0] as $call ) {
			if ( is_array( $call ) && isset( $call['methodName'], $call['params'] ) && $method === $call['methodName'] && is_array( $call['params'] ) ) {
				$sets[] = $call['params'];
			}
		}
		return $sets;
	}

	/**
	 * Drop the user rows mask_xmlrpc_author_names() put in the object cache
	 * (R33SEC-01 review), so the next read loads the real row.
	 *
	 * @return void
	 */
	public static function unmask_xmlrpc_author_names() {
		foreach ( array_keys( self::$masked_xmlrpc_authors ) as $author_id ) {
			wp_cache_delete( $author_id, 'users' );
		}
		self::$masked_xmlrpc_authors = array();
	}

	/**
	 * Blocks core's block renderer (GET or POST
	 * /wp/v2/block-renderer/<name>) draws a user's avatar and name for:
	 * core/avatar (attributes.userId, else the post_id's author) and
	 * core/post-author, core/post-author-name and core/post-author-biography
	 * (the post_id's author) (R32SEC-01).
	 */
	const USER_BLOCKS = array( 'core/avatar', 'core/post-author', 'core/post-author-name', 'core/post-author-biography' );

	/**
	 * rest_pre_dispatch filter (R32SEC-01): core's block renderer needs only
	 * edit_posts (edit_post for a post_id), and core/avatar renders
	 * get_avatar() for any attributes.userId, with the user's display name
	 * (which defaults to the login name) as alt text; core/post-author does
	 * the same for a post's author. The AI Site Operator role has
	 * edit_posts but not list_users, so for an AI client (is_ai_request())
	 * without list_users refuse those blocks when the user they would draw
	 * is not the client's own. hash_free_avatar_data() keeps the Gravatar
	 * hash out of every other avatar an AI client is shown.
	 *
	 * @param mixed $result  Short-circuit value.
	 * @param mixed $server  WP_REST_Server (unused).
	 * @param mixed $request WP_REST_Request.
	 * @return mixed The short-circuit value, or a 403 WP_Error.
	 */
	public static function refuse_block_renderer_user_pii( $result, $server = null, $request = null ) {
		unset( $server );
		if ( null !== $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}
		$route = strtolower( untrailingslashit( (string) $request->get_route() ) );
		if ( 1 !== preg_match( '#^/wp/v2/block-renderer/([^/]+/[^/]+)$#', $route, $m ) ) {
			return $result;
		}
		$params = method_exists( $request, 'get_params' ) ? (array) $request->get_params() : array();
		// A name query or body parameter outranks the route's own (core's
		// URL parameters come last), and core renders that block, so judge
		// the block it will render. URL parameters are not set yet here.
		$block = isset( $params['name'] ) && is_string( $params['name'] ) && '' !== $params['name'] ? strtolower( $params['name'] ) : $m[1];
		if ( ! in_array( $block, self::USER_BLOCKS, true ) || ! self::is_ai_request() ) {
			return $result;
		}
		$target = self::block_renderer_target_user( $block, $params );
		if ( $target <= 0 || get_current_user_id() === $target || current_user_can( 'list_users' ) ) {
			return $result;
		}
		return new WP_Error(
			'ai_site_connector_user_pii_block',
			__( 'AI clients cannot render another user\'s avatar or author block without the list_users capability.', 'ai-site-connector' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The user core's block renderer would draw for a USER_BLOCKS block:
	 * core/avatar's attributes.userId, else (and for core/post-author) the
	 * author of post_id. 0 when none.
	 *
	 * @param string $block  Block name.
	 * @param array  $params Request parameters.
	 * @return int
	 */
	private static function block_renderer_target_user( $block, array $params ) {
		$attributes = isset( $params['attributes'] ) ? $params['attributes'] : array();
		if ( is_string( $attributes ) ) {
			$decoded    = json_decode( $attributes, true );
			$attributes = is_array( $decoded ) ? $decoded : array();
		}
		if ( 'core/avatar' === $block && is_array( $attributes ) && isset( $attributes['userId'] )
			&& is_scalar( $attributes['userId'] ) && is_numeric( $attributes['userId'] ) ) {
			$user_id = (int) $attributes['userId'];
			if ( 0 !== $user_id ) {
				return abs( $user_id );
			}
		}
		$post_id = isset( $params['post_id'] ) && is_scalar( $params['post_id'] ) ? absint( $params['post_id'] ) : 0;
		return $post_id > 0 ? (int) get_post_field( 'post_author', $post_id ) : 0;
	}

	/**
	 * render_block filter (R32SEC-01 review): rest_pre_dispatch only sees
	 * the block a block-renderer request names, but core renders every
	 * block nested in it too (core/post-content of the client's own draft
	 * holding <!-- wp:avatar {"userId":N} /-->, a synced pattern, a
	 * template part), and a post's content.rendered renders its blocks the
	 * same way. So wherever a USER_BLOCKS block renders for an AI client
	 * (is_ai_request()) without list_users, its markup is dropped unless
	 * the user it draws is the client's own.
	 *
	 * @param mixed $content  Rendered block markup.
	 * @param mixed $block    Parsed block.
	 * @param mixed $instance WP_Block being rendered.
	 * @return mixed The markup, or '' for another user's block.
	 */
	public static function hide_nested_user_blocks( $content, $block = null, $instance = null ) {
		if ( ! is_array( $block ) || ! isset( $block['blockName'] ) || ! is_string( $block['blockName'] ) ) {
			return $content;
		}
		$name = strtolower( $block['blockName'] );
		if ( ! in_array( $name, self::USER_BLOCKS, true ) || ! self::is_ai_request() || current_user_can( 'list_users' ) ) {
			return $content;
		}
		$target = self::rendered_block_target_user( $name, $block, $instance );
		if ( 0 === $target || ( $target > 0 && get_current_user_id() === $target ) ) {
			return $content;
		}
		return '';
	}

	/**
	 * The user a rendered USER_BLOCKS block draws, as core resolves it:
	 * the commentId context's comment author, else core/avatar's
	 * attrs.userId, else (and for the post-author blocks) the postId context's
	 * (or current post's) author. 0 when it draws no user; -1 when that
	 * cannot be told, so the caller fails closed.
	 *
	 * @param string $name     Lower-cased block name.
	 * @param array  $block    Parsed block.
	 * @param mixed  $instance WP_Block being rendered.
	 * @return int
	 */
	private static function rendered_block_target_user( $name, array $block, $instance ) {
		$attrs   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$context = is_object( $instance ) && isset( $instance->context ) && is_array( $instance->context ) ? $instance->context : array();
		if ( 'core/avatar' === $name ) {
			// Core's own order: a comment context wins over attrs.userId.
			if ( isset( $context['commentId'] ) ) {
				$comment = is_scalar( $context['commentId'] ) ? get_comment( absint( $context['commentId'] ) ) : null;
				return $comment instanceof WP_Comment ? (int) $comment->user_id : -1;
			}
			if ( isset( $attrs['userId'] ) ) {
				if ( ! is_scalar( $attrs['userId'] ) || ! is_numeric( $attrs['userId'] ) ) {
					return -1;
				}
				$user_id = abs( (int) $attrs['userId'] );
				if ( $user_id > 0 ) {
					return $user_id;
				}
			}
		}
		$post_id = isset( $context['postId'] ) && is_scalar( $context['postId'] ) ? absint( $context['postId'] ) : 0;
		if ( 0 === $post_id ) {
			$post_id = (int) get_the_ID();
		}
		return $post_id > 0 ? (int) get_post_field( 'post_author', $post_id ) : 0;
	}

	/**
	 * pre_get_avatar_data filter (R32SEC-01): while an AI client
	 * (is_ai_request()) is served, every avatar but its own user's resolves
	 * to Gravatar's default image with no hash in the URL, so no rendered
	 * block, comment or other markup hands it a hash of another user's or
	 * commenter's email to check guesses against.
	 *
	 * @param mixed $args        Avatar arguments (filter input, so unchecked).
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 * @return mixed The arguments, with a hash-free url for an AI client.
	 */
	public static function hash_free_avatar_data( $args, $id_or_email = null ) {
		if ( ! is_array( $args ) || ! self::is_ai_request() ) {
			return $args;
		}
		$own = get_current_user_id();
		if ( $own > 0 && self::avatar_user_id( $id_or_email ) === $own ) {
			return $args;
		}
		$size    = isset( $args['size'] ) && is_numeric( $args['size'] ) && (int) $args['size'] > 0 ? (int) $args['size'] : 96;
		$default = isset( $args['default'] ) && is_string( $args['default'] ) && '' !== $args['default'] ? $args['default'] : 'mm';
		if ( in_array( $default, array( 'mystery', 'mystery-man', 'gravatar_default' ), true ) ) {
			$default = 'mm';
		}
		$args['url']          = 'https://secure.gravatar.com/avatar/?s=' . $size . '&d=' . rawurlencode( $default ) . '&f=y&r=g';
		$args['found_avatar'] = false;
		return $args;
	}

	/**
	 * The user an avatar request is for, as get_avatar_data() resolves it;
	 * 0 for a guest commenter or an address that is not the caller's.
	 *
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 * @return int
	 */
	private static function avatar_user_id( $id_or_email ) {
		if ( is_numeric( $id_or_email ) ) {
			return absint( $id_or_email );
		}
		if ( $id_or_email instanceof WP_User ) {
			return (int) $id_or_email->ID;
		}
		if ( $id_or_email instanceof WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( $id_or_email instanceof WP_Comment ) {
			return (int) $id_or_email->user_id;
		}
		if ( is_string( $id_or_email ) && '' !== $id_or_email ) {
			$me = wp_get_current_user();
			if ( '' !== (string) $me->user_email && 0 === strcasecmp( (string) $me->user_email, $id_or_email ) ) {
				return (int) $me->ID;
			}
		}
		return 0;
	}

	/**
	 * rest_user_query filter (R30SEC-01): with list_users, core searches
	 * GET /wp/v2/users across user_email and user_login too (WP_User_Query
	 * picks user_email for a search containing "@"), so for an AI client
	 * the hit count would confirm an address or login name it never sees.
	 * Keep its search on AI_USER_SEARCH_COLUMNS (the columns core allows a
	 * user without list_users), and its ordering off email and login.
	 *
	 * R33SEC-02: slugs of users who are not public authors are hidden from
	 * AI clients (hides_user_slug_from_ai()), so a slug lookup (?slug=,
	 * nicename__in) only matches public authors, a list_users search skips
	 * the slug and ordering by slug falls back to display name. A search
	 * without list_users that core does not already limit to public
	 * authors (who=authors) is limited to them too, as names and slugs of
	 * other users are hidden from such a client. A client without
	 * list_users whose list core does not limit (who=authors) orders by ID
	 * instead of by slug or name, as those of authors with no published
	 * posts are hidden.
	 *
	 * R56SEC-01: with list_users the search and any display-name order run
	 * on the masked name (mask_login_name_query_args()), so neither matches
	 * nor places a hidden display name, which is the user's login name.
	 *
	 * Also hooked to woocommerce_rest_customer_query, whose email filter is a
	 * search on user_email (R57SEC-01).
	 *
	 * @param mixed $args    WP_User_Query arguments (filter input, so unchecked).
	 * @param mixed $request WP_REST_Request (unused).
	 * @return mixed The arguments, restricted for an AI client.
	 */
	public static function restrict_core_user_search( $args, $request = null ) {
		unset( $request );
		if ( ! is_array( $args ) ) {
			return $args;
		}
		// Any search at all, even only wildcards and spaces: WP_User_Query
		// still matches an embedded space, so nothing is treated as empty.
		$search  = isset( $args['search'] ) && is_scalar( $args['search'] ) && '' !== (string) $args['search'];
		$by      = isset( $args['orderby'] ) && is_string( $args['orderby'] ) ? strtolower( $args['orderby'] ) : '';
		$orderby = in_array( $by, array( 'email', 'user_email', 'login', 'user_login' ), true );
		$slugs   = ! empty( $args['nicename__in'] ) || ( isset( $args['nicename'] ) && is_scalar( $args['nicename'] ) && '' !== (string) $args['nicename'] );
		$by_slug = in_array( $by, array( 'nicename', 'user_nicename' ), true );
		$by_name = in_array( $by, array( 'name', 'display_name' ), true );
		if ( ( ! $search && ! $orderby && ! $slugs && ! $by_slug && ! $by_name ) || ! self::is_ai_request() ) {
			return $args;
		}
		$full = current_user_can( 'list_users' );
		if ( $search ) {
			$allowed                = self::ai_user_search_columns();
			$asked                  = isset( $args['search_columns'] ) ? array_values( array_intersect( (array) $args['search_columns'], $allowed ) ) : array();
			$args['search_columns'] = array() !== $asked ? $asked : $allowed;
		}
		if ( ( $slugs || ( $search && ! $full ) ) && empty( $args['has_published_posts'] ) ) {
			$args['has_published_posts'] = array_values( (array) get_post_types( array( 'show_in_rest' => true ), 'names' ) );
		}
		if ( ! $full && empty( $args['has_published_posts'] ) && ( $by_slug || $by_name ) ) {
			// who=authors without list_users lists authors with no
			// published posts too, whose slug and name are both hidden:
			// order by ID, which the response shows anyway.
			$args['orderby'] = 'ID';
		} elseif ( $orderby || ( $by_slug && $full ) ) {
			$args['orderby'] = 'display_name';
		}
		// R56SEC-01: with list_users the search and the display-name order
		// reach users whose name is hidden (it is their login name).
		return $full ? self::mask_login_name_query_args( $args ) : $args;
	}

	/**
	 * Per-Application-Password scope + IP allowlist + expiry enforcement.
	 *
	 * Returns true (allow), null (no-op — request not authed via App Password,
	 * or password has no extras), or WP_Error (deny). Called from the
	 * rest_pre_dispatch filter for every REST request once auth has run.
	 *
	 * @param string $route  REST route (e.g. '/wp/v2/posts').
	 * @param string $method HTTP method ('GET', 'POST', ...).
	 * @return true|null|WP_Error
	 */
	public static function require_route_scope( $route, $method ) {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' )
			|| ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return null;
		}
		$uuid = AI_Site_Connector_App_Password_Resolver::current_uuid();
		if ( ! $uuid ) {
			return null;
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return null;
		}
		return self::check_app_password_extras( $user_id, $uuid, $route, $method, 'rest' );
	}

	/**
	 * Expiry, route scopes and IP allowlist for one Application Password.
	 * Shared by the REST gate and the XML-RPC (non-REST) sign-in gate.
	 *
	 * @param int    $user_id User the password belongs to.
	 * @param string $uuid    Application Password UUID.
	 * @param string $route   Route being called ('/xmlrpc.php' outside REST).
	 * @param string $method  HTTP method.
	 * @param string $channel Audit label: 'rest' or 'xmlrpc'.
	 * @return true|WP_Error
	 */
	public static function check_app_password_extras( $user_id, $uuid, $route, $method, $channel = 'rest' ) {
		$user_id = (int) $user_id;
		$uuid    = (string) $uuid;

		// 1. Expiry check (defense in depth alongside the daily sweep cron).
		if ( AI_Site_Connector_App_Password_Meta::is_expired( $user_id, $uuid ) ) {
			AI_Site_Connector_Audit_Log::record(
				'application_password_expired_use',
				array(
					'tool'    => $channel,
					'status'  => 'denied',
					'message' => sprintf( 'Expired Application Password used: uuid=%s, route=%s.', $uuid, $route ),
					'meta'    => array( 'uuid' => $uuid, 'route' => $route ),
					'app_password_uuid' => $uuid,
				)
			);
			return new WP_Error(
				'rest_application_password_expired',
				__( 'This Application Password has expired.', 'ai-site-connector' ),
				array( 'status' => 401, 'reason' => 'expired' )
			);
		}

		// 2. Scope check.
		$scopes = AI_Site_Connector_App_Password_Meta::get_scopes( $user_id, $uuid );
		if ( ! empty( $scopes ) && ! AI_Site_Connector_App_Password_Meta::route_matches_scopes( $method, $route, $scopes ) ) {
			AI_Site_Connector_Audit_Log::record(
				'route_scope_denied',
				array(
					'tool'    => $channel,
					'status'  => 'denied',
					'message' => sprintf( 'Scope denied: method=%s route=%s uuid=%s.', $method, $route, $uuid ),
					'meta'    => array( 'route' => $route, 'method' => $method, 'uuid' => $uuid ),
					'app_password_uuid' => $uuid,
				)
			);
			return new WP_Error(
				'rest_forbidden_scope',
				__( 'This Application Password is not allowed to call this route.', 'ai-site-connector' ),
				array( 'status' => 403, 'reason' => 'scope_off' )
			);
		}

		// 3. IP allowlist check (per-password). Source IP is REMOTE_ADDR by
		// default; XFF only honored when WP_TRUSTED_PROXIES is set (admin
		// opt-in for sites behind a reverse proxy), and then only the
		// right-most untrusted hop is used.
		$cidrs = AI_Site_Connector_App_Password_Meta::get_ip_allowlist( $user_id, $uuid );
		if ( ! empty( $cidrs ) ) {
			$client_ip = self::resolve_client_ip();
			if ( '' === $client_ip || ! AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $client_ip, $cidrs ) ) {
				AI_Site_Connector_Audit_Log::record(
					'ip_allowlist_denied',
					array(
						'tool'    => $channel,
						'status'  => 'denied',
						'message' => sprintf( 'IP allowlist denied: route=%s uuid=%s.', $route, $uuid ),
						'meta'    => array( 'uuid' => $uuid, 'route' => $route, 'ip_hash' => AI_Site_Connector_Audit_Log::hash_ip( $client_ip ) ),
						'app_password_uuid' => $uuid,
					)
				);
				return new WP_Error(
					'rest_forbidden_ip',
					__( 'This Application Password is not allowed from your IP.', 'ai-site-connector' ),
					array( 'status' => 403, 'reason' => 'ip_off' )
				);
			}
		}

		// 4. Site allowlist (R5SEC-05). Passwords are network-wide user meta,
		// so on multisite one credential reaches every site its user can;
		// a non-empty blog_ids list limits it to those sites.
		$blog_id = (int) get_current_blog_id();
		if ( ! AI_Site_Connector_App_Password_Meta::site_allowed( $user_id, $uuid, $blog_id ) ) {
			AI_Site_Connector_Audit_Log::record(
				'site_allowlist_denied',
				array(
					'tool'    => $channel,
					'status'  => 'denied',
					'message' => sprintf( 'Site allowlist denied: blog_id=%d route=%s uuid=%s.', $blog_id, $route, $uuid ),
					'meta'    => array( 'uuid' => $uuid, 'route' => $route, 'blog_id' => $blog_id ),
					'app_password_uuid' => $uuid,
				)
			);
			return new WP_Error(
				'rest_forbidden_site',
				__( 'This Application Password is not allowed on this site.', 'ai-site-connector' ),
				array( 'status' => 403, 'reason' => 'site_off' )
			);
		}

		return true;
	}

	/**
	 * wp_authenticate_application_password_errors callback: refuse an
	 * expired, out-of-scope or off-allowlist Application Password when it is
	 * used outside the REST API (XML-RPC). REST requests are skipped because
	 * the route is not known yet; rest_pre_dispatch checks them per route.
	 *
	 * Scopes are REST route allowlists, so a scoped password only works over
	 * XML-RPC when one of its scopes is a bare '/*' (method * or POST).
	 *
	 * @param WP_Error $error    Errors core will return when non-empty.
	 * @param WP_User  $user     User being authenticated.
	 * @param array    $item     Matched Application Password record.
	 * @param string   $password Plain password (unused).
	 */
	public static function enforce_app_password_extras_outside_rest( $error, $user, $item, $password = '' ) {
		unset( $password );
		if ( ! ( $error instanceof WP_Error ) || ! ( $user instanceof WP_User ) || ! is_array( $item ) || empty( $item['uuid'] ) ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		// Kill switch / read-only mode for AI credentials (SEC2-01). XML-RPC
		// methods are not known at sign-in, so read-only refuses the sign-in.
		$switch = self::check_core_switches( $user, (string) $item['uuid'], isset( $item['app_id'] ) ? (string) $item['app_id'] : '', '/xmlrpc.php', 'POST', 'xmlrpc' );
		if ( is_wp_error( $switch ) ) {
			$error->add( $switch->get_error_code(), $switch->get_error_message(), $switch->get_error_data() );
			return;
		}
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return;
		}
		$check = self::check_app_password_extras( $user->ID, (string) $item['uuid'], '/xmlrpc.php', 'POST', 'xmlrpc' );
		if ( is_wp_error( $check ) ) {
			$error->add( $check->get_error_code(), $check->get_error_message(), $check->get_error_data() );
		}
	}

	/**
	 * Resolve the client IP for allowlist matching. Default is REMOTE_ADDR;
	 * X-Forwarded-For is only honored if the WP_TRUSTED_PROXIES constant is
	 * defined and truthy (operator opt-in for reverse-proxy setups). See
	 * pick_forwarded_ip() for which hop is used.
	 */
	private static function resolve_client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( defined( 'WP_TRUSTED_PROXIES' ) && WP_TRUSTED_PROXIES
			&& ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$xff = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
			$ip  = self::pick_forwarded_ip( $ip, $xff, WP_TRUSTED_PROXIES );
		}
		/**
		 * Filter the resolved client IP used for per-password allowlist
		 * matching. Hosts with non-standard proxy headers can override.
		 *
		 * @param string $ip
		 */
		return (string) apply_filters( 'ai_site_connector_request_ip', $ip );
	}

	/**
	 * How a WP_TRUSTED_PROXIES value is interpreted by pick_forwarded_ip().
	 *
	 * @param mixed $trusted WP_TRUSTED_PROXIES value (null when undefined).
	 * @return string 'off' (XFF ignored), 'named' (XFF honoured only from the
	 *                listed proxies) or 'any' (XFF honoured from any peer, so
	 *                a client that reaches the origin directly can spoof it).
	 */
	public static function trusted_proxies_mode( $trusted ) {
		if ( null === $trusted || false === $trusted || '' === $trusted || 0 === $trusted || array() === $trusted ) {
			return 'off';
		}
		if ( true === $trusted || ( is_scalar( $trusted ) && in_array( strtolower( trim( (string) $trusted ) ), array( '1', 'true', 'yes', 'on' ), true ) ) ) {
			return 'any';
		}
		if ( is_array( $trusted ) || is_string( $trusted ) ) {
			$list = is_array( $trusted ) ? $trusted : explode( ',', $trusted );
			$list = array_filter(
				array_map( 'trim', array_map( 'strval', $list ) ),
				static function ( $v ) {
					return '' !== $v;
				}
			);
			return empty( $list ) ? 'off' : 'named';
		}
		return 'any';
	}

	/**
	 * Pick the client IP from an X-Forwarded-For chain.
	 *
	 * The left-most entries are whatever the client sent, so they are never
	 * trusted. Each trusted proxy appends the address it received the request
	 * from, so the right-most entry that is not itself a trusted proxy is the
	 * real client.
	 *
	 * $trusted is the WP_TRUSTED_PROXIES value: true means "one proxy in
	 * front of WordPress" (use the right-most entry); an array or
	 * comma-separated string of IPs/CIDRs names the proxies, in which case
	 * XFF is only honored when REMOTE_ADDR is one of them and trusted hops are
	 * skipped from the right. Anything unparseable falls back to REMOTE_ADDR.
	 *
	 * @param string            $remote_addr REMOTE_ADDR.
	 * @param string            $xff         Raw X-Forwarded-For header.
	 * @param bool|string|array $trusted     WP_TRUSTED_PROXIES value.
	 * @return string
	 */
	public static function pick_forwarded_ip( $remote_addr, $xff, $trusted ) {
		$hops = array_values(
			array_filter(
				array_map( 'trim', explode( ',', (string) $xff ) ),
				'strlen'
			)
		);
		if ( empty( $hops ) ) {
			return $remote_addr;
		}

		$proxies = array();
		if ( is_array( $trusted ) ) {
			$proxies = $trusted;
		} elseif ( is_string( $trusted ) && ! in_array( strtolower( trim( $trusted ) ), array( '1', 'true', 'yes', 'on' ), true ) ) {
			$proxies = explode( ',', $trusted );
		}
		$proxies = array_values( array_filter( array_map( 'trim', array_map( 'strval', $proxies ) ), 'strlen' ) );

		if ( empty( $proxies ) ) {
			$candidate = end( $hops );
			return false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ? $candidate : $remote_addr;
		}

		if ( ! class_exists( 'AI_Site_Connector_App_Password_Meta' )
			|| ! AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $remote_addr, $proxies ) ) {
			// The request did not come through a named proxy: XFF is client-controlled.
			return $remote_addr;
		}
		for ( $i = count( $hops ) - 1; $i >= 0; $i-- ) {
			if ( false === filter_var( $hops[ $i ], FILTER_VALIDATE_IP ) ) {
				return $remote_addr;
			}
			if ( ! AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $hops[ $i ], $proxies ) ) {
				return $hops[ $i ];
			}
		}
		return $remote_addr;
	}

	private static function denied( $tool, $reason, $message ) {
		// Tool denial is itself an auditable event. Logging the denial is
		// critical for security review — silent denies mask hostile probing.
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'tool_denied',
				array(
					'tool'    => $tool,
					'status'  => 'denied',
					'summary' => sprintf( 'Denied: %s (%s)', $tool, $reason ),
					'meta'    => array( 'reason' => $reason ),
				)
			);
		}
		return new WP_Error(
			'rest_forbidden_tool',
			$message,
			array( 'status' => 403, 'reason' => $reason, 'tool' => $tool )
		);
	}

	/**
	 * Apply the can-execute filter consistently from can().
	 *
	 * @param string $tool
	 * @param bool   $allowed
	 * @param array  $context
	 * @param string $reason  Informational only — passed to the filter as context.
	 * @return bool
	 */
	private static function apply_filter( $tool, $allowed, $context, $reason ) {
		/**
		 * Filter the final allow/deny decision for an AI tool.
		 *
		 * @param bool   $allowed Current decision.
		 * @param string $tool    Tool slug.
		 * @param array  $context Caller-supplied context.
		 * @param string $reason  Informational reason for the current decision.
		 */
		return (bool) apply_filters( 'ai_site_connector_can_execute_tool', $allowed, $tool, $context, $reason );
	}

	/**
	 * Every catalog key mapped to its default switch state.
	 *
	 * @return array<string, bool>
	 */
	public static function default_switches() {
		$out = array();
		foreach ( self::catalog() as $key => $meta ) {
			$out[ $key ] = (bool) $meta['default'];
		}
		return $out;
	}

	/**
	 * Put every per-tool switch back to its catalog default (R5UX-25) and
	 * audit-log the change like a save. Global read-only mode and the
	 * core-routes switch are separate settings and stay as they are, so a
	 * reset can never relax read-only mode.
	 *
	 * @return array<string, bool> The switches now stored.
	 */
	public static function reset_to_defaults() {
		$update = self::default_switches();
		update_option( self::OPTION_KEY, $update );

		$read_only  = self::is_read_only();
		$cover_core = self::switches_cover_core();
		AI_Site_Connector_Audit_Log::record(
			'permissions_updated',
			array(
				'tool'    => '',
				'status'  => 'success',
				'summary' => sprintf(
					'Tool permissions reset to defaults: %d enabled. Read-only mode: %s. Switches cover core routes: %s.',
					count( array_filter( $update ) ),
					$read_only ? 'on' : 'off',
					$cover_core ? 'on' : 'off'
				),
				'meta'    => array(
					'reset'      => true,
					'enabled'    => array_keys( array_filter( $update ) ),
					'disabled'   => array_keys( array_diff_key( $update, array_filter( $update ) ) ),
					'read_only'  => (bool) $read_only,
					'cover_core' => (bool) $cover_core,
				),
			)
		);
		return $update;
	}

	/**
	 * Admin-post handler for the Permissions tab's "Reset to defaults" form.
	 */
	public static function handle_reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_reset_permissions', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// R20UX-05: confirm on the server too, for browsers without admin.js.
		AI_Site_Connector_Admin_Confirm::require_confirmation(
			array(
				'title'        => __( 'Confirm reset', 'ai-site-connector' ),
				// R21UX-06: no "Unsaved changes above" here; this page has no form above it.
				'question'     => __( 'Reset every tool switch to the Default column? Read-only mode and the core-routes switch are not changed.', 'ai-site-connector' ),
				'button'       => __( 'Reset to defaults', 'ai-site-connector' ),
				'cancel_url'   => AI_Site_Connector_Admin_Page::tab_url( 'permissions' ),
				'nonce_action' => 'ai_site_connector_reset_permissions',
				'fields'       => array( 'action' => 'ai_site_connector_reset_permissions' ),
			)
		);

		self::reset_to_defaults();

		AI_Site_Connector_Admin_Page::flash_public(
			__( 'Tool permissions reset to their defaults. Read-only mode and the core-routes switch were not changed.', 'ai-site-connector' ),
			'success'
		);
		AI_Site_Connector_Admin_Page::redirect_back_public( 'permissions' );
		wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'permissions' ) );
		exit;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_permissions', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$catalog = self::catalog();
		$update  = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer above.
		$posted = isset( $_POST['ai_site_connector_perms'] ) && is_array( $_POST['ai_site_connector_perms'] )
			? array_map( 'rest_sanitize_boolean', wp_unslash( $_POST['ai_site_connector_perms'] ) )
			: array();
		$stored = (array) get_option( self::OPTION_KEY, array() );
		foreach ( $catalog as $key => $meta ) {
			if ( ! empty( $meta['reserved'] ) ) {
				// Rendered disabled, so never posted: keep what was stored.
				$update[ $key ] = array_key_exists( $key, $stored ) ? (bool) $stored[ $key ] : (bool) $meta['default'];
				continue;
			}
			$update[ $key ] = isset( $posted[ $key ] ) ? (bool) $posted[ $key ] : false;
		}
		update_option( self::OPTION_KEY, $update );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$read_only = ! empty( $_POST['ai_site_connector_read_only_mode'] );
		update_option( self::READ_ONLY_OPTION, $read_only ? 1 : 0 );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$cover_core = ! empty( $_POST['ai_site_connector_switches_cover_core'] );
		update_option( self::CORE_SWITCHES_OPTION, $cover_core ? 1 : 0 );

		AI_Site_Connector_Audit_Log::record(
			'permissions_updated',
			array(
				'tool'    => '',
				'status'  => 'success',
				'summary' => sprintf(
					'Tool permissions updated: %d enabled. Read-only mode: %s. Switches cover core routes: %s.',
					count( array_filter( $update ) ),
					$read_only ? 'on' : 'off',
					$cover_core ? 'on' : 'off'
				),
				'meta'    => array(
					'enabled'    => array_keys( array_filter( $update ) ),
					'disabled'   => array_keys( array_diff_key( $update, array_filter( $update ) ) ),
					'read_only'  => (bool) $read_only,
					'cover_core' => (bool) $cover_core,
				),
			)
		);

		if ( class_exists( 'AI_Site_Connector_Admin_Page' ) ) {
			AI_Site_Connector_Admin_Page::flash_public(
				__( 'Tool permissions saved.', 'ai-site-connector' ),
				'success'
			);
			AI_Site_Connector_Admin_Page::redirect_back_public( 'permissions' );
		}
		wp_safe_redirect( AI_Site_Connector_Admin_Page::tab_url( 'permissions' ) );
		exit;
	}
}
