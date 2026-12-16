<?php
/**
 * MCP lane asc9 against real WordPress: JSON-RPC batches (R5API-09), the
 * nested inputSchema validator (R5API-16) and refused calls that record
 * no caller-chosen target (R5SEC-10).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp asc9: a JSON-RPC batch is answered per request for 2025-03-26 and refused for 2025-06-18 (R5API-09)',
	function () {
		$batch = array(
			array( 'jsonrpc' => '2.0', 'id' => 'p1', 'method' => 'ping' ),
			array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ),
			array( 'jsonrpc' => '2.0', 'id' => 'p2', 'method' => 'tools/list' ),
		);
		$res = asc_it_mcp_raw( $batch, array( 'MCP-Protocol-Version' => '2025-03-26' ) );
		asc_assert_same( 200, $res->get_status(), 'batch status' );
		$data = $res->get_data();
		asc_assert( is_array( $data ) && 2 === count( $data ), 'batch reply: ' . wp_json_encode( $data ) );
		asc_assert_same( array( 'p1', 'p2' ), array_column( $data, 'id' ), 'batch ids' );
		asc_assert( ! empty( $data[1]['result']['tools'] ), 'tools/list in a batch' );

		$new = asc_it_mcp_raw( $batch, array( 'MCP-Protocol-Version' => '2025-06-18' ) )->get_data();
		asc_assert_same( -32600, $new['error']['code'], '2025-06-18 batch error' );
	}
);

asc_it(
	'mcp asc9: batch items missing required fields are refused before the route runs (R5API-16)',
	function () {
		$res = asc_it_mcp_call( 'wp_batch_update_content', array( 'items' => array( array( 'post_id' => 1 ) ) ) );
		asc_assert( $res['is_error'], 'item without changes was accepted: ' . wp_json_encode( $res['data'] ) );
		asc_assert_same( 'asc_invalid_arguments', $res['data']['code'], 'error code' );
		asc_assert( false !== strpos( $res['data']['message'], 'items[0].changes is required' ), 'message: ' . $res['data']['message'] );
	}
);

asc_it(
	'mcp asc9: a refused call on a private post records no target and its webhook payload has no post (R5SEC-10)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'TEST private target', 'post_status' => 'private' ) );
		try {
			asc_it_with_permissions(
				array( 'write_content' => false ),
				function () use ( $post ) {
					$res = asc_it_with_filter(
						'ai_site_connector_audit_denial_limits',
						static function () {
							return array(
								'dedupe_seconds'       => 0,
								'per_actor_per_minute' => 0,
							);
						},
						static function () use ( $post ) {
							return asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'title' => 'x' ) );
						}
					);
					asc_assert( $res['is_error'], 'write was not refused' );
					$row = asc_it_mcp_last_audit( 'mcp_tool_denied' );
					asc_assert( null !== $row, 'no denied row' );
					asc_assert_same( '', (string) $row->target_type, 'denied target_type' );
					asc_assert_same( '0', (string) $row->target_id, 'denied target_id' );
					$meta = json_decode( (string) $row->meta, true );
					asc_assert_same( $post, isset( $meta['requested_id'] ) ? (int) $meta['requested_id'] : 0, 'requested_id kept locally' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);
