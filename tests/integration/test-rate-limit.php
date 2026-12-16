<?php
/**
 * Per-credential rate limits on the plugin REST/MCP surface (SEC-19) and
 * bounded denial audit rows (SEC-18).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Run $fn with rate limiting forced on (WP-CLI turns it off by default)
 * and the given limits.
 */
function asc_it_with_rate_limits( array $limits, $fn ) {
	$on  = '__return_true';
	$set = static function ( $defaults ) use ( $limits ) {
		return array_merge( $defaults, $limits );
	};
	asc_it_rl_avoid_window_edge();
	add_filter( 'ai_site_connector_rate_limit_enabled', $on );
	add_filter( 'ai_site_connector_rate_limits', $set );
	try {
		return $fn();
	} finally {
		remove_filter( 'ai_site_connector_rate_limit_enabled', $on );
		remove_filter( 'ai_site_connector_rate_limits', $set );
		AI_Site_Connector_Rate_Limiter::reset_request_state();
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

/**
 * Fixed one-minute windows: start a counting test well inside a window so
 * a rollover mid-test cannot reset the counters.
 */
function asc_it_rl_avoid_window_edge() {
	$left = AI_Site_Connector_Rate_Limiter::WINDOW - ( time() % AI_Site_Connector_Rate_Limiter::WINDOW );
	if ( $left < 8 ) {
		sleep( $left + 1 );
	}
}

/**
 * One plugin REST call as a fresh top-level request authenticated with the
 * (fake) Application Password $uuid.
 *
 * @return WP_REST_Response
 */
function asc_it_rl_call( $uuid, $route = '/site-info' ) {
	AI_Site_Connector_Rate_Limiter::reset_request_state();
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), array( 'uuid' => $uuid ) );
	$req = new WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . $route );
	$res = asc_it_response( rest_do_request( $req ) );
	return apply_filters( 'rest_post_dispatch', $res, rest_get_server(), $req );
}

asc_it(
	'rate limit: a credential over its per-minute budget gets 429 with Retry-After (SEC-19)',
	function () {
		asc_assert( ! AI_Site_Connector_Rate_Limiter::enabled(), 'rate limits should be off for WP-CLI by default' );
		asc_it_with_rate_limits(
			array(
				'requests_per_minute'  => 3,
				'expensive_per_minute' => 0,
			),
			function () {
				$uuid  = wp_generate_uuid4();
				$other = wp_generate_uuid4();
				for ( $i = 1; $i <= 3; $i++ ) {
					asc_assert_same( 200, asc_it_rl_call( $uuid )->get_status(), "request {$i} within budget" );
				}
				$over = asc_it_rl_call( $uuid );
				asc_assert_same( 429, $over->get_status(), 'request over budget' );
				asc_assert_same( AI_Site_Connector_Rate_Limiter::ERROR_CODE, $over->get_data()['code'], 'error code' );
				$headers = $over->get_headers();
				asc_assert( isset( $headers['Retry-After'] ) && (int) $headers['Retry-After'] >= 1, 'Retry-After header missing' );

				asc_assert_same( 200, asc_it_rl_call( $other )->get_status(), 'another credential shares the budget' );
				asc_assert_same( 200, asc_it_rl_call( $uuid, '/health' )->get_status(), '/health was limited' );
			}
		);
	}
);

asc_it(
	'rate limit: expensive routes have their own small budget, MCP inner calls count once per request (SEC-19)',
	function () {
		$ns = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		asc_it_with_rate_limits(
			array(
				'requests_per_minute'  => 1000,
				'expensive_per_minute' => 2,
				'expensive_routes'     => array( $ns . '/site-info' ),
			),
			function () {
				$uuid = wp_generate_uuid4();
				asc_assert_same( 200, asc_it_rl_call( $uuid )->get_status(), 'first expensive call' );
				asc_assert_same( 200, asc_it_rl_call( $uuid )->get_status(), 'second expensive call' );
				$over = asc_it_rl_call( $uuid );
				asc_assert_same( 429, $over->get_status(), 'third expensive call' );
				asc_assert_same( 'expensive', $over->get_data()['data']['bucket'], 'bucket' );
				asc_assert_same( 200, asc_it_rl_call( $uuid, '/me/capabilities' )->get_status(), 'cheap route refused' );
			}
		);

		// An MCP tools/call dispatches an inner REST request: only the
		// outer request uses the request budget.
		asc_it_with_rate_limits(
			array(
				'requests_per_minute'  => 1,
				'expensive_per_minute' => 0,
			),
			function () {
				AI_Site_Connector_Rate_Limiter::reset_request_state();
				AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), array( 'uuid' => wp_generate_uuid4() ) );
				$call = asc_it_mcp_call( 'wp_site_info' );
				asc_assert( ! $call['is_error'], 'MCP call counted twice: ' . wp_json_encode( $call['data'] ) );
			}
		);
	}
);

asc_it(
	'audit log: repeated denials are deduplicated and capped per actor (SEC-18)',
	function () {
		global $wpdb;
		$table  = AI_Site_Connector_Audit_Log::table_name();
		$action = 'asc_it_denial_' . strtolower( wp_generate_password( 6, false ) );
		$count  = static function () use ( $wpdb, $table, $action ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s", $action ) );
		};
		$deny   = static function ( $summary ) use ( $action ) {
			AI_Site_Connector_Audit_Log::record(
				$action,
				array(
					'tool'    => 'rest',
					'status'  => 'denied',
					'summary' => $summary,
				)
			);
		};
		// A fresh actor so denials earlier in this run do not count against it.
		$actor = asc_it_user( 'subscriber' );
		asc_it_rl_avoid_window_edge();
		try {
			asc_it_as_user(
				$actor,
				static function () use ( $deny, $count, $action ) {
					$deny( 'same' );
					$deny( 'same' );
					$deny( 'same' );
					asc_assert_same( 1, $count(), 'identical denials within a minute' );

					// Successful rows are never deduplicated.
					AI_Site_Connector_Audit_Log::record( $action, array( 'status' => 'success', 'summary' => 'ok' ) );
					AI_Site_Connector_Audit_Log::record( $action, array( 'status' => 'success', 'summary' => 'ok' ) );
					asc_assert_same( 3, $count(), 'success rows deduplicated' );

					$cap = static function () {
						return array(
							'dedupe_seconds'       => 0,
							'per_actor_per_minute' => 3,
						);
					};
					asc_it_with_filter(
						'ai_site_connector_audit_denial_limits',
						$cap,
						static function () use ( $deny ) {
							for ( $i = 0; $i < 6; $i++ ) {
								$deny( 'probe ' . $i );
							}
						}
					);
					// The 'same' row already used one of the actor's three slots.
					asc_assert_same( 5, $count(), 'per-actor cap did not hold' );
				}
			);
		} finally {
			asc_it_delete_user( $actor );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $table, array( 'action' => $action ) );
		}
	}
);

asc_it(
	'rate limit: without a persistent object cache counters are atomic option rows, swept when expired (R5SEC-18)',
	function () {
		global $wpdb;
		if ( wp_using_ext_object_cache() ) {
			return; // Counters use wp_cache_incr() here.
		}
		asc_it_rl_avoid_window_edge();
		$key  = 'it-r5sec18|' . wp_generate_uuid4();
		$name = AI_Site_Connector_Rate_Limiter::counter_option( $key );
		$old  = AI_Site_Connector_Rate_Limiter::counter_option( $key, 60, time() - 3600 );
		$read = static function ( $option ) use ( $wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		};
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $old,
					'option_value' => '99',
					'autoload'     => 'no',
				)
			);
			asc_assert_same( 1, AI_Site_Connector_Rate_Limiter::hit( $key ), 'first hit of the window' );
			asc_assert_same( null, $read( $old ), 'expired counter row was not swept' );
			asc_assert_same( 3, AI_Site_Connector_Rate_Limiter::hit( $key, 60, 2 ), 'weighted hit' );
			asc_assert_same( '3', (string) $read( $name ), 'counter row value' );
			asc_assert_same( false, (bool) get_transient( 'asc_rl_' . md5( $key ) . '_' . (int) floor( time() / 60 ) ), 'counter fell back to a transient' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$autoload = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			asc_assert( in_array( $autoload, array( 'no', 'off' ), true ), 'counter row must not autoload' );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", $name, $old ) );
		}
	}
);
