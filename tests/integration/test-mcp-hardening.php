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

/**
 * Newest audit row for an action, or null.
 *
 * @param string $action Action slug.
 * @return object|null
 */
function asc_it_mcp_last_audit( $action ) {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 1", $action ) );
}

asc_it(
	'mcp hardening: denied and isError tool calls are audited with the credential (API-31, SEC-30)',
	function () {
		$uuid = '5a1d9e40-aaaa-4bbb-8ccc-0123456789ab';
		$post = asc_it_post( array( 'post_title' => 'Audit target' ) );
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), array( 'uuid' => $uuid ) );
		try {
			asc_it_with_permissions(
				array( 'write_content' => false ),
				function () use ( $uuid ) {
					$before = asc_it_audit_count( 'mcp_tool_denied' );
					// The suite has already spent this actor's SEC-18 denial
					// budget; switch the throttle off for this one assertion.
					$res = asc_it_with_filter(
						'ai_site_connector_audit_denial_limits',
						static function () {
							return array(
								'dedupe_seconds'       => 0,
								'per_actor_per_minute' => 0,
							);
						},
						static function () {
							return asc_it_mcp_call( 'wp_create_post', array( 'title' => 'Refused', 'content' => 'x' ) );
						}
					);
					asc_assert( $res['is_error'], 'write was not refused' );
					asc_assert_same( $before + 1, asc_it_audit_count( 'mcp_tool_denied' ), 'denied call not audited' );
					$row = asc_it_mcp_last_audit( 'mcp_tool_denied' );
					asc_assert_same( 'wp_create_post', $row->tool, 'denied tool' );
					asc_assert_same( AI_Site_Connector_Audit_Log::STATUS_DENIED, $row->status, 'denied status' );
					asc_assert_same( $uuid, $row->app_password_uuid, 'denied credential' );
					asc_assert( false === strpos( (string) $row->meta, 'Refused' ), 'argument values stored in the audit row' );
				}
			);

			$before = asc_it_audit_count( 'mcp_tool_error' );
			// Earlier files make the same bad call; identical tool errors
			// within a minute are recorded once (R5API-21).
			$bad = asc_it_with_filter(
				'ai_site_connector_audit_denial_limits',
				static function () {
					return array(
						'dedupe_seconds'       => 0,
						'per_actor_per_minute' => 0,
					);
				},
				static function () {
					return asc_it_mcp_call( 'wp_get_post', array( 'id' => 'not-a-number' ) );
				}
			);
			asc_assert( $bad['is_error'], 'bad argument accepted' );
			asc_assert_same( $before + 1, asc_it_audit_count( 'mcp_tool_error' ), 'isError call not audited' );
			asc_assert_same( AI_Site_Connector_Audit_Log::STATUS_FAILURE, asc_it_mcp_last_audit( 'mcp_tool_error' )->status, 'error status' );

			$ok = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post ) );
			asc_assert( ! $ok['is_error'], 'get failed: ' . wp_json_encode( $ok['data'] ) );
			$row = asc_it_mcp_last_audit( 'mcp_tool_called' );
			asc_assert_same( 'wp_get_post', $row->tool, 'success tool' );
			asc_assert_same( AI_Site_Connector_Audit_Log::STATUS_SUCCESS, $row->status, 'success status' );
			asc_assert_same( 'post', $row->target_type, 'success target type' );
			asc_assert_same( (string) $post, (string) $row->target_id, 'success target id' );
			asc_assert_same( $uuid, $row->app_password_uuid, 'success credential' );
		} finally {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp hardening: GET and DELETE get 405 with Allow: POST; a foreign Origin gets 403 (API-28)',
	function () {
		foreach ( array( 'GET', 'DELETE' ) as $method ) {
			$res = asc_it_response( rest_do_request( new WP_REST_Request( $method, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ) ) );
			asc_assert_same( 405, $res->get_status(), $method . ' status' );
			$headers = $res->get_headers();
			asc_assert_same( 'POST', isset( $headers['Allow'] ) ? $headers['Allow'] : null, $method . ' Allow header' );
		}

		$ping = array( 'jsonrpc' => '2.0', 'id' => 'o1', 'method' => 'ping' );
		$evil = asc_it_mcp_raw( $ping, array( 'Origin' => 'https://rebind.example.net' ) );
		asc_assert_same( 403, $evil->get_status(), 'foreign origin status' );
		asc_assert_same( 'asc_mcp_origin_forbidden', $evil->get_data()['code'], 'foreign origin code' );

		$parts = wp_parse_url( home_url() );
		$own   = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		asc_assert_same( 200, asc_it_mcp_raw( $ping, array( 'Origin' => $own ) )->get_status(), 'own origin refused' );
		asc_assert_same( 200, asc_it_mcp_raw( $ping )->get_status(), 'request without Origin refused' );

		$extra = function () {
			return array( 'https://client.example.org' );
		};
		$res = asc_it_with_filter(
			'ai_site_connector_mcp_allowed_origins',
			$extra,
			function () use ( $ping ) {
				return asc_it_mcp_raw( $ping, array( 'Origin' => 'https://client.example.org' ) );
			}
		);
		asc_assert_same( 200, $res->get_status(), 'filter-allowed origin refused' );
	}
);

asc_it(
	'mcp hardening: initialize instructions name the site, read-only mode and the safe write flow (API-35)',
	function () {
		$text = static function () {
			$res = asc_it_mcp( 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
			return (string) $res['result']['instructions'];
		};
		$prev = get_option( 'blogname' );
		update_option( 'blogname', 'ASC IT Instructions Site' );
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $text ) {
					$on = $text();
					asc_assert( false !== strpos( $on, 'ASC IT Instructions Site' ), 'site name missing: ' . $on );
					asc_assert( false !== strpos( $on, 'dry_run=false' ), 'safe write flow missing' );
					asc_assert( false === strpos( $on, 'READ-ONLY' ), 'read-only reported while off' );
					asc_assert( false === strpos( $on, 'Content writes are off' ), 'writes reported off while on' );

					update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, 1 );
					try {
						asc_assert( false !== strpos( $text(), 'READ-ONLY MODE is on' ), 'read-only mode not reported' );
					} finally {
						delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION );
					}
				}
			);
			asc_it_with_permissions(
				array( 'write_content' => false ),
				function () use ( $text ) {
					asc_assert( false !== strpos( $text(), 'Content writes are off' ), 'write_content off not reported' );
				}
			);
			// R24API-02: dry runs need read_content; never promise them without it.
			asc_it_with_permissions(
				array( 'write_content' => false, 'read_content' => false ),
				function () use ( $text ) {
					$off = $text();
					asc_assert( false === strpos( $off, 'only dry-run' ), 'dry runs promised without read_content' );
					asc_assert( false !== strpos( $off, 'dry runs included' ), 'content tools not reported unavailable' );
				}
			);
		} finally {
			update_option( 'blogname', $prev );
		}
	}
);

asc_it(
	'mcp hardening: wp_create_post with an idempotency_key creates one post across retries (FEAT-23)',
	function () {
		$key     = 'asc-it-' . wp_generate_password( 12, false );
		$created = array();
		asc_it_with_permissions(
			array( 'write_content' => true ),
			function () use ( $key, &$created ) {
				$args  = array( 'title' => 'ASC IT idempotent', 'content' => 'Body.', 'idempotency_key' => $key );
				$first = asc_it_mcp_call( 'wp_create_post', $args );
				asc_assert( ! $first['is_error'], 'create failed: ' . wp_json_encode( $first['data'] ) );
				$created[] = (int) $first['data']['id'];

				$retry = asc_it_mcp_call( 'wp_create_post', $args );
				asc_assert( ! $retry['is_error'], 'retry failed: ' . wp_json_encode( $retry['data'] ) );
				$created[] = (int) $retry['data']['id'];
				asc_assert_same( $created[0], $created[1], 'retry created a second post' );

				// R5SEC-17: the stored entry holds no post content, and a caller
				// who lost edit access gets 403 instead of a stored copy.
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test inspection of stored transients.
				$stored = (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(option_value) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_' . AI_Site_Connector_Idempotency::PREFIX ) . '%' ) );
				asc_assert( '' !== $stored, 'no idempotency entry stored' );
				asc_assert( false === strpos( $stored, 'Body.' ), 'idempotency entry stores post content' );
				$deny = static function ( $caps, $cap, $user_id, $args ) use ( $created ) {
					return 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $created[0] ? array( 'do_not_allow' ) : $caps;
				};
				add_filter( 'map_meta_cap', $deny, 10, 4 );
				try {
					$lost = asc_it_mcp_call( 'wp_create_post', $args );
				} finally {
					remove_filter( 'map_meta_cap', $deny, 10 );
				}
				asc_assert( $lost['is_error'], 'replay after access loss returned the post: ' . wp_json_encode( $lost['data'] ) );
				asc_assert_same( 'asc_idempotency_replay_forbidden', $lost['data']['code'], 'replay after access loss code' );
				asc_assert_same( 403, $lost['data']['status'], 'replay after access loss status' );

				$reused = asc_it_mcp_call( 'wp_create_post', array_merge( $args, array( 'title' => 'Different' ) ) );
				asc_assert( $reused['is_error'], 'key reused with other arguments was accepted' );
				asc_assert_same( 'asc_idempotency_key_reused', $reused['data']['code'], 'reuse code' );
				asc_assert_same( 422, $reused['data']['status'], 'reuse status' );

				$bad = asc_it_mcp_call( 'wp_create_post', array_merge( $args, array( 'idempotency_key' => 'has spaces' ) ) );
				asc_assert( $bad['is_error'] && 'asc_invalid_idempotency_key' === $bad['data']['code'], 'invalid key accepted: ' . wp_json_encode( $bad['data'] ) );

				// Without a key every call creates a post, as before.
				$plain = array( 'title' => 'ASC IT idempotent', 'content' => 'Body.' );
				foreach ( array( 1, 2 ) as $i ) {
					$res = asc_it_mcp_call( 'wp_create_post', $plain );
					asc_assert( ! $res['is_error'], 'plain create ' . $i . ' failed' );
					$created[] = (int) $res['data']['id'];
				}
				asc_assert( $created[2] !== $created[3], 'calls without a key were deduplicated' );
			}
		);
		$found = get_posts( array( 'title' => 'Different', 'post_status' => 'any', 'fields' => 'ids' ) );
		foreach ( array_unique( $created ) as $id ) {
			wp_delete_post( $id, true );
		}
		asc_assert_same( array(), $found, 'reused key created a post' );
	}
);

asc_it(
	'mcp hardening: POST /media/sideload with an Idempotency-Key downloads once across retries (FEAT-23)',
	function () {
		// A 1x1 PNG.
		$png    = hex2bin( '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da636460f85f0f0002870180eb47ba920000000049454e44ae426082' );
		$url    = 'http://93.184.216.34/asc-it-idem.png';
		$seen   = array();
		$script = asc_it_http_script( array( $url => array( 200, array( 'content-type' => 'image/png' ), $png ) ), $seen );
		$key    = 'asc-it-' . wp_generate_password( 12, false );
		$send   = static function ( array $params ) use ( $key ) {
			$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/media/sideload' );
			$req->set_header( 'Idempotency-Key', $key );
			$req->set_body_params( $params );
			return asc_it_response( rest_do_request( $req ) );
		};
		$ids = array();
		try {
			asc_it_with_permissions(
				array( 'upload_media' => true ),
				function () use ( $script, $send, $url, &$seen, &$ids ) {
					asc_it_with_filter(
						'pre_http_request',
						$script,
						function () use ( $send, $url, &$seen, &$ids ) {
							$first = $send( array( 'url' => $url, 'title' => 'ASC IT idem' ) );
							asc_assert_same( 200, $first->get_status(), 'sideload failed: ' . wp_json_encode( $first->get_data() ) );
							$ids[] = (int) $first->get_data()['attachment_id'];

							$retry = $send( array( 'url' => $url, 'title' => 'ASC IT idem' ) );
							asc_assert_same( 200, $retry->get_status(), 'retry failed: ' . wp_json_encode( $retry->get_data() ) );
							$ids[]   = (int) $retry->get_data()['attachment_id'];
							$headers = $retry->get_headers();
							asc_assert_same( $ids[0], $ids[1], 'retry sideloaded a second attachment' );
							asc_assert_same( 1, count( $seen ), 'retry downloaded the file again' );
							asc_assert_same( 'true', isset( $headers['Idempotent-Replayed'] ) ? $headers['Idempotent-Replayed'] : null, 'replay not flagged' );

							$other = $send( array( 'url' => $url, 'title' => 'Another title' ) );
							asc_assert_same( 422, $other->get_status(), 'key reused with other arguments' );
							asc_assert_same( 1, count( $seen ), 'reused key downloaded' );
						},
						10,
						3
					);
				}
			);
		} finally {
			foreach ( array_unique( array_filter( $ids ) ) as $id ) {
				wp_delete_attachment( $id, true );
			}
		}
	}
);
