<?php
// D1: a stored allowlist that the pre-PR normalize_cidrs accepted
// (e.g. '10.0.0.0/33': inet_pton ok + ctype_digit mask) denied every IP.
// After the PR, any set_extras() round-trip (increment_usage runs on every
// tracked request, including the 403 the allowlist itself returns) re-runs
// normalize_cidrs, which now drops the entry -> allowlist [] -> no IP
// restriction at all (fail-open).
define( 'ABSPATH', __DIR__ );
$GLOBALS['meta'] = array();
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function get_user_meta( $u, $k, $single ) { return isset( $GLOBALS['meta'][ $u ][ $k ] ) ? $GLOBALS['meta'][ $u ][ $k ] : ''; }
function update_user_meta( $u, $k, $v ) { $GLOBALS['meta'][ $u ][ $k ] = $v; return true; }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
function wp_unslash( $s ) { return $s; }
require dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
$C = 'AI_Site_Connector_App_Password_Meta';
// Legacy stored record written by the pre-PR code.
$GLOBALS['meta'][7][ $C::META_KEY ] = array( 'u1' => array( 'ip_allowlist' => array( '10.0.0.0/33' ) ) );
$attacker = '203.0.113.9';
$denied_before = ! $C::ip_matches_cidr( $attacker, $C::get_ip_allowlist( 7, 'u1' ) ) && ! empty( $C::get_ip_allowlist( 7, 'u1' ) );
// The denied request is itself counted by the usage tracker.
$C::increment_usage( 7, 'u1', '/wp/v2/users', true );
$list = $C::get_ip_allowlist( 7, 'u1' );
$restricted_after = ! empty( $list );
echo 'before: denied=' . var_export( $denied_before, true ) . ' after: allowlist=' . json_encode( $list ) . ' restricted=' . var_export( $restricted_after, true ) . "\n";
exit( $denied_before && ! $restricted_after ? 1 : 0 );
