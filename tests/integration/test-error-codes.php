<?php
/**
 * HTTP error aliases cover validation/gates; MCP keeps the same vocabulary.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'errors: HTTP alias filter preserves validation detail and scopes itself to connector routes',
	function () {
		$request = new WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/export/media-manifest' );
		$request->set_param( 'limit', 5001 );
		$response = asc_it_response( rest_do_request( $request ) );
		// rest_post_dispatch belongs to HTTP serving, not in-process dispatch.
		$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
		$data = $response->get_data();
		asc_assert_same( 'rest_invalid_param', $data['code'], 'legacy code retained' );
		asc_assert_same( 'ai_site_connector_invalid_param', $data['data']['canonical_code'], 'canonical alias' );
		asc_assert( isset( $data['data']['params']['limit'] ), 'validation detail retained' );
		$core = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$raw = new WP_REST_Response( array( 'code' => 'rest_forbidden', 'data' => array( 'status' => 403 ) ), 403 );
		$before = $raw->get_data();
		asc_assert_same( $before, apply_filters( 'rest_post_dispatch', $raw, rest_get_server(), $core )->get_data(), 'core routes untouched' );
		$spec = AI_Site_Connector_OpenAPI::generate();
		asc_assert_same( AI_Site_Connector_Errors::ALIASES, $spec['x-error-code-aliases'], 'OpenAPI catalog' );
	}
);

asc_it(
	'errors: MCP tool errors retain legacy code and add canonical alias',
	function () {
		$method = new ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'checked_data' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		}
		foreach ( array(
			new WP_Error( 'rest_forbidden_scope', 'Synthetic scope error', array( 'status' => 403 ) ),
			new WP_REST_Response( array( 'code' => 'rest_forbidden_scope', 'message' => 'Synthetic scope error' ), 403 ),
		) as $result ) {
			try {
				$method->invoke( null, $result );
				asc_assert( false, 'expected MCP tool error' );
			} catch ( AI_Site_Connector_MCP_Tool_Error $error ) {
				$payload = $error->payload;
				asc_assert_same( 'rest_forbidden_scope', $payload['code'], 'legacy MCP code' );
				asc_assert_same( 'ai_site_connector_forbidden_scope', $payload['canonical_code'], 'canonical MCP code' );
				asc_assert_same( 403, $payload['status'], 'status preserved' );
			}
		}
	}
);
