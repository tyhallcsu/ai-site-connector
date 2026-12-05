<?php
/**
 * Self-updater against real WordPress HTTP: GitHub responses are faked with
 * pre_http_request, so these cases cover the release check, its caching,
 * the requirements WordPress is told about, what is sent to GitHub and the
 * SHA-256 check on the package download (download_url()).
 *
 * The in-plugin "Update now" flow (handle_run_update, #44 reactivation) is
 * exercised end to end by tests/zip-upgrade-smoke.sh, because it replaces
 * the installed plugin and exits.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Run $fn with GitHub faked: $routes maps URL => array( code, body, headers ).
 * A streamed request (download_url) gets the body written to its file.
 * Unrouted URLs fail like an unreachable host. Returns array( result, requests ).
 */
function asc_it_with_fake_github( array $routes, $fn ) {
	$requests = array();
	$fake     = static function ( $preempt, $args, $url ) use ( $routes, &$requests ) {
		$requests[] = array(
			'url'        => $url,
			'user-agent' => isset( $args['user-agent'] ) ? $args['user-agent'] : '',
		);
		if ( ! isset( $routes[ $url ] ) ) {
			return new WP_Error( 'http_request_failed', 'unrouted test URL' );
		}
		list( $code, $body, $headers ) = array_pad( $routes[ $url ], 3, array() );
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body );
		}
		return array(
			'headers'  => $headers,
			'body'     => ! empty( $args['stream'] ) ? '' : $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => ! empty( $args['stream'] ) ? $args['filename'] : null,
		);
	};
	$key  = AI_Site_Connector_Updater::TRANSIENT_KEY;
	$prev = get_site_transient( $key );
	delete_site_transient( $key );
	add_filter( 'pre_http_request', $fake, 10, 3 );
	try {
		$result = $fn();
	} finally {
		remove_filter( 'pre_http_request', $fake, 10 );
		if ( false === $prev ) {
			delete_site_transient( $key );
		} else {
			set_site_transient( $key, $prev, HOUR_IN_SECONDS );
		}
	}
	return array( $result, $requests );
}

function asc_it_fake_release( $version, $assets = null ) {
	$dl = AI_Site_Connector_Updater::DOWNLOAD_BASE . 'v' . $version . '/';
	if ( null === $assets ) {
		$assets = array(
			array(
				'name'                 => 'ai-site-connector-v' . $version . '.zip',
				'browser_download_url' => $dl . 'ai-site-connector-v' . $version . '.zip',
			),
			array(
				'name'                 => 'ai-site-connector-v' . $version . '.zip.sha256',
				'browser_download_url' => $dl . 'ai-site-connector-v' . $version . '.zip.sha256',
			),
		);
	}
	return wp_json_encode(
		array(
			'tag_name'     => 'v' . $version,
			'body'         => 'Fake release for the integration suite.',
			'published_at' => '2026-12-01T00:00:00Z',
			'prerelease'   => false,
			'html_url'     => 'https://github.com/tyhallcsu/ai-site-connector/releases/tag/v' . $version,
			'zipball_url'  => AI_Site_Connector_Updater::API_BASE . 'zipball/v' . $version,
			'assets'       => $assets,
		)
	);
}

asc_it(
	'updater: a newer release is offered with its own readme requirements and no site URL is sent (QA-03, QA-05, COMPAT-11)',
	function () {
		$routes = array(
			AI_Site_Connector_Updater::API_BASE . 'releases/latest' => array( 200, asc_it_fake_release( '99.0.0' ) ),
			AI_Site_Connector_Updater::RAW_BASE . 'v99.0.0/readme.txt' => array( 200, "=== AI Site Connector ===\nRequires at least: 6.1\nTested up to: 7.9\nRequires PHP: 8.4\nStable tag: 99.0.0\n\n== Description ==\nx\n" ),
		);
		list( $result, $requests ) = asc_it_with_fake_github(
			$routes,
			function () {
				$remote = AI_Site_Connector_Updater::ensure_check();
				$offer  = AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
				return array( $remote, $offer );
			}
		);
		list( $remote, $offer ) = $result;
		asc_assert( is_array( $remote ) && '99.0.0' === $remote['version'], 'release not parsed: ' . wp_json_encode( $remote ) );
		$item = $offer->response[ AI_SITE_CONNECTOR_BASENAME ];
		asc_assert_same( '8.4', $item->requires_php, 'requires_php offered to WordPress' );
		asc_assert_same( '6.1', $item->requires, 'requires offered to WordPress' );
		asc_assert_same( '7.9', $item->tested, 'tested offered to WordPress' );
		asc_assert_same( AI_Site_Connector_Updater::DOWNLOAD_BASE . 'v99.0.0/ai-site-connector-v99.0.0.zip', $item->package, 'package is the release ZIP' );
		asc_assert_same( 2, count( $requests ), 'requests made' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( $requests as $r ) {
			asc_assert_same( 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION, $r['user-agent'], 'User-Agent for ' . $r['url'] );
			asc_assert( '' === $host || false === strpos( $r['user-agent'], $host ), 'site host sent to GitHub' );
		}
	}
);

asc_it(
	'updater: failed checks are cached for ERROR_TTL with their reason and not retried (QA-02, QA-05)',
	function () {
		$latest = AI_Site_Connector_Updater::API_BASE . 'releases/latest';
		$cases  = array(
			'rate_limited'   => array( 403, '{"message":"API rate limit exceeded"}', array( 'x-ratelimit-remaining' => '0' ) ),
			'http_500'       => array( 500, '' ),
			'no_release_zip' => array( 200, asc_it_fake_release( '99.0.0', array() ) ),
		);
		foreach ( $cases as $code => $route ) {
			list( $result, $requests ) = asc_it_with_fake_github(
				array( $latest => $route ),
				function () {
					$first   = AI_Site_Connector_Updater::ensure_check();
					$error   = AI_Site_Connector_Updater::cached_error();
					$timeout = (int) get_site_option( '_site_transient_timeout_' . AI_Site_Connector_Updater::TRANSIENT_KEY );
					$second  = AI_Site_Connector_Updater::ensure_check();
					return array( $first, $error, $timeout, $second );
				}
			);
			list( $first, $error, $timeout, $second ) = $result;
			asc_assert( null === $first && null === $second, $code . ': a failed check returned a release' );
			asc_assert_same( $code, is_array( $error ) ? $error['error'] : null, $code . ': cached error code' );
			if ( $timeout > 0 ) {
				asc_assert( $timeout <= time() + AI_Site_Connector_Updater::ERROR_TTL + 5, $code . ': error cached longer than ERROR_TTL' );
			}
			asc_assert_same( 1, count( $requests ), $code . ': the cached error did not stop a second request' );
		}
	}
);

asc_it(
	'updater: the package download is checked against the published SHA-256 (QA-01)',
	function () {
		$zip    = AI_Site_Connector_Updater::DOWNLOAD_BASE . 'v99.0.0/ai-site-connector-v99.0.0.zip';
		$good   = 'PK integration fake package';
		$routes = array(
			$zip             => array( 200, $good ),
			$zip . '.sha256' => array( 200, hash( 'sha256', $good ) . "  ai-site-connector-v99.0.0.zip\n" ),
		);
		list( $file ) = asc_it_with_fake_github(
			$routes,
			function () use ( $zip ) {
				return AI_Site_Connector_Updater::verify_package( false, $zip );
			}
		);
		asc_assert( is_string( $file ) && file_exists( $file ), 'verified package not returned: ' . ( is_wp_error( $file ) ? $file->get_error_code() : wp_json_encode( $file ) ) );
		asc_assert_same( $good, file_get_contents( $file ), 'package contents' );
		wp_delete_file( $file );

		$routes[ $zip ] = array( 200, 'PK tampered package' );
		list( $bad, $requests ) = asc_it_with_fake_github(
			$routes,
			function () use ( $zip ) {
				return AI_Site_Connector_Updater::verify_package( false, $zip );
			}
		);
		asc_assert( is_wp_error( $bad ) && 'ai_site_connector_checksum_mismatch' === $bad->get_error_code(), 'tampered package accepted' );
		foreach ( $requests as $r ) {
			asc_assert_same( 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION, $r['user-agent'], 'download User-Agent for ' . $r['url'] );
		}

		unset( $routes[ $zip . '.sha256' ] );
		list( $missing, $requests ) = asc_it_with_fake_github(
			$routes,
			function () use ( $zip ) {
				return AI_Site_Connector_Updater::verify_package( false, $zip );
			}
		);
		asc_assert( is_wp_error( $missing ) && 'ai_site_connector_checksum_unavailable' === $missing->get_error_code(), 'package without a checksum accepted' );
		asc_assert_same( array( $zip . '.sha256' ), wp_list_pluck( $requests, 'url' ), 'package downloaded although its checksum was unavailable' );

		asc_assert_same( false, AI_Site_Connector_Updater::verify_package( false, 'https://downloads.wordpress.org/plugin/hello-dolly.zip' ), 'another plugin package was intercepted' );
	}
);
