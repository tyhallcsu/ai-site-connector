<?php
/**
 * Usage counters keep increments written by concurrent requests (PERF-04).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'usage counters: a flush re-reads the stored counts, so another process\'s increments are not overwritten (PERF-04)',
	function () {
		global $wpdb;
		$user = asc_it_user( 'editor' );
		$uuid = 'asc-it-usage-' . wp_generate_password( 8, false );
		$key  = AI_Site_Connector_App_Password_Meta::META_KEY;
		$day  = gmdate( 'Y-m-d' );
		try {
			AI_Site_Connector_App_Password_Meta::add_usage( $user, $uuid, 1, 0, array( '/wp/v2/posts' => 1 ) );

			// This request now holds the blob in the object cache...
			$blob = get_user_meta( $user, $key, true );
			asc_assert_same( 1, $blob[ $uuid ]['usage_counters'][ $day ]['requests'], 'first write' );

			// ...while another PHP process adds 10 requests straight to the database.
			$blob[ $uuid ]['usage_counters'][ $day ]['requests']                 += 10;
			$blob[ $uuid ]['usage_counters'][ $day ]['by_route']['/wp/v2/posts'] += 10;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $wpdb->usermeta, array( 'meta_value' => maybe_serialize( $blob ) ), array( 'user_id' => $user, 'meta_key' => $key ) );

			$stale = get_user_meta( $user, $key, true );
			asc_assert_same( 1, $stale[ $uuid ]['usage_counters'][ $day ]['requests'], 'fixture: the cached copy should be stale' );

			// This request flushes its own two requests.
			AI_Site_Connector_App_Password_Meta::add_usage( $user, $uuid, 2, 1, array( '/wp/v2/posts' => 2 ) );

			wp_cache_delete( $user, 'user_meta' );
			$day_counts = AI_Site_Connector_App_Password_Meta::get_extras( $user, $uuid )['usage_counters'][ $day ];
			asc_assert_same( 13, $day_counts['requests'], 'the other process\'s increments were lost' );
			asc_assert_same( 1, $day_counts['errors'], 'errors' );
			asc_assert_same( 13, $day_counts['by_route']['/wp/v2/posts'], 'by_route' );

			// The Credentials-tab rollup reports the merged total.
			$rollup = AI_Site_Connector_Usage_Tracker::rollup_for( $user, $uuid, 1 );
			asc_assert_same( 13, $rollup['requests'], 'rollup' );
		} finally {
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
			asc_it_delete_user( $user );
		}
	}
);
