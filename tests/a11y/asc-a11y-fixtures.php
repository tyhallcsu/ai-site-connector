<?php
/**
 * Plugin Name: AI Site Connector a11y fixtures (test only)
 * Description: Installed as a must-use plugin by tests/runtime-smoke.sh when ASC_A11Y=1. Never shipped.
 *
 * Gives the axe gate (tests/a11y/admin-a11y.mjs) deterministic pages:
 *
 * - R5UX-04: outbound HTTP to anything but this site is answered with an
 *   error at once, so the Overview, Connection, Diagnostics and Onboarding
 *   tabs never wait on GitHub or another host. Loopback requests to the
 *   site itself still go out (php -S runs with PHP_CLI_SERVER_WORKERS, so
 *   they do not deadlock) and exercise the real code path.
 * - R5UX-05: ?asc_a11y_flash=<key> on the plugin page queues one of the
 *   snapshot flash fixtures (tests/admin-snapshots/flashes.php) for the
 *   current administrator, so the page renders the post-action state: the
 *   connection pack with its format tabs, the preflight result, and each
 *   notice type.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable -- Test fixture copied into a disposable site, never loaded by the plugin.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( false !== $pre || ! $host || 0 === strcasecmp( (string) $host, (string) $site ) ) {
			return $pre;
		}
		return new WP_Error( 'asc_a11y_offline', 'Outbound HTTP is disabled in the accessibility test site.' );
	},
	1,
	3
);

add_action(
	'admin_init',
	static function () {
		if ( empty( $_GET['asc_a11y_flash'] ) || empty( $_GET['page'] ) || ! class_exists( 'AI_Site_Connector_Admin_Page' ) ) {
			return;
		}
		if ( AI_Site_Connector_Admin_Page::PAGE_SLUG !== $_GET['page'] || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		require_once __DIR__ . '/asc-a11y/flashes.php';
		$flashes = asc_snapshot_flashes( '00000000-0000-4000-8000-000000000000' );
		$key     = sanitize_key( wp_unslash( $_GET['asc_a11y_flash'] ) );
		if ( ! isset( $flashes[ $key ] ) ) {
			wp_die( 'Unknown asc_a11y_flash fixture.', '', array( 'response' => 400 ) );
		}
		list( $msg, $type, $extra ) = $flashes[ $key ];
		// Drop any flash left by an earlier visit, then queue this one.
		AI_Site_Connector_Admin_Page::consume_flash_public();
		AI_Site_Connector_Admin_Page::flash_public( $msg, $type, $extra );
	}
);
