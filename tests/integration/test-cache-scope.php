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

asc_it(
	'cache: agent purges are limited to one per cooldown window and answer 429 with Retry-After (SEC2-17)',
	function () {
		$permissions = get_option( 'ai_site_connector_tool_permissions', array() );
		update_option( 'ai_site_connector_tool_permissions', array_merge( $permissions, array( 'purge_cache' => true ) ) );
		$params   = array( 'object' => false, 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => false, 'siteground' => false, 'super_cache' => false, 'breeze' => false, 'nginx_helper' => false, 'kinsta' => false, 'wp_engine' => false );
		$cooldown = static function () {
			return 30;
		};
		delete_transient( AI_Site_Connector_Cache::COOLDOWN_TRANSIENT );
		add_filter( 'ai_site_connector_cache_purge_cooldown', $cooldown, 20 );
		try {
			asc_assert_same( 200, asc_it_rest( 'POST', '/cache/purge', $params )->get_status(), 'first purge' );
			$second = asc_it_rest( 'POST', '/cache/purge', $params );
			asc_assert_same( 429, $second->get_status(), 'second purge inside the cooldown' );
			asc_assert_same( 'ai_site_connector_rate_limited', $second->get_data()['code'], 'cooldown error code' );
			$headers = $second->get_headers();
			asc_assert( isset( $headers['Retry-After'] ) && (int) $headers['Retry-After'] >= 1, 'Retry-After missing' );
			$mcp = asc_it_mcp_call( 'wp_purge_cache', $params );
			asc_assert( $mcp['is_error'], 'MCP purge bypassed the cooldown' );
			asc_assert_same( 429, $mcp['data']['status'], 'MCP cooldown status' );
		} finally {
			remove_filter( 'ai_site_connector_cache_purge_cooldown', $cooldown, 20 );
			delete_transient( AI_Site_Connector_Cache::COOLDOWN_TRANSIENT );
			update_option( 'ai_site_connector_tool_permissions', $permissions );
		}
	}
);
