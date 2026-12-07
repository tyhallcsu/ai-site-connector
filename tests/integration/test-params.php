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
