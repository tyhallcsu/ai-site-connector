<?php
/**
 * Every registered plugin operation is present in all route references.
 *
 * @package AI_Site_Connector_Tests
 */

/** Normalize registry patterns and human-facing placeholders to OpenAPI paths. */
function asc_it_documented_route_path( $path ) {
	$path = preg_replace( '/\(\?P<([a-zA-Z_][a-zA-Z0-9_]*)>[^)]+\)/', '{$1}', $path );
	return preg_replace( '/<([a-zA-Z_][a-zA-Z0-9_]*)>/', '{$1}', $path );
}

/**
 * Return missing method/path pairs for each independently maintained reference.
 * The README and FEATURES keys are absent when README.md or docs/FEATURES.md is
 * not in the plugin directory: the release ZIP omits both, and the source-tree
 * runtime smoke still checks them.
 */
function asc_it_route_documentation_missing( $spec ) {
	$prefix     = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/';
	$registered = array();
	foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
		if ( 0 !== strpos( $route, $prefix ) ) {
			continue;
		}
		$path = asc_it_documented_route_path( substr( $route, strlen( $prefix ) - 1 ) );
		foreach ( $handlers as $handler ) {
			foreach ( isset( $handler['methods'] ) ? $handler['methods'] : array() as $method => $enabled ) {
				// WordPress supplies HEAD/OPTIONS without separate plugin operations.
				if ( $enabled && ! in_array( $method, array( 'HEAD', 'OPTIONS' ), true ) ) {
					$registered[] = $method . ' ' . $path;
				}
			}
		}
	}
	$registered = array_values( array_unique( $registered ) );
	sort( $registered );
	asc_assert( count( $registered ) > 20, 'registered operation inventory is unexpectedly empty' );

	$documented = array( 'OpenAPI' => array(), 'route docblock' => array() );
	foreach ( $spec['paths'] as $path => $operations ) {
		foreach ( $operations as $method => $operation ) {
			$documented['OpenAPI'][] = strtoupper( $method ) . ' ' . $path;
		}
	}
	$root = dirname( __DIR__, 2 );
	if ( is_file( $root . '/README.md' ) ) {
		$documented['README'] = array();
		preg_match_all( '/^\|\s*`(GET|POST|PUT|PATCH|DELETE)\s+([^`]+)`\s*\|/m', file_get_contents( $root . '/README.md' ), $rows, PREG_SET_ORDER );
		foreach ( $rows as $row ) {
			$documented['README'][] = $row[1] . ' ' . asc_it_documented_route_path( $row[2] );
		}
	} else {
		static $noticed = false;
		if ( ! $noticed ) {
			echo "  SKIP route documentation: README.md is not in the plugin directory (installed release ZIP); README tables not checked\n";
			$noticed = true;
		}
	}
	// The generated parity matrix and "other routes" table (API-38).
	if ( is_file( $root . '/docs/FEATURES.md' ) ) {
		$documented['FEATURES'] = array();
		preg_match_all( '/^\|\s*`(GET|POST|PUT|PATCH|DELETE)\s+([^`]+)`\s*\|/m', file_get_contents( $root . '/docs/FEATURES.md' ), $rows, PREG_SET_ORDER );
		foreach ( $rows as $row ) {
			$documented['FEATURES'][] = $row[1] . ' ' . asc_it_documented_route_path( $row[2] );
		}
	} else {
		static $features_noticed = false;
		if ( ! $features_noticed ) {
			echo "  SKIP route documentation: docs/FEATURES.md is not in the plugin directory (installed release ZIP); its tables are not checked\n";
			$features_noticed = true;
		}
	}
	$source = file_get_contents( $root . '/includes/class-rest-controller.php' );
	preg_match( '#/\*\*(.*?)\*/#s', $source, $docblock );
	preg_match_all( '#^\s*\*\s+-\s+(GET|POST|PUT|PATCH|DELETE)\s+(\S+)#m', $docblock[1], $rows, PREG_SET_ORDER );
	foreach ( $rows as $row ) {
		$documented['route docblock'][] = $row[1] . ' ' . asc_it_documented_route_path( $row[2] );
	}
	$missing = array();
	foreach ( $documented as $name => $operations ) {
		$missing[ $name ] = array_values( array_diff( $registered, $operations ) );
	}
	return $missing;
}

asc_it(
	'route documentation: every registered operation appears in OpenAPI, README tables and route docblock',
	function () {
		foreach ( asc_it_route_documentation_missing( AI_Site_Connector_OpenAPI::generate() ) as $name => $missing ) {
			asc_assert_same( array(), $missing, $name . ' has undocumented routes' );
		}
	}
);

asc_it(
	'route documentation: a new undocumented operation fails each reference check',
	function () {
		$route = '/asc-it-undocumented/(?P<id>\d+)';
		// A temporary rest_endpoints entry: WordPress has no unregister_rest_route(),
		// and a leaked registration would break the surface-parity test.
		$add = static function ( $endpoints ) use ( $route ) {
			$endpoints[ '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . $route ] = array(
				array(
					'methods'             => 'GET, POST',
					'callback'            => '__return_empty_array',
					'permission_callback' => '__return_true',
				),
			);
			return $endpoints;
		};
		add_filter( 'rest_endpoints', $add );
		try {
			$spec     = AI_Site_Connector_OpenAPI::generate();
			$expected = array( 'GET /asc-it-undocumented/{id}', 'POST /asc-it-undocumented/{id}' );
			$missing  = asc_it_route_documentation_missing( $spec );
			asc_assert_same( array(), $missing['OpenAPI'], 'live OpenAPI did not include the new operation' );
			if ( isset( $missing['README'] ) ) {
				asc_assert_same( $expected, $missing['README'], 'README drift escaped detection' );
			}
			if ( isset( $missing['FEATURES'] ) ) {
				asc_assert_same( $expected, $missing['FEATURES'], 'FEATURES.md drift escaped detection' );
			}
			asc_assert_same( $expected, $missing['route docblock'], 'docblock drift escaped detection' );
			unset( $spec['paths']['/asc-it-undocumented/{id}']['post'] );
			$missing = asc_it_route_documentation_missing( $spec );
			asc_assert_same( array( 'POST /asc-it-undocumented/{id}' ), $missing['OpenAPI'], 'OpenAPI method drift escaped detection' );
		} finally {
			remove_filter( 'rest_endpoints', $add );
		}
	}
);
