<?php
/**
 * OpenAPI path parameters (#120): every {template} variable has exactly one
 * required `in: path` parameter; other arguments stay in the query.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'openapi: template variables are required path parameters; others stay in the query (#120)',
	function () {
		$doc = AI_Site_Connector_OpenAPI::generate();
		asc_assert( isset( $doc['paths']['/content/snapshots/{id}'] ), 'snapshot route missing from the document' );

		$templated = 0;
		foreach ( $doc['paths'] as $path => $operations ) {
			preg_match_all( '/\{([^}]+)\}/', $path, $vars );
			foreach ( $operations as $method => $op ) {
				$params      = isset( $op['parameters'] ) ? $op['parameters'] : array();
				$path_params = array();
				foreach ( $params as $p ) {
					if ( 'path' === $p['in'] ) {
						asc_assert( true === $p['required'], "{$method} {$path}: path parameter {$p['name']} not required" );
						$path_params[] = $p['name'];
					}
				}
				sort( $path_params );
				$expected = $vars[1];
				sort( $expected );
				asc_assert_same( $expected, $path_params, "{$method} {$path}: path parameters" );
				if ( $expected ) {
					++$templated;
				}
			}
		}
		asc_assert( $templated >= 1, 'no templated operations were checked' );

		$inventory = $doc['paths']['/export/content-inventory']['get']['parameters'];
		$limit     = wp_list_filter( $inventory, array( 'name' => 'limit' ) );
		asc_assert_same( 'query', reset( $limit )['in'], 'query arguments stay in the query' );
	}
);

asc_it(
	'openapi: POST arguments are a JSON requestBody, never query parameters (API-14)',
	function () {
		$doc = AI_Site_Connector_OpenAPI::generate();
		$op  = $doc['paths']['/content/update']['post'];
		asc_assert( ! isset( $op['parameters'] ), '/content/update still has parameters: ' . wp_json_encode( isset( $op['parameters'] ) ? $op['parameters'] : null ) );
		$schema = $op['requestBody']['content']['application/json']['schema'];
		asc_assert_same( 'object', $schema['properties']['changes']['type'], 'changes is an object in the body' );
		asc_assert_same( array( 'post_id', 'changes' ), $schema['required'], 'required body fields' );
		asc_assert_same( true, $op['requestBody']['required'], 'requestBody required' );

		foreach ( $doc['paths'] as $path => $operations ) {
			foreach ( $operations as $method => $operation ) {
				foreach ( isset( $operation['parameters'] ) ? $operation['parameters'] : array() as $param ) {
					asc_assert( 'query' !== $param['in'] || ! in_array( $method, array( 'post', 'put', 'patch' ), true ), "{$method} {$path}: {$param['name']} is a query parameter" );
					asc_assert( ! isset( $param['schema']['type'] ) || 'object' !== $param['schema']['type'], "{$method} {$path}: object parameter {$param['name']} outside a body" );
				}
			}
		}
		// GET arguments stay in the query.
		$audit = wp_list_pluck( $doc['paths']['/media/audit']['get']['parameters'], 'in', 'name' );
		asc_assert_same( 'query', $audit['limit'], 'GET limit stays in the query' );
	}
);

asc_it(
	'openapi: every operation has a unique operationId, a summary and documented responses (API-15)',
	function () {
		$doc = AI_Site_Connector_OpenAPI::generate();
		$ids = array();
		foreach ( $doc['paths'] as $path => $operations ) {
			foreach ( $operations as $method => $op ) {
				asc_assert( isset( $op['operationId'] ) && 1 === preg_match( '/^[a-z][a-z0-9_]*$/', $op['operationId'] ), "{$method} {$path}: bad operationId" );
				asc_assert( ! isset( $ids[ $op['operationId'] ] ), "{$method} {$path}: duplicate operationId {$op['operationId']}" );
				$ids[ $op['operationId'] ] = true;
				asc_assert( '' !== trim( (string) $op['summary'] ), "{$method} {$path}: empty summary" );
				foreach ( array( '200', '400', '401', '403', '404', '429', '503' ) as $code ) {
					asc_assert( isset( $op['responses'][ $code ] ), "{$method} {$path}: no {$code} response" );
				}
			}
		}
		foreach ( AI_Site_Connector_OpenAPI::ERROR_RESPONSES as $name ) {
			asc_assert( isset( $doc['components']['responses'][ $name ] ), "components.responses.{$name} missing" );
		}

		// Tools carry their catalog name, summary and response schema.
		$update = $doc['paths']['/content/update']['post'];
		asc_assert_same( 'update_content', $update['operationId'], 'update_content operationId' );
		asc_assert_same( 'boolean', $update['responses']['200']['content']['application/json']['schema']['properties']['applied']['type'], 'update_content response schema' );
		$inventory = $doc['paths']['/export/content-inventory']['get']['responses']['200']['content']['application/json']['schema'];
		asc_assert_same( true, $inventory['properties']['next_offset']['nullable'], 'null types become nullable (OpenAPI 3.0)' );
		asc_assert_same( 'integer', $inventory['properties']['next_offset']['type'], 'nullable integer type' );
		asc_assert_same( array(), $doc['paths']['/health']['get']['security'], 'public route needs no auth' );
		asc_assert( ! isset( $update['security'] ), 'authenticated route overrides security' );
		$snap = wp_list_pluck( $doc['paths']['/content/snapshots/{id}']['get']['parameters'], 'schema', 'name' );
		asc_assert_same( 'integer', $snap['id']['type'], 'numeric path variable type' );
	}
);
