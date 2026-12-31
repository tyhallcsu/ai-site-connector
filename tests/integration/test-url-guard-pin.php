<?php
/**
 * DNS-rebinding pin (SEC-03) under the real WordPress HTTP stack (SEC2-25):
 * http_api_curl must fire through core's Requests/cURL transport and carry
 * the pin, and a request that never reaches cURL must fail closed (SEC2-04).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'url guard: http_api_curl fires through the bundled Requests transport and the pin is applied (SEC2-25)',
	function () {
		// Port 9 is outside the default port policy (R5SEC-11); allow it here.
		$ports = static function ( $allowed ) {
			$allowed[] = 9;
			return $allowed;
		};
		if ( '' !== AI_Site_Connector_Url_Guard::pinning_unavailable_reason( 'http://asc-pin-test.invalid:9/' ) ) {
			// Without cURL the guard must refuse hostname fetches outright.
			add_filter( 'ai_site_connector_allowed_ports', $ports );
			try {
				$res = AI_Site_Connector_Url_Guard::request( 'GET', 'http://asc-pin-test.invalid:9/', array( 'timeout' => 2 ), 'test' );
			} finally {
				remove_filter( 'ai_site_connector_allowed_ports', $ports );
			}
			asc_assert( is_wp_error( $res ) && 'asc_url_pin_unavailable' === $res->get_error_code(), 'no-cURL host fetched by hostname' );
			return;
		}

		$seen    = array();
		$observe = static function ( $handle, $args, $url ) use ( &$seen ) {
			$seen[] = array(
				'url'     => $url,
				'applied' => AI_Site_Connector_Url_Guard::pin_applied(),
			);
		};
		$resolve = static function ( $ips, $host ) {
			return 'asc-pin-test.invalid' === $host ? array( '1.1.1.1' ) : $ips;
		};
		add_action( 'http_api_curl', $observe, 11, 3 );
		add_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve, 10, 2 );
		add_filter( 'ai_site_connector_allowed_ports', $ports );
		try {
			// Port 9 (discard) on the pinned public IP: the request fails fast
			// or times out, but cURL never tries to resolve the .invalid host.
			$res = AI_Site_Connector_Url_Guard::request( 'GET', 'http://asc-pin-test.invalid:9/', array( 'timeout' => 2 ), 'test' );
		} finally {
			remove_action( 'http_api_curl', $observe, 11 );
			remove_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve, 10 );
			remove_filter( 'ai_site_connector_allowed_ports', $ports );
		}

		asc_assert_same( 1, count( $seen ), 'http_api_curl did not fire exactly once under core Requests' );
		asc_assert( $seen[0]['applied'], 'pin was not applied to the cURL handle' );
		asc_assert( ! is_wp_error( $res ) || 'asc_url_pin_unavailable' !== $res->get_error_code(), 'applied pin reported as missing' );
		if ( is_wp_error( $res ) ) {
			asc_assert( false === stripos( $res->get_error_message(), 'resolve host' ), 'cURL resolved the hostname itself instead of using the pin: ' . $res->get_error_message() );
		}
		asc_assert( null === AI_Site_Connector_Url_Guard::current_pin(), 'pin left behind' );
		asc_assert( false === has_action( 'http_api_curl', array( 'AI_Site_Connector_Url_Guard', 'pin_curl_handle' ) ), 'pin hook left attached' );
	}
);

asc_it(
	'url guard: a response that never went through cURL is discarded (SEC2-04)',
	function () {
		$resolve = static function ( $ips, $host ) {
			return 'asc-pin-test.invalid' === $host ? array( '1.1.1.1' ) : $ips;
		};
		// Stands in for a non-cURL transport (fsockopen/streams): a response
		// arrives without core ever firing http_api_curl.
		$other_transport = static function () {
			return array(
				'headers'  => array(),
				'body'     => 'SECRET',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve, 10, 2 );
		add_filter( 'pre_http_request', $other_transport, 10, 3 );
		try {
			$res = AI_Site_Connector_Url_Guard::request( 'GET', 'http://asc-pin-test.invalid/', array(), 'test' );
		} finally {
			remove_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve, 10 );
			remove_filter( 'pre_http_request', $other_transport, 10 );
		}
		asc_assert( is_wp_error( $res ), 'unpinned response returned to the caller' );
		asc_assert_same( 'asc_url_pin_unavailable', $res->get_error_code(), 'error code' );
		asc_assert_same( 'pin_not_applied', $res->get_error_data()['reason'], 'reason' );

		// And a forced "no cURL" refuses before anything is sent.
		$sent  = 0;
		$count = static function ( $pre ) use ( &$sent ) {
			++$sent;
			return $pre;
		};
		$no_curl = static function () {
			return 'no_curl';
		};
		add_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve, 10, 2 );
		add_filter( 'ai_site_connector_url_guard_pinning_unavailable', $no_curl );
		add_filter( 'pre_http_request', $count );
		try {
			$res = AI_Site_Connector_Url_Guard::request( 'GET', 'http://asc-pin-test.invalid/', array(), 'test' );
		} finally {
			remove_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve, 10 );
			remove_filter( 'ai_site_connector_url_guard_pinning_unavailable', $no_curl );
			remove_filter( 'pre_http_request', $count );
		}
		asc_assert( is_wp_error( $res ) && 'no_curl' === $res->get_error_data()['reason'], 'no-cURL fetch not refused' );
		asc_assert_same( 0, $sent, 'a request was sent without a pin' );
	}
);

asc_it(
	'url guard: the host cURL connects to is the pinned host, and rewritten hosts are never sent (R58SEC-01)',
	function () {
		$ports = static function ( $allowed ) {
			$allowed[] = 9;
			return $allowed;
		};
		// Every spelling "resolves" to a public address, as an attacker's DNS
		// server could answer for the raw label.
		$resolve = static function () {
			return array( '1.1.1.1' );
		};
		$pinnable = '' === AI_Site_Connector_Url_Guard::pinning_unavailable_reason( 'http://asc-pin-test.invalid:9/' );
		$seen     = array();
		$observe  = static function ( $handle ) use ( &$seen ) {
			$pin    = AI_Site_Connector_Url_Guard::current_pin();
			$seen[] = array(
				// The URL core gave cURL, after Requests normalised it.
				'curl_host' => wp_parse_url( (string) curl_getinfo( $handle, CURLINFO_EFFECTIVE_URL ), PHP_URL_HOST ), // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
				'pin_host'  => null === $pin ? null : strtolower( $pin['host'] ),
				'applied'   => AI_Site_Connector_Url_Guard::pin_applied(),
			);
		};
		add_action( 'http_api_curl', $observe, 11 );
		add_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve );
		add_filter( 'ai_site_connector_allowed_ports', $ports );
		try {
			foreach ( array( "\u{fc}.asc-pin-test.invalid", '%61.asc-pin-test.invalid', '%C3%BC.asc-pin-test.invalid', '127.1' ) as $host ) {
				$res = AI_Site_Connector_Url_Guard::request( 'GET', 'http://' . $host . ':9/', array( 'timeout' => 1 ), 'test' );
				asc_assert( is_wp_error( $res ), $host . ' was fetched' );
				asc_assert_same( 'asc_url_invalid', $res->get_error_code(), $host . ' error code' );
				asc_assert_same( 'host_not_canonical', $res->get_error_data()['reason'], $host . ' reason' );
			}
			foreach ( array( '-x.asc-pin-test.invalid:9' => 'host_not_canonical', 'asc-pin-test.invalid:9x' => 'port_not_canonical' ) as $authority => $reason ) {
				$res = AI_Site_Connector_Url_Guard::request( 'GET', 'http://' . $authority . '/', array( 'timeout' => 1 ), 'test' );
				asc_assert( is_wp_error( $res ), $authority . ' was fetched' );
				asc_assert_same( 'asc_url_invalid', $res->get_error_code(), $authority . ' error code' );
				asc_assert_same( $reason, $res->get_error_data()['reason'], $authority . ' reason' );
			}
			asc_assert_same( array(), $seen, 'a rewritten host reached cURL' );

			if ( $pinnable ) {
				foreach ( array( 'xn--tda.asc-pin-test.invalid', 'ASC-Pin_Test.invalid' ) as $host ) {
					$seen = array();
					AI_Site_Connector_Url_Guard::request( 'GET', 'http://' . $host . ':9/', array( 'timeout' => 1 ), 'test' );
					asc_assert_same( 1, count( $seen ), $host . ' did not reach cURL once' );
					asc_assert_same( strtolower( $host ), strtolower( (string) $seen[0]['curl_host'] ), $host . ' effective host' );
					asc_assert_same( $seen[0]['pin_host'], strtolower( (string) $seen[0]['curl_host'] ), $host . ' effective host is not the pinned host' );
					asc_assert( $seen[0]['applied'], $host . ' pin not applied' );
				}
			}
		} finally {
			remove_action( 'http_api_curl', $observe, 11 );
			remove_filter( 'ai_site_connector_url_guard_pre_resolve', $resolve );
			remove_filter( 'ai_site_connector_allowed_ports', $ports );
		}
	}
);
