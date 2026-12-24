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
			// app_password_uuid (SEC-30), request_id (R5UX-10) and auth (R22SEC-03) are appended, so older columns keep their positions.
			asc_assert_same( 16, count( $header ), 'CSV header' );
			asc_assert_same( 'auth', end( $header ), 'auth column (R22SEC-03)' );
			asc_assert_same( 'app_password_uuid', $header[13], 'SEC-30 column position' );
			asc_assert_same( 'request_id', $header[14], 'R5UX-10 column position' );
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

asc_it(
	'audit log: rows record the Application Password that made the request (SEC-30)',
	function () {
		global $wpdb;
		$table  = AI_Site_Connector_Audit_Log::table_name();
		$uuid   = '0b5e7c2a-1111-4222-8333-944455556666';
		$latest = static function ( $action ) use ( $wpdb, $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 1", $action ) );
		};
		try {
			// A v2 table (no column) is upgraded in place.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN app_password_uuid" );
			update_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION, '2' );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			asc_assert( null !== $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'app_password_uuid'" ), 'v2 table not upgraded' );
			asc_assert_same( AI_Site_Connector_Audit_Log::DB_VERSION, get_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION ), 'schema version' );

			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), array( 'uuid' => $uuid ) );
			AI_Site_Connector_Audit_Log::record( 'asc_it_uuid_default', array( 'message' => 'x' ) );
			asc_assert_same( $uuid, $latest( 'asc_it_uuid_default' )->app_password_uuid, 'current credential not recorded' );

			AI_Site_Connector_Audit_Log::record( 'asc_it_uuid_explicit', array( 'app_password_uuid' => 'ABCDEF01-2222', 'message' => 'x' ) );
			asc_assert_same( 'abcdef01-2222', $latest( 'asc_it_uuid_explicit' )->app_password_uuid, 'explicit uuid' );
			AI_Site_Connector_Audit_Log::record( 'asc_it_uuid_explicit', array( 'app_password_uuid' => "x' OR 1=1", 'message' => 'x' ) );
			asc_assert_same( '', $latest( 'asc_it_uuid_explicit' )->app_password_uuid, 'junk uuid stored' );

			asc_assert_same( 1, AI_Site_Connector_Audit_Log::count( array( 'action' => 'asc_it_uuid_default', 'app_password_uuid' => $uuid ) ), 'filter by credential' );
			asc_assert_same( 0, AI_Site_Connector_Audit_Log::count( array( 'action' => 'asc_it_uuid_default', 'app_password_uuid' => 'abcdef01-2222' ) ), 'filter by another credential' );
			asc_assert( false !== strpos( AI_Site_Connector_Audit_Log::export_csv( array( 'action' => 'asc_it_uuid_default' ) ), $uuid ), 'uuid missing from CSV' );

			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_Audit_Log::record( 'asc_it_uuid_none', array( 'message' => 'x' ) );
			asc_assert_same( '', $latest( 'asc_it_uuid_none' )->app_password_uuid, 'cookie/CLI rows carry a uuid' );

			asc_assert_same( '', AI_Site_Connector_Admin_Page::audit_credential_label( get_current_user_id(), '' ), 'label without credential' );
			asc_assert_same( '0b5e7c2a', AI_Site_Connector_Admin_Page::audit_credential_label( get_current_user_id(), $uuid ), 'label of a revoked credential' );
		} finally {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			update_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION, AI_Site_Connector_Audit_Log::DB_VERSION );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$table} WHERE action LIKE 'asc\\_it\\_uuid\\_%'" );
		}
	}
);

asc_it(
	'audit log: the schema upgrade runs after the plugin boots on plugins_loaded (SEC-30)',
	function () {
		// The plugin boots from plugins_loaded; WordPress skips a callback added
		// to the priority that is executing, so the upgrade must run later.
		$boot    = has_action( 'plugins_loaded', array( 'AI_Site_Connector_Plugin', 'instance' ) );
		$upgrade = has_action( 'plugins_loaded', array( 'AI_Site_Connector_Audit_Log', 'maybe_upgrade' ) );
		asc_assert( false !== $boot && false !== $upgrade, 'hooks missing' );
		asc_assert( $upgrade > $boot, 'maybe_upgrade at priority ' . var_export( $upgrade, true ) . ' never runs after boot at ' . var_export( $boot, true ) );
	}
);

asc_it(
	'audit log: schema install is serialized across requests and skipped after a rollback (OPS-16)',
	function () {
		global $wpdb;
		$option = AI_Site_Connector_Audit_Log::DB_VERSION_OPTION;
		$lock   = AI_Site_Connector_Audit_Log::upgrade_lock_name();
		$alters = 0;
		$watch  = static function ( $sql ) use ( &$alters ) {
			if ( 0 === stripos( ltrim( $sql ), 'ALTER TABLE' ) || 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) || 0 === stripos( ltrim( $sql ), 'DESCRIBE' ) ) {
				++$alters;
			}
			return $sql;
		};
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			asc_assert( strlen( $lock ) <= 64, 'lock name exceeds 64 chars' );

			// Another request (second connection) is mid-install: this one skips.
			update_option( $option, '1' );
			asc_assert_same( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ), 'could not take install lock on second connection' );
			add_filter( 'query', $watch );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			remove_filter( 'query', $watch );
			asc_assert_same( 0, $alters, 'install ran while another request held the lock' );
			asc_assert_same( '1', get_option( $option ), 'version bumped without installing' );

			// Lock released: the next request installs and bumps the version.
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			asc_assert_same( AI_Site_Connector_Audit_Log::DB_VERSION, get_option( $option ), 'install did not run once the lock was free' );
			asc_assert_same( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ), 'install lock left held' );

			// Rolled back to an older plugin: a newer stored schema is left alone.
			update_option( $option, '99' );
			$alters = 0;
			add_filter( 'query', $watch );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			remove_filter( 'query', $watch );
			asc_assert_same( 0, $alters, 'dbDelta re-ran against a newer schema' );
			asc_assert_same( '99', get_option( $option ), 'newer schema version was downgraded' );
		} finally {
			remove_filter( 'query', $watch );
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
			update_option( $option, AI_Site_Connector_Audit_Log::DB_VERSION );
		}
	}
);

asc_it(
	'audit log: only the ip_hash is stored unless the site opts in to raw IPs (SEC-29)',
	function () {
		global $wpdb;
		$table  = AI_Site_Connector_Audit_Log::table_name();
		$had    = isset( $_SERVER['REMOTE_ADDR'] );
		$prev   = $had ? $_SERVER['REMOTE_ADDR'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved verbatim to restore it.
		$latest = static function ( $action ) use ( $wpdb, $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $wpdb->get_row( $wpdb->prepare( "SELECT ip, ip_hash FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 1", $action ) );
		};
		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
			AI_Site_Connector_Audit_Log::record( 'asc_it_rawip_default', array( 'message' => 'x' ) );
			$row = $latest( 'asc_it_rawip_default' );
			asc_assert_same( '', $row->ip, 'raw IP stored by default' );
			asc_assert_same( AI_Site_Connector_Audit_Log::hash_ip( '203.0.113.9' ), $row->ip_hash, 'ip_hash missing' );

			asc_it_with_filter(
				'ai_site_connector_store_raw_ip',
				'__return_true',
				function () {
					AI_Site_Connector_Audit_Log::record( 'asc_it_rawip_optin', array( 'message' => 'x' ) );
				}
			);
			asc_assert_same( '203.0.113.9', $latest( 'asc_it_rawip_optin' )->ip, 'opt-in raw IP not stored' );
		} finally {
			if ( $had ) {
				$_SERVER['REMOTE_ADDR'] = $prev;
			} else {
				unset( $_SERVER['REMOTE_ADDR'] );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$table} WHERE action LIKE 'asc\\_it\\_rawip\\_%'" );
		}
	}
);

asc_it(
	'audit log: CSV export includes every matching row past 500, in bounded batches (R5UX-02)',
	function () {
		global $wpdb;
		$table   = AI_Site_Connector_Audit_Log::table_name();
		$action  = 'asc_it_csv_bulk';
		$total   = AI_Site_Connector_Audit_Log::EXPORT_BATCH * 2 + 3;
		$selects = array();
		$watch   = static function ( $sql ) use ( &$selects, $table ) {
			if ( 0 === strpos( $sql, "SELECT * FROM {$table} WHERE" ) && false !== strpos( $sql, 'asc_it_csv_bulk' ) ) {
				$selects[] = $sql;
			}
			return $sql;
		};
		try {
			for ( $done = 0; $done < $total; $done += 250 ) {
				$values = array();
				for ( $i = $done; $i < min( $total, $done + 250 ); $i++ ) {
					$values[] = $wpdb->prepare( '(%s, %s, %s)', gmdate( 'Y-m-d H:i:s' ), $action, 'bulk row ' . $i );
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixture rows, values prepared above.
				$wpdb->query( "INSERT INTO {$table} (created_at, action, message) VALUES " . implode( ',', $values ) );
			}
			asc_assert_same( $total, AI_Site_Connector_Audit_Log::count( array( 'action' => $action ) ), 'fixture rows' );

			add_filter( 'query', $watch );
			$csv = AI_Site_Connector_Audit_Log::export_csv( array( 'action' => $action, 'offset' => 50 ) );
			remove_filter( 'query', $watch );

			$fh = fopen( 'php://temp', 'r+' );
			fwrite( $fh, $csv );
			rewind( $fh );
			fgetcsv( $fh, 0, ',', '"', '' );
			$ids = array();
			while ( false !== ( $row = fgetcsv( $fh, 0, ',', '"', '' ) ) ) {
				$ids[] = (int) $row[0];
			}
			fclose( $fh );
			asc_assert_same( $total, count( $ids ), 'every matching row exported, offset ignored' );
			asc_assert_same( $total, count( array_unique( $ids ) ), 'no row exported twice' );
			$sorted = $ids;
			rsort( $sorted );
			asc_assert_same( $sorted, $ids, 'newest first' );
			asc_assert_same( 3, count( $selects ), 'one bounded query per batch' );
			foreach ( $selects as $sql ) {
				asc_assert( false !== strpos( $sql, 'LIMIT ' . AI_Site_Connector_Audit_Log::EXPORT_BATCH ), 'batch is bounded: ' . $sql );
			}
		} finally {
			remove_filter( 'query', $watch );
			$wpdb->delete( $table, array( 'action' => $action ) );
		}
	}
);

asc_it(
	'audit log: rows store the request correlation ID; v3 tables gain the column (R5UX-10)',
	function () {
		global $wpdb;
		$table  = AI_Site_Connector_Audit_Log::table_name();
		$latest = static function ( $action ) use ( $wpdb, $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 1", $action ) );
		};
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN request_id" );
			update_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION, '3' );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			asc_assert( null !== $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'request_id'" ), 'v3 table not upgraded' );
			asc_assert_same( '4', get_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION ), 'schema version' );

			AI_Site_Connector_Request_Id::reset();
			AI_Site_Connector_Audit_Log::record( 'asc_it_reqid_none', array( 'message' => 'x' ) );
			asc_assert_same( '', $latest( 'asc_it_reqid_none' )->request_id, 'CLI rows carry no request id' );

			AI_Site_Connector_Request_Id::start( 'agent-trace-r5ux10' );
			AI_Site_Connector_Audit_Log::record( 'asc_it_reqid', array( 'message' => 'x' ) );
			asc_assert_same( 'agent-trace-r5ux10', $latest( 'asc_it_reqid' )->request_id, 'current request id recorded' );
			AI_Site_Connector_Audit_Log::record( 'asc_it_reqid_junk', array( 'message' => 'x', 'request_id' => "x' OR 1=1" ) );
			asc_assert_same( '', $latest( 'asc_it_reqid_junk' )->request_id, 'junk request id stored' );

			asc_assert_same( 1, AI_Site_Connector_Audit_Log::count( array( 'search' => 'agent-trace-r5ux10' ) ), 'search by request id' );
			asc_assert_same( 1, AI_Site_Connector_Audit_Log::count( array( 'request_id' => 'agent-trace-r5ux10' ) ), 'filter by request id' );
			asc_assert( false !== strpos( AI_Site_Connector_Audit_Log::export_csv( array( 'action' => 'asc_it_reqid' ) ), 'agent-trace-r5ux10' ), 'request id missing from CSV' );
			$read = AI_Site_Connector_Audit_Log::tool_query( array( 'action' => 'asc_it_reqid' ) );
			asc_assert_same( 'agent-trace-r5ux10', $read['rows'][0]['request_id'], 'audit-log read tool returns the request id' );
		} finally {
			AI_Site_Connector_Request_Id::reset();
			update_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION, '0' );
			AI_Site_Connector_Audit_Log::maybe_upgrade();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$table} WHERE action LIKE 'asc\\_it\\_reqid%'" );
		}
	}
);

asc_it(
	'request id: REST responses send X-Request-Id, plugin errors and MCP tool errors carry it (R5UX-10)',
	function () {
		AI_Site_Connector_Request_Id::reset();
		try {
			$req = new WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/no-such-route' );
			$req->set_header( 'X-Request-Id', 'agent-trace-rest-01' );
			// serve_request() order: dispatch (rest_pre_dispatch), then rest_post_dispatch.
			$res = asc_it_response( rest_get_server()->dispatch( $req ) );
			$res = apply_filters( 'rest_post_dispatch', $res, rest_get_server(), $req );
			asc_assert_same( 'agent-trace-rest-01', $res->get_headers()['X-Request-Id'], 'response header' );
			$data = $res->get_data();
			asc_assert_same( 'agent-trace-rest-01', $data['data']['request_id'], 'REST error data' );
			asc_assert( in_array( 'X-Request-Id', apply_filters( 'rest_exposed_cors_headers', array() ), true ), 'CORS exposes the header' );

			AI_Site_Connector_Request_Id::reset();
			$mcp = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
			$mcp->set_header( 'content-type', 'application/json' );
			$mcp->set_header( 'X-Request-Id', 'agent-trace-mcp-01' );
			$mcp->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => 'wp_get_post', 'arguments' => array( 'id' => 'not-a-number' ) ) ) ) );
			$out = (array) asc_it_response( rest_do_request( $mcp ) )->get_data();
			asc_assert( ! empty( $out['result']['isError'] ), 'tool error expected: ' . wp_json_encode( $out ) );
			asc_assert_same( 'agent-trace-mcp-01', $out['result']['structuredContent']['request_id'], 'MCP tool error payload' );
			$text = json_decode( $out['result']['content'][0]['text'], true );
			asc_assert_same( 'agent-trace-mcp-01', $text['request_id'], 'MCP tool error text' );
		} finally {
			AI_Site_Connector_Request_Id::reset();
		}
	}
);
