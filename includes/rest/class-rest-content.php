<?php
/**
 * Content routes: broken links, taxonomies, terms, URL resolution, and the
 * update / rollback / trash / search-replace / snapshot writes.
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

class AI_Site_Connector_REST_Content {

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/content/broken-links',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_broken_links' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( AI_Site_Connector_Link_Scanner::DEFAULT_LIMIT, AI_Site_Connector_Link_Scanner::MAX_LIMIT ) + array(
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( AI_Site_Connector_Taxonomies::DEFAULT_LIMIT, AI_Site_Connector_Taxonomies::MAX_LIMIT, false ) + array(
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
				'args'                => array(
					'id' => array(
						'type'        => 'integer',
						'required'    => true,
						'description' => 'Post ID.',
					),
				),
			)
		);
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
}
