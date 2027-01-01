<?php
/**
 * PHPUnit bootstrap — loads Composer autoload + wp-mock + WP function stubs.
 *
 * Stubs are defined here once so tests can require_once the production
 * class file without WordPress installed. Each stub is function_exists-
 * guarded so wp-mock or the real WP function (in integration mode) wins
 * when present.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'AI_SITE_CONNECTOR_VERSION' ) ) {
	// QA-31: track the shipped plugin version, never a hard-coded copy.
	$asc_plugin_main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/ai-site-connector.php' );
	if ( ! preg_match( "/define\\(\\s*'AI_SITE_CONNECTOR_VERSION',\\s*'([^']+)'\\s*\\)/", $asc_plugin_main, $asc_version_match ) ) {
		fwrite( STDERR, "Could not read AI_SITE_CONNECTOR_VERSION from ai-site-connector.php.\n" );
		exit( 1 );
	}
	define( 'AI_SITE_CONNECTOR_VERSION', $asc_version_match[1] );
	unset( $asc_plugin_main, $asc_version_match );
}
if ( ! defined( 'AI_SITE_CONNECTOR_REST_NAMESPACE' ) ) {
	define( 'AI_SITE_CONNECTOR_REST_NAMESPACE', 'ai-site-connector/v1' );
}
if ( ! defined( 'AI_SITE_CONNECTOR_OPERATOR_ROLE' ) ) {
	define( 'AI_SITE_CONNECTOR_OPERATOR_ROLE', 'ai_site_operator' );
}
if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
if ( ! is_file( $autoload ) ) {
	fwrite( STDERR, "Run `composer install` first.\n" );
	exit( 1 );
}
require_once $autoload;

// Patchwork lets WP_Mock::userFunction() override a function that already
// exists (such as a stub below). Without it the mock is silently ignored and
// the stub runs instead.
WP_Mock::setUsePatchwork( true );
WP_Mock::bootstrap();

// Stubs live in their own file, loaded after Patchwork, so they are
// instrumented and redefinable (see stubs.php).
require_once __DIR__ . '/stubs.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-params.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-paging.php';

// QAL-11: the admin page delegates to per-tab classes in includes/admin/.
// The plugin bootstrap requires them; tests that load only
// class-admin-page.php get them on demand.
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'AI_Site_Connector_Admin_' ) || 'AI_Site_Connector_Admin_Page' === $class ) {
			return;
		}
		$file = dirname( __DIR__, 2 ) . '/includes/admin/class-admin-' . str_replace( '_', '-', strtolower( substr( $class, strlen( 'AI_Site_Connector_Admin_' ) ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

require_once dirname( __DIR__, 2 ) . '/includes/class-errors.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-request-id.php';
