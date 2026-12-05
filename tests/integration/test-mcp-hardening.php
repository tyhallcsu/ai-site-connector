<?php
/**
 * MCP transport and tool hardening against real WordPress: error detail
 * (QAL-03), audit coverage (API-31, SEC-30), Streamable HTTP methods and
 * Origin (API-28), initialize instructions (API-35), scoped passwords
 * (SEC-24) and idempotent writes (FEAT-23).
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

asc_it(
	'mcp hardening: tool errors keep the field that failed (QAL-03)',
	function () {
		$res = asc_it_mcp_call( 'wp_broken_links', array( 'post_type' => 'asc_it_no_such_type' ) );
		asc_assert( $res['is_error'], 'unknown post_type was accepted: ' . wp_json_encode( $res['data'] ) );
		asc_assert_same( 'asc_invalid_param', $res['data']['code'], 'error code' );
		asc_assert_same( 400, $res['data']['status'], 'error status' );
		asc_assert( isset( $res['data']['data']['param'] ), 'error detail dropped: ' . wp_json_encode( $res['data'] ) );
		asc_assert_same( 'post_type', $res['data']['data']['param'], 'failing field' );
		asc_assert( ! isset( $res['data']['data']['status'] ), 'status repeated inside data' );
	}
);
