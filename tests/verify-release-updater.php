<?php
/**
 * Exercise the real updater parsers against downloaded public release data.
 *
 * Usage: php tests/verify-release-updater.php <download-directory> <tag>
 * The stubs provide WP_Error without installing WordPress or Composer.
 *
 * @package AI_Site_Connector_Tests
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
require_once __DIR__ . '/phpunit/stubs.php';
require_once dirname( __DIR__ ) . '/includes/class-updater.php';

try {
	$ai_site_connector_directory = $argv[1] ?? '';
	$ai_site_connector_tag       = $argv[2] ?? '';
	$ai_site_connector_metadata  = json_decode( file_get_contents( $ai_site_connector_directory . '/release.json' ), true, 512, JSON_THROW_ON_ERROR );
	$ai_site_connector_method    = new ReflectionMethod( AI_Site_Connector_Updater::class, 'parse_release' );
	if ( PHP_VERSION_ID < 80100 ) {
		$ai_site_connector_method->setAccessible( true );
	}
	$ai_site_connector_release = $ai_site_connector_method->invoke( null, $ai_site_connector_metadata );
	if ( is_wp_error( $ai_site_connector_release ) ) {
		throw new RuntimeException( 'Updater rejected release: ' . $ai_site_connector_release->get_error_code() );
	}
	if ( $ai_site_connector_release['tag'] !== $ai_site_connector_tag || $ai_site_connector_release['asset_name'] !== 'ai-site-connector-' . $ai_site_connector_tag . '.zip' ) {
		throw new RuntimeException( 'Updater selected the wrong release or asset.' );
	}
	$ai_site_connector_method = new ReflectionMethod( AI_Site_Connector_Updater::class, 'parse_readme' );
	if ( PHP_VERSION_ID < 80100 ) {
		$ai_site_connector_method->setAccessible( true );
	}
	$ai_site_connector_headers = $ai_site_connector_method->invoke( null, file_get_contents( $ai_site_connector_directory . '/readme.txt' ) )['headers'];
	if ( ( $ai_site_connector_headers['stable_tag'] ?? '' ) !== substr( $ai_site_connector_tag, 1 ) ) {
		throw new RuntimeException( 'Updater readme has the wrong stable tag.' );
	}
	foreach ( array( 'requires_at_least', 'requires_php', 'tested_up_to' ) as $ai_site_connector_header ) {
		if ( ! preg_match( '/^\d+(\.\d+){0,2}$/', $ai_site_connector_headers[ $ai_site_connector_header ] ?? '' ) ) {
			throw new RuntimeException( 'Updater readme is missing ' . $ai_site_connector_header );
		}
	}
	fwrite( STDOUT, "The updater accepted the public release metadata and requirements.\n" );
} catch ( Throwable $ai_site_connector_error ) {
	fwrite( STDERR, $ai_site_connector_error->getMessage() . "\n" );
	exit( 1 );
}
