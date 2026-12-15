<?php
/**
 * Plugin Name: AI Site Connector site guard
 * Description: Enforces AI Site Connector per-password site allowlists on sites where the connector is not active. Installed by AI Site Connector on multisite; safe to keep after the connector is removed.
 * Version:     1
 *
 * This file is the template AI_Site_Connector_App_Password_Meta copies to
 * wp-content/mu-plugins/ai-site-connector-site-guard.php (D3). Must-use
 * plugins load on every site of the network, including sites where the
 * connector is not active or that were created while it was not loaded, so
 * a password limited to some sites is refused everywhere else. Where the
 * connector runs, its own check answers instead.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'ai_site_connector_site_guard_check' ) ) {
	/**
	 * Refuse an Application Password outside its site allowlist.
	 *
	 * @param WP_Error|mixed $error Errors collected for this authentication.
	 * @param WP_User|mixed  $user  User the password belongs to.
	 * @param array|mixed    $item  Core password record.
	 * @return void
	 */
	function ai_site_connector_site_guard_check( $error, $user, $item ) {
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! is_multisite() ) {
			return;
		}
		if ( ! ( $error instanceof WP_Error ) || ! ( $user instanceof WP_User ) || ! is_array( $item ) || empty( $item['uuid'] ) ) {
			return;
		}
		$extras = get_user_meta( (int) $user->ID, 'ai_site_connector_app_password_extras', true );
		$uuid   = (string) $item['uuid'];
		if ( ! is_array( $extras ) || ! isset( $extras[ $uuid ]['blog_ids'] ) || ! is_array( $extras[ $uuid ]['blog_ids'] ) || array() === $extras[ $uuid ]['blog_ids'] ) {
			return;
		}
		if ( in_array( (int) get_current_blog_id(), array_map( 'intval', $extras[ $uuid ]['blog_ids'] ), true ) ) {
			return;
		}
		$error->add(
			'rest_forbidden_site',
			__( 'This Application Password is not allowed on this site.', 'ai-site-connector' ),
			array( 'status' => 403 )
		);
	}

	add_action( 'wp_authenticate_application_password_errors', 'ai_site_connector_site_guard_check', 10, 3 );
}
