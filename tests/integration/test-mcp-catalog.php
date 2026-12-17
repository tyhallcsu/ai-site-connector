<?php
/**
 * MCP catalog contract and write-tool guidance (#109). The tool set is
 * frozen here so removing or renaming a tool is a deliberate, visible
 * change; agents are pointed at the safe update tool without breaking the
 * legacy ones.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp catalog: tool names are unchanged and the legacy write tools point agents to wp_update_content (#109)',
	function () {
		$res   = asc_it_mcp( 'tools/list' );
		$tools = array();
		foreach ( $res['result']['tools'] as $tool ) {
			$tools[ $tool['name'] ] = $tool;
		}
		$names = array_keys( $tools );
		sort( $names );
		$expected = array(
			'wp_audit_log', 'wp_batch_update_content', 'wp_broken_links', 'wp_content_inventory', 'wp_create_post', 'wp_create_redirect', 'wp_delete_redirect', 'wp_edit_block', 'wp_export_bundle', 'wp_export_page',
			'wp_get_blocks', 'wp_get_post', 'wp_health', 'wp_list_block_parts', 'wp_list_blocks', 'wp_list_comments', 'wp_list_content_snapshots', 'wp_list_menus', 'wp_list_pages', 'wp_list_plugins',
			'wp_list_posts', 'wp_list_revisions', 'wp_list_taxonomies', 'wp_list_terms', 'wp_list_themes', 'wp_list_users', 'wp_media_audit', 'wp_media_duplicates', 'wp_media_manifest', 'wp_network_site',
			'wp_network_sites', 'wp_page_builder', 'wp_purge_cache', 'wp_recent_changes', 'wp_redirects', 'wp_resolve_url', 'wp_rest_routes',
			'wp_rollback_content', 'wp_search_replace_content', 'wp_self_test', 'wp_site_info', 'wp_site_manifest', 'wp_site_report', 'wp_trash_content', 'wp_update_content', 'wp_update_media_metadata',
			'wp_update_post', 'wp_upload_media', 'wp_upload_media_inline', 'wp_whoami',
		);
		// Present only while ACF / WooCommerce are active (API-26).
		if ( AI_Site_Connector_Integrations::acf_active() ) {
			$expected[] = 'wp_acf_fields';
		}
		if ( AI_Site_Connector_Integrations::woocommerce_active() ) {
			$expected[] = 'wp_woocommerce_products';
		}
		sort( $expected );
		asc_assert_same( $expected, $names, 'MCP tool names' );

		$update = $tools['wp_update_post']['description'];
		asc_assert( false !== strpos( $update, 'wp_update_content' ), 'wp_update_post does not name wp_update_content' );
		asc_assert( false !== strpos( $update, 'no rollback' ), 'wp_update_post does not say it cannot be rolled back' );
		asc_assert( false !== strpos( $tools['wp_create_post']['description'], 'wp_update_content' ), 'wp_create_post does not name wp_update_content' );

		$pack = array(
			'username'             => 'asc-it',
			'application_password' => 'synthetic',
			'rest_api_base'        => 'https://example.com/wp-json/',
		);
		$instructions = '';
		foreach ( AI_Site_Connector_Connection_Formats::all( $pack ) as $format ) {
			if ( 'agent_instructions' === $format['id'] ) {
				$instructions = $format['code'];
			}
		}
		asc_assert( false !== strpos( $instructions, 'wp_update_content' ), 'agent instructions do not name wp_update_content' );
		asc_assert( false !== strpos( $instructions, 'https://example.com/wp-json/ai-site-connector/v1/content/update' ), 'agent instructions lack the REST route' );
	}
);

asc_it(
	'mcp catalog: tools/list stays under its byte ceiling and reads the route map at most twice more than ping (R5API-30)',
	function () {
		// Live counterpart of the unit ceiling in
		// tests/phpunit/test-mcp-descriptions-r5api26.php. About 57 KB of
		// descriptors at 0.24.0; this ceiling also covers the per-credential
		// _meta and UNAVAILABLE / DRY RUNS ONLY prefixes and the optional
		// ACF / WooCommerce tools. tools/list is loaded into every agent's
		// context: raise it deliberately, never to fit a longer description.
		$max_bytes = 90000;

		// get_routes() applies rest_endpoints on every call, so counting the
		// filter counts route-map builds (R5API-02). Measure against ping so
		// the REST dispatch itself is not part of the budget, and drop the
		// per-request memo first so the list pays for a cold build.
		$count = function ( $method ) {
			$calls  = 0;
			$filter = function ( $endpoints ) use ( &$calls ) {
				++$calls;
				return $endpoints;
			};
			AI_Site_Connector_REST_Controller::reset_route_memo();
			$res = asc_it_with_filter(
				'rest_endpoints',
				$filter,
				function () use ( $method ) {
					return asc_it_mcp( $method );
				}
			);
			return array( $calls, $res );
		};

		list( $ping_calls ) = $count( 'ping' );
		list( $list_calls, $res ) = $count( 'tools/list' );
		asc_assert( isset( $res['result']['tools'] ) && count( $res['result']['tools'] ) > 40, 'tools/list returned no tools' );
		asc_assert(
			$list_calls - $ping_calls <= 2,
			sprintf( 'tools/list read the route map %d times (ping: %d); the per-request memo should keep it to one extra build', $list_calls, $ping_calls )
		);

		$bytes = strlen( (string) wp_json_encode( $res['result'] ) );
		asc_assert( $bytes <= $max_bytes, sprintf( 'tools/list is %d bytes, over the %d byte ceiling', $bytes, $max_bytes ) );
	}
);
