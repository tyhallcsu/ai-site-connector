<?php
/**
 * Multisite connection-pack token purge (SEC-10): on a network,
 * set_site_transient() writes to sitemeta, which uninstall must sweep.
 *
 * Run by the CI "Multisite activation" job with `wp eval-file`.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
if ( ! is_multisite() ) {
	WP_CLI::error( 'Run this against a multisite install.' );
}

global $wpdb;
$asc_ms_count = static function () use ( $wpdb ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", '%' . $wpdb->esc_like( AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE ) . '%' ) );
};

AI_Site_Connector_Connection_Pack_Token::mint( 1, 'uuid-asc-ms-sec10', array( 'application_password' => 'TEST_FAKE_KEY' ) );
if ( $asc_ms_count() < 1 ) {
	WP_CLI::error( 'FAIL fixture: pack token not stored in sitemeta' );
}
WP_CLI::log( 'ok   pack token stored in sitemeta' );

AI_Site_Connector_Connection_Pack_Token::purge_all();
if ( 0 !== $asc_ms_count() ) {
	WP_CLI::error( 'FAIL purge_all() left pack tokens in sitemeta' );
}
WP_CLI::success( 'purge_all() removes network pack tokens from sitemeta.' );
