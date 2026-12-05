<?php
/**
 * GET /tools catalog contract.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'tools catalog: every input_schema encodes as a JSON Schema object, never [] (API-13)',
	function () {
		$res = asc_it_rest( 'GET', '/tools' );
		asc_assert_same( 200, $res->get_status(), '/tools status' );
		// Round-trip through JSON exactly as a client receives it.
		$json = json_decode( (string) wp_json_encode( $res->get_data() ) );
		asc_assert( is_object( $json ) && is_array( $json->tools ) && count( $json->tools ) > 0, '/tools returned no tools' );
		foreach ( $json->tools as $tool ) {
			asc_assert( is_object( $tool->input_schema ), "{$tool->name}: input_schema is not a JSON object" );
			asc_assert_same( 'object', isset( $tool->input_schema->type ) ? $tool->input_schema->type : null, "{$tool->name}: input_schema.type" );
			asc_assert( isset( $tool->input_schema->properties ) && is_object( $tool->input_schema->properties ), "{$tool->name}: input_schema.properties is not an object" );
			asc_assert( is_object( $tool->output_schema ), "{$tool->name}: output_schema is not a JSON object" );
		}
	}
);
