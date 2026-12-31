<?php
/**
 * Site-wide search and replace (FEAT-06).
 *
 * @package AI_Site_Connector_Tests
 */

function asc_it_sr( $args ) {
	return AI_Site_Connector_Content_Search_Replace::run( $args );
}

asc_it(
	'search-replace: dry run previews per-post diffs without writing; apply needs the plan_token and snapshots each post',
	function () {
		$a     = asc_it_post( array( 'post_title' => 'Visit asc-old.example.com', 'post_content' => 'Link: https://asc-old.example.com/page and https://asc-old.example.com/' ) );
		$b     = asc_it_post( array( 'post_status' => 'draft', 'post_excerpt' => 'See asc-old.example.com', 'post_content' => 'No match here.' ) );
		$miss  = asc_it_post( array( 'post_content' => 'ASC-OLD.EXAMPLE.COM in capitals' ) );
		$base  = array(
			'search'  => 'asc-old.example.com',
			'replace' => 'asc-new.example.org',
		);
		try {
			$before = asc_it_db_fingerprint();
			$dry    = asc_it_sr( $base );
			asc_assert( ! is_wp_error( $dry ), 'dry run error: ' . ( is_wp_error( $dry ) ? $dry->get_error_message() : '' ) );
			asc_assert_same( 'dry_run', $dry['reason'], 'reason' );
			asc_assert_same( 2, $dry['matched'], 'case-sensitive match count (capitals excluded)' );
			asc_assert_same( 4, $dry['occurrences'], 'occurrences' );
			asc_assert( '' !== $dry['plan_token'], 'plan_token returned' );
			$by_id = array();
			foreach ( $dry['items'] as $item ) {
				$by_id[ $item['post_id'] ] = $item;
			}
			asc_assert_same( array( 'title', 'content' ), $by_id[ $a ]['fields'], 'fields for post a' );
			asc_assert_same( 'Visit asc-new.example.org', $by_id[ $a ]['diff']['title']['after'], 'title diff' );
			asc_assert_same( array( 'excerpt' ), $by_id[ $b ]['fields'], 'fields for post b' );
			asc_assert( ! isset( $by_id[ $miss ] ), 'case-insensitive collation match leaked into a case-sensitive run' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'dry run mutated the DB' );

			$ci = asc_it_sr( array_merge( $base, array( 'case_sensitive' => false ) ) );
			asc_assert_same( 3, $ci['matched'], 'case-insensitive match count' );

			// Mandatory dry run: no token, wrong token, no permission.
			$no_token = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $base ) {
					return asc_it_sr( array_merge( $base, array( 'dry_run' => false ) ) );
				}
			);
			asc_assert( is_wp_error( $no_token ) && 'asc_plan_token_required' === $no_token->get_error_code(), 'apply without plan_token' );
			$other_args = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $base, $dry ) {
					return asc_it_sr( array_merge( $base, array( 'replace' => 'asc-evil.example.net', 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) ) );
				}
			);
			asc_assert( is_wp_error( $other_args ) && 'asc_plan_changed' === $other_args->get_error_code(), 'token reused for different arguments' );
			$gated = asc_it_sr( array_merge( $base, array( 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) ) );
			asc_assert( is_wp_error( $gated ) && 'rest_forbidden_tool' === $gated->get_error_code(), 'apply without write_content' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'refused runs mutated the DB' );

			// A post edited after the preview invalidates the plan.
			wp_update_post( array( 'ID' => $b, 'post_title' => 'Edited after preview' ) );
			$stale = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $base, $dry ) {
					return asc_it_sr( array_merge( $base, array( 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) ) );
				}
			);
			asc_assert( is_wp_error( $stale ) && 'asc_plan_changed' === $stale->get_error_code(), 'stale plan applied' );

			$fresh = asc_it_sr( $base );
			$done  = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $base, $fresh ) {
					return asc_it_sr( array_merge( $base, array( 'dry_run' => false, 'plan_token' => $fresh['plan_token'] ) ) );
				}
			);
			asc_assert( ! is_wp_error( $done ) && 'ok' === $done['reason'], 'apply failed: ' . wp_json_encode( is_wp_error( $done ) ? $done->get_error_code() : $done ) );
			asc_assert_same( 2, $done['changed'], 'changed count' );
			asc_assert_same( 'Visit asc-new.example.org', get_post_field( 'post_title', $a ), 'title replaced' );
			asc_assert_same( 'Link: https://asc-new.example.org/page and https://asc-new.example.org/', get_post_field( 'post_content', $a ), 'content replaced' );
			asc_assert_same( 'See asc-new.example.org', get_post_field( 'post_excerpt', $b ), 'excerpt replaced' );
			asc_assert_same( 'ASC-OLD.EXAMPLE.COM in capitals', get_post_field( 'post_content', $miss ), 'non-matching case untouched' );

			// Every changed post can be rolled back on its own.
			foreach ( $done['items'] as $item ) {
				asc_assert( '' !== $item['snapshot_id'], 'snapshot for post ' . $item['post_id'] );
			}
			$first = $done['items'][0];
			$rb    = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $first ) {
					return AI_Site_Connector_Content_Update::rollback( $first['post_id'], $first['snapshot_id'], false );
				}
			);
			asc_assert( ! is_wp_error( $rb ) && 'ok' === $rb['reason'], 'rollback of one post' );
			asc_assert_same( 'Visit asc-old.example.com', get_post_field( 'post_title', $a ), 'rolled back' );
		} finally {
			foreach ( array( $a, $b, $miss ) as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'search-replace: validation, paging, field and type filters, per-post permissions, REST and MCP',
	function () {
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = asc_it_post( array( 'post_title' => 'asc-sr-page-token ' . $i, 'post_content' => 'body asc-sr-page-token' ) );
		}
		$contrib = asc_it_user( 'contributor' );
		try {
			$cases = array(
				array( array( 'search' => 'ab', 'replace' => 'x' ), 'asc_invalid_search' ),
				array( array( 'search' => 'same', 'replace' => 'same' ), 'asc_invalid_replace' ),
				array( array( 'search' => 'abc', 'replace' => 'x', 'fields' => 'title,meta' ), 'asc_invalid_fields' ),
				array( array( 'search' => 'abc', 'replace' => 'x', 'post_types' => 'nav_menu_item' ), 'asc_invalid_post_types' ),
				array( array( 'search' => 'abc', 'replace' => 'x', 'statuses' => 'trash' ), 'asc_invalid_statuses' ),
				// R59QA-01: a list of blanks is not "no filter".
				array( array( 'search' => 'abc', 'replace' => 'x', 'fields' => ',' ), 'asc_invalid_fields' ),
				array( array( 'search' => 'abc', 'replace' => 'x', 'post_types' => ' , ' ), 'asc_invalid_post_types' ),
				array( array( 'search' => 'abc', 'replace' => 'x', 'statuses' => ',' ), 'asc_invalid_statuses' ),
			);
			foreach ( $cases as $case ) {
				$res = asc_it_sr( $case[0] );
				asc_assert( is_wp_error( $res ) && $case[1] === $res->get_error_code(), 'expected ' . $case[1] . ' for ' . wp_json_encode( $case[0] ) . ', got ' . ( is_wp_error( $res ) ? $res->get_error_code() : 'success' ) );
			}

			$page1 = asc_it_sr( array( 'search' => 'asc-sr-page-token', 'replace' => 'x', 'limit' => 2, 'fields' => 'title' ) );
			asc_assert_same( 2, $page1['matched'], 'page 1 size' );
			asc_assert_same( true, $page1['has_more'], 'has_more' );
			asc_assert_same( array( 'title' ), $page1['items'][0]['fields'], 'only the requested field' );
			$page2 = asc_it_sr( array( 'search' => 'asc-sr-page-token', 'replace' => 'x', 'limit' => 2, 'fields' => 'title', 'after_id' => $page1['next_after_id'] ) );
			asc_assert_same( 1, $page2['matched'], 'page 2 size' );
			asc_assert_same( false, $page2['has_more'], 'last page' );
			asc_assert_same( $ids[2], $page2['items'][0]['post_id'], 'page 2 continues after page 1' );

			$pages = asc_it_sr( array( 'search' => 'asc-sr-page-token', 'replace' => 'x', 'post_types' => 'page' ) );
			asc_assert_same( 0, $pages['matched'], 'post type filter' );
			asc_assert_same( 'no_matches', $pages['reason'], 'no_matches reason' );

			$as_contrib = asc_it_as_user(
				$contrib,
				function () {
					return asc_it_sr( array( 'search' => 'asc-sr-page-token', 'replace' => 'x' ) );
				}
			);
			asc_assert_same( 0, $as_contrib['matched'], 'contributor matched others\' posts' );
			asc_assert_same( array(), $as_contrib['skipped'], 'others\' posts are not disclosed' );
			asc_assert_same( false, $as_contrib['has_more'], 'others\' posts do not count towards has_more' );
			asc_assert_same( null, $as_contrib['next_after_id'], 'others\' posts do not move the cursor' );

			$rest = asc_it_rest( 'POST', '/content/search-replace', array( 'search' => 'asc-sr-page-token', 'replace' => 'x' ) );
			asc_assert_same( 200, $rest->get_status(), 'REST status' );
			asc_assert_same( 'dry_run', $rest->get_data()['reason'], 'REST default dry run' );
			$short = asc_it_rest( 'POST', '/content/search-replace', array( 'search' => 'ab', 'replace' => 'x' ) );
			asc_assert_same( 400, $short->get_status(), 'REST rejects short search' );
			foreach ( array( 'fields', 'post_types', 'statuses' ) as $arg ) {
				$blank = asc_it_rest( 'POST', '/content/search-replace', array( 'search' => 'asc-sr-page-token', 'replace' => 'x', $arg => ',' ) );
				asc_assert_same( 400, $blank->get_status(), "REST rejects a blank-only {$arg}" );
				asc_assert_same( 'asc_invalid_' . $arg, $blank->get_data()['code'], "REST error code for {$arg}" );
			}

			$mcp = asc_it_mcp_call( 'wp_search_replace_content', array( 'search' => 'asc-sr-page-token', 'replace' => 'x' ) );
			asc_assert_same( false, $mcp['is_error'], 'MCP isError' );
			asc_assert_same( 3, $mcp['data']['matched'], 'MCP dry run' );
			asc_assert_same( 'asc-sr-page-token 0', get_post_field( 'post_title', $ids[0] ), 'REST/MCP dry runs wrote' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $contrib );
		}
	}
);
