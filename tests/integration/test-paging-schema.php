<?php
/**
 * Paging limits must agree in REST, OpenAPI and MCP's shared tool catalog.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'paging: schemas advertise and enforce the service bounds',
	function () {
		$spec    = AI_Site_Connector_OpenAPI::generate();
		$catalog = array_column( AI_Site_Connector_REST_Controller::tools_catalog(), null, 'route' );
		$cases   = array(
			'/export/media-manifest'    => array( 1000, 5000, true, true ),
			'/export/recent-changes'    => array( 50, 500, false, false ),
			'/export/content-inventory' => array( 100, 500, true, true ),
			'/media/audit'              => array( 100, 500, true, true ),
			'/content/broken-links'     => array( 50, 200, true, true ),
			'/terms'                    => array( 100, 500, false, true ),
			'/diagnostics/redirects'     => array( 500, 1000, false, true ),
		);
		foreach ( $cases as $route => $bounds ) {
			$expected = AI_Site_Connector_REST_Controller::paging_args( ...$bounds );
			$params   = array_column( $spec['paths'][ $route ]['get']['parameters'], null, 'name' );
			foreach ( $expected as $name => $schema ) {
				$mcp = $catalog[ $route ]['input_schema']['properties'][ $name ];
				ksort( $schema );
				ksort( $mcp );
				asc_assert_same( $schema, $mcp, $route . ' MCP ' . $name );
				if ( isset( $schema['description'] ) ) {
					asc_assert_same( $schema['description'], $params[ $name ]['description'], 'shared cursor description' );
					unset( $schema['description'] );
				}
				// OpenAPI may emit schema keywords in a different order.
				$openapi = $params[ $name ]['schema'];
				ksort( $openapi );
				asc_assert_same( $schema, $openapi, $route . ' OpenAPI ' . $name );
			}
			foreach ( array( 0, $bounds[1] + 1 ) as $limit ) {
				$params = array( 'limit' => $limit );
				if ( '/terms' === $route ) {
					$params['taxonomy'] = 'category';
				}
				asc_assert_same( 400, asc_it_rest( 'GET', $route, $params )->get_status(), $route . ' rejects out-of-bounds limit' );
			}
			if ( $bounds[3] ) {
				asc_assert_same( 400, asc_it_rest( 'GET', $route, array( 'offset' => -1, 'taxonomy' => 'category' ) )->get_status(), $route . ' rejects negative offset' );
			}
			if ( $bounds[2] ) {
				asc_assert_same( 400, asc_it_rest( 'GET', $route, array( 'after_id' => -1 ) )->get_status(), $route . ' rejects negative cursor' );
			}
		}
	}
);
