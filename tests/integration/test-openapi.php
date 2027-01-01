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
				// GET and DELETE /mcp always answer 405, so they document 405 instead of 200 (R18API-03).
				$success = ( '/mcp' === $path && 'post' !== $method ) ? '405' : '200';
				if ( '405' === $success ) {
					asc_assert( ! isset( $op['responses']['200'] ), "{$method} {$path}: documents 200 but always answers 405" );
				}
				foreach ( array( $success, '400', '401', '403', '404', '429', '503' ) as $code ) {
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

asc_it(
	'openapi: /mcp documents its JSON-RPC body and arg limits are copied (API-16)',
	function () {
		$doc    = AI_Site_Connector_OpenAPI::generate();
		$mcp    = $doc['paths']['/mcp']['post'];
		$schema = $mcp['requestBody']['content']['application/json']['schema'];
		asc_assert_same( array( 'jsonrpc', 'method' ), $schema['oneOf'][0]['required'], 'JSON-RPC required members' );
		asc_assert_same( 'array', $schema['oneOf'][1]['type'], 'batch body documented (R14API-03)' );
		foreach ( AI_Site_Connector_MCP_Server::METHODS as $method ) {
			asc_assert( false !== strpos( $mcp['description'], $method ), '/mcp description lists ' . $method );
		}
		asc_assert( false !== strpos( $mcp['responses']['403']['description'], 'asc_mcp_origin_forbidden' ), '/mcp: origin refusal documented' );
		asc_assert( isset( $mcp['responses']['202'] ), '/mcp: no 202 response' );
		asc_assert( ! isset( $doc['paths']['/mcp']['get']['requestBody'] ), 'GET /mcp has no body' );

		$search = $doc['paths']['/content/search-replace']['post']['requestBody']['content']['application/json']['schema']['properties'];
		asc_assert_same( AI_Site_Connector_Content_Search_Replace::MIN_SEARCH, $search['search']['minLength'], 'minLength' );
		asc_assert_same( AI_Site_Connector_Content_Search_Replace::MAX_STRING, $search['search']['maxLength'], 'maxLength' );
		asc_assert_same( AI_Site_Connector_Content_Search_Replace::MAX_LIMIT, $search['limit']['maximum'], 'maximum' );
		$rollback = $doc['paths']['/content/rollback']['post']['requestBody']['content']['application/json']['schema']['properties'];
		asc_assert( isset( $rollback['snapshot_id']['pattern'] ), 'snapshot_id pattern' );
	}
);

asc_it(
	'openapi: the snapshots route declares id as an integer argument (API-36)',
	function () {
		$routes = rest_get_server()->get_routes();
		$route  = $routes[ '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/content/snapshots/(?P<id>\\d+)' ];
		asc_assert_same( 'integer', $route[0]['args']['id']['type'], 'declared route arg' );
		$params = array_column( AI_Site_Connector_OpenAPI::generate()['paths']['/content/snapshots/{id}']['get']['parameters'], null, 'name' );
		asc_assert_same( 'integer', $params['id']['schema']['type'], 'path parameter type' );
		asc_assert_same( 'Post ID.', $params['id']['description'], 'path parameter description' );
	}
);

asc_it(
	'openapi: writes document the 409/413/422 they can return (R19API-02)',
	function () {
		$doc = AI_Site_Connector_OpenAPI::generate();
		foreach ( AI_Site_Connector_OpenAPI::EXTRA_ERROR_CODES as $key => $codes ) {
			list( $method, $path ) = explode( ' ', $key, 2 );
			$method                = strtolower( $method );
			asc_assert( isset( $doc['paths'][ $path ][ $method ] ), "{$key}: listed in EXTRA_ERROR_CODES but not a registered operation" );
			foreach ( $codes as $code ) {
				$name = AI_Site_Connector_OpenAPI::ERROR_RESPONSES[ $code ];
				asc_assert_same( '#/components/responses/' . $name, $doc['paths'][ $path ][ $method ]['responses'][ $code ]['$ref'], "{$key}: {$code}" );
			}
		}
		asc_assert( ! isset( $doc['paths']['/site-info']['get']['responses']['409'] ), 'reads do not document 409' );
		asc_assert( isset( $doc['paths']['/content/update']['post']['responses']['409'] ), 'content update documents the edit conflict' );
		asc_assert( isset( $doc['paths']['/media/upload']['post']['responses']['413'] ), 'media upload documents the size refusal' );
	}
);

asc_it(
	'openapi: spent pack links and refused file types answer a documented status (R59API-04)',
	function () {
		$doc   = AI_Site_Connector_OpenAPI::generate();
		$token = str_repeat( 'a', 32 );
		$calls = array(
			array( 'GET', '/connection-pack/{token}', '/connection-pack/' . $token, array(), '410' ),
			array( 'POST', '/connection-pack/{token}', '/connection-pack/' . $token, array(), '410' ),
			array(
				'POST',
				'/media/upload',
				'/media/upload',
				array( 'filename' => 'asc-it-r59api04.exe', 'data' => base64_encode( 'not an image' ) ),
				'415',
			),
		);
		asc_it_with_permissions(
			array( 'upload_media' => true ),
			static function () use ( $calls, $doc ) {
				foreach ( $calls as $call ) {
					list( $method, $path, $route, $params, $expected ) = $call;
					$res = asc_it_rest( $method, $route, $params );
					asc_assert_same( $expected, (string) $res->get_status(), "{$method} {$path}: " . wp_json_encode( $res->get_data() ) );
					asc_assert( isset( $doc['paths'][ $path ][ strtolower( $method ) ]['responses'][ $expected ] ), "{$method} {$path}: {$expected} is not documented" );
				}
			}
		);
		asc_assert( isset( $doc['paths']['/media/sideload']['post']['responses']['502'] ), 'sideload documents a failed download' );
		asc_assert( isset( $doc['paths']['/media/upload']['post']['responses']['501'] ), 'upload documents missing sodium' );
	}
);

asc_it(
	'openapi: routes driven into a 409 document it (R20QA-02)',
	function () {
		$doc    = AI_Site_Connector_OpenAPI::generate();
		$actor  = asc_it_user( 'administrator' );
		$target = asc_it_user( 'editor' );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $target, 'asc-it-r20qa02-expired' );
			asc_assert( is_array( $minted ), 'could not mint' );
			AI_Site_Connector_App_Password_Meta::set_expires_at( $target, $minted['uuid'], time() - HOUR_IN_SECONDS );

			$calls = array(
				'POST /redirects'                   => array( 'source' => '/asc-it-r20qa02', 'target' => '/b' ),
				'POST /redirects/delete'            => array( 'id' => 1 ),
				'POST /credentials/rotate-password' => array( 'user_id' => $target, 'uuid' => $minted['uuid'] ),
			);
			foreach ( $calls as $key => $params ) {
				list( $method, $path ) = explode( ' ', $key, 2 );
				// No redirect plugin is writable, so both redirect writes answer
				// 409 asc_redirect_no_plugin; the expired password answers 409
				// password_expired.
				$res = asc_it_as_user(
					$actor,
					static function () use ( $method, $path, $params ) {
						return asc_it_with_filter(
							'ai_site_connector_redirect_plugins',
							static function ( $candidates ) {
								return array_map( '__return_false', (array) $candidates );
							},
							static function () use ( $method, $path, $params ) {
								return asc_it_rest( $method, $path, $params );
							}
						);
					}
				);
				$status = (string) $res->get_status();
				asc_assert_same( '409', $status, "{$key}: " . wp_json_encode( $res->get_data() ) );
				asc_assert( isset( $doc['paths'][ $path ][ strtolower( $method ) ]['responses'][ $status ] ), "{$key}: answers {$status} but the OpenAPI operation does not document it" );
			}
		} finally {
			asc_it_delete_user( $target );
			asc_it_delete_user( $actor );
		}
	}
);

asc_it(
	'openapi: recent-changes documents cursor/has_more/next_cursor and /tools marks last_successful_request admin-only (R21API-01, R21SEC-03)',
	function () {
		$doc   = AI_Site_Connector_OpenAPI::generate();
		$op    = $doc['paths']['/export/recent-changes']['get'];
		$names = array_column( isset( $op['parameters'] ) ? $op['parameters'] : array(), 'name' );
		asc_assert( in_array( 'cursor', $names, true ), 'recent-changes cursor parameter missing' );
		$props = $op['responses']['200']['content']['application/json']['schema']['properties'];
		asc_assert( isset( $props['has_more'], $props['next_cursor'] ), 'recent-changes has_more/next_cursor not documented' );

		$tools = $doc['paths']['/tools']['get']['responses']['200']['content']['application/json']['schema'];
		asc_assert( ! in_array( 'last_successful_request', $tools['required'], true ), 'last_successful_request must be optional' );
		asc_assert( false !== strpos( $tools['properties']['last_successful_request']['description'], 'administrators' ), 'admin-only not documented' );
	}
);

asc_it(
	'openapi: array query params are comma-separated (explode=false) and the routes accept that form (R23API-01)',
	function () {
		$doc = AI_Site_Connector_OpenAPI::generate();
		foreach ( array( '/export/recent-changes' => 'post_types', '/diagnostics/page-builder' => 'post_ids' ) as $path => $name ) {
			$params = isset( $doc['paths'][ $path ]['get']['parameters'] ) ? $doc['paths'][ $path ]['get']['parameters'] : array();
			$param  = wp_list_filter( $params, array( 'name' => $name ) );
			asc_assert( ! empty( $param ), "{$path}: {$name} parameter missing" );
			$param = reset( $param );
			asc_assert_same( 'form', $param['style'], "{$path}: {$name} style" );
			asc_assert_same( false, $param['explode'], "{$path}: {$name} explode" );
		}

		$admin = asc_it_user( 'administrator' );
		$post  = asc_it_post( array( 'post_title' => 'ASC IT R23API-01 post' ) );
		$page  = asc_it_post( array( 'post_type' => 'page', 'post_title' => 'ASC IT R23API-01 page' ) );
		try {
			$res = asc_it_as_user(
				$admin,
				function () {
					return asc_it_rest( 'GET', '/export/recent-changes', array( 'post_types' => 'post,page', 'limit' => 500 ) );
				}
			);
			asc_assert_same( 200, $res->get_status(), 'status' );
			$ids = array_column( $res->get_data()['items'], 'id' );
			asc_assert( in_array( $post, $ids, true ), 'post missing from a comma-separated post_types list' );
			asc_assert( in_array( $page, $ids, true ), 'page missing from a comma-separated post_types list' );
		} finally {
			wp_delete_post( $post, true );
			wp_delete_post( $page, true );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'openapi: every array schema in the document declares items (R60API-01)',
	function () {
		// Decode as objects so {} and [] stay distinguishable.
		$doc     = json_decode( wp_json_encode( AI_Site_Connector_OpenAPI::generate() ) );
		$arrays  = 0;
		$missing = array();
		$walk    = static function ( $node, $at ) use ( &$walk, &$arrays, &$missing ) {
			if ( is_object( $node ) && isset( $node->type ) && 'array' === $node->type ) {
				++$arrays;
				if ( ! isset( $node->items ) || ! is_object( $node->items ) ) {
					$missing[] = $at;
				}
			}
			if ( is_object( $node ) || is_array( $node ) ) {
				foreach ( $node as $key => $child ) {
					$walk( $child, $at . '/' . $key );
				}
			}
		};
		$walk( $doc, '' );
		asc_assert( $arrays > 0, 'no array schemas were checked' );
		asc_assert_same( array(), $missing, 'array schemas without an items object' );
	}
);
