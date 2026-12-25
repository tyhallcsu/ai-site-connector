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

asc_it(
	'mcp asc18: a tools/call over an Application Password builds the catalog once, usage tracker included (R18QA-04, R20API-02)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$uuid  = 'asc-it-r20api02-' . wp_generate_password( 8, false );
		try {
			asc_it_as_user(
				$admin,
				function () use ( $uuid ) {
					// The usage tracker only observes Application Password requests.
					AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => $uuid ) );
					$before = AI_Site_Connector_MCP_Server::definitions_builds();
					$res    = asc_it_mcp(
						'tools/call',
						array(
							'name'      => 'wp_list_posts',
							'arguments' => (object) array(),
						)
					);
					asc_assert( isset( $res['result'] ), 'tools/call failed: ' . wp_json_encode( $res ) );
					asc_assert_same( 1, AI_Site_Connector_MCP_Server::definitions_builds() - $before, 'catalog builds across rest_do_request() of a tools/call' );
					AI_Site_Connector_Usage_Tracker::flush_buffer();
				}
			);
			$rollup = AI_Site_Connector_Usage_Tracker::rollup_for( $admin, $uuid );
			asc_assert_same( array( 'wp_list_posts' => 1 ), $rollup['by_tool'], 'the call is still credited' );
		} finally {
			AI_Site_Connector_Usage_Tracker::flush_buffer();
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Meta::delete_extras( $admin, $uuid );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'mcp asc21: list methods answer -32602 for a cursor, never a silent first page (R21API-02, R27API-01)',
	function () {
		foreach ( array( 'tools/list', 'resources/list', 'resources/templates/list', 'prompts/list' ) as $method ) {
			foreach ( array( 'stale-cursor', 5, array( 'page' => 2 ) ) as $cursor ) {
				$res = asc_it_mcp( $method, array( 'cursor' => $cursor ) );
				asc_assert( isset( $res['error'] ) && ! isset( $res['result'] ), $method . ' returned a result for cursor ' . wp_json_encode( $cursor ) );
				asc_assert_same( -32602, (int) $res['error']['code'], $method . ' error code' );
			}
			$ok = asc_it_mcp( $method, array( 'cursor' => '' ) );
			asc_assert( isset( $ok['result'] ) && ! isset( $ok['result']['nextCursor'] ), $method . ': an empty cursor is the first page' );
			// R27API-01: a JSON null cursor means "not provided".
			$ok = asc_it_mcp( $method, array( 'cursor' => null ) );
			asc_assert( isset( $ok['result'] ) && ! isset( $ok['error'] ) && ! isset( $ok['result']['nextCursor'] ), $method . ': a null cursor is the first page' );
			$ok = asc_it_mcp( $method );
			asc_assert( isset( $ok['result'] ), $method . ' without a cursor' );
		}
	}
);

asc_it(
	'mcp asc21: GET /tools shows last_successful_request to admins only (R21SEC-03)',
	function () {
		$subscriber = asc_it_user( 'subscriber' );
		$admin      = asc_it_user( 'administrator' );
		$key        = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prev       = get_option( $key, null );
		update_option( $key, gmdate( 'c' ) );
		try {
			$sub = asc_it_as_user(
				$subscriber,
				function () {
					return asc_it_rest( 'GET', '/tools' );
				}
			);
			asc_assert_same( 200, $sub->get_status(), 'subscriber /tools status' );
			asc_assert( ! array_key_exists( 'last_successful_request', $sub->get_data() ), 'subscriber sees when the AI client last connected' );
			$adm = asc_it_as_user(
				$admin,
				function () {
					return asc_it_rest( 'GET', '/tools' )->get_data();
				}
			);
			asc_assert( array_key_exists( 'last_successful_request', $adm ) && '' !== $adm['last_successful_request'], 'admin lost last_successful_request' );
		} finally {
			if ( null === $prev ) {
				delete_option( $key );
			} else {
				update_option( $key, $prev );
			}
			asc_it_delete_user( $subscriber );
			asc_it_delete_user( $admin );
		}
	}
);
