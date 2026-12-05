<?php
/**
 * MCP protocol conformance against real WordPress (API-37, QA-16):
 * notifications, version negotiation, JSON-RPC error codes, argument
 * validation, tool results, permission denials and read-only mode.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * POST a raw JSON-RPC message to the MCP route in-process.
 *
 * @param array $message Message, encoded as-is (no id is added).
 * @param array $headers Request headers.
 * @return WP_REST_Response
 */
function asc_it_mcp_raw( array $message, array $headers = array() ) {
	$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
	$req->set_header( 'content-type', 'application/json' );
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	$req->set_body( wp_json_encode( $message ) );
	return asc_it_response( rest_do_request( $req ) );
}

asc_it(
	'mcp protocol: notifications/initialized gets 202 and an empty body (API-02)',
	function () {
		$res = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
		asc_assert_same( 202, $res->get_status(), 'notification status' );
		asc_assert_same( null, $res->get_data(), 'notification body' );

		// What the REST server prints for it: nothing.
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $res, $req, rest_get_server() );
		$out    = ob_get_clean();
		asc_assert( true === $served, 'the 202 body was not suppressed' );
		asc_assert_same( '', $out, 'printed body' );

		$reply = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 'srv-1', 'result' => array() ) );
		asc_assert_same( 202, $reply->get_status(), 'client response status' );
	}
);

asc_it(
	'mcp protocol: initialize negotiates the version and checks MCP-Protocol-Version (API-03)',
	function () {
		foreach ( array( '2025-03-26', '2025-06-18', '2025-11-25' ) as $version ) {
			$res = asc_it_mcp( 'initialize', array( 'protocolVersion' => $version ) );
			asc_assert_same( $version, $res['result']['protocolVersion'], "negotiated {$version}" );
		}
		$res = asc_it_mcp( 'initialize', array( 'protocolVersion' => '1999-01-01' ) );
		asc_assert_same( AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS[0], $res['result']['protocolVersion'], 'unsupported version fallback' );

		$ok = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'MCP-Protocol-Version' => '2025-06-18' ) );
		asc_assert_same( 200, $ok->get_status(), 'supported header' );
		$bad = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'MCP-Protocol-Version' => '1999-01-01' ) );
		asc_assert_same( 400, $bad->get_status(), 'unsupported header' );
	}
);
