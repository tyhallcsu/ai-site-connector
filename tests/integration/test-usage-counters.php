<?php
/**
 * Usage counters keep increments written by concurrent requests (PERF-04).
 *
 * @package AI_Site_Connector_Tests
 */

/** Sleep past UTC midnight when it is under 3s away, so the day key cannot roll mid-test. */
if ( ! function_exists( 'asc_it_avoid_utc_midnight' ) ) {
	function asc_it_avoid_utc_midnight() {
		$left = DAY_IN_SECONDS - ( time() % DAY_IN_SECONDS );
		if ( $left < 3 ) {
			sleep( $left + 1 );
		}
	}
}

asc_it(
	'usage counters: a flush re-reads the stored counts, so another process\'s increments are not overwritten (PERF-04)',
	function () {
		global $wpdb;
		$user = asc_it_user( 'editor' );
		$uuid = 'asc-it-usage-' . wp_generate_password( 8, false );
		$key  = AI_Site_Connector_App_Password_Meta::META_KEY;
		asc_it_avoid_utc_midnight();
		$day  = gmdate( 'Y-m-d' );
		try {
			AI_Site_Connector_App_Password_Meta::add_usage( $user, $uuid, 1, 0, array( '/wp/v2/posts' => 1 ), array(), array( 'wp_list_posts' => 1 ) );

			// This request now holds the blob in the object cache...
			$blob = get_user_meta( $user, $key, true );
			asc_assert_same( 1, $blob[ $uuid ]['usage_counters'][ $day ]['requests'], 'first write' );

			// ...while another PHP process adds 10 requests straight to the database.
			$blob[ $uuid ]['usage_counters'][ $day ]['requests']                 += 10;
			$blob[ $uuid ]['usage_counters'][ $day ]['by_route']['/wp/v2/posts'] += 10;
			$blob[ $uuid ]['usage_counters'][ $day ]['by_tool']['wp_list_posts'] += 10;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $wpdb->usermeta, array( 'meta_value' => maybe_serialize( $blob ) ), array( 'user_id' => $user, 'meta_key' => $key ) );

			$stale = get_user_meta( $user, $key, true );
			asc_assert_same( 1, $stale[ $uuid ]['usage_counters'][ $day ]['requests'], 'fixture: the cached copy should be stale' );

			// This request flushes its own two requests.
			AI_Site_Connector_App_Password_Meta::add_usage( $user, $uuid, 2, 1, array( '/wp/v2/posts' => 2 ), array(), array( 'wp_list_posts' => 2 ) );

			wp_cache_delete( $user, 'user_meta' );
			$day_counts = AI_Site_Connector_App_Password_Meta::get_extras( $user, $uuid )['usage_counters'][ $day ];
			asc_assert_same( 13, $day_counts['requests'], 'the other process\'s increments were lost' );
			asc_assert_same( 1, $day_counts['errors'], 'errors' );
			asc_assert_same( 13, $day_counts['by_route']['/wp/v2/posts'], 'by_route' );
			asc_assert_same( 13, $day_counts['by_tool']['wp_list_posts'], 'by_tool' );

			// The Credentials-tab rollup reports the merged total.
			$rollup = AI_Site_Connector_Usage_Tracker::rollup_for( $user, $uuid, 1 );
			asc_assert_same( 13, $rollup['requests'], 'rollup' );
			asc_assert_same( array( 'wp_list_posts' => 13 ), $rollup['by_tool'], 'tool rollup' );
		} finally {
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
			asc_it_delete_user( $user );
		}
	}
);


asc_it(
	'usage counters: MCP dispatch attributes tools to the authenticated credential (FEAT-19)',
	function () {
		$user = asc_it_user( 'administrator' );
		$uuid = 'asc-it-mcp-usage-' . wp_generate_password( 8, false );
		try {
			asc_it_as_user(
				$user,
				function () use ( $uuid ) {
					AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => $uuid ) );
					asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_posts', 'arguments' => (object) array() ) );
					asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_posts', 'arguments' => (object) array() ) );
					asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_pages', 'arguments' => (object) array() ) );
					asc_it_mcp( 'ping' );
					AI_Site_Connector_Usage_Tracker::flush_buffer();
				}
			);
			$rollup = AI_Site_Connector_Usage_Tracker::rollup_for( $user, $uuid );
			asc_assert_same( array( 'wp_list_posts' => 2, 'wp_list_pages' => 1 ), $rollup['by_tool'], 'MCP tool counts' );
			asc_assert_same( 4, $rollup['by_route'][ '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ], 'outer MCP route remains counted' );
		} finally {
			AI_Site_Connector_Usage_Tracker::flush_buffer();
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'usage counters: a real REST dispatch records handler latency and the status class (FEAT-20)',
	function () {
		$user  = get_current_user_id();
		$uuid  = 'asc-it-latency-' . wp_generate_password( 8, false );
		asc_it_avoid_utc_midnight();
		$day   = gmdate( 'Y-m-d' );
		$cache = new ReflectionProperty( 'AI_Site_Connector_App_Password_Resolver', 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$cache->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		}
		$saved = $cache->getValue();
		try {
			// Act as if this request authenticated with the App Password $uuid.
			AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => $uuid ) );
			asc_it_rest( 'GET', '/health' );
			asc_it_rest( 'GET', '/diagnostics/audit-log', array( 'since' => 'not a date' ) );
			AI_Site_Connector_Usage_Tracker::flush_buffer();

			wp_cache_delete( $user, 'user_meta' );
			$counts = AI_Site_Connector_App_Password_Meta::get_extras( $user, $uuid )['usage_counters'][ $day ];
			asc_assert_same( 2, $counts['requests'], 'requests' );
			asc_assert_same( 2, $counts['latency']['n'], 'both calls timed' );
			asc_assert( $counts['latency']['ms'] >= 0 && $counts['latency']['max'] >= 0, 'latency recorded' );
			asc_assert( isset( $counts['latency_by_route']['/ai-site-connector/v1/health'] ), 'per-route latency' );
			asc_assert_same( array( '2xx' => 1, '4xx' => 1 ), $counts['status'], 'status classes' );

			$rollup = AI_Site_Connector_Usage_Tracker::rollup_for( $user, $uuid, 1 );
			asc_assert( is_int( $rollup['avg_ms'] ), 'rollup avg_ms' );
			asc_assert_same( 2, count( $rollup['slow_routes'] ), 'rollup slow_routes' );
		} finally {
			$cache->setValue( null, $saved );
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
		}
	}
);

asc_it(
	'usage counters: every tools/call in a JSON-RPC batch is credited to its tool (R20API-01)',
	function () {
		$user = asc_it_user( 'administrator' );
		$uuid = 'asc-it-mcp-batch-' . wp_generate_password( 8, false );
		try {
			asc_it_as_user(
				$user,
				function () use ( $uuid ) {
					AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => $uuid ) );
					$call  = function ( $id, $name ) {
						return array(
							'jsonrpc' => '2.0',
							'id'      => $id,
							'method'  => 'tools/call',
							'params'  => array(
								'name'      => $name,
								'arguments' => (object) array(),
							),
						);
					};
					$batch = array(
						$call( 1, 'wp_list_posts' ),
						$call( 2, 'wp_list_posts' ),
						$call( 3, 'wp_list_pages' ),
						$call( 4, 'asc_it_no_such_tool' ),
						array(
							'jsonrpc' => '2.0',
							'id'      => 5,
							'method'  => 'ping',
						),
					);
					$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
					$req->set_header( 'content-type', 'application/json' );
					$req->set_body( (string) wp_json_encode( $batch ) );
					$data = (array) asc_it_response( rest_do_request( $req ) )->get_data();
					asc_assert_same( 5, count( $data ), 'one reply per batch request: ' . wp_json_encode( $data ) );
					AI_Site_Connector_Usage_Tracker::flush_buffer();
				}
			);
			$rollup = AI_Site_Connector_Usage_Tracker::rollup_for( $user, $uuid );
			asc_assert_same( array( 'wp_list_posts' => 2, 'wp_list_pages' => 1 ), $rollup['by_tool'], 'batched tool calls' );
			asc_assert_same( 1, $rollup['by_route'][ '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ], 'the batch is one MCP request' );
		} finally {
			AI_Site_Connector_Usage_Tracker::flush_buffer();
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'usage counters: a flush never undoes a limit written after its read (R57SEC-02)',
	function () {
		global $wpdb;
		$user = asc_it_user( 'editor' );
		$uuid = 'asc-it-race-' . wp_generate_password( 8, false );
		$key   = AI_Site_Connector_App_Password_Meta::META_KEY;
		$raced = false;
		try {
			AI_Site_Connector_App_Password_Meta::set_expires_at( $user, $uuid, time() + DAY_IN_SECONDS );
			$blob                        = get_user_meta( $user, $key, true );
			$blob[ $uuid ]['expires_at'] = time() + HOUR_IN_SECONDS;
			$blob['asc-it-minted']       = array( 'expires_at' => time() + HOUR_IN_SECONDS );
			// Another process stores its change between this flush's read and its write.
			asc_it_with_filter(
				'update_user_metadata',
				static function ( $check, $object_id, $meta_key ) use ( $wpdb, $user, $key, $blob, &$raced ) {
					if ( ! $raced && (int) $object_id === $user && $meta_key === $key ) {
						$raced = true;
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->update( $wpdb->usermeta, array( 'meta_value' => maybe_serialize( $blob ) ), array( 'user_id' => $user, 'meta_key' => $key ) );
					}
					return $check;
				},
				static function () use ( $user, $uuid ) {
					AI_Site_Connector_App_Password_Meta::add_usage( $user, $uuid, 1, 0, array( '/wp/v2/posts' => 1 ) );
				},
				10,
				3
			);
			asc_assert( $raced, 'fixture: the concurrent write ran' );
			wp_cache_delete( $user, 'user_meta' );
			asc_assert_same( $blob, get_user_meta( $user, $key, true ), 'the flush overwrote the new limits' );

			AI_Site_Connector_App_Password_Meta::add_usage( $user, $uuid, 1, 0 );
			$extras = AI_Site_Connector_App_Password_Meta::get_extras( $user, $uuid );
			asc_assert_same( $blob[ $uuid ]['expires_at'], $extras['expires_at'], 'expiry after a normal flush' );
			asc_assert_same( 1, count( $extras['usage_counters'] ), 'a normal flush is stored' );
		} finally {
			delete_user_meta( $user, $key );
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'usage counters: a limit change waits for the per-user lock and saves nothing when it stays busy (R57SEC-02)',
	function () {
		global $wpdb;
		$user  = asc_it_user( 'editor' );
		$uuid  = 'asc-it-lock-' . wp_generate_password( 8, false );
		$name  = 'asc_usage_' . md5( DB_NAME . '|' . $wpdb->usermeta . '|' . $user );
		$scope = array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ); // A second connection, as another process has.
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			asc_assert_same( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ), 'fixture: lock taken' );
			asc_assert_same( false, AI_Site_Connector_App_Password_Meta::set_scopes( $user, $uuid, $scope ), 'saved while the lock was busy' );
			asc_assert_same( array(), AI_Site_Connector_App_Password_Meta::get_extras( $user, $uuid ), 'nothing stored' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			asc_assert_same( true, AI_Site_Connector_App_Password_Meta::set_scopes( $user, $uuid, $scope ), 'saved once the lock is free' );
			asc_assert_same( 1, count( AI_Site_Connector_App_Password_Meta::get_scopes( $user, $uuid ) ), 'scope stored' );
		} finally {
			$other->close();
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
			asc_it_delete_user( $user );
		}
	}
);
