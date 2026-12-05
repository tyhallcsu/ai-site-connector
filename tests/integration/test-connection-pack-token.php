<?php
/**
 * One-time connection-pack links: link-preview-safe GET (SEC-05),
 * single-use POST, expiry and audit rows (QA-12), uninstall purge (SEC-10).
 *
 * @package AI_Site_Connector_Tests
 */

function asc_it_pack_fixture() {
	return array(
		'site_url'             => 'https://example.com',
		'username'             => 'asc_it_pack_user',
		'application_password' => 'TEST_FAKE_KEY',
	);
}

function asc_it_pack_request( $method, $token ) {
	return asc_it_response( rest_do_request( new WP_REST_Request( $method, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/connection-pack/' . $token ) ) );
}

function asc_it_pack_audit_count( $action, $uuid ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ai_site_connector_log WHERE action = %s AND message LIKE %s", $action, '%' . $wpdb->esc_like( $uuid ) . '%' ) );
}

asc_it(
	'connection-pack link: GET shows a landing page and never consumes; POST downloads once (SEC-05)',
	function () {
		$token = AI_Site_Connector_Connection_Pack_Token::mint( 1, 'uuid-asc-it-sec05', asc_it_pack_fixture() );

		// A link-preview bot (or the recipient) opens the URL twice.
		foreach ( array( 1, 2 ) as $attempt ) {
			$get = asc_it_pack_request( 'GET', $token );
			asc_assert_same( 200, $get->get_status(), "GET #{$attempt} status" );
			$data = $get->get_data();
			asc_assert_same( 'ready', $data['status'], "GET #{$attempt} landing status" );
			asc_assert( false === strpos( wp_json_encode( $data ), 'TEST_FAKE_KEY' ), "GET #{$attempt} leaked the password" );
			asc_assert( false !== stripos( $data['html'], '<form method="post"' ), "GET #{$attempt} page has no POST form" );
			asc_assert( false !== strpos( $data['html'], esc_url( AI_Site_Connector_Connection_Pack_Token::build_url( $token ) ) ), "GET #{$attempt} form does not post back to the link" );
			$headers = $get->get_headers();
			asc_assert( 0 === strpos( $headers['Content-Type'], 'text/html' ), "GET #{$attempt} is not served as HTML" );
			asc_assert( false !== strpos( $headers['Cache-Control'], 'no-store' ), "GET #{$attempt} is cacheable" );
			asc_assert( AI_Site_Connector_Connection_Pack_Token::is_pending( $token ), "GET #{$attempt} consumed the token" );
		}

		// The REST server prints the landing page as HTML, not JSON.
		ob_start();
		$served = AI_Site_Connector_REST_Controller::serve_pack_landing_html( false, $get );
		$out    = ob_get_clean();
		asc_assert( true === $served && 0 === strpos( $out, '<!DOCTYPE html>' ), 'landing page not printed as HTML' );
		$json = new WP_REST_Response( array( 'html' => 'x' ), 200 );
		asc_assert( false === AI_Site_Connector_REST_Controller::serve_pack_landing_html( false, $json ), 'HTML filter hijacked an unmarked response' );

		$post = asc_it_pack_request( 'POST', $token );
		asc_assert_same( 200, $post->get_status(), 'POST status' );
		asc_assert_same( asc_it_pack_fixture(), $post->get_data(), 'POST returned the pack' );
		asc_assert( false !== strpos( (string) $post->get_headers()['Content-Disposition'], 'attachment' ), 'POST is not a download' );
	}
);
