<?php
/**
 * Per-site activation on a network (COMPAT-06): a network activation sets
 * up every existing site, and a site created later is set up by
 * wp_initialize_site, without waiting for a first request on that site.
 *
 * Run by the CI "Multisite activation" job with `wp eval-file` on the main
 * site after `wp plugin activate --network`. The second site has never
 * served a request, so only activation can have set it up. The site this
 * test creates is deleted at the end.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
if ( ! is_multisite() ) {
	WP_CLI::error( 'Run this against a multisite install.' );
}

$asc_ss_check = static function ( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( 'FAIL ' . $message );
	}
	WP_CLI::log( 'ok   ' . $message );
};

$asc_ss_assert_site = static function ( $site_id, $label ) use ( $asc_ss_check ) {
	global $wpdb;
	switch_to_blog( (int) $site_id );
	try {
		$table = $wpdb->prefix . 'ai_site_connector_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		$asc_ss_check( $exists === $table, $label . ': audit log table exists' );
		$asc_ss_check( null !== get_role( AI_SITE_CONNECTOR_OPERATOR_ROLE ), $label . ': operator role exists' );
		$asc_ss_check( false !== wp_next_scheduled( AI_Site_Connector_Audit_Log::CRON_HOOK ), $label . ': prune cron scheduled' );
		$asc_ss_check( false !== get_option( AI_Site_Connector_Onboarding::OPTION, false ), $label . ': onboarding default seeded' );
	} finally {
		restore_current_blog();
	}
};

$asc_ss_check( is_plugin_active_for_network( AI_SITE_CONNECTOR_BASENAME ), 'network-activated at start' );

// 1. Every existing site was set up by the network activation.
foreach ( get_sites( array( 'fields' => 'ids', 'number' => 50 ) ) as $asc_ss_id ) {
	$asc_ss_assert_site( $asc_ss_id, 'site ' . $asc_ss_id );
}

// 2. A new site is set up as soon as it is created.
$asc_ss_new = wp_insert_site(
	array(
		'domain' => get_network()->domain,
		'path'   => '/asc-site-setup-test/',
		'title'  => 'ASC site setup test',
	)
);
$asc_ss_check( ! is_wp_error( $asc_ss_new ), 'created a new site' );
try {
	$asc_ss_assert_site( $asc_ss_new, 'new site ' . $asc_ss_new );
} finally {
	wp_delete_site( $asc_ss_new );
}

WP_CLI::success( 'Network activation and new sites get the per-site setup.' );
