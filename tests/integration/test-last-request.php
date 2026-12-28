<?php
/**
 * "Last successful plugin API request" counts only real successes (#121).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'last request: denied, missing and failed requests never refresh the success timestamp (#121)',
	function () {
		$key   = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prev  = get_option( $key, null );
		$stamp = static function () use ( $key ) {
			return (string) get_option( $key, '' );
		};
		$subscriber = asc_it_user( 'subscriber' );
		// Only Application Password requests are stamped (R20UX-01).
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		try {
			delete_option( $key );
			$denied = asc_it_as_user(
				$subscriber,
				function () {
					return asc_it_rest( 'GET', '/plugins' );
				}
			);
			asc_assert( $denied->get_status() >= 400, 'subscriber was allowed to list plugins' );
			asc_assert_same( '', $stamp(), 'denied request stamped' );

			$missing = rest_do_request( new WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/no-such-route' ) );
			asc_assert_same( 404, $missing->get_status(), 'unregistered route status' );
			asc_assert_same( '', $stamp(), 'unregistered route stamped' );

			$rpc_error = asc_it_mcp( 'no/such-method' );
			asc_assert( isset( $rpc_error['error'] ), 'unknown MCP method did not error' );
			asc_assert_same( '', $stamp(), 'MCP JSON-RPC error stamped' );

			$tool_error = asc_it_mcp_call( 'wp_update_content', array( 'post_id' => 0, 'changes' => array( 'title' => 'x' ) ) );
			asc_assert( $tool_error['is_error'], 'invalid content update did not fail' );
			asc_assert_same( '', $stamp(), 'MCP tool failure stamped' );

			$ok = asc_it_rest( 'GET', '/health' );
			asc_assert_same( 200, $ok->get_status(), 'health status' );
			asc_assert( '' !== $stamp(), 'successful request was not stamped' );

			delete_option( $key );
			asc_it_mcp( 'initialize', array( 'protocolVersion' => '2024-11-05', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'asc-it', 'version' => '1' ) ) );
			asc_assert( '' !== $stamp(), 'successful MCP initialize was not stamped' );

			// Batches (R57API-04): the reply is a list of JSON-RPC responses.
			$batch = static function ( array $messages ) {
				$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
				$req->set_header( 'content-type', 'application/json' );
				$req->set_body( wp_json_encode( $messages ) );
				return (array) asc_it_response( rest_do_request( $req ) )->get_data();
			};
			$bad_method = array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'no/such-method' );
			$bad_tool   = array(
				'jsonrpc' => '2.0',
				'id'      => 2,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => 'wp_update_content',
					'arguments' => array( 'post_id' => 0, 'changes' => array( 'title' => 'x' ) ),
				),
			);
			$ping       = array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping' );

			delete_option( $key );
			$failed = $batch( array( $bad_method, $bad_tool ) );
			asc_assert_same( 2, count( $failed ), 'failed batch reply count' );
			asc_assert( isset( $failed[0]['error'] ), 'batched unknown method did not error' );
			asc_assert( ! empty( $failed[1]['result']['isError'] ), 'batched invalid content update did not fail' );
			asc_assert_same( '', $stamp(), 'MCP batch where every message failed stamped' );

			$mixed = $batch( array( $bad_method, $bad_tool, $ping ) );
			asc_assert_same( 3, count( $mixed ), 'mixed batch reply count' );
			asc_assert( isset( $mixed[2]['result'] ), 'batched ping did not succeed' );
			asc_assert( '' !== $stamp(), 'MCP batch with one success was not stamped' );
		} finally {
			unset( $GLOBALS['wp_rest_application_password_status'] );
			asc_it_delete_user( $subscriber );
			if ( null === $prev ) {
				delete_option( $key );
			} else {
				update_option( $key, $prev, false );
			}
		}
	}
);
