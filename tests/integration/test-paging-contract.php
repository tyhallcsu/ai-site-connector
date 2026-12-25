<?php
/**
 * One paging contract across tools (R5API-17) and core-proxy schemas that
 * declare what the code enforces (R5API-15): limit + offset everywhere,
 * per_page / page as aliases, one pagination block in results, and
 * per_page / status refused up front instead of clamped or passed to core.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Decode both text blocks of a paged MCP tools/call result.
 *
 * @return array { is_error: bool, items: mixed, pagination: array }
 */
function asc_it_paging_mcp( $tool, array $arguments ) {
	$res = asc_it_mcp(
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $arguments,
		)
	);
	asc_assert( isset( $res['result']['content'][0]['text'] ), 'no content: ' . wp_json_encode( $res ) );
	$paging = isset( $res['result']['content'][1]['text'] ) ? json_decode( $res['result']['content'][1]['text'], true ) : array();
	return array(
		'is_error'   => ! empty( $res['result']['isError'] ),
		'items'      => json_decode( $res['result']['content'][0]['text'], true ),
		'pagination' => is_array( $paging ) && isset( $paging['pagination'] ) ? $paging['pagination'] : array(),
	);
}

asc_it(
	'paging contract: plugin routes take per_page/page as aliases of limit/offset and return one pagination block (R5API-17)',
	function () {
		$ids = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = asc_it_post( array( 'post_title' => 'ASC IT paging ' . $i ) );
		}
		$base = array(
			'post_type' => 'post',
			'status'    => 'any',
		);
		try {
			$canonical = asc_it_rest( 'GET', '/export/content-inventory', $base + array( 'limit' => 2, 'offset' => 2 ) );
			$alias     = asc_it_rest( 'GET', '/export/content-inventory', $base + array( 'per_page' => 2, 'page' => 2 ) );
			asc_assert_same( 200, $canonical->get_status(), 'canonical status' );
			asc_assert_same( 200, $alias->get_status(), 'alias status' );
			$c = $canonical->get_data();
			$a = $alias->get_data();
			asc_assert_same( wp_list_pluck( $c['items'], 'id' ), wp_list_pluck( $a['items'], 'id' ), 'per_page=2&page=2 is limit=2&offset=2' );
			asc_assert_same( 2, count( $a['items'] ), 'alias page size' );
			asc_assert_same( 2, $a['pagination']['limit'], 'pagination.limit' );
			asc_assert_same( 2, $a['pagination']['offset'], 'pagination.offset' );
			asc_assert_same( $a['total'], $a['pagination']['total'], 'pagination.total' );
			asc_assert_same( $a['next_offset'], $a['pagination']['next_offset'], 'pagination.next_offset' );
			asc_assert_same( null !== $a['next_offset'], $a['pagination']['has_more'], 'pagination.has_more' );

			$wins = asc_it_rest( 'GET', '/export/content-inventory', $base + array( 'limit' => 1, 'per_page' => 3, 'offset' => 0, 'page' => 2 ) )->get_data();
			asc_assert_same( 1, count( $wins['items'] ), 'limit wins over per_page' );
			asc_assert_same( 0, $wins['pagination']['offset'], 'offset wins over page' );

			asc_assert_same( 400, asc_it_rest( 'GET', '/export/content-inventory', array( 'per_page' => 501 ) )->get_status(), 'the alias has the same maximum' );

			// The same aliases through MCP (catalog tool -> REST route).
			$mcp = asc_it_mcp_call( 'wp_content_inventory', $base + array( 'per_page' => 2, 'page' => 2 ) );
			asc_assert( ! $mcp['is_error'], 'MCP alias call failed: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert_same( wp_list_pluck( $c['items'], 'id' ), wp_list_pluck( $mcp['data']['items'], 'id' ), 'MCP aliases' );
			asc_assert_same( 2, $mcp['data']['pagination']['offset'], 'MCP pagination block' );

			// network_sites (single site: just this one).
			$sites = asc_it_rest( 'GET', '/network/sites', array( 'per_page' => 1, 'page' => 1 ) )->get_data();
			asc_assert_same( 1, $sites['pagination']['limit'], 'network_sites per_page alias' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'paging contract: wp_list_posts and wp_list_users take limit/offset and report the shared block (R5API-17)',
	function () {
		$ids   = array();
		$users = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[]   = asc_it_post( array( 'post_title' => 'ASC IT list paging ' . $i ) );
			$users[] = asc_it_user( 'author' );
		}
		try {
			$by_page   = asc_it_paging_mcp( 'wp_list_posts', array( 'status' => 'any', 'per_page' => 1, 'page' => 2, 'orderby' => 'id', 'order' => 'desc' ) );
			$by_offset = asc_it_paging_mcp( 'wp_list_posts', array( 'status' => 'any', 'limit' => 1, 'offset' => 1, 'orderby' => 'id', 'order' => 'desc' ) );
			asc_assert( ! $by_page['is_error'] && ! $by_offset['is_error'], 'wp_list_posts failed' );
			asc_assert_same( wp_list_pluck( $by_page['items'], 'id' ), wp_list_pluck( $by_offset['items'], 'id' ), 'limit/offset == per_page/page' );
			asc_assert_same( 1, $by_page['pagination']['limit'], 'limit' );
			asc_assert_same( 1, $by_page['pagination']['offset'], 'page 2 of 1 = offset 1' );
			asc_assert_same( 2, $by_page['pagination']['next_offset'], 'next_offset' );
			asc_assert_same( 3, $by_page['pagination']['next_page'], 'next_page kept' );
			asc_assert_same( 1, $by_offset['pagination']['offset'], 'offset mode' );

			$u_page   = asc_it_paging_mcp( 'wp_list_users', array( 'per_page' => 1, 'page' => 2 ) );
			$u_offset = asc_it_paging_mcp( 'wp_list_users', array( 'limit' => 1, 'offset' => 1 ) );
			asc_assert( ! $u_page['is_error'] && ! $u_offset['is_error'], 'wp_list_users failed' );
			asc_assert_same( wp_list_pluck( $u_page['items'], 'id' ), wp_list_pluck( $u_offset['items'], 'id' ), 'users limit/offset == per_page/page' );
			asc_assert_same( 1, $u_offset['pagination']['offset'], 'users pagination.offset' );
			asc_assert( ! array_key_exists( 'page', $u_offset['pagination'] ), 'offset mode reports no page' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			foreach ( $users as $user ) {
				asc_it_delete_user( $user );
			}
		}
	}
);

asc_it(
	'paging contract: wp_list_users pages users who share a display_name without repeats or gaps (R37API-01)',
	function () {
		$token = 'ascitr37api01' . strtolower( wp_generate_password( 8, false ) );
		$users = array();
		try {
			for ( $i = 0; $i < 4; $i++ ) {
				$id = asc_it_user( 'author' );
				wp_update_user(
					array(
						'ID'           => $id,
						'display_name' => $token,
					)
				);
				$users[] = $id;
			}
			sort( $users );
			$seen = array();
			for ( $offset = 0; $offset < 4; $offset++ ) {
				$page = asc_it_paging_mcp( 'wp_list_users', array( 'search' => $token, 'limit' => 1, 'offset' => $offset ) );
				asc_assert( ! $page['is_error'], 'wp_list_users failed at offset ' . $offset );
				asc_assert_same( 4, $page['pagination']['total'], 'total of the shared-name users' );
				$seen = array_merge( $seen, array_map( 'intval', wp_list_pluck( $page['items'], 'id' ) ) );
			}
			// Every user once, in ID order: ID breaks the display_name tie.
			asc_assert_same( $users, $seen, 'one-row pages over a shared display_name' );
		} finally {
			foreach ( $users as $user ) {
				asc_it_delete_user( $user );
			}
		}
	}
);

asc_it(
	'paging contract: wp_list_posts offset mode steps past rows core hides from the caller (R25API-01)',
	function () {
		$admin_id    = get_current_user_id();
		$contributor = asc_it_user( 'contributor' );
		$token       = 'ascitr25api01' . strtolower( wp_generate_password( 8, false ) );
		$ids         = array();
		try {
			// Ordered by id: own, other, other, own. Core reads two rows per
			// page and drops the other author's drafts for a contributor.
			$ids['own_a']   = asc_it_post( array( 'post_title' => $token . ' own a', 'post_status' => 'draft', 'post_author' => $contributor ) );
			$ids['other_b'] = asc_it_post( array( 'post_title' => $token . ' other b', 'post_status' => 'draft', 'post_author' => $admin_id ) );
			$ids['other_c'] = asc_it_post( array( 'post_title' => $token . ' other c', 'post_status' => 'draft', 'post_author' => $admin_id ) );
			$ids['own_d']   = asc_it_post( array( 'post_title' => $token . ' own d', 'post_status' => 'draft', 'post_author' => $contributor ) );

			$list = static function ( $offset ) use ( $contributor, $token ) {
				return asc_it_as_user(
					$contributor,
					static function () use ( $offset, $token ) {
						return asc_it_paging_mcp( 'wp_list_posts', array( 'status' => 'draft', 'search' => $token, 'limit' => 2, 'offset' => $offset, 'orderby' => 'id', 'order' => 'asc' ) );
					}
				);
			};

			$first = $list( 0 );
			asc_assert( ! $first['is_error'], 'contributor wp_list_posts failed: ' . wp_json_encode( $first['items'] ) );
			asc_assert_same( array( $ids['own_a'] ), array_map( 'intval', wp_list_pluck( $first['items'], 'id' ) ), 'first page: own draft only' );
			asc_assert_same( 4, $first['pagination']['total'], 'X-WP-Total counts every row' );
			asc_assert_same( 2, $first['pagination']['next_offset'], 'next_offset steps by rows read, not items returned' );
			asc_assert_same( true, $first['pagination']['has_more'], 'first page has_more' );

			$hidden = $list( 1 );
			asc_assert_same( array(), $hidden['items'], 'rows 1-2 are both hidden' );
			asc_assert_same( 3, $hidden['pagination']['next_offset'], 'an empty page must not loop on the same offset' );

			$last = $list( 2 );
			asc_assert_same( array( $ids['own_d'] ), array_map( 'intval', wp_list_pluck( $last['items'], 'id' ) ), 'second page: own draft only' );
			asc_assert_same( false, $last['pagination']['has_more'], 'has_more turns false after the last row' );
			asc_assert_same( null, $last['pagination']['next_offset'], 'no next_offset after the last row' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $contributor );
		}
	}
);

asc_it(
	'core proxy schemas: per_page above 100 and unknown statuses are refused, not clamped or passed to core (R5API-15)',
	function () {
		$list   = null;
		$update = null;
		foreach ( AI_Site_Connector_MCP_Server::core_tools() as $def ) {
			if ( 'wp_list_posts' === $def['name'] ) {
				$list = $def['input_schema']['properties'];
			} elseif ( 'wp_update_post' === $def['name'] ) {
				$update = $def['input_schema']['properties'];
			}
		}
		asc_assert_same( 1, $list['per_page']['minimum'], 'per_page minimum' );
		asc_assert_same( 100, $list['per_page']['maximum'], 'per_page maximum' );
		asc_assert( in_array( 'any', $list['status']['enum'], true ) && in_array( 'draft', $list['status']['enum'], true ), 'list status enum' );
		asc_assert( ! in_array( 'inherit', $update['status']['enum'], true ) && in_array( 'publish', $update['status']['enum'], true ), 'update status enum is non-internal statuses' );

		$big = asc_it_mcp_call( 'wp_list_posts', array( 'per_page' => 500 ) );
		asc_assert( $big['is_error'], 'per_page=500 must be an error' );
		asc_assert( false !== strpos( (string) $big['data']['message'], 'per_page must be <= 100' ), 'names the bound: ' . wp_json_encode( $big['data'] ) );

		$bad = asc_it_mcp_call( 'wp_list_posts', array( 'status' => 'publshed' ) );
		asc_assert( $bad['is_error'], 'unknown status must be an error' );
		asc_assert_same( 'asc_invalid_arguments', $bad['data']['code'], 'validated by the tool, not core' );

		$ok = asc_it_mcp_call( 'wp_list_posts', array( 'per_page' => 100, 'status' => 'publish' ) );
		asc_assert( ! $ok['is_error'], 'the bounds themselves are accepted' );
	}
);
