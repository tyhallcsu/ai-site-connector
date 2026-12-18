<?php
/**
 * MCP lane asc11 against real WordPress: JSON-RPC id validation
 * (R5API-28), audited resources/read failures (R5API-23) and
 * deduplicated repeated tool-error rows (R5API-21).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * POST a raw JSON body to the MCP endpoint.
 *
 * @param string $body JSON text.
 * @return WP_REST_Response
 */
function asc_it_asc11_raw( $body ) {
	$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_body( $body );
	return asc_it_response( rest_do_request( $req ) );
}

/**
 * Number of audit rows for an action written by one user.
 *
 * @param string $action  Action slug.
 * @param int    $user_id Actor.
 * @return int
 */
function asc_it_asc11_rows( $action, $user_id ) {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s AND actor_user_id = %d", $action, $user_id ) );
}

asc_it(
	'mcp asc11: null, object, array and float ids are Invalid Request with id null (R5API-28)',
	function () {
		foreach ( array( 'null', '{"a":1}', '[1]', '1.5', 'true' ) as $id ) {
			$res  = asc_it_asc11_raw( '{"jsonrpc":"2.0","id":' . $id . ',"method":"ping"}' );
			$data = $res->get_data();
			asc_assert_same( 200, $res->get_status(), $id . ' status' );
			asc_assert( ! isset( $data['result'] ), $id . ' was answered as a request' );
			asc_assert_same( -32600, $data['error']['code'], $id . ' code' );
			asc_assert( array_key_exists( 'id', $data ) && null === $data['id'], $id . ' id echoed' );
		}
		$ok = asc_it_asc11_raw( '{"jsonrpc":"2.0","id":"s-1","method":"ping"}' )->get_data();
		asc_assert_same( 's-1', $ok['id'], 'string id' );
		asc_assert( isset( $ok['result'] ), 'string id ping' );
		asc_assert_same( 202, asc_it_asc11_raw( '{"jsonrpc":"2.0","method":"notifications/initialized"}' )->get_status(), 'notification' );

		$batch = asc_it_asc11_raw( '[{"jsonrpc":"2.0","id":null,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"ping"}]' )->get_data();
		asc_assert_same( -32600, $batch[0]['error']['code'], 'batched null id' );
		asc_assert_same( null, $batch[0]['id'], 'batched null id echoed' );
		asc_assert_same( 2, $batch[1]['id'], 'batched valid id' );
	}
);

asc_it(
	'mcp asc11: a denied resources/read is audited like a denied tool call (R5API-23)',
	function () {
		$post  = asc_it_post( array( 'post_title' => 'R5API-23 resource' ) );
		$admin = asc_it_user( 'administrator' );
		try {
			asc_it_as_user(
				$admin,
				function () use ( $post, $admin ) {
					asc_it_with_permissions(
						array( 'export_manifest' => false ),
						function () use ( $post, $admin ) {
							$read = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/' . $post ) );
							asc_assert( isset( $read['error'] ), 'read without export_manifest succeeded' );
							asc_assert_same( -32001, $read['error']['code'], 'denied read code (R17API-03)' );
							asc_assert_same( 1, asc_it_asc11_rows( 'mcp_resource_denied', $admin ), 'denied read not audited' );
							$row = asc_it_mcp_last_audit( 'mcp_resource_denied' );
							asc_assert_same( AI_Site_Connector_Audit_Log::STATUS_DENIED, $row->status, 'denied status' );
							$meta = json_decode( (string) $row->meta, true );
							asc_assert_same( 'wp://post/' . $post, $meta['uri'], 'meta uri' );
							asc_assert_same( 403, $meta['http'], 'meta http' );
							asc_assert_same( $post, $meta['requested_id'], 'meta requested_id' );
							asc_assert_same( '0', (string) $row->target_id, 'no row target' );
						}
					);
					$ok = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/' . $post ) );
					asc_assert( isset( $ok['result'] ), 'allowed read failed: ' . wp_json_encode( $ok ) );
					asc_assert_same( 1, asc_it_asc11_rows( 'mcp_resource_read', $admin ), 'successful read audited once' );
				}
			);
		} finally {
			asc_it_delete_user( $admin );
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc11: identical repeated tool errors write one audit row, different ones are kept (R5API-21)',
	function () {
		$admin = asc_it_user( 'administrator' );
		// Dedupe counters live in fixed one-minute buckets.
		asc_it_rl_avoid_window_edge();
		try {
			asc_it_as_user(
				$admin,
				function () use ( $admin ) {
					for ( $i = 0; $i < 4; $i++ ) {
						$bad = asc_it_mcp_call( 'wp_get_post', array( 'id' => 'not-a-number' ) );
						asc_assert( $bad['is_error'], 'bad id accepted' );
					}
					asc_assert_same( 1, asc_it_asc11_rows( 'mcp_tool_error', $admin ), 'repeats were recorded' );

					asc_it_mcp_call( 'wp_get_post', array( 'id' => 'not-a-number', 'fields' => 'nope' ) );
					asc_assert_same( 2, asc_it_asc11_rows( 'mcp_tool_error', $admin ), 'a different error was merged' );
				}
			);
		} finally {
			asc_it_delete_user( $admin );
		}
	}
);
