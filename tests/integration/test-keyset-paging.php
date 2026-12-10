<?php
/**
 * Keyset (after_id) pagination for the list services (PERF-10): pages
 * continue after the last ID seen, so a deep page costs the same as the
 * first and rows added or removed between pages are never skipped or
 * repeated.
 *
 * Fixtures are created last, so they hold the highest IDs; after_id =
 * first fixture - 1 starts a walk at them.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'keyset paging: content inventory walks by after_id without skipping rows deleted between pages (PERF-10)',
	function () {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = asc_it_post( array( 'post_title' => 'ASC IT keyset ' . $i ) );
		}
		$args = array(
			'post_type' => 'post',
			'status'    => 'any',
			'limit'     => 2,
		);
		try {
			// Walk the fixtures two at a time.
			$seen  = array();
			$after = $ids[0] - 1;
			$guard = 0;
			do {
				$page = AI_Site_Connector_Content_Inventory::query( array_merge( $args, array( 'after_id' => $after ) ) );
				asc_assert( ! is_wp_error( $page ), 'after_id query failed: ' . ( is_wp_error( $page ) ? $page->get_error_message() : '' ) );
				asc_assert_same( null, $page['next_offset'], 'keyset pages report no next_offset' );
				$seen  = array_merge( $seen, wp_list_pluck( $page['items'], 'id' ) );
				$after = $page['next_after_id'];
			} while ( null !== $after && ++$guard < 10 );
			asc_assert_same( $ids, $seen, 'keyset walk' );

			// Offset pages also report next_after_id, so a client can switch.
			$first = AI_Site_Connector_Content_Inventory::query( array_merge( $args, array( 'after_id' => $ids[0] - 1 ) ) );
			asc_assert_same( $ids[1], $first['next_after_id'], 'next_after_id is the last id of the page' );
			asc_assert_same( 5, $first['total'], 'with after_id, total counts the rows after it' );

			// A row on page 1 is deleted before page 2 is fetched.
			wp_delete_post( $ids[0], true );
			$second = AI_Site_Connector_Content_Inventory::query( array_merge( $args, array( 'after_id' => $first['next_after_id'] ) ) );
			asc_assert_same( array( $ids[2], $ids[3] ), wp_list_pluck( $second['items'], 'id' ), 'keyset page 2 after a deletion' );

			// Same request over REST and MCP.
			$rest = asc_it_rest( 'GET', '/export/content-inventory', array_merge( $args, array( 'after_id' => $ids[1] ) ) )->get_data();
			asc_assert_same( array( $ids[2], $ids[3] ), wp_list_pluck( $rest['items'], 'id' ), 'REST after_id' );
			$mcp = asc_it_mcp_call( 'wp_content_inventory', array_merge( $args, array( 'after_id' => $ids[1] ) ) );
			asc_assert( ! $mcp['is_error'], 'MCP after_id failed: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert_same( array( $ids[2], $ids[3] ), wp_list_pluck( $mcp['data']['items'], 'id' ), 'MCP after_id' );

			$both = asc_it_rest( 'GET', '/export/content-inventory', array( 'after_id' => 1, 'offset' => 1 ) );
			asc_assert_same( 400, $both->get_status(), 'after_id with offset is refused' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'keyset paging: media audit, media manifest and broken links accept after_id (PERF-10)',
	function () {
		$atts = array(
			asc_it_attachment( 'asc-it-keyset-a.jpg', 'aaaa' ),
			asc_it_attachment( 'asc-it-keyset-b.jpg', 'bbbb' ),
			asc_it_attachment( 'asc-it-keyset-c.jpg', 'cccc' ),
		);
		$posts = array(
			asc_it_post( array( 'post_content' => '<a href="/asc-it-missing-a/">a</a>' ) ),
			asc_it_post( array( 'post_content' => '<a href="/asc-it-missing-b/">b</a>' ) ),
		);
		try {
			$audit = AI_Site_Connector_Media_Audit::audit(
				array(
					'after_id'    => $atts[0],
					'limit'       => 1,
					'mime'        => 'all',
					'only_issues' => false,
				)
			);
			asc_assert( ! is_wp_error( $audit ), 'media audit after_id failed' );
			asc_assert_same( array( $atts[1] ), wp_list_pluck( $audit['items'], 'attachment_id' ), 'media audit page' );
			asc_assert_same( $atts[1], $audit['next_after_id'], 'media audit next_after_id' );
			$last = AI_Site_Connector_Media_Audit::audit(
				array(
					'after_id'    => $audit['next_after_id'],
					'limit'       => 1,
					'mime'        => 'all',
					'only_issues' => false,
				)
			);
			asc_assert_same( array( $atts[2] ), wp_list_pluck( $last['items'], 'attachment_id' ), 'media audit last page' );
			asc_assert_same( null, $last['next_after_id'], 'media audit end' );

			$manifest = asc_it_rest( 'GET', '/export/media-manifest', array( 'after_id' => $atts[0], 'limit' => 1, 'include_sha256' => false ) )->get_data();
			asc_assert_same( array( $atts[1] ), wp_list_pluck( $manifest['items'], 'attachment_id' ), 'media manifest page' );
			asc_assert_same( $atts[1], $manifest['next_after_id'], 'media manifest next_after_id' );

			$links = AI_Site_Connector_Link_Scanner::scan(
				array(
					'post_type' => 'post',
					'after_id'  => $posts[0],
					'limit'     => 1,
				)
			);
			asc_assert( ! is_wp_error( $links ), 'broken links after_id failed' );
			asc_assert_same( array( $posts[1] ), array_values( array_unique( wp_list_pluck( $links['items'], 'source_post_id' ) ) ), 'broken links page' );
			asc_assert_same( null, $links['next_after_id'], 'broken links end' );
			$mcp = asc_it_mcp_call( 'wp_broken_links', array( 'post_type' => 'post', 'after_id' => $posts[0] - 1, 'limit' => 1 ) );
			asc_assert( ! $mcp['is_error'], 'wp_broken_links after_id failed: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert_same( $posts[0], $mcp['data']['next_after_id'], 'wp_broken_links next_after_id' );
		} finally {
			foreach ( $posts as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_cleanup_attachments( $atts );
		}
	}
);

asc_it(
	'keyset paging: id_query always ignores third-party query filters, with or without after_id (R5-10)',
	function () {
		$id   = asc_it_post( array( 'post_title' => 'ASC IT id_query suppress' ) );
		$hide = static function ( $where ) {
			return $where . ' AND 1 = 0';
		};
		add_filter( 'posts_where', $hide );
		try {
			// Callers no longer pass suppress_filters; id_query() must force it.
			foreach ( array( 0, $id - 1 ) as $after ) {
				$query = AI_Site_Connector_Content_Inventory::id_query(
					array(
						'post_type'      => 'post',
						'post_status'    => 'any',
						'posts_per_page' => 1,
						'orderby'        => 'ID',
						'order'          => 'ASC',
						'p'              => $id,
					),
					$after
				);
				asc_assert( ! is_wp_error( $query ), 'id_query failed' );
				asc_assert_same( true, (bool) $query->get( 'suppress_filters' ), 'suppress_filters forced (after_id ' . $after . ')' );
				asc_assert_same( array( $id ), wp_list_pluck( $query->posts, 'ID' ), 'posts_where filter ignored (after_id ' . $after . ')' );
			}
		} finally {
			remove_filter( 'posts_where', $hide );
			wp_delete_post( $id, true );
		}
	}
);
