<?php
/**
 * Cache backend safety through the real REST dispatch path.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'cache: REST preserves persistent object cache unless a full flush is explicitly requested',
	function () {
		$previous = wp_using_ext_object_cache();
		$permissions = get_option( 'ai_site_connector_tool_permissions', array() );
		update_option( 'ai_site_connector_tool_permissions', array_merge( $permissions, array( 'purge_cache' => true ) ) );
		$params = array( 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => false );
		try {
			// Use the disposable site's core cache with a persistent-backend flag.
			wp_using_ext_object_cache( true );
			$response = asc_it_rest( 'POST', '/cache/purge', $params );
			asc_assert_same( 200, $response->get_status(), 'cache route status' );
			$report = $response->get_data();
			asc_assert( ! in_array( 'object_cache', $report['purged'], true ), 'persistent backend globally flushed by default' );
			asc_assert( ! empty( $report['warnings'] ), 'preserved persistent entries must be reported' );
			$params['object_global'] = true;
			$report = asc_it_rest( 'POST', '/cache/purge', $params )->get_data();
			asc_assert( in_array( 'object_cache', $report['purged'], true ), 'explicit full-flush opt-in ignored' );
		} finally {
			// WP < 6.1 leaves the global null without a drop-in, and passing
			// null is a no-op; a stuck true disables WP_Query result caching.
			wp_using_ext_object_cache( (bool) $previous );
			update_option( 'ai_site_connector_tool_permissions', $permissions );
		}
	}
);
