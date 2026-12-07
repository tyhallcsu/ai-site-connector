<?php
// D2: the PR's new integration case "route documentation: every registered
// operation appears in OpenAPI, README tables and route docblock" requires
// every registered connector operation in the class-rest-controller.php
// docblock. POST /media/upload and POST /media/metadata are registered but
// absent, so that case (and the integration suite / CI) fails.
// Uses the test's own docblock extraction regexes. Exits non-zero while missing.
$root   = dirname( __DIR__, 2 );
$source = file_get_contents( $root . '/includes/class-rest-controller.php' );
// Registered operations with a literal path + literal method in this file.
preg_match_all( "#register_rest_route\(\s*\\\$ns,\s*'([^']+)',\s*array\(\s*'methods'\s*=>\s*'(GET|POST|PUT|PATCH|DELETE)'#s", $source, $m, PREG_SET_ORDER );
$registered = array();
foreach ( $m as $r ) {
	$path = preg_replace( '/\(\?P<([a-zA-Z_][a-zA-Z0-9_]*)>[^)]+\)/', '{$1}', $r[1] );
	$registered[] = $r[2] . ' ' . $path;
}
if ( count( $registered ) < 10 ) { fwrite( STDERR, "setup: route extraction found too few routes\n" ); exit( 2 ); }
// Same extraction as tests/integration/test-route-documentation.php.
preg_match( '#/\*\*(.*?)\*/#s', $source, $docblock );
preg_match_all( '#^\s*\*\s+-\s+(GET|POST|PUT|PATCH|DELETE)\s+(\S+)#m', $docblock[1], $rows, PREG_SET_ORDER );
$documented = array();
foreach ( $rows as $row ) {
	$documented[] = $row[1] . ' ' . preg_replace( '/<([a-zA-Z_][a-zA-Z0-9_]*)>/', '{$1}', $row[2] );
}
$missing = array_values( array_diff( array_unique( $registered ), $documented ) );
if ( $missing ) {
	fwrite( STDERR, 'FAIL: registered but missing from route docblock: ' . implode( ', ', $missing ) . "\n" );
	exit( 1 );
}
echo 'ok: ' . count( $registered ) . " literal registrations documented\n";
