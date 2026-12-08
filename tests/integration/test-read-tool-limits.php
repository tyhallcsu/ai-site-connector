<?php
/**
 * Negative-path coverage for the parity read tools (SEC2-27): taxonomy and
 * term access control on every surface, and the recent-changes post type
 * allowlist on REST, MCP and the service.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'terms: a forbidden non-public taxonomy returns asc_forbidden_taxonomy on the service, REST and MCP (SEC2-27)',
	function () {
		register_taxonomy(
			'asc_it_staff',
			'post',
			array(
				'public'       => false,
				'show_ui'      => true,
				'capabilities' => array(
					'manage_terms' => 'manage_options',
					'edit_terms'   => 'manage_options',
					'delete_terms' => 'manage_options',
					'assign_terms' => 'manage_options',
				),
			)
		);
		$term        = wp_insert_term( 'ASC IT staff only', 'asc_it_staff' );
		$contributor = asc_it_user( 'contributor' );
		try {
			asc_assert( ! is_wp_error( $term ), 'term fixture' );
			asc_it_as_user(
				$contributor,
				function () {
					$direct = AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'asc_it_staff' ) );
					asc_assert( is_wp_error( $direct ), 'service listed forbidden terms' );
					asc_assert_same( 'asc_forbidden_taxonomy', $direct->get_error_code(), 'service error code' );
					asc_assert_same( 403, $direct->get_error_data()['status'], 'service error status' );

					$rest = asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'asc_it_staff', 'search' => 'ASC IT' ) );
					asc_assert_same( 403, $rest->get_status(), 'REST status' );
					asc_assert_same( 'asc_forbidden_taxonomy', $rest->get_data()['code'], 'REST error code' );
					asc_assert( false === strpos( wp_json_encode( $rest->get_data() ), 'ASC IT staff only' ), 'REST error leaked a term name' );

					$mcp = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'asc_it_staff' ) );
					asc_assert( $mcp['is_error'], 'MCP listed forbidden terms' );
					asc_assert_same( 'asc_forbidden_taxonomy', $mcp['data']['code'], 'MCP error code' );
					asc_assert( false === strpos( wp_json_encode( $mcp['data'] ), 'ASC IT staff only' ), 'MCP error leaked a term name' );

					// The taxonomy itself is still listed (show_ui), but not as assignable.
					$taxes = AI_Site_Connector_Taxonomies::list_taxonomies( array( 'post_type' => 'post' ) );
					$row   = array_values( wp_list_filter( $taxes['items'], array( 'name' => 'asc_it_staff' ) ) );
					asc_assert_same( 1, count( $row ), 'show_ui taxonomy not listed' );
					asc_assert_same( false, $row[0]['can_assign'], 'contributor reported as able to assign' );
				}
			);
		} finally {
			if ( ! is_wp_error( $term ) ) {
				wp_delete_term( $term['term_id'], 'asc_it_staff' );
			}
			unregister_taxonomy( 'asc_it_staff' );
			asc_it_delete_user( $contributor );
		}
	}
);

asc_it(
	'terms: a non-public taxonomy is listed to a user who may assign its terms (SEC2-27)',
	function () {
		register_taxonomy(
			'asc_it_assignable',
			'post',
			array(
				'public'       => false,
				'show_ui'      => true,
				'capabilities' => array(
					'manage_terms' => 'manage_options',
					'edit_terms'   => 'manage_options',
					'delete_terms' => 'manage_options',
					'assign_terms' => 'edit_posts',
				),
			)
		);
		$contributor = asc_it_user( 'contributor' );
		try {
			$res = asc_it_as_user(
				$contributor,
				function () {
					return AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'asc_it_assignable' ) );
				}
			);
			asc_assert( ! is_wp_error( $res ), 'assigner refused: ' . ( is_wp_error( $res ) ? $res->get_error_code() : '' ) );
		} finally {
			unregister_taxonomy( 'asc_it_assignable' );
			asc_it_delete_user( $contributor );
		}
	}
);

asc_it(
	'terms: a hidden taxonomy (not public, no UI) is unknown even to an administrator (SEC2-27)',
	function () {
		register_taxonomy(
			'asc_it_hidden',
			'post',
			array(
				'public'  => false,
				'show_ui' => false,
			)
		);
		try {
			$direct = AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'asc_it_hidden' ) );
			asc_assert( is_wp_error( $direct ), 'service listed a hidden taxonomy' );
			asc_assert_same( 'asc_invalid_param', $direct->get_error_code(), 'hidden taxonomy error code' );
			asc_assert( false === strpos( $direct->get_error_message(), 'asc_it_hidden,' ) && false === strpos( $direct->get_error_message(), ',asc_it_hidden' ), 'hidden taxonomy named in the known list' );

			asc_assert_same( 400, asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'asc_it_hidden' ) )->get_status(), 'REST status' );
			$mcp = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'asc_it_hidden' ) );
			asc_assert( $mcp['is_error'] && 400 === $mcp['data']['status'], 'MCP listed a hidden taxonomy' );

			$names = array_column( AI_Site_Connector_Taxonomies::list_taxonomies()['items'], 'name' );
			asc_assert( ! in_array( 'asc_it_hidden', $names, true ), 'hidden taxonomy listed' );
		} finally {
			unregister_taxonomy( 'asc_it_hidden' );
		}
	}
);

asc_it(
	'export: recent-changes refuses hidden custom post types on the service, REST and MCP (SEC2-27)',
	function () {
		register_post_type(
			'asc_it_internal',
			array(
				'public'  => false,
				'show_ui' => false,
			)
		);
		$internal = asc_it_post( array( 'post_type' => 'asc_it_internal', 'post_title' => 'ASC IT internal row' ) );
		try {
			$direct = AI_Site_Connector_Export::recent_changes( array( 'post_types' => array( 'asc_it_internal' ) ) );
			asc_assert( is_wp_error( $direct ), 'service listed a hidden post type' );
			asc_assert_same( 'post_types', $direct->get_error_data()['param'], 'service error param' );

			$rest = asc_it_rest( 'GET', '/export/recent-changes', array( 'post_types' => array( 'post', 'asc_it_internal' ) ) );
			asc_assert_same( 400, $rest->get_status(), 'REST status' );
			asc_assert( false === strpos( wp_json_encode( $rest->get_data() ), 'ASC IT internal row' ), 'REST error leaked a row' );

			$mcp = asc_it_mcp_call( 'wp_recent_changes', array( 'post_types' => array( 'wp_template' ) ) );
			asc_assert( $mcp['is_error'], 'MCP listed wp_template' );
			asc_assert_same( 400, $mcp['data']['status'], 'MCP error status' );

			$mcp = asc_it_mcp_call( 'wp_recent_changes', array( 'post_types' => array( 'asc_it_internal' ) ) );
			asc_assert( $mcp['is_error'], 'MCP listed a hidden post type' );

			// The default (post, page) never includes it either.
			$default = asc_it_mcp_call( 'wp_recent_changes', array( 'limit' => 500 ) );
			asc_assert( ! $default['is_error'], 'default recent changes failed' );
			asc_assert( ! in_array( 'asc_it_internal', array_column( $default['data']['items'], 'type' ), true ), 'hidden post type listed by default' );
		} finally {
			wp_delete_post( $internal, true );
			unregister_post_type( 'asc_it_internal' );
		}
	}
);
