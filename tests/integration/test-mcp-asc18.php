<?php
/**
 * MCP lane asc18 against real WordPress: an upload into a post is audited
 * against the created attachment, not the parent post (R18API-02), and a
 * request builds the tool catalog once (R18QA-04).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp asc18: wp_upload_media_inline with post_id audits the created attachment (R18API-02)',
	function () {
		$post    = asc_it_post( array( 'post_title' => 'R18API-02 parent' ) );
		$admin   = asc_it_user( 'administrator' );
		$created = 0;
		try {
			asc_it_as_user(
				$admin,
				function () use ( $post, &$created ) {
					asc_it_with_permissions(
						array( 'upload_media' => true ),
						function () use ( $post, &$created ) {
							$res = asc_it_mcp_call(
								'wp_upload_media_inline',
								array(
									'data'     => ASC_IT_PNG_BASE64,
									'filename' => 'asc18-dot.png',
									'post_id'  => $post,
								)
							);
							asc_assert( ! $res['is_error'], 'upload failed: ' . wp_json_encode( $res['data'] ) );
							$created = (int) $res['data']['attachment_id'];
							asc_assert( $created > 0 && $created !== $post, 'no attachment id' );
							$row = asc_it_mcp_last_audit( 'mcp_tool_called' );
							asc_assert( null !== $row, 'no mcp_tool_called row' );
							asc_assert_same( 'wp_upload_media_inline', (string) $row->tool, 'row tool' );
							asc_assert_same( 'attachment', (string) $row->target_type, 'target_type' );
							asc_assert_same( (string) $created, (string) $row->target_id, 'target_id is the attachment, not the parent post' );
						}
					);
				}
			);
		} finally {
			if ( $created > 0 ) {
				wp_delete_attachment( $created, true );
			}
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc18: tools/list builds the tool catalog once per request (R18QA-04)',
	function () {
		$admin = asc_it_user( 'administrator' );
		asc_it_as_user(
			$admin,
			function () {
				$before = AI_Site_Connector_MCP_Server::definitions_builds();
				$list   = asc_it_mcp( 'tools/list' );
				asc_assert( isset( $list['result']['tools'] ), 'tools/list failed: ' . wp_json_encode( $list ) );
				asc_assert_same( 1, AI_Site_Connector_MCP_Server::definitions_builds() - $before, 'catalog builds per tools/list request' );

				$before = AI_Site_Connector_MCP_Server::definitions_builds();
				asc_it_mcp( 'ping' );
				asc_it_mcp( 'ping' );
				asc_assert_same( 2, AI_Site_Connector_MCP_Server::definitions_builds() - $before, 'each request starts from a fresh build' );
			}
		);
	}
);
