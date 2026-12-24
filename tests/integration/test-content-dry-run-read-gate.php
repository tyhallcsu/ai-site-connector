<?php
/**
 * R22SEC-04: content dry runs echo current post values, so with the
 * read_content switch off they are refused; R22SEC-05: the search-replace
 * plan_token has the v2 format (issued_at + HMAC).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'read_content off: update, block-edit, batch, trash and search-replace dry runs are refused (R22SEC-04, R23SEC-02)',
	function () {
		$post = asc_it_post(
			array(
				'post_title'   => 'ASC IT r22sec04 secret-title',
				'post_content' => "<!-- wp:paragraph -->\n<p>asc-r22-codeword</p>\n<!-- /wp:paragraph -->",
			)
		);
		try {
			$runs = array(
				'update'         => function () use ( $post ) {
					return AI_Site_Connector_Content_Update::update( $post, array( 'title' => 'x' ), array( 'text_diff' => true ) );
				},
				'block_edit'     => function () use ( $post ) {
					return AI_Site_Connector_Block_Edit::edit(
						array(
							'post_id' => $post,
							'path'    => '0',
							'action'  => 'remove',
						)
					);
				},
				'batch'          => function () use ( $post ) {
					return AI_Site_Connector_Content_Batch::run( array( 'items' => array( array( 'post_id' => $post, 'changes' => array( 'title' => 'x' ) ) ) ) );
				},
				// R23SEC-02: the trash dry run returns the title too.
				'trash'          => function () use ( $post ) {
					return AI_Site_Connector_Content_Trash::run( $post, 'trash', true );
				},
				'search_replace' => function () {
					return AI_Site_Connector_Content_Search_Replace::run(
						array(
							'search'  => 'asc-r22-codeword',
							'replace' => 'x',
						)
					);
				},
			);
			asc_it_with_permissions(
				array( 'read_content' => false ),
				function () use ( $runs ) {
					foreach ( $runs as $name => $run ) {
						$res = $run();
						$out = wp_json_encode( $res );
						asc_assert( false === strpos( (string) $out, 'secret-title' ) && false === strpos( (string) $out, 'asc-r22-codeword' ), "{$name} dry run leaked content without read_content" );
						if ( 'batch' === $name ) {
							asc_assert( is_array( $res ) && 'invalid_items' === $res['reason'] && '' === $res['plan_token'], 'batch without read_content returned a plan' );
							continue;
						}
						asc_assert( is_wp_error( $res ) && 'rest_forbidden_tool' === $res->get_error_code(), "{$name} dry run without read_content" );
					}
				}
			);
			asc_it_with_permissions(
				array( 'read_content' => true ),
				function () use ( $runs ) {
					foreach ( $runs as $name => $run ) {
						$res = $run();
						asc_assert( ! is_wp_error( $res ), "{$name} dry run with read_content: " . ( is_wp_error( $res ) ? $res->get_error_message() : '' ) );
					}
					$sr = $runs['search_replace']();
					asc_assert( 1 === preg_match( '/^v2\.[0-9]+\.[0-9a-f]{64}$/', $sr['plan_token'] ), 'search-replace plan_token format (R22SEC-05)' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'read_content and write_content off: rollback dry and real runs are refused before the snapshot check (R24SEC-02, R24API-01, R24QA-03)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'ASC IT r24 original-title' ) );
		try {
			$res = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					return AI_Site_Connector_Content_Update::update( $post, array( 'title' => 'ASC IT r24 ai-title' ), array( 'dry_run' => false ) );
				}
			);
			asc_assert( is_array( $res ) && '' !== $res['snapshot_id'], 'update for rollback fixture' );
			// Edited since: an ungated rollback answers reason=conflict.
			wp_update_post( array( 'ID' => $post, 'post_title' => 'ASC IT r24 edited-title' ) );
			asc_it_with_permissions(
				array( 'read_content' => false, 'write_content' => false ),
				function () use ( $post, $res ) {
					foreach ( array( 'dry' => true, 'real' => false ) as $name => $dry_run ) {
						$rb = AI_Site_Connector_Content_Update::rollback( $post, $res['snapshot_id'], $dry_run );
						asc_assert( is_wp_error( $rb ) && 'rest_forbidden_tool' === $rb->get_error_code(), "rollback {$name} run answered without read_content/write_content: " . wp_json_encode( $rb ) );
					}
				}
			);
			asc_it_with_permissions(
				array( 'read_content' => true, 'write_content' => false ),
				function () use ( $post, $res ) {
					$rb = AI_Site_Connector_Content_Update::rollback( $post, $res['snapshot_id'], true );
					asc_assert( is_array( $rb ) && 'conflict' === $rb['reason'], 'rollback dry run with read_content' );
					$rb = AI_Site_Connector_Content_Update::rollback( $post, $res['snapshot_id'], false );
					asc_assert( is_wp_error( $rb ) && 'rest_forbidden_tool' === $rb->get_error_code(), 'rollback real run without write_content answered before the gate' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);
