<?php
// D1: deactivate() must clear legacy per-row webhook delivery events, which
// were scheduled with args array( $row_id ). Runs the exact DELIVERY_HOOK /
// DRAIN_HOOK statements from AI_Site_Connector_Plugin::deactivate() against
// the real WordPress core cron.php. Exit 1 while the event survives.
$core = getenv( 'WP_CORE' ) ?: '/Users/tylerhall/Downloads/wordpress-6.8.1/wordpress';
define( 'ABSPATH', $core . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['__opts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['__opts'] ) ? $GLOBALS['__opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['__opts'][ $k ] = $v; return true; }
function apply_filters( $t, $v ) { return $v; }
function do_action() {}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function __( $s ) { return $s; }
function wp_cache_get() { return false; }
function wp_cache_set() { return true; }
function wp_cache_delete() { return true; }
function wp_using_ext_object_cache() { return false; }
class WP_Error { public function __construct( ...$a ) {} }
require $core . '/wp-includes/cron.php';

$root = dirname( __DIR__, 2 );
$wh   = file_get_contents( $root . '/includes/class-audit-webhook.php' );
preg_match( "/const DRAIN_HOOK\s*=\s*'([^']+)'/", $wh, $d );
preg_match( "/const DELIVERY_HOOK\s*=\s*'([^']+)'/", $wh, $l );
eval( "class AI_Site_Connector_Audit_Webhook { const DRAIN_HOOK = '{$d[1]}'; const DELIVERY_HOOK = '{$l[1]}'; }" );

$src = file_get_contents( $root . '/includes/class-plugin.php' );
preg_match( '/function deactivate\(\)\s*\{(.*?)\n\t\}/s', $src, $m );
$stmts = array();
foreach ( explode( "\n", $m[1] ) as $line ) {
	if ( preg_match( '/^\s*[a-z_]+\(.*AI_Site_Connector_Audit_Webhook::(DRAIN|DELIVERY)_HOOK.*;\s*$/', $line ) ) {
		$stmts[] = trim( $line );
	}
}
if ( ! $stmts ) { fwrite( STDERR, "no webhook cron statements found in deactivate()\n" ); exit( 2 ); }

// Legacy (<= PERF-05) scheduling: one event per queued row, with its id as arg.
wp_schedule_single_event( time() + 600, $l[1], array( 41 ) );
wp_schedule_single_event( time() + 601, $l[1], array( 42 ) );
wp_schedule_single_event( time() + 600, $d[1] );

foreach ( $stmts as $s ) { eval( $s ); }

$left = array();
foreach ( array( 41, 42 ) as $id ) {
	if ( false !== wp_next_scheduled( $l[1], array( $id ) ) ) { $left[] = $id; }
}
$drain = wp_next_scheduled( $d[1] );
echo 'ran: ' . implode( ' ', $stmts ) . "\n";
echo 'legacy delivery events still scheduled for rows: ' . ( $left ? implode( ',', $left ) : 'none' ) . "\n";
echo 'drain still scheduled: ' . ( false === $drain ? 'no' : 'yes' ) . "\n";
exit( ( $left || false !== $drain ) ? 1 : 0 );
