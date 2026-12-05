<?php
/**
 * Host purge adapters through the real REST route and tool catalog.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'cache adapters: REST dispatch honors default-enabled and explicit-disabled host options',
	function () {
		$calls = 0;
		$purge = static function () use ( &$calls ) {
			++$calls;
		};
		$permissions = get_option( 'ai_site_connector_tool_permissions', array() );
		update_option( 'ai_site_connector_tool_permissions', array_merge( $permissions, array( 'purge_cache' => true ) ) );
		add_action( 'rt_nginx_helper_purge_all', $purge, 0 );
		$params = array( 'object' => false, 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => false, 'siteground' => false, 'super_cache' => false, 'breeze' => false, 'kinsta' => false, 'wp_engine' => false );
		try {
			$response = asc_it_rest( 'POST', '/cache/purge', $params );
			asc_assert_same( 200, $response->get_status(), 'cache route status' );
			asc_assert_same( 1, $calls, 'default-enabled Nginx adapter did not call priority-zero hook' );
			asc_assert( in_array( 'nginx_helper', $response->get_data()['purged'], true ), 'host not reported in purged layers' );
			$params['nginx_helper'] = false;
			$response = asc_it_rest( 'POST', '/cache/purge', $params );
			asc_assert_same( 1, $calls, 'explicit disabled adapter was invoked' );
			asc_assert_same( array(), $response->get_data()['purged'], 'disabled adapters reported as purged' );

			$catalog = AI_Site_Connector_REST_Controller::tools_catalog();
			$tool = null;
			foreach ( $catalog as $entry ) {
				if ( 'purge_cache' === $entry['name'] ) {
					$tool = $entry;
					break;
				}
			}
			asc_assert( is_array( $tool ), 'purge tool missing from catalog' );
			foreach ( array( 'siteground', 'super_cache', 'breeze', 'nginx_helper', 'kinsta', 'wp_engine' ) as $option ) {
				asc_assert_same( true, $tool['input_schema']['properties'][ $option ]['default'], $option . ' catalog default' );
			}
			asc_assert_same( false, $tool['input_schema']['properties']['object_global']['default'], 'full object-cache flush must be opt-in' );
		} finally {
			remove_action( 'rt_nginx_helper_purge_all', $purge, 0 );
			update_option( 'ai_site_connector_tool_permissions', $permissions );
		}
	}
);
