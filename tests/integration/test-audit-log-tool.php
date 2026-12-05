<?php
/**
 * wp_audit_log read tool (FEAT-21): REST /diagnostics/audit-log, MCP
 * wp_audit_log and the shared Audit_Log::tool_query() service. Filters,
 * paging, the no-IP row shape, admin-only access, bad input.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Insert three synthetic rows for a unique tool slug; returns array( tool, ids ).
 */
function asc_it_audit_tool_rows() {
	global $wpdb;
	$tool  = 'asc_it_audit_' . wp_rand( 1000, 999999 );
	$table = AI_Site_Connector_Audit_Log::table_name();
	$ids   = array();
	$rows  = array(
		array( 'asc_it_old', 'success', gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ), 'Old synthetic row.' ),
		array( 'asc_it_new', 'denied', gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), 'Fresh synthetic row with needle-xyz.' ),
		array( 'asc_it_new', 'success', gmdate( 'Y-m-d H:i:s', time() - 60 ), 'Newest synthetic row.' ),
	);
	foreach ( $rows as $r ) {
		$wpdb->insert(
			$table,
			array(
				'created_at'    => $r[2],
				'action'        => $r[0],
				'tool'          => $tool,
				'status'        => $r[1],
				'actor_user_id' => get_current_user_id(),
				'ip'            => '203.0.113.7',
				'ip_hash'       => 'TEST_FAKE_HASH',
				'user_agent'    => 'TEST_FAKE_AGENT',
				'message'       => $r[3],
				'meta'          => wp_json_encode( array( 'k' => 'v' ) ),
			)
		);
		$ids[] = (int) $wpdb->insert_id;
	}
	return array( $tool, $ids );
}

function asc_it_audit_tool_cleanup( $tool ) {
	global $wpdb;
	$wpdb->delete( AI_Site_Connector_Audit_Log::table_name(), array( 'tool' => $tool ) );
}

asc_it(
	'audit log tool: REST filters by tool, action, status, since and search, newest first, without IPs (FEAT-21)',
	function () {
		list( $tool, $ids ) = asc_it_audit_tool_rows();
		try {
			$all = asc_it_rest( 'GET', '/diagnostics/audit-log', array( 'tool' => $tool ) );
			asc_assert_same( 200, $all->get_status(), 'status' );
			$data = $all->get_data();
			asc_assert_same( 3, $data['total'], 'total' );
			asc_assert_same( array_reverse( $ids ), array_column( $data['rows'], 'id' ), 'newest first' );
			asc_assert_same( null, $data['next_offset'], 'single page' );
			$row = $data['rows'][0];
			foreach ( array( 'ip', 'ip_hash', 'user_agent' ) as $hidden ) {
				asc_assert( ! array_key_exists( $hidden, $row ), "row exposes {$hidden}" );
			}
			asc_assert( false === strpos( wp_json_encode( $data ), '203.0.113.7' ), 'raw IP leaked' );
			asc_assert_same( array( 'k' => 'v' ), $row['meta'], 'meta decoded' );
			asc_assert_same( wp_get_current_user()->user_login, $row['actor_login'], 'actor login' );

			$since = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'since' => '24h' ) );
			asc_assert_same( array( $ids[2], $ids[1] ), array_column( $since['rows'], 'id' ), 'since=24h' );
			$iso = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'since' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 2 * DAY_IN_SECONDS ) ) );
			asc_assert_same( 2, $iso['total'], 'since ISO 8601' );
			$until = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'until' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) ) );
			asc_assert_same( array( $ids[0] ), array_column( $until['rows'], 'id' ), 'until date' );
			$denied = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'status' => 'denied' ) );
			asc_assert_same( array( $ids[1] ), array_column( $denied['rows'], 'id' ), 'status' );
			$action = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'action' => 'asc_it_old' ) );
			asc_assert_same( array( $ids[0] ), array_column( $action['rows'], 'id' ), 'action' );
			$search = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'search' => 'needle-xyz' ) );
			asc_assert_same( array( $ids[1] ), array_column( $search['rows'], 'id' ), 'search' );
			$actor = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'actor' => wp_get_current_user()->user_login ) );
			asc_assert_same( 3, $actor['total'], 'actor by login' );

			$page = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'limit' => 2 ) );
			asc_assert_same( 2, $page['count'], 'page size' );
			asc_assert_same( 2, $page['next_offset'], 'next_offset' );
			$rest = AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'limit' => 2, 'offset' => 2 ) );
			asc_assert_same( array( $ids[0] ), array_column( $rest['rows'], 'id' ), 'second page' );
		} finally {
			asc_it_audit_tool_cleanup( $tool );
		}
	}
);

asc_it(
	'audit log tool: bad since and unknown actor are 400s; editors are refused (FEAT-21)',
	function () {
		$route = '/diagnostics/audit-log';
		$bad   = asc_it_rest( 'GET', $route, array( 'since' => 'last tuesday' ) );
		asc_assert_same( 400, $bad->get_status(), 'bad since' );
		$who = asc_it_rest( 'GET', $route, array( 'actor' => 'asc-it-no-such-user' ) );
		asc_assert_same( 400, $who->get_status(), 'unknown actor' );
		$big = asc_it_rest( 'GET', $route, array( 'limit' => AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT + 1 ) );
		asc_assert_same( 400, $big->get_status(), 'limit over max' );

		$editor = asc_it_user( 'editor' );
		try {
			$res = asc_it_as_user(
				$editor,
				function () use ( $route ) {
					return asc_it_rest( 'GET', $route );
				}
			);
			asc_assert( in_array( $res->get_status(), array( 401, 403 ), true ), 'editor read the audit log: ' . $res->get_status() );
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'audit log tool: MCP wp_audit_log is read-only and returns the same rows (FEAT-21)',
	function () {
		list( $tool, $ids ) = asc_it_audit_tool_rows();
		try {
			$list = asc_it_mcp( 'tools/list' );
			$def  = null;
			foreach ( $list['result']['tools'] as $t ) {
				if ( 'wp_audit_log' === $t['name'] ) {
					$def = $t;
				}
			}
			asc_assert( null !== $def, 'wp_audit_log missing from tools/list' );
			asc_assert_same( true, $def['annotations']['readOnlyHint'], 'readOnlyHint' );
			$call = asc_it_mcp_call( 'wp_audit_log', array( 'tool' => $tool, 'since' => '24h' ) );
			asc_assert_same( false, $call['is_error'], 'isError' );
			asc_assert_same( array( $ids[2], $ids[1] ), array_column( $call['data']['rows'], 'id' ), 'MCP rows' );
		} finally {
			asc_it_audit_tool_cleanup( $tool );
		}
	}
);
