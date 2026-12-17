<?php
/**
 * MCP tools/call failure paths (QA-16): JSON-RPC error shapes, tool
 * errors, permission denials, admin-only tools and read-only mode. Every
 * denial must be an isError result with {status, code, message}, and must
 * leave the database untouched.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Assert the MCP tool-error contract and return the payload.
 *
 * @param array  $res   asc_it_mcp() response for a tools/call.
 * @param string $label Case label.
 * @return array
 */
function asc_it_assert_tool_error( array $res, $label ) {
	asc_assert( ! isset( $res['error'] ), $label . ': JSON-RPC error instead of a tool error: ' . wp_json_encode( $res ) );
	asc_assert( true === $res['result']['isError'], $label . ': not isError: ' . wp_json_encode( $res ) );
	$payload = json_decode( $res['result']['content'][0]['text'], true );
	asc_assert( is_int( $payload['status'] ) && $payload['status'] >= 400, $label . ': status' );
	asc_assert( is_string( $payload['code'] ) && '' !== $payload['code'], $label . ': code' );
	asc_assert( is_string( $payload['message'] ) && '' !== $payload['message'], $label . ': message' );
	asc_assert_same( $payload, $res['result']['structuredContent'], $label . ': structuredContent' );
	return $payload;
}

function asc_it_tools_call( $tool, array $args = array() ) {
	return asc_it_mcp( 'tools/call', array( 'name' => $tool, 'arguments' => (object) $args ) );
}

asc_it(
	'mcp tools/call: JSON-RPC error shapes for malformed messages (QA-16)',
	function () {
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( '{"jsonrpc": "2.0", "id": 1, "method": ' );
		$parse = (array) asc_it_response( rest_do_request( $req ) )->get_data();
		asc_assert_same( -32700, $parse['error']['code'], 'parse error' );
		asc_assert( array_key_exists( 'id', $parse ) && null === $parse['id'], 'parse error id must be null' );

		$no_name = asc_it_mcp( 'tools/call', array( 'arguments' => (object) array() ) );
		asc_assert_same( -32602, $no_name['error']['code'], 'missing tool name' );
		asc_assert_same( 1, $no_name['id'], 'error echoes the request id' );

		$method = asc_it_mcp( 'sampling/createMessage' );
		asc_assert_same( -32601, $method['error']['code'], 'unknown method' );

		$not_obj = asc_it_mcp( 'tools/call', array( 'name' => 'wp_health', 'arguments' => array( 1, 2 ) ) );
		$payload = asc_it_assert_tool_error( $not_obj, 'list arguments' );
		asc_assert_same( 'asc_invalid_arguments', $payload['code'], 'list arguments code' );
	}
);

asc_it(
	'mcp tools/call: denied writes are tool errors and change nothing (QA-16)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'QA16 original' ) );
		try {
			$before = asc_it_db_fingerprint();
			asc_it_with_permissions(
				array( 'write_content' => false ),
				function () use ( $post ) {
					// Dry runs stay available without write_content.
					$dry = asc_it_tools_call( 'wp_update_content', array( 'post_id' => $post, 'changes' => array( 'title' => 'QA16 dry' ) ) );
					asc_assert( empty( $dry['result']['isError'] ), 'dry run denied: ' . wp_json_encode( $dry ) );

					$write = asc_it_tools_call( 'wp_update_content', array( 'post_id' => $post, 'changes' => array( 'title' => 'QA16 written' ), 'dry_run' => false ) );
					$p     = asc_it_assert_tool_error( $write, 'update_content without write_content' );
					asc_assert( in_array( $p['status'], array( 401, 403 ), true ), 'update_content denial status ' . $p['status'] );

					$create = asc_it_tools_call( 'wp_create_post', array( 'title' => 'QA16 create', 'content' => 'x' ) );
					asc_assert_same( 403, asc_it_assert_tool_error( $create, 'create without write_content' )['status'], 'create denial status' );
				}
			);
			asc_assert_same( $before, asc_it_db_fingerprint(), 'denied writes mutated the DB' );
			asc_assert_same( 'QA16 original', get_post_field( 'post_title', $post ), 'title changed' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp tools/call: read-only mode blocks every write tool but not reads (QA-16)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'QA16 read-only' ) );
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, 1 );
					try {
						$before = asc_it_db_fingerprint();
						$calls  = array(
							'wp_update_content' => array( 'post_id' => $post, 'changes' => array( 'title' => 'QA16 bypass' ), 'dry_run' => false ),
							'wp_update_post'    => array( 'id' => $post, 'title' => 'QA16 bypass' ),
							'wp_create_post'    => array( 'title' => 'QA16 bypass', 'content' => 'x' ),
						);
						foreach ( $calls as $tool => $args ) {
							$p = asc_it_assert_tool_error( asc_it_tools_call( $tool, $args ), $tool . ' in read-only mode' );
							asc_assert( in_array( $p['status'], array( 401, 403 ), true ), $tool . ' read-only status ' . $p['status'] );
						}
						asc_assert_same( $before, asc_it_db_fingerprint(), 'read-only mode was bypassed' );

						$read = asc_it_tools_call( 'wp_get_post', array( 'id' => $post ) );
						asc_assert( empty( $read['result']['isError'] ), 'reads blocked in read-only mode: ' . wp_json_encode( $read ) );
					} finally {
						delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION );
					}
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp tools/call: admin-only and disabled tools are refused per caller (QA-16)',
	function () {
		$editor = asc_it_user( 'editor' );
		$sub    = asc_it_user( 'subscriber' );
		$draft  = asc_it_post( array( 'post_title' => 'QA16 private draft', 'post_status' => 'draft' ) );
		try {
			asc_it_as_user(
				$editor,
				function () {
					foreach ( array( 'wp_list_plugins', 'wp_list_themes', 'wp_self_test', 'wp_export_bundle' ) as $tool ) {
						$p = asc_it_assert_tool_error( asc_it_tools_call( $tool ), $tool . ' as editor' );
						asc_assert( in_array( $p['status'], array( 401, 403 ), true ), $tool . ' editor status ' . $p['status'] );
					}
				}
			);

			$hidden = asc_it_as_user(
				$sub,
				function () use ( $draft ) {
					return asc_it_tools_call( 'wp_get_post', array( 'id' => $draft ) );
				}
			);
			$p = asc_it_assert_tool_error( $hidden, 'subscriber reading a draft' );
			asc_assert( false === strpos( wp_json_encode( $hidden ), 'QA16 private draft' ), 'draft title leaked to a subscriber' );
			asc_assert( in_array( $p['status'], array( 401, 403, 404 ), true ), 'draft status ' . $p['status'] );

			asc_it_with_permissions(
				array( 'view_diagnostics' => false ),
				function () {
					asc_it_assert_tool_error( asc_it_tools_call( 'wp_self_test' ), 'self-test with view_diagnostics off' );
				}
			);
		} finally {
			wp_delete_post( $draft, true );
			asc_it_delete_user( $editor );
			asc_it_delete_user( $sub );
		}
	}
);
