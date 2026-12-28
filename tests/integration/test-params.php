<?php
/**
 * Shared parameter behavior across the domain services.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'params: every list service returns the common invalid limit contract',
	function () {
		$calls = array(
			array( 'AI_Site_Connector_Content_Inventory', 'query' ),
			array( 'AI_Site_Connector_Link_Scanner', 'scan' ),
			array( 'AI_Site_Connector_Media_Audit', 'audit' ),
			array( 'AI_Site_Connector_Taxonomies', 'list_terms' ),
		);
		foreach ( $calls as $call ) {
			$result = call_user_func( $call, array( 'taxonomy' => 'category', 'limit' => 0 ) );
			asc_assert( is_wp_error( $result ), $call[0] . ' accepted limit 0' );
			asc_assert_same( 'asc_invalid_param', $result->get_error_code(), $call[0] . ' error code' );
			asc_assert_same( array( 'status' => 400, 'param' => 'limit' ), $result->get_error_data(), $call[0] . ' error data' );
		}
	}
);

asc_it(
	'params: term list sanitization preserves encoded slugs',
	function () {
		$taxonomy = 'asc_it_params';
		register_taxonomy( $taxonomy, 'post', array( 'public' => true ) );
		$ids = array();
		try {
			// wp_insert_term() treats slug "0" as empty, so the zero case lives in
			// the Params unit test; here "0" is passed only as noise.
			foreach ( array( '文', 'asc-it-params-b' ) as $slug ) {
				$created = wp_insert_term( 'Test term ' . $slug, $taxonomy, array( 'slug' => $slug ) );
				asc_assert( ! is_wp_error( $created ), 'term fixture failed' );
				$ids[] = (int) $created['term_id'];
			}
			$result = AI_Site_Connector_Taxonomies::list_terms(
				array( 'taxonomy' => $taxonomy, 'slug' => ' 文,0,asc-it-params-b,文,, ' )
			);
			asc_assert( ! is_wp_error( $result ), 'term lookup failed' );
			$found = array_column( $result['items'], 'id' );
			sort( $ids );
			sort( $found );
			asc_assert_same( $ids, $found, 'valid slugs were lost' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_term( $id, $taxonomy );
			}
			unregister_taxonomy( $taxonomy );
		}
	}
);

asc_it(
	'params: an invalid term include or slug is a 400 over REST and MCP, never an unfiltered list (R57API-02)',
	function () {
		$created = wp_insert_term( 'ASC IT strict filter', 'category', array( 'slug' => 'asc-it-strict-filter' ) );
		asc_assert( ! is_wp_error( $created ), 'term fixture failed' );
		$id = (int) $created['term_id'];
		try {
			$cases = array(
				array( 'include', 'asc-it-strict-filter' ),
				array( 'include', '0' ),
				array( 'include', '-' . $id ),
				array( 'include', $id . ',abc' ),
				array( 'slug', '!!!' ),
			);
			foreach ( $cases as $case ) {
				list( $param, $value ) = $case;
				$args = array( 'taxonomy' => 'category', $param => $value );
				$rest = asc_it_rest( 'GET', '/terms', $args );
				asc_assert_same( 400, $rest->get_status(), "REST {$param}={$value}" );
				$body = $rest->get_data();
				asc_assert_same( $param, $body['data']['param'], "REST {$param}={$value} names the parameter" );
				$mcp = asc_it_mcp_call( 'wp_list_terms', $args );
				asc_assert( $mcp['is_error'] && 400 === $mcp['data']['status'], "MCP accepted {$param}={$value}" );
			}
			$found = asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'category', 'include' => $id . ',' ) )->get_data();
			asc_assert_same( array( $id ), array_column( $found['items'], 'id' ), 'valid include' );
		} finally {
			wp_delete_term( $id, 'category' );
		}
	}
);
