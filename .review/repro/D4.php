<?php
// D4: the PR's integration case "route documentation: every registered
// operation appears in OpenAPI, README tables and route docblock" still fails:
// class-mcp-server.php registers GET and DELETE on /mcp (405 handlers), and
// the D3 fix added them to README only. The class-rest-controller.php route
// docblock lists just POST /mcp. Observed in the integration run:
//   FAIL route documentation: ... route docblock has undocumented routes
//   got array ( 0 => 'DELETE /mcp', 1 => 'GET /mcp' )
// Uses the test's own docblock extraction regexes. Exits non-zero while missing.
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
$source = file_get_contents( $root . '/includes/class-rest-controller.php' );
preg_match( '#/\*\*(.*?)\*/#s', $source, $docblock );
preg_match_all( '#^\s*\*\s+-\s+(GET|POST|PUT|PATCH|DELETE)\s+(\S+)#m', $docblock[1], $rows, PREG_SET_ORDER );
$documented = array();
foreach ( $rows as $row ) {
	$documented[] = $row[1] . ' ' . $row[2];
}
$missing = array_values( array_diff( $registered, $documented ) );
if ( $missing ) {
	fwrite( STDERR, 'FAIL: registered but missing from route docblock: ' . implode( ', ', $missing ) . "\n" );
	exit( 1 );
}
echo 'ok: ' . implode( ', ', $registered ) . " documented in route docblock\n";
