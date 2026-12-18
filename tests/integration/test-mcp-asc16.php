<?php
/**
 * MCP lane asc16 against real WordPress: an unknown tools/call argument is
 * refused and nothing is written (R16API-01), an integer enum accepts the
 * digit string its type check accepts (R16API-02), and resources/list
 * clients get notifications/resources/list_changed after an access change
 * (R16API-04).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp asc16: wp_update_post refuses an unknown argument and writes nothing (R16API-01)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'ASC16 original', 'post_excerpt' => 'Old excerpt' ) );
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'title' => 'ASC16 changed', 'excerpt' => 'New excerpt' ) );
					asc_assert( $res['is_error'], 'unknown argument accepted: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 'asc_invalid_arguments', $res['data']['code'], 'error code' );
					asc_assert( false !== strpos( (string) wp_json_encode( $res['data'] ), 'excerpt is not a known argument' ), 'error names the argument' );
					asc_assert_same( 'ASC16 original', get_post_field( 'post_title', $post ), 'title written despite the refusal' );
					asc_assert_same( 'Old excerpt', get_post_field( 'post_excerpt', $post ), 'excerpt changed' );

					$res = asc_it_mcp_call( 'wp_update_content', array( 'post_id' => $post, 'changes' => array( 'title' => 'X' ), 'expected_modified' => '2001-01-01 00:00:00' ) );
					asc_assert( $res['is_error'], 'mistyped guard key accepted' );
					asc_assert_same( 'asc_invalid_arguments', $res['data']['code'], 'guard typo code' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc16: wp_create_redirect accepts status_code "302" like the REST route (R16API-02)',
	function () {
		$ok = asc_it_mcp_call( 'wp_create_redirect', array( 'source' => '/asc16-old', 'target' => '/asc16-new', 'status_code' => '302' ) );
		asc_assert( ! ( $ok['is_error'] && 'asc_invalid_arguments' === $ok['data']['code'] ), 'digit string refused: ' . wp_json_encode( $ok['data'] ) );
		$bad = asc_it_mcp_call( 'wp_create_redirect', array( 'source' => '/asc16-old', 'target' => '/asc16-new', 'status_code' => '303' ) );
		asc_assert( $bad['is_error'], '303 accepted' );
		asc_assert_same( 'asc_invalid_arguments', $bad['data']['code'], '303 code' );
	}
);

asc_it(
	'mcp asc16: resources.listChanged and a notification after export_manifest changes (R16API-04)',
	function () {
		$init = asc_it_mcp( 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
		asc_assert_same( true, $init['result']['capabilities']['resources']['listChanged'], 'resources.listChanged' );

		$suffix = md5( get_current_user_id() . '|' . (string) AI_Site_Connector_App_Password_Resolver::current_uuid() );
		$keys   = array( AI_Site_Connector_MCP_List_Changed::TRANSIENT_PREFIX . $suffix, AI_Site_Connector_MCP_List_Changed::RESOURCES_TRANSIENT_PREFIX . $suffix );
		array_map( 'delete_transient', $keys );
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );
		try {
			asc_it_mcp( 'resources/list' );
			AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
			asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'nothing changed' );
			$on = ! AI_Site_Connector_Permissions::can( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
			asc_it_with_permissions(
				array( 'export_manifest' => $on ),
				function () use ( $req ) {
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( array( 'notifications/resources/list_changed' ), array_column( AI_Site_Connector_MCP_List_Changed::pending(), 'method' ), 'resource notification queued (tools never listed)' );
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'notified once' );
				}
			);
		} finally {
			array_map( 'delete_transient', $keys );
		}
	}
);
