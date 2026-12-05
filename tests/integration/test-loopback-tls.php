<?php
/**
 * Both diagnostic loopbacks verify TLS unless explicitly overridden (SEC-14).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'loopback TLS: secure defaults, no automatic fallback, explicit filter override (SEC-14)',
	function () {
		$requests = array();
		$http     = static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = array( 'sslverify' => $args['sslverify'], 'url' => $url );
			return new WP_Error( 'http_request_failed', 'Certificate verification failed.' );
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		try {
			$run = static function () {
				asc_assert_same( false, AI_Site_Connector_Plugin::rest_reachable(), 'certificate failure must fail reachability' );
				$result = AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
				asc_assert_same( 'fail', $result['status'], 'certificate failure must fail credential probe' );
			};
			$run();
			asc_assert_same( array( true, true ), array_column( $requests, 'sslverify' ), 'TLS must be verified without retries' );
			asc_assert_same( array( rest_url( 'wp/v2' ), rest_url( 'wp/v2/users/me' ) ), array_column( $requests, 'url' ), 'both loopback URLs exercised' );
			$requests = array();
			asc_it_with_filter( 'ai_site_connector_loopback_sslverify', '__return_false', $run );
			asc_assert_same( array( false, false ), array_column( $requests, 'sslverify' ), 'explicit TLS opt-out must be honored by both loopbacks' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}
	}
);
