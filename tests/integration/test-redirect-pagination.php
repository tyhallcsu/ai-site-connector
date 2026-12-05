<?php
/**
 * Redirect keyset traversal against real plugin tables (OPS-17).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'redirects: cursor traverses sparse IDs through REST and MCP without counts or offsets',
	function () {
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_redirects';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$table} (id bigint unsigned NOT NULL, source_url text, target_url text, type int, regex int, enabled int, unused_payload longtext, PRIMARY KEY (id))" );
		foreach ( array( 3, 11, 90000 ) as $id ) {
			$wpdb->insert( $table, array( 'id' => $id, 'source_url' => '/old-' . $id, 'target_url' => '/new-' . $id, 'type' => 301, 'regex' => 0, 'enabled' => 1, 'unused_payload' => str_repeat( 'unused', 1000 ) ) );
		}
		$queries = array();
		$capture = static function ( $sql ) use ( &$queries, $table ) {
			if ( false !== strpos( $sql, $table ) && preg_match( '/^SELECT/i', $sql ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $capture );
		try {
			asc_it_with_redirect_plugins(
				array( 'aioseo' ),
				function () use ( $wpdb, $table, &$queries ) {
					$first = asc_it_rest( 'GET', '/diagnostics/redirects', array( 'limit' => 2, 'after_id' => 0 ) )->get_data();
					asc_assert_same( array( 3, 11 ), array_column( $first['redirects'], 'id' ), 'first page' );
					asc_assert_same( 11, $first['next_after_id'], 'cursor is last returned ID, not lookahead ID' );
					asc_assert_same( null, $first['total'], 'cursor skips count' );
					asc_assert_same( null, $first['next_offset'], 'cursor has no offset continuation' );
					$wpdb->delete( $table, array( 'id' => 3 ) );
					$next = asc_it_mcp_call( 'wp_redirects', array( 'limit' => 2, 'after_id' => $first['next_after_id'] ) );
					asc_assert_same( false, $next['is_error'], 'MCP accepts cursor' );
					asc_assert_same( array( 90000 ), array_column( $next['data']['redirects'], 'id' ), 'deletion before cursor cannot skip a row' );
					asc_assert_same( null, $next['data']['next_after_id'], 'last page' );
					$end = AI_Site_Connector_Diagnostics::redirects( array( 'after_id' => 90000 ) );
					asc_assert_same( 'aioseo', $end['plugin_detected'], 'exhausted cursor retains populated plugin' );
					asc_assert_same( array(), $end['redirects'], 'past final ID' );
					asc_assert_same( null, $end['next_after_id'], 'no empty-page loop' );
					asc_assert( count( $queries ) >= 3, 'queries captured' );
					foreach ( $queries as $sql ) {
						asc_assert( ! preg_match( '/COUNT\s*\(|\bOFFSET\b|SELECT\s+\*/i', $sql ), 'cursor used an unbounded query: ' . $sql );
					}
				}
			);
		} finally {
			remove_filter( 'query', $capture );
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			// phpcs:enable
		}
	}
);

asc_it(
	'redirects: cursor rejects negative IDs and mixed offset mode',
	function () {
		foreach ( array( array( 'after_id' => -1 ), array( 'after_id' => 0, 'offset' => 1 ), array( 'after_id' => 10, 'offset' => 1 ) ) as $args ) {
			asc_assert_same( 400, asc_it_rest( 'GET', '/diagnostics/redirects', $args )->get_status(), 'invalid cursor arguments' );
		}
	}
);

asc_it(
	'redirects: empty table falls through but exhausted populated table does not',
	function () {
		global $wpdb;
		$table = $wpdb->prefix . 'redirection_items';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$table} (id int unsigned NOT NULL, url text, action_data text, action_code int, regex int, match_type varchar(20), status varchar(20), PRIMARY KEY (id))" );
		$previous = get_option( 'wpseo-premium-redirects-base', null );
		update_option( 'wpseo-premium-redirects-base', array( '/yoast' => array( 'url' => '/target', 'type' => 301 ) ) );
		try {
			asc_it_with_redirect_plugins(
				array( 'redirection', 'yoast_premium' ),
				function () use ( $wpdb, $table ) {
					$page = AI_Site_Connector_Diagnostics::redirects( array( 'after_id' => 0 ) );
					asc_assert_same( 'yoast_premium', $page['plugin_detected'], 'empty table falls through' );
					asc_assert_same( array( 1 ), array_column( $page['redirects'], 'id' ), 'Yoast cursor page' );
					$wpdb->insert( $table, array( 'id' => 1, 'url' => '/first', 'action_data' => '/second', 'action_code' => 301 ) );
					$page = AI_Site_Connector_Diagnostics::redirects( array( 'after_id' => 1 ) );
					asc_assert_same( 'redirection', $page['plugin_detected'], 'exhausted populated table stays selected' );
					asc_assert_same( array(), $page['redirects'], 'no redirects beyond cursor' );
				}
			);
		} finally {
			if ( null === $previous ) {
				delete_option( 'wpseo-premium-redirects-base' );
			} else {
				update_option( 'wpseo-premium-redirects-base', $previous );
			}
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			// phpcs:enable
		}
	}
);
