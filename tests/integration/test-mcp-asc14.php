<?php
/**
 * MCP lane asc14 against real WordPress: wp_list_posts lists attachments
 * without a status argument (R14API-01), valid non-object JSON is -32600
 * (R14API-05) and an error thrown during completion/complete is a
 * JSON-RPC error with an audit row (R14API-02).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * POST a raw body to the MCP endpoint.
 *
 * @param string $body Raw body.
 * @return array Decoded reply.
 */
function asc_it_asc14_raw( $body ) {
	$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_body( $body );
	return (array) asc_it_response( rest_do_request( $req ) )->get_data();
}

/**
 * Audit rows with this action.
 *
 * @param string $action Action.
 * @return int
 */
function asc_it_asc14_audit_count( $action ) {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s", $action ) );
}

asc_it(
	'mcp asc14: wp_list_posts lists attachments without a status argument (R14API-01)',
	function () {
		$id = wp_insert_attachment(
			array(
				'post_title'     => 'ASC14 media',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
			)
		);
		asc_assert( $id > 0, 'attachment not created' );
		try {
			foreach ( array( 'attachment', 'media' ) as $pt ) {
				$res = asc_it_mcp_call( 'wp_list_posts', array( 'post_type' => $pt, 'per_page' => 100 ) );
				asc_assert( ! $res['is_error'], $pt . ' listing failed: ' . wp_json_encode( $res['data'] ) );
				asc_assert( in_array( (int) $id, array_map( 'intval', wp_list_pluck( $res['data'], 'id' ) ), true ), $pt . ': attachment missing' );
			}
		} finally {
			wp_delete_attachment( $id, true );
		}
	}
);

asc_it(
	'mcp asc14: valid JSON that is not a message is -32600, invalid JSON -32700 (R14API-05)',
	function () {
		foreach ( array( '5', '"x"', 'true', 'null' ) as $body ) {
			$res = asc_it_asc14_raw( $body );
			asc_assert_same( -32600, $res['error']['code'], $body . ': ' . wp_json_encode( $res ) );
			asc_assert_same( null, $res['id'], $body . ' id' );
		}
		$bad = asc_it_asc14_raw( '{"jsonrpc":' );
		asc_assert_same( -32700, $bad['error']['code'], 'invalid JSON' );
	}
);

asc_it(
	'mcp asc14: an error thrown during completion/complete is -32603 with an audit row (R14API-02)',
	function () {
		$before = asc_it_asc14_audit_count( 'mcp_completion_failed' );
		// get_posts() runs pre_get_posts (suppress_filters false), outside
		// any nested REST dispatch.
		$boom = function () {
			throw new TypeError( 'synthetic completion failure' );
		};
		$res  = asc_it_with_filter(
			'pre_get_posts',
			$boom,
			function () {
				return asc_it_mcp(
					'completion/complete',
					array(
						'ref'      => array(
							'type' => 'ref/resource',
							'uri'  => 'wp://post/{id}',
						),
						'argument' => array(
							'name'  => 'id',
							'value' => '', // Recent posts: a get_posts() query.
						),
					)
				);
			}
		);
		asc_assert_same( -32603, $res['error']['code'], 'not mapped to -32603: ' . wp_json_encode( $res ) );
		asc_assert( ! empty( $res['error']['data']['error_id'] ), 'error_id missing' );
		asc_assert( false === strpos( $res['error']['message'], 'synthetic' ), 'exception text leaked to the client' );
		asc_assert_same( $before + 1, asc_it_asc14_audit_count( 'mcp_completion_failed' ), 'failure not audited' );
	}
);
