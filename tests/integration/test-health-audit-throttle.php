<?php
/**
 * Authenticated /health polls write at most one audit row per actor per
 * hour; anonymous polls write none (R5API-22).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'health audit: repeated authenticated polls record one row per actor per window; anonymous polls none (R5API-22)',
	function () {
		global $wpdb;
		$table = AI_Site_Connector_Audit_Log::table_name();
		// Only rows written by this check count: a reused user id or an earlier
		// check's health row must not leak in.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$marker = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$table}" );
		$count  = static function ( $user_id ) use ( $wpdb, $table, $marker ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s AND actor_user_id = %d AND id > %d", 'health_accessed_authenticated', $user_id, $marker ) );
		};
		// The throttle is a fixed window (floor(time() / interval)). Polls that
		// straddle an hour edge are two windows and rightly write two rows, so
		// start well inside one; two-hour edges are a subset of hour edges.
		asc_it_wait_for_window_room( HOUR_IN_SECONDS );
		$subscriber = asc_it_user( 'subscriber' );
		$key        = AI_Site_Connector_REST_Read::HEALTH_AUDIT_KEY . $subscriber . '|';
		$counters   = array(
			AI_Site_Connector_Rate_Limiter::counter_option( $key, HOUR_IN_SECONDS ),
			AI_Site_Connector_Rate_Limiter::counter_option( $key, 2 * HOUR_IN_SECONDS ),
		);
		$two_hours  = static function () {
			return 2 * HOUR_IN_SECONDS;
		};
		try {
			foreach ( $counters as $counter ) {
				asc_assert( 0 === strpos( $counter, 'asc_rl_' ), 'throttle counter outside the prefix uninstall.php sweeps' );
				delete_option( $counter );
			}
			AI_Site_Connector_App_Password_Resolver::reset_cache();

			$anon_before = $count( 0 );
			$prev        = get_current_user_id();
			wp_set_current_user( 0 );
			try {
				for ( $i = 0; $i < 3; $i++ ) {
					asc_assert_same( 200, asc_it_rest( 'GET', '/health' )->get_status(), 'anonymous health status' );
				}
			} finally {
				wp_set_current_user( $prev );
			}
			asc_assert_same( $anon_before, $count( 0 ), 'anonymous health poll wrote an audit row' );

			asc_it_as_user(
				$subscriber,
				function () {
					for ( $i = 0; $i < 5; $i++ ) {
						$res = asc_it_rest( 'GET', '/health' );
						asc_assert_same( 200, $res->get_status(), 'authenticated health status' );
						$data = $res->get_data();
						asc_assert( ! empty( $data['authenticated'] ), 'health did not see the authenticated user' );
					}
				}
			);
			asc_assert_same( 1, $count( $subscriber ), 'authenticated health polls inside one hour' );

			// A different window is a fresh counter: one more row, then throttled again.
			asc_it_with_filter(
				'ai_site_connector_health_audit_interval',
				$two_hours,
				function () use ( $subscriber ) {
					asc_it_as_user(
						$subscriber,
						function () {
							asc_it_rest( 'GET', '/health' );
							asc_it_rest( 'GET', '/health' );
						}
					);
				}
			);
			asc_assert_same( 2, $count( $subscriber ), 'a new window did not audit exactly one poll' );

			// Interval 0 audits every poll.
			asc_it_with_filter(
				'ai_site_connector_health_audit_interval',
				'__return_zero',
				function () use ( $subscriber ) {
					asc_it_as_user(
						$subscriber,
						function () {
							asc_it_rest( 'GET', '/health' );
							asc_it_rest( 'GET', '/health' );
						}
					);
				}
			);
			asc_assert_same( 4, $count( $subscriber ), 'interval 0 did not audit every poll' );
		} finally {
			foreach ( $counters as $counter ) {
				delete_option( $counter );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $table, array( 'action' => 'health_accessed_authenticated', 'actor_user_id' => $subscriber ) );
			asc_it_delete_user( $subscriber );
		}
	}
);
