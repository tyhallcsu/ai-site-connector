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

/**
 * tools/list as the current user, keyed by tool name.
 *
 * @return array
 */
function asc_it_listed_tools() {
	$res   = asc_it_mcp( 'tools/list' );
	$tools = array();
	foreach ( $res['result']['tools'] as $tool ) {
		$tools[ $tool['name'] ] = $tool;
	}
	return $tools;
}

asc_it(
	'mcp tools/list: tools the caller cannot use are flagged, dry-run-only tools say so, and hiding them is opt-in (API-19)',
	function () {
		$admin = asc_it_listed_tools();
		asc_assert_same( true, $admin['wp_self_test']['_meta']['ai-site-connector/allowed'], 'admin self-test allowed' );
		asc_assert( 0 !== strpos( $admin['wp_self_test']['description'], 'UNAVAILABLE' ), 'admin self-test flagged' );

		$editor = asc_it_user( 'editor' );
		try {
			asc_it_as_user(
				$editor,
				function () {
					$tools = asc_it_listed_tools();
					// Admin-only route: refused by the WordPress capability check.
					asc_assert_same( false, $tools['wp_self_test']['_meta']['ai-site-connector/allowed'], 'editor self-test flag' );
					asc_assert_same( 'wp_cap', $tools['wp_self_test']['_meta']['ai-site-connector/reason'], 'editor self-test reason' );
					asc_assert_same( 0, strpos( $tools['wp_self_test']['description'], 'UNAVAILABLE' ), 'editor self-test description' );
					// Permission off by default: refused by the tool gate.
					asc_assert_same( false, $tools['wp_create_post']['_meta']['ai-site-connector/allowed'], 'create_post flag' );
					asc_assert_same( 'write_content:whitelist_off', $tools['wp_create_post']['_meta']['ai-site-connector/reason'], 'create_post reason' );
					// Dry runs still work without write_content.
					asc_assert_same( true, $tools['wp_update_content']['_meta']['ai-site-connector/allowed'], 'update_content allowed' );
					asc_assert_same( true, $tools['wp_update_content']['_meta']['ai-site-connector/dry_run_only'], 'update_content dry_run_only' );
					asc_assert_same( 0, strpos( $tools['wp_update_content']['description'], 'DRY RUNS ONLY' ), 'update_content description' );
					asc_assert_same( true, $tools['wp_list_posts']['_meta']['ai-site-connector/allowed'], 'list_posts allowed' );
					asc_assert_same( true, $tools['wp_whoami']['_meta']['ai-site-connector/allowed'], 'whoami allowed' );

					// The flag predicts the real outcome.
					asc_assert( asc_it_mcp_call( 'wp_self_test' )['is_error'], 'flagged self-test was not refused' );
					asc_assert( ! asc_it_mcp_call( 'wp_whoami' )['is_error'], 'allowed whoami was refused' );

					// Opt-in: hide what cannot be used; tools/call still knows the tool.
					$hidden = asc_it_with_filter(
						'ai_site_connector_mcp_list_unavailable_tools',
						'__return_false',
						function () {
							return asc_it_listed_tools();
						}
					);
					asc_assert( ! isset( $hidden['wp_self_test'] ) && ! isset( $hidden['wp_create_post'] ), 'unavailable tools still listed' );
					asc_assert( isset( $hidden['wp_update_content'], $hidden['wp_list_posts'] ), 'usable tools were hidden' );
					$call = asc_it_mcp( 'tools/call', array( 'name' => 'wp_self_test', 'arguments' => (object) array() ) );
					asc_assert( ! isset( $call['error'] ) && ! empty( $call['result']['isError'] ), 'hidden tool became unknown to tools/call' );
				}
			);
		} finally {
			asc_it_delete_user( $editor );
		}

		$subscriber = asc_it_user( 'subscriber' );
		try {
			asc_it_as_user(
				$subscriber,
				function () {
					$tools = asc_it_listed_tools();
					asc_assert_same( false, $tools['wp_list_posts']['_meta']['ai-site-connector/allowed'], 'subscriber list_posts' );
					asc_assert_same( false, $tools['wp_update_content']['_meta']['ai-site-connector/allowed'], 'subscriber update_content (no edit_posts)' );
					asc_assert_same( true, $tools['wp_health']['_meta']['ai-site-connector/allowed'], 'subscriber health' );
				}
			);
		} finally {
			asc_it_delete_user( $subscriber );
		}
	}
);

asc_it(
	'read_content off: tools/list and GET /tools refuse the content-editing tools whose dry runs need it (R23QA-01)',
	function () {
		$tools = array(
			'update_content'         => 'wp_update_content',
			'edit_block'             => 'wp_edit_block',
			'search_replace_content' => 'wp_search_replace_content',
			'batch_update_content'   => 'wp_batch_update_content',
			'trash_content'          => 'wp_trash_content',
			'update_media_metadata'  => 'wp_update_media_metadata',
		);
		$by_rest = function () {
			$out = array();
			foreach ( asc_it_rest( 'GET', '/tools' )->get_data()['tools'] as $tool ) {
				$out[ $tool['name'] ] = $tool;
			}
			return $out;
		};

		// Both switches off: dry runs are refused too, so nothing is usable.
		asc_it_with_permissions(
			array(
				'read_content'  => false,
				'write_content' => false,
				'upload_media'  => false,
			),
			function () use ( $tools, $by_rest ) {
				$listed = asc_it_listed_tools();
				$rest   = $by_rest();
				foreach ( $tools as $name => $mcp ) {
					asc_assert_same( false, $listed[ $mcp ]['_meta']['ai-site-connector/allowed'], "{$mcp} allowed" );
					asc_assert_same( 'read_content:whitelist_off', $listed[ $mcp ]['_meta']['ai-site-connector/reason'], "{$mcp} reason" );
					asc_assert_same( 0, strpos( $listed[ $mcp ]['description'], 'UNAVAILABLE' ), "{$mcp} description" );
					asc_assert_same( false, $rest[ $name ]['allowed'], "GET /tools {$name} allowed" );
					asc_assert_same( false, $rest[ $name ]['dry_run_only'], "GET /tools {$name} dry_run_only" );
				}
				// The flag predicts the real outcome: a dry run is refused.
				$post = asc_it_post( array( 'post_title' => 'ASC IT r23qa01' ) );
				try {
					$call = asc_it_mcp_call(
						'wp_update_content',
						array(
							'post_id' => $post,
							'changes' => array( 'title' => 'x' ),
						)
					);
					asc_assert( $call['is_error'], 'flagged update_content dry run was not refused' );
				} finally {
					wp_delete_post( $post, true );
				}
			}
		);

		// write_content on, read_content off: real runs work, the batch never does.
		asc_it_with_permissions(
			array(
				'read_content'  => false,
				'write_content' => true,
			),
			function () use ( $by_rest ) {
				$listed = asc_it_listed_tools();
				$rest   = $by_rest();
				asc_assert_same( true, $listed['wp_update_content']['_meta']['ai-site-connector/allowed'], 'update_content allowed for real runs' );
				asc_assert( empty( $listed['wp_update_content']['_meta']['ai-site-connector/dry_run_only'] ), 'update_content dry_run_only' );
				asc_assert_same( false, $listed['wp_batch_update_content']['_meta']['ai-site-connector/allowed'], 'batch allowed without read_content' );
				asc_assert_same( 'read_content:whitelist_off', $rest['batch_update_content']['reason'], 'GET /tools batch reason' );
			}
		);
	}
);
