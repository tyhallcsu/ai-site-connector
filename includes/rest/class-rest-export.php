<?php
/**
 * Export routes: media manifest, recent changes, bundle, content inventory,
 * page content and site manifest.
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

class AI_Site_Connector_REST_Export {

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_manifest_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/export/media-manifest',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_media_manifest' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( 1000, 5000 ) + array(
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( 50, 500, false, false ) + array(
					'since'      => array( 'type' => 'string' ),
					'cursor'     => AI_Site_Connector_REST_Controller::recent_cursor_arg(),
					'post_types' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'string' ),
						'default' => array( 'post', 'page' ),
					),
				),
			)
		);
	}

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/export/bundle',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_export_bundle' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( AI_Site_Connector_Content_Inventory::DEFAULT_LIMIT, AI_Site_Connector_Content_Inventory::MAX_LIMIT ) + array(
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_edit_posts' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
			)
		);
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
			'cursor'     => (string) $request->get_param( 'cursor' ),
		);
		$res = AI_Site_Connector_Export::recent_changes( $args );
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
}
