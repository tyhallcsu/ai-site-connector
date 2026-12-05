<?php
/**
 * Audit-log hot-path, maintenance and CSV regressions.
 *
 * @package AI_Site_Connector_Tests
 */

class AI_Site_Connector_Test_Request_Screen {
	public $admin = false;
	public function in_admin() { return $this->admin; }
}

asc_it(
	'audit log: current schema avoids frontend probes but checks during admin and cron',
	function () {
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries ) {
			if ( 0 === strpos( $sql, 'SHOW TABLES LIKE' ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		$screen = isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen'] : null;
		// Explicitly model frontend/admin contexts regardless of WP-CLI defaults.
		$GLOBALS['current_screen'] = new AI_Site_Connector_Test_Request_Screen();
		add_filter( 'query', $watch );
		try {
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			asc_assert_same( array(), $queries, 'frontend must not probe audit table' );
			$GLOBALS['current_screen']->admin = true;
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			asc_assert_same( 1, count( $queries ), 'admin must retain self-heal check' );
			$GLOBALS['current_screen']->admin = false;
			asc_it_with_filter( 'wp_doing_cron', '__return_true', function () {
				AI_Site_Connector_Audit_Log::maybe_upgrade();
			} );
			asc_assert_same( 2, count( $queries ), 'cron must retain self-heal check' );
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

asc_it(
	'audit log: CSV uses explicit RFC-compatible escaping without PHP deprecations',
	function () {
		global $wpdb;
		$table   = AI_Site_Connector_Audit_Log::table_name();
		$message = "Slash before quote: \\\" then, comma\nand newline";
		$wpdb->insert( $table, array( 'action' => 'asc_it_csv', 'message' => $message ) );
		$deprecations = array();
		set_error_handler( static function ( $severity, $message ) use ( &$deprecations ) {
			if ( E_DEPRECATED === $severity && false !== strpos( $message, 'fputcsv' ) ) {
				$deprecations[] = $message;
				return true;
			}
			return false;
		} );
		try {
			$csv = AI_Site_Connector_Audit_Log::export_csv( array( 'action' => 'asc_it_csv' ) );
			asc_assert_same( array(), $deprecations, 'implicit escape deprecated on PHP 8.4+' );
			$fh = fopen( 'php://temp', 'r+' );
			fwrite( $fh, $csv );
			rewind( $fh );
			$header = fgetcsv( $fh, 0, ',', '"', '' );
			$row    = fgetcsv( $fh, 0, ',', '"', '' );
			fclose( $fh );
			asc_assert_same( 13, count( $header ), 'CSV header' );
			asc_assert_same( count( $header ), count( $row ), 'CSV row width' );
			asc_assert_same( $message, $row[12], 'slashes, quotes, commas and newlines must round-trip' );
		} finally {
			restore_error_handler();
			$wpdb->delete( $table, array( 'action' => 'asc_it_csv' ) );
		}
	}
);

asc_it(
	'audit log: untrusted CSV fields cannot become spreadsheet formulas',
	function () {
		global $wpdb;
		$table    = AI_Site_Connector_Audit_Log::table_name();
		$payloads = array( '=1+1', '+SUM(1,2)', '-1+1', '@SUM(1,2)', "\t=1+1", "\r=1+1", "\n=1+1", '  =1+1', 'normal "quoted", text' );
		try {
			foreach ( $payloads as $payload ) {
				$wpdb->insert( $table, array( 'action' => 'asc_it_csv_formula', 'user_agent' => $payload, 'summary' => $payload, 'message' => $payload, 'target_type' => $payload ) );
			}
			$fh = fopen( 'php://temp', 'r+' );
			fwrite( $fh, AI_Site_Connector_Audit_Log::export_csv( array( 'action' => 'asc_it_csv_formula' ) ) );
			rewind( $fh );
			fgetcsv( $fh, 0, ',', '"', '' );
			foreach ( array_reverse( $payloads ) as $i => $payload ) {
				$row      = fgetcsv( $fh, 0, ',', '"', '' );
				$expected = 0 === $i ? $payload : "'" . $payload;
				foreach ( array( 6, 10, 11, 12 ) as $column ) {
					asc_assert_same( $expected, $row[ $column ], 'untrusted CSV cell ' . $column );
				}
				asc_assert( ctype_digit( $row[0] ), 'numeric id unchanged' );
			}
			fclose( $fh );
		} finally {
			$wpdb->delete( $table, array( 'action' => 'asc_it_csv_formula' ) );
		}
	}
);
