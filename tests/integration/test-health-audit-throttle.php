<?php
/**
 * Authenticated /health polls write at most one audit row per actor per
 * hour; anonymous polls write none (R5API-22).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'health audit: repeated authenticated polls record one row per actor per hour; anonymous polls none (R5API-22)',
	function () {
		global $wpdb;
		$table = AI_Site_Connector_Audit_Log::table_name();
		$count = static function ( $user_id ) use ( $wpdb, $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s AND actor_user_id = %d", 'health_accessed_authenticated', $user_id ) );
		};
		$subscriber = asc_it_user( 'subscriber' );
		$key        = AI_Site_Connector_REST_Read::HEALTH_AUDIT_PREFIX . md5( $subscriber . '|' );
		try {
			asc_assert( 0 === strpos( $key, 'asc_rl_' ), 'throttle key outside the prefix uninstall.php sweeps' );
			delete_transient( $key );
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
			asc_assert( false !== get_transient( $key ), 'throttle transient missing' );

			// After the window (transient gone) the next poll is audited again.
			delete_transient( $key );
			asc_it_as_user(
				$subscriber,
				function () {
					asc_it_rest( 'GET', '/health' );
				}
			);
			asc_assert_same( 2, $count( $subscriber ), 'poll after the window was not audited' );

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
			delete_transient( $key );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $table, array( 'action' => 'health_accessed_authenticated', 'actor_user_id' => $subscriber ) );
			asc_it_delete_user( $subscriber );
		}
	}
);
