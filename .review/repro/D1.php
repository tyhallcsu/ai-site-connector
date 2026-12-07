<?php
namespace WP_CLI\Utils {
	function get_flag_value( $a, $k, $d = null ) { return isset( $a[ $k ] ) ? $a[ $k ] : $d; }
}
namespace {
// Repro D1: WP-CLI machine output (content-inventory --format=csv,
// audit-log --format=json) still goes through WP_CLI::log(), which WP-CLI's
// global --quiet flag suppresses. Exits non-zero while any machine output is lost.
define( 'ABSPATH', __DIR__ );
define( 'JSON_FLAGS', 0 );
class WP_CLI {
	public static $out = array();
	public static $quiet = true; // Simulates `wp ... --quiet`.
	public static function log( $m ) { if ( ! self::$quiet ) { self::$out[] = $m; } }
	public static function line( $m ) { self::$out[] = $m; }
	public static function error( $m ) { throw new RuntimeException( $m ); }
}
function get_current_user_id() { return 1; }
function is_wp_error( $v ) { return false; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
class AI_Site_Connector_Content_Inventory {
	const DEFAULT_LIMIT = 100;
	public static function query( $q ) {
		return array( 'total' => 1, 'omitted_forbidden' => 0, 'items' => array( array( 'id' => 1 ) ), 'next_after_id' => null, 'seo_plugin' => '' );
	}
	public static function to_csv( $items, $seo ) { return "id\n1\n"; }
}
class AI_Site_Connector_Audit_Log {
	public static function tool_query( $q ) { return array( 'total' => 0, 'count' => 0, 'next_offset' => null, 'items' => array() ); }
}
require __DIR__ . '/../../includes/class-wp-cli.php';
$fail = 0;
$cli  = new AI_Site_Connector_CLI();
foreach ( array(
	'content-inventory --format=csv --quiet' => function () use ( $cli ) { $cli->content_inventory( array(), array( 'format' => 'csv' ) ); },
	'audit-log --format=json --quiet'        => function () use ( $cli ) { $cli->audit_log( array(), array( 'format' => 'json' ) ); },
) as $label => $run ) {
	WP_CLI::$out = array();
	$run();
	if ( array() === WP_CLI::$out ) {
		fwrite( STDERR, "FAIL: $label produced no output (machine output routed through WP_CLI::log)\n" );
		$fail = 1;
	} else {
		echo "ok: $label\n";
	}
}
exit( $fail );
}
