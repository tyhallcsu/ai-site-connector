<?php
/**
 * Review of PR #208, round 4, D1: the duplicate-source check behind
 * wp_create_redirect (409 asc_redirect_exists) only scans the first 5000
 * rows of a plugin's table (ORDER BY id ASC LIMIT 5000). On a site with
 * more redirects (common for Redirection after 404-log or CSV imports) a
 * source that a newer row already redirects is accepted and written, so
 * the two rules shadow each other while the tool reports applied=true,
 * although the docs promise "sources that already redirect (409)".
 *
 * Uses the table helpers from test-redirects.php.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

asc_it(
	'review r4 D1: a source already redirected beyond the first 5000 rows is refused (409), not duplicated',
	function () {
		global $wpdb;
		asc_it_redirect_tables();
		try {
			$values = array();
			for ( $i = 1; $i <= 5000; $i++ ) {
				$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %d, %s)', '/bulk-' . $i, '/bulk-target', 'url', 'url', 301, 'enabled' );
			}
			foreach ( array_chunk( $values, 1000 ) as $chunk ) {
				$wpdb->query( "INSERT INTO {$wpdb->prefix}redirection_items (url, action_data, action_type, match_type, action_code, status) VALUES " . implode( ',', $chunk ) );
			}
			$wpdb->insert(
				"{$wpdb->prefix}redirection_items",
				array( 'url' => '/late-src', 'action_type' => 'url', 'action_code' => 301, 'action_data' => '/late-target', 'match_type' => 'url', 'group_id' => 2 )
			);
			asc_it_redirects_as(
				array( 'redirection' ),
				function () {
					$res = AI_Site_Connector_Redirects::create( array( 'source' => '/late-src', 'target' => '/somewhere-else' ) );
					asc_assert(
						is_wp_error( $res ) && 'asc_redirect_exists' === $res->get_error_code(),
						'source redirected by row 5001 was accepted: ' . ( is_wp_error( $res ) ? $res->get_error_code() : $res['reason'] )
					);
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

// phpcs:enable
