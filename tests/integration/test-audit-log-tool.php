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
				'meta'          => wp_json_encode( array( 'route' => '/asc-it', 'k' => 'v' ) ),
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
			asc_assert_same( array( 'route' => '/asc-it', 'redacted' => array( 'k' ) ), $row['meta'], 'meta decoded, unlisted keys redacted' );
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
		foreach ( array( 'since', 'until' ) as $key ) {
			$rolled = asc_it_rest( 'GET', $route, array( $key => '2026-02-31' ) );
			asc_assert_same( 400, $rolled->get_status(), 'impossible ' . $key . ' date (R62QA-05)' );
			$data = $rolled->get_data();
			asc_assert_same( 'asc_audit_bad_time', $data['code'], 'impossible ' . $key . ' date error code' );
		}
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
	'audit log tool: actor=0 returns only rows without a signed-in user, over REST and MCP (R58API-03)',
	function () {
		global $wpdb;
		list( $tool ) = asc_it_audit_tool_rows();
		$wpdb->insert(
			AI_Site_Connector_Audit_Log::table_name(),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'action'        => 'asc_it_system',
				'tool'          => $tool,
				'status'        => 'info',
				'actor_user_id' => 0,
				'message'       => 'Synthetic system row.',
			)
		);
		$system = (int) $wpdb->insert_id;
		try {
			$res = asc_it_rest( 'GET', '/diagnostics/audit-log', array( 'tool' => $tool, 'actor' => '0' ) );
			asc_assert_same( 200, $res->get_status(), 'status' );
			$data = $res->get_data();
			asc_assert_same( 1, $data['total'], 'REST total' );
			asc_assert_same( array( $system ), array_column( $data['rows'], 'id' ), 'REST rows' );
			asc_assert_same( 0, $data['filters']['actor_user_id'], 'filter echoed' );

			$call = asc_it_mcp_call( 'wp_audit_log', array( 'tool' => $tool, 'actor' => '0' ) );
			asc_assert_same( false, $call['is_error'], 'isError' );
			asc_assert_same( array( $system ), array_column( $call['data']['rows'], 'id' ), 'MCP rows' );
		} finally {
			asc_it_audit_tool_cleanup( $tool );
		}
	}
);

asc_it(
	'audit log tool: a tool or action that sanitises to nothing is a 400, not an unfiltered list (R58API-03)',
	function () {
		foreach ( array( 'tool', 'action' ) as $param ) {
			$res = asc_it_rest( 'GET', '/diagnostics/audit-log', array( $param => '!!!' ) );
			asc_assert_same( 400, $res->get_status(), $param . ' status' );
			$data = $res->get_data();
			asc_assert_same( 'asc_invalid_param', $data['code'], $param . ' code' );
			asc_assert_same( $param, $data['data']['param'], $param . ' named in the error' );
		}
		$status = AI_Site_Connector_Audit_Log::tool_query( array( 'status' => '!!!' ) );
		asc_assert( is_wp_error( $status ), 'status (no enum check on WP-CLI) is refused by the service' );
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

asc_it(
	'audit log tool: REST and MCP drop exception detail, file:line, credential uuids and ip hashes from meta; the admin row keeps them (R5SEC-02)',
	function () {
		global $wpdb;
		$tool  = 'asc_it_audit_meta_' . wp_rand( 1000, 999999 );
		$table = AI_Site_Connector_Audit_Log::table_name();
		$wpdb->insert(
			$table,
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 30 ),
				'action'        => 'mcp_tool_failed',
				'tool'          => $tool,
				'status'        => 'failure',
				'actor_user_id' => get_current_user_id(),
				'ip'            => '203.0.113.7',
				'ip_hash'       => 'TEST_FAKE_HASH',
				'user_agent'    => 'TEST_FAKE_AGENT',
				'message'       => 'MCP tool failed (error id abc123).',
				'meta'          => wp_json_encode(
					array(
						'error_id'          => 'abc123',
						'class'             => 'RuntimeException',
						'detail'            => 'TEST_FAKE_DETAIL open /var/www/html/wp-content/secret.php failed',
						'where'             => 'class-fake.php:42',
						'app_password_uuid' => '00000000-0000-4000-8000-00000000fake',
						'credential'        => 'pw:00000000-0000-4000-8000-00000000fake',
						'ip_hash'           => 'TEST_FAKE_HASH',
						'nested'            => array( 'detail' => 'TEST_FAKE_DETAIL' ),
					)
				),
			)
		);
		$id = (int) $wpdb->insert_id;
		$raw_ok = $wpdb->insert(
			$table,
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 20 ),
				'action'        => 'asc_it_raw_meta',
				'tool'          => $tool,
				'status'        => 'info',
				'actor_user_id' => get_current_user_id(),
				'message'       => 'Raw meta row.',
				'meta'          => 'TEST_FAKE_DETAIL not json /var/www/html',
			)
		);
		asc_assert( false !== $raw_ok, 'raw meta row inserted' );
		try {
			$res = asc_it_rest( 'GET', '/diagnostics/audit-log', array( 'tool' => $tool ) );
			asc_assert_same( 200, $res->get_status(), 'status' );
			$rows = array_column( $res->get_data()['rows'], null, 'action' );
			asc_assert_same(
				array(
					'error_id' => 'abc123',
					'redacted' => array( 'class', 'detail', 'where', 'app_password_uuid', 'credential', 'ip_hash', 'nested' ),
				),
				$rows['mcp_tool_failed']['meta'],
				'REST meta allow-list'
			);
			asc_assert_same( array( 'redacted' => array( '*' ) ), $rows['asc_it_raw_meta']['meta'], 'raw string meta withheld' );
			$json = wp_json_encode( $res->get_data() );
			foreach ( array( 'TEST_FAKE_DETAIL', '/var/www', 'class-fake.php', '00000000-0000-4000-8000-00000000fake', 'TEST_FAKE_HASH' ) as $needle ) {
				asc_assert( false === strpos( $json, $needle ), "REST audit log leaked {$needle}" );
			}

			$call = asc_it_mcp_call( 'wp_audit_log', array( 'tool' => $tool ) );
			asc_assert_same( false, $call['is_error'], 'isError' );
			$mcp_json = wp_json_encode( $call['data'] );
			foreach ( array( 'TEST_FAKE_DETAIL', '/var/www', 'class-fake.php', '00000000-0000-4000-8000-00000000fake', 'TEST_FAKE_HASH' ) as $needle ) {
				asc_assert( false === strpos( $mcp_json, $needle ), "MCP audit log leaked {$needle}" );
			}

			$admin = AI_Site_Connector_Audit_Log::get_row( $id );
			asc_assert( false !== strpos( (string) $admin->meta, 'TEST_FAKE_DETAIL' ), 'admin row keeps the exception detail' );
		} finally {
			asc_it_audit_tool_cleanup( $tool );
		}
	}
);

/**
 * GET /diagnostics/audit-log as $user_id signed in with a plugin-minted
 * Application Password (an AI credential).
 *
 * @param int    $user_id User to act as.
 * @param string $uuid    Application Password UUID.
 * @param array  $params  Query parameters.
 * @return WP_REST_Response
 */
function asc_it_audit_log_as_ai( $user_id, $uuid, array $params ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	AI_Site_Connector_App_Password_Resolver::capture_uuid(
		get_userdata( $user_id ),
		array(
			'uuid'   => $uuid,
			'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
		)
	);
	try {
		return asc_it_as_user(
			$user_id,
			static function () use ( $params ) {
				return asc_it_rest( 'GET', '/diagnostics/audit-log', $params );
			}
		);
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

asc_it(
	'audit log tool: an AI credential cannot look up a login or email, gets no resolved id back and sees only its own login (R31SEC-01)',
	function () {
		global $wpdb;
		$admin  = asc_it_user( 'administrator' );
		$suffix = strtolower( wp_generate_password( 6, false, false ) );
		$login  = 'ascitauditlogin' . $suffix;
		$email  = 'audit-actor-asc-it-' . $suffix . '@example.test';
		$other  = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 24 ),
				'user_email'   => $email,
				'display_name' => 'ASC IT Audit Actor',
				'role'         => 'author',
			)
		);
		asc_assert( is_int( $other ), 'could not create the other actor' );
		$tool = 'asc_it_audit_ai_' . wp_rand( 1000, 999999 );
		foreach ( array( $other, $admin ) as $i => $actor ) {
			$wpdb->insert(
				AI_Site_Connector_Audit_Log::table_name(),
				array(
					'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 60 + $i ),
					'action'        => 'asc_it_ai_actor',
					'tool'          => $tool,
					'status'        => 'success',
					'actor_user_id' => $actor,
					'message'       => 'Synthetic actor row.',
				)
			);
		}
		try {
			$minted = WP_Application_Passwords::create_new_application_password(
				$admin,
				array(
					'name'   => 'asc-it-audit-actor',
					'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
				)
			);
			asc_assert( is_array( $minted ) && isset( $minted[1]['uuid'] ), 'could not mint an Application Password' );
			$uuid = $minted[1]['uuid'];

			// Baseline: the cookie session (not an AI client) still resolves a login.
			$cookie = asc_it_as_user(
				$admin,
				static function () use ( $tool, $login ) {
					return AI_Site_Connector_Audit_Log::tool_query( array( 'tool' => $tool, 'actor' => $login ) );
				}
			);
			asc_assert_same( 1, $cookie['total'], 'cookie session filters by login' );

			// 1. Known and unknown login/email look the same: no existence or id oracle.
			$codes = array();
			foreach ( array( $login, $email, 'asc-it-no-such-user-' . $suffix, 'nobody-' . $suffix . '@example.test' ) as $probe ) {
				$res = asc_it_audit_log_as_ai( $admin, $uuid, array( 'tool' => $tool, 'actor' => $probe ) );
				asc_assert_same( 400, $res->get_status(), 'AI actor probe ' . $probe . ': ' . wp_json_encode( $res->get_data() ) );
				$codes[] = $res->get_data()['code'];
			}
			asc_assert_same( array_fill( 0, 4, 'asc_audit_unknown_actor' ), $codes, 'same error for known and unknown users' );

			// 2. A numeric id and the caller's own login/email still work; a login is not echoed as an id.
			$by_id = asc_it_audit_log_as_ai( $admin, $uuid, array( 'tool' => $tool, 'actor' => (string) $other ) );
			asc_assert_same( 200, $by_id->get_status(), 'AI filter by id' );
			asc_assert_same( 1, $by_id->get_data()['total'], 'AI filter by id total' );
			$me = get_userdata( $admin );
			foreach ( array( $me->user_login, strtoupper( $me->user_email ) ) as $own ) {
				$res = asc_it_audit_log_as_ai( $admin, $uuid, array( 'tool' => $tool, 'actor' => $own ) );
				asc_assert_same( 200, $res->get_status(), 'AI filter by own ' . $own );
				asc_assert_same( 1, $res->get_data()['total'], 'AI own filter total' );
				asc_assert( ! array_key_exists( 'actor_user_id', $res->get_data()['filters'] ), 'resolved id echoed in filters' );
			}

			// 3. Rows: display names for everyone, login only on the caller's own rows.
			$all  = asc_it_audit_log_as_ai( $admin, $uuid, array( 'tool' => $tool ) );
			$rows = array_column( $all->get_data()['rows'], null, 'actor_user_id' );
			asc_assert_same( '', $rows[ $other ]['actor_login'], 'other actor login hidden' );
			asc_assert_same( 'ASC IT Audit Actor', $rows[ $other ]['actor_name'], 'other actor display name' );
			asc_assert_same( $me->user_login, $rows[ $admin ]['actor_login'], 'own login kept' );
			$json = wp_json_encode( $all->get_data() );
			asc_assert( false === strpos( $json, $login ) && false === strpos( $json, $email ), 'other actor login or email leaked' );
		} finally {
			asc_it_audit_tool_cleanup( $tool );
			asc_it_delete_user( $other );
			asc_it_delete_user( $admin );
		}
	}
);
