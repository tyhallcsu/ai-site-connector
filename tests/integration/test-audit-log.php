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
