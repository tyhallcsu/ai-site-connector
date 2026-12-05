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
				$key = 'ai_site_connector_rest_reachable_' . md5( rest_url( 'wp/v2' ) . '|' . (int) apply_filters( 'ai_site_connector_loopback_sslverify', true ) );
				delete_transient( $key );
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
			foreach ( array( 0, 1 ) as $tls ) {
				delete_transient( 'ai_site_connector_rest_reachable_' . md5( rest_url( 'wp/v2' ) . '|' . $tls ) );
			}
		}
	}
);

asc_it(
	'loopback reachability: caches both outcomes and rejects WAF, auth and malformed responses (OPS-07)',
	function () {
		$index = '{"namespace":"wp/v2","routes":{}}';
		$cases = array(
			array( 200, $index, '', true ),
			array( 401, $index, '', false ),
			array( 403, $index, '', false ),
			array( 404, '{}', '', false ),
			array( 503, '{}', '', false ),
			array( 302, '', '', false ),
			array( 200, '<html>Challenge</html>', '', false ),
			array( 200, $index, 'challenge', false ),
			array( 200, '{"code":"denied"}', '', false ),
			array( 0, '', '', false ),
		);
		$key = 'ai_site_connector_rest_reachable_' . md5( rest_url( 'wp/v2' ) . '|1' );
		foreach ( $cases as $case ) {
			delete_transient( $key );
			$calls = 0;
			$http = static function ( $pre, $args, $url ) use ( $case, &$calls ) {
				++$calls;
				asc_assert_same( rest_url( 'wp/v2' ), $url, 'namespace URL' );
				asc_assert_same( true, $args['sslverify'], 'TLS verification retained' );
				asc_assert_same( 5, $args['timeout'], 'bounded timeout' );
				return 0 === $case[0] ? new WP_Error( 'http_request_failed', 'TLS failure' ) : array(
					'response' => array( 'code' => $case[0] ),
					'headers' => array( 'cf-mitigated' => $case[2] ),
					'body' => $case[1],
				);
			};
			add_filter( 'pre_http_request', $http, 10, 3 );
			try {
				asc_assert_same( $case[3], AI_Site_Connector_Plugin::rest_reachable(), 'first response classified' );
				asc_assert_same( $case[3], AI_Site_Connector_Plugin::rest_reachable(), 'cached response classified' );
				asc_assert_same( 1, $calls, 'second call used transient' );
				$ttl = (int) get_option( '_transient_timeout_' . $key ) - time();
				asc_assert( $ttl > 0 && $ttl <= 300, 'cache expires within five minutes' );
				delete_transient( $key );
				AI_Site_Connector_Plugin::rest_reachable();
				asc_assert_same( 2, $calls, 'expired/missing transient probes again' );
			} finally {
				remove_filter( 'pre_http_request', $http, 10 );
				delete_transient( $key );
			}
		}
	}
);
