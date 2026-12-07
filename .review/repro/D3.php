<?php
// D3: the PR's new integration case "route documentation: every registered
// operation appears in OpenAPI, README tables and route docblock" fails on
// every install: class-mcp-server.php registers GET and DELETE on /mcp (405
// handlers), but README's route tables only list POST /mcp. Uses the test's
// own README extraction regex. Exits non-zero while any /mcp method is missing.
$root   = dirname( __DIR__, 2 );
$server = file_get_contents( $root . '/includes/class-mcp-server.php' );
if ( ! preg_match( "#'/mcp',\s*array\((.*?)\n\t\t\t\)\n\t\t\);#s", $server, $reg ) ) {
	fwrite( STDERR, "setup: /mcp registration not found\n" );
	exit( 2 );
}
preg_match_all( "#'methods'\s*=>\s*array\(([^)]*)\)#", $reg[1], $m );
$registered = array();
foreach ( $m[1] as $list ) {
	preg_match_all( "#'([A-Z]+)'#", $list, $methods );
	foreach ( $methods[1] as $method ) {
		$registered[] = $method . ' /mcp';
	}
}
if ( count( $registered ) < 1 ) { fwrite( STDERR, "setup: no /mcp methods\n" ); exit( 2 ); }
$readme = file_get_contents( $root . '/README.md' );
preg_match_all( '/^\|\s*`(GET|POST|PUT|PATCH|DELETE)\s+([^`]+)`\s*\|/m', $readme, $rows, PREG_SET_ORDER );
$documented = array();
foreach ( $rows as $row ) {
	$documented[] = $row[1] . ' ' . trim( $row[2] );
}
$missing = array_values( array_diff( $registered, $documented ) );
if ( $missing ) {
	fwrite( STDERR, 'FAIL: registered but missing from README route tables: ' . implode( ', ', $missing ) . "\n" );
	exit( 1 );
}
echo 'ok: ' . implode( ', ', $registered ) . " documented in README\n";
