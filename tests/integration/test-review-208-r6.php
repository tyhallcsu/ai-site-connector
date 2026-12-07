<?php
/**
 * Review of PR #208, round 6, D1: wp_create_redirect promises to refuse
 * loops, but only compares the new rule's own source and target. A target
 * that an existing redirect already sends back to the new source (the
 * common case: a published post's slug is changed and later changed back,
 * and the agent passes each redirect_suggestion to wp_create_redirect) is
 * accepted, so /a -> /b -> /a loops forever and the live post at /a can no
 * longer be reached, while the write reports applied.
 *
 * Uses the table helpers from test-redirects.php.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

asc_it(
	'review r6 D1: a redirect whose target already redirects back to its source is refused as a loop',
	function () {
		global $wpdb;
		asc_it_redirect_tables();
		try {
			// Slug changed /loop-a -> /loop-b earlier; the suggested 301 was created.
			$wpdb->insert(
				"{$wpdb->prefix}redirection_items",
				array( 'url' => '/loop-a', 'action_type' => 'url', 'action_code' => 301, 'action_data' => '/loop-b', 'match_type' => 'url', 'group_id' => 2 )
			);
			asc_it_redirects_as(
				array( 'redirection' ),
				function () {
					// Slug changed back: the new suggestion is /loop-b -> /loop-a.
					$res = AI_Site_Connector_Redirects::create( array( 'source' => '/loop-b', 'target' => '/loop-a' ) );
					asc_assert(
						is_wp_error( $res ),
						'/loop-b -> /loop-a accepted while /loop-a -> /loop-b exists (redirect loop): ' . ( is_wp_error( $res ) ? $res->get_error_code() : $res['reason'] )
					);
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

// phpcs:enable
