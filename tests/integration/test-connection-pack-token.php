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

asc_it(
	'connection-pack token: single use, 410 after use and after expiry, audit rows (QA-12)',
	function () {
		$uuid  = 'uuid-asc-it-qa12-' . wp_generate_password( 6, false );
		$token = AI_Site_Connector_Connection_Pack_Token::mint( 1, $uuid, asc_it_pack_fixture() );
		asc_assert( (bool) preg_match( '/^[A-Za-z0-9]{48}$/', $token ), 'token shape' );
		asc_assert_same( 1, asc_it_pack_audit_count( 'pack_download_token_minted', $uuid ), 'mint audit row' );

		// Only a hash of the token is stored.
		global $wpdb;
		$key = AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE . hash( 'sha256', $token );
		asc_assert( false !== get_site_transient( $key ), 'pack stored under the hashed key' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( $token ) . '%' ) );
		asc_assert_same( 0, $raw, 'plaintext token stored in an option name' );

		$first = AI_Site_Connector_Connection_Pack_Token::consume( $token );
		asc_assert_same( asc_it_pack_fixture(), $first, 'first consume returns the pack' );
		asc_assert_same( 1, asc_it_pack_audit_count( 'connection_pack_downloaded', $uuid ), 'download audit row' );
		asc_assert( false === get_site_transient( $key ), 'transient survived consume' );

		$again = asc_it_pack_request( 'POST', $token );
		asc_assert_same( 410, $again->get_status(), 'second POST' );
		asc_assert_same( 'pack_token_invalid', $again->get_data()['code'], 'second POST error code' );
		asc_assert_same( 410, asc_it_pack_request( 'GET', $token )->get_status(), 'GET after use' );

		// R16UX-02: a second click on the landing page's Download button
		// (a browser form POST) gets the expired HTML page, not raw JSON.
		$browser = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/connection-pack/' . $token );
		$browser->set_header( 'Accept', 'text/html,application/xhtml+xml,*/*;q=0.8' );
		$page = asc_it_response( rest_do_request( $browser ) );
		asc_assert_same( 410, $page->get_status(), 'browser POST after use' );
		asc_assert( 0 === strpos( $page->get_headers()['Content-Type'], 'text/html' ), 'browser POST after use is not HTML' );
		asc_assert( false === stripos( $page->get_data()['html'], '<form' ), 'expired page still offers a Download button' );
		asc_assert( false === strpos( wp_json_encode( $page->get_data() ), 'TEST_FAKE_KEY' ), 'expired page leaked the password' );
		asc_assert( 1 === preg_match( '/<html\b[^>]*\blang="[^"]+"/', $page->get_data()['html'] ), 'R16UX-08: landing page has no lang attribute' );
		asc_assert_same( 1, asc_it_pack_audit_count( 'connection_pack_downloaded', $uuid ), 'a refused POST wrote a download row' );

		// Expiry: push the transient timeout into the past.
		$expired_uuid  = $uuid . '-expired';
		$expired_token = AI_Site_Connector_Connection_Pack_Token::mint( 1, $expired_uuid, asc_it_pack_fixture() );
		$expired_key   = AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE . hash( 'sha256', $expired_token );
		update_site_option( '_site_transient_timeout_' . $expired_key, time() - 10 );
		asc_assert( ! AI_Site_Connector_Connection_Pack_Token::is_pending( $expired_token ), 'expired token still pending' );
		asc_assert_same( 410, asc_it_pack_request( 'GET', $expired_token )->get_status(), 'GET on an expired token' );
		asc_assert_same( 410, asc_it_pack_request( 'POST', $expired_token )->get_status(), 'POST on an expired token' );
		asc_assert_same( 0, asc_it_pack_audit_count( 'connection_pack_downloaded', $expired_uuid ), 'expired token logged a download' );

		// Unknown and malformed tokens.
		asc_assert_same( 410, asc_it_pack_request( 'POST', str_repeat( 'A', 48 ) )->get_status(), 'unknown token' );
		asc_assert_same( 404, asc_it_pack_request( 'POST', 'not-a-token!' )->get_status(), 'malformed token does not match the route' );
	}
);

asc_it(
	'connection-pack token: purge_all removes stored packs and their timeouts (SEC-10)',
	function () {
		global $wpdb;
		$count = static function () use ( $wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE ) . '%' ) );
			if ( is_multisite() ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$n += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", '%' . $wpdb->esc_like( AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE ) . '%' ) );
			}
			return $n;
		};
		$token = AI_Site_Connector_Connection_Pack_Token::mint( 1, 'uuid-asc-it-sec10', asc_it_pack_fixture() );
		asc_assert( $count() >= 2, 'fixture: pack and timeout rows stored' );
		asc_assert( AI_Site_Connector_Connection_Pack_Token::purge_all() >= 2, 'purge_all reported no deletions' );
		asc_assert_same( 0, $count(), 'pack token rows left after purge_all' );
		wp_cache_delete( '_site_transient_' . AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE . hash( 'sha256', $token ), 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		asc_assert_same( 410, asc_it_pack_request( 'POST', $token )->get_status(), 'purged token still downloads' );
	}
);

asc_it(
	'connection-pack token: the stored row holds no plaintext password (SEC-11)',
	function () {
		global $wpdb;
		$token = AI_Site_Connector_Connection_Pack_Token::mint( 1, 'uuid-asc-it-sec11', asc_it_pack_fixture() );
		asc_assert( '' !== $token, 'mint failed: Secret_Box unavailable on this install' );
		$key = AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE . hash( 'sha256', $token );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_site_transient_' . $key ) );
		if ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$raw .= (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s", '_site_transient_' . $key ) );
		}
		$stored = get_site_transient( $key );
		asc_assert( is_array( $stored ) && ! isset( $stored['pack'] ) && ! empty( $stored['pack_sealed'] ), 'pack is not stored sealed' );
		asc_assert( false === strpos( $raw . serialize( $stored ), 'TEST_FAKE_KEY' ), 'plaintext password in the stored row' );
		asc_assert_same( asc_it_pack_fixture(), AI_Site_Connector_Connection_Pack_Token::consume( $token ), 'sealed pack does not round-trip' );
	}
);
