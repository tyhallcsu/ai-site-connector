<?php
/**
 * Diagnostics routes: site report, self-test, REST route and page-builder
 * inventories, the audit log, and redirect reads/writes.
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

class AI_Site_Connector_REST_Diagnostics {

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_site_report_route() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/diagnostics/site-report',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_site_report' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
			'/diagnostics/self-test',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_self_test' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
			)
		);

		register_rest_route(
			$ns,
			'/diagnostics/rest-routes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_rest_routes' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
				) + AI_Site_Connector_Paging::alias_args( AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT ),
			)
		);

		register_rest_route(
			$ns,
			'/redirects',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_redirect_create' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( 500, AI_Site_Connector_Diagnostics::REDIRECTS_MAX_LIMIT, false ) + array(
					// Presence-detected keyset cursor: no default, or every call would switch to keyset mode.
					'after_id' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Keyset paging: start at 0, then pass next_after_id. Skips total counts. Do not combine with offset.',
					),
				),
			)
		);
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
}
