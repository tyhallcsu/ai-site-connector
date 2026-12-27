<?php
/**
 * Trash / restore (FEAT-03).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'content-trash: dry run by default; trashing needs write_content AND destructive_operations; restore keeps the old status',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Duplicate draft to clean up', 'post_status' => 'publish', 'post_name' => 'asc-it-trash-me' ) );
		try {
			$before = asc_it_db_fingerprint();
			$dry    = AI_Site_Connector_Content_Trash::run( $post, 'trash' );
			asc_assert( ! is_wp_error( $dry ), 'dry run error: ' . ( is_wp_error( $dry ) ? $dry->get_error_code() : '' ) );
			asc_assert_same( 'dry_run', $dry['reason'], 'dry run reason' );
			asc_assert_same( false, $dry['applied'], 'dry run applied' );
			asc_assert( ! empty( $dry['warnings'] ), 'published post warning' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'dry run mutated the DB' );

			$no_perm = AI_Site_Connector_Content_Trash::run( $post, 'trash', false );
			asc_assert( is_wp_error( $no_perm ) && 'rest_forbidden_tool' === $no_perm->get_error_code(), 'trash without permissions' );
			$write_only = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'trash', false );
				}
			);
			asc_assert( is_wp_error( $write_only ) && 'destructive_operations' === $write_only->get_error_data()['tool'], 'trash with write_content only: ' . ( is_wp_error( $write_only ) ? wp_json_encode( $write_only->get_error_data() ) : 'allowed' ) );
			asc_assert_same( 'publish', get_post_status( $post ), 'nothing trashed while gated' );

			$done = asc_it_with_permissions(
				array(
					'write_content'          => true,
					'destructive_operations' => true,
				),
				function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'trash', false );
				}
			);
			asc_assert( ! is_wp_error( $done ) && true === $done['applied'], 'trash failed: ' . wp_json_encode( is_wp_error( $done ) ? $done->get_error_code() : $done ) );
			asc_assert_same( 'trash', get_post_status( $post ), 'post trashed' );
			asc_assert( null !== get_post( $post ), 'post still exists (not deleted)' );

			$restore_dry = AI_Site_Connector_Content_Trash::run( $post, 'restore' );
			asc_assert_same( 'publish', $restore_dry['status_after'], 'restore preview names the previous status' );
			$restored = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'restore', false );
				}
			);
			asc_assert( ! is_wp_error( $restored ) && true === $restored['applied'], 'restore failed: ' . wp_json_encode( is_wp_error( $restored ) ? $restored->get_error_code() : $restored ) );
			asc_assert_same( 'publish', get_post_status( $post ), 'previous status restored (not draft)' );
			asc_assert_same( 'asc-it-trash-me', get_post_field( 'post_name', $post ), 'slug restored' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-trash: refuses special pages, other users\' posts and unknown actions; REST and MCP default to dry run',
	function () {
		$page    = asc_it_post( array( 'post_type' => 'page', 'post_title' => 'Home' ) );
		$post    = asc_it_post();
		$prev    = get_option( 'page_on_front' );
		$contrib = asc_it_user( 'contributor' );
		update_option( 'page_on_front', $page );
		try {
			$home = AI_Site_Connector_Content_Trash::run( $page, 'trash' );
			asc_assert( is_wp_error( $home ) && 'asc_protected_page' === $home->get_error_code(), 'front page trash allowed' );

			$other = asc_it_as_user(
				$contrib,
				function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'trash' );
				}
			);
			asc_assert( is_wp_error( $other ) && 'asc_forbidden_post' === $other->get_error_code(), 'contributor may trash others\' posts' );

			$bad = AI_Site_Connector_Content_Trash::run( $post, 'delete' );
			asc_assert( is_wp_error( $bad ) && 'asc_invalid_action' === $bad->get_error_code(), 'unknown action accepted' );

			$rest = asc_it_rest( 'POST', '/content/trash', array( 'post_id' => $post ) );
			asc_assert_same( 200, $rest->get_status(), 'REST status' );
			asc_assert_same( 'dry_run', $rest->get_data()['reason'], 'REST default dry run' );
			$rest_bad = asc_it_rest( 'POST', '/content/trash', array( 'post_id' => $post, 'action' => 'delete' ) );
			asc_assert_same( 400, $rest_bad->get_status(), 'REST rejects unknown action' );

			$mcp = asc_it_mcp_call( 'wp_trash_content', array( 'post_id' => $post ) );
			asc_assert_same( false, $mcp['is_error'], 'MCP isError' );
			asc_assert_same( 'dry_run', $mcp['data']['reason'], 'MCP default dry run' );
			asc_assert_same( 'publish', get_post_status( $post ), 'REST/MCP dry runs trashed the post' );
		} finally {
			update_option( 'page_on_front', $prev );
			wp_delete_post( $page, true );
			wp_delete_post( $post, true );
			asc_it_delete_user( $contrib );
		}
	}
);

asc_it(
	'content-trash: restore of a schedule agrees in preview and apply; expired schedules come back as drafts',
	function () {
		foreach ( array( '2001-01-01 00:00:00', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) as $when ) {
			$post = asc_it_post( array( 'post_status' => 'trash', 'post_date_gmt' => $when, 'post_date' => get_date_from_gmt( $when ) ) );
			update_post_meta( $post, '_wp_trash_meta_status', 'future' );
			update_post_meta( $post, '_wp_trash_meta_time', time() );
			try {
				$before = asc_it_db_fingerprint();
				$dry = AI_Site_Connector_Content_Trash::run( $post, 'restore', true );
				asc_assert_same( $before, asc_it_db_fingerprint(), 'restore preview mutated DB' );
				$done = asc_it_with_permissions( array( 'write_content' => true ), function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'restore', false );
				} );
				if ( '2001-01-01 00:00:00' === $when ) {
					foreach ( array( $dry, $done ) as $result ) {
						asc_assert( is_array( $result ), 'expired restore refused' );
						asc_assert_same( 'draft', $result['status_after'], 'expired restore target' );
						asc_assert( 1 === count( $result['warnings'] ) && false !== strpos( $result['warnings'][0], $when . ' UTC' ), 'expired restore warning names the old date' );
					}
					asc_assert_same( true, $done['applied'], 'expired apply' );
					asc_assert_same( 'draft', get_post_status( $post ), 'expired schedule not restored as draft' );
				} else {
					asc_assert_same( array(), $dry['warnings'], 'future preview warnings' );
					asc_assert_same( 'future', $dry['status_after'], 'future preview' );
					asc_assert_same( true, $done['applied'], 'future apply' );
					asc_assert_same( 'future', get_post_status( $post ), 'future status' );
					asc_assert_same( $when, get_post_field( 'post_date_gmt', $post ), 'retained scheduled date' );
				}
			} finally {
				wp_delete_post( $post, true );
			}
		}
	}
);

asc_it(
	'content-trash: failed core update preserves recovery metadata and retry restores publish',
	function () {
		$post = asc_it_post();
		wp_trash_post( $post );
		$status = get_post_meta( $post, '_wp_trash_meta_status', true );
		$time = get_post_meta( $post, '_wp_trash_meta_time', true );
		$fail = static function ( $empty, $data ) use ( $post ) {
			return isset( $data['ID'] ) && (int) $data['ID'] === $post ? true : $empty;
		};
		$filters_before = isset( $GLOBALS['wp_filter']['wp_untrash_post_status'] ) ? $GLOBALS['wp_filter']['wp_untrash_post_status']->callbacks : array();
		try {
			add_filter( 'wp_insert_post_empty_content', $fail, 10, 2 );
			try {
				$done = asc_it_with_permissions( array( 'write_content' => true ), function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'restore', false );
				} );
			} finally {
				remove_filter( 'wp_insert_post_empty_content', $fail, 10 );
			}
			asc_assert_same( 'write_failed', $done['reason'], 'injected update failure' );
			asc_assert_same( false, $done['applied'], 'failed apply' );
			asc_assert_same( 'trash', get_post_status( $post ), 'failed post stays trashed' );
			asc_assert_same( $status, get_post_meta( $post, '_wp_trash_meta_status', true ), 'status recovery retained' );
			asc_assert_same( $time, get_post_meta( $post, '_wp_trash_meta_time', true ), 'time recovery retained' );
			$filters_after = isset( $GLOBALS['wp_filter']['wp_untrash_post_status'] ) && ! empty( $GLOBALS['wp_filter']['wp_untrash_post_status']->callbacks ) ? $GLOBALS['wp_filter']['wp_untrash_post_status']->callbacks : array();
			asc_assert_same( $filters_before, $filters_after, 'temporary restore filter leaked' );
			asc_assert_same( 'publish', AI_Site_Connector_Content_Trash::run( $post, 'restore' )['status_after'], 'retry preview' );
			$retry = asc_it_with_permissions( array( 'write_content' => true ), function () use ( $post ) {
				return AI_Site_Connector_Content_Trash::run( $post, 'restore', false );
			} );
			asc_assert_same( true, $retry['applied'], 'retry apply' );
			asc_assert_same( 'publish', get_post_status( $post ), 'retry retained original status' );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $fail, 10 );
			wp_delete_post( $post, true );
		}
	}
);
