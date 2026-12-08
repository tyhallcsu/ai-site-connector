<?php
/**
 * Cache route: POST /cache/purge.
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

class AI_Site_Connector_REST_Cache {

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/cache/purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_cache_purge' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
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
}
