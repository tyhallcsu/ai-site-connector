<?php
/**
 * Audit-log hot-path, maintenance and CSV regressions.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'audit log: current schema avoids table probes on frontend but checks during cron',
	function () {
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries ) {
			if ( 0 === strpos( $sql, 'SHOW TABLES LIKE' ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		$screen = isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen'] : null;
		// WP-CLI loads the frontend environment, as do ordinary page views.
		unset( $GLOBALS['current_screen'] );
		add_filter( 'query', $watch );
		try {
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			asc_assert_same( array(), $queries, 'frontend must not probe audit table' );
			asc_it_with_filter( 'wp_doing_cron', '__return_true', function () {
				AI_Site_Connector_Audit_Log::maybe_upgrade();
			} );
			asc_assert_same( 1, count( $queries ), 'cron must retain self-heal check' );
			$queries = array();
			update_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION, '0' );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			asc_assert_same( AI_Site_Connector_Audit_Log::DB_VERSION, get_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION ), 'frontend upgrades old schemas' );
			asc_assert( count( $queries ) > 0, 'upgrade verifies install' );
		} finally {
			remove_filter( 'query', $watch );
			$GLOBALS['current_screen'] = $screen;
			update_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION, AI_Site_Connector_Audit_Log::DB_VERSION );
		}
	}
);

asc_it(
	'audit log: pruning uses bounded batches and preserves the floor and recent rows',
	function () {
		global $wpdb;
		$table   = AI_Site_Connector_Audit_Log::table_name();
		$marker  = 'asc_it_prune';
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries, $table ) {
			if ( 0 === strpos( $sql, "DELETE FROM {$table} WHERE id <" ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		try {
			// Two full batches plus a partial batch, with 100 old rows protected.
			for ( $i = 0; $i < 11; ++$i ) {
				$values = array_fill( 0, 1000, "('2000-01-01 00:00:00', 'asc_it_prune', '')" );
				$wpdb->query( "INSERT INTO {$table} (created_at, action, message) VALUES " . implode( ',', $values ) );
			}
			$wpdb->insert( $table, array( 'action' => $marker, 'message' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
			$recent_id = (int) $wpdb->insert_id;
			add_filter( 'query', $watch );
			$deleted = AI_Site_Connector_Audit_Log::prune();
			remove_filter( 'query', $watch );
			asc_assert( $deleted >= 10901, 'old rows pruned across batches' );
			asc_assert( count( $queries ) >= 3, 'multiple bounded delete statements expected' );
			foreach ( $queries as $query ) {
				asc_assert( false !== strpos( $query, 'LIMIT 5000' ), 'unbounded prune statement' );
			}
			asc_assert_same( 100, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s", $marker ) ), 'minimum recent rows preserved' );
			asc_assert( null !== AI_Site_Connector_Audit_Log::get_row( $recent_id ), 'recent row deleted' );
		} finally {
			remove_filter( 'query', $watch );
			$wpdb->delete( $table, array( 'action' => $marker ) );
		}
	}
);
