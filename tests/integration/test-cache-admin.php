<?php
/**
 * Admin cache purge authorization with WordPress capabilities and nonces (QA-18).
 *
 * @package AI_Site_Connector_Tests
 */

/** Invoke the real handler while replacing terminal responses with exceptions. */
function asc_it_cache_admin_request( $nonce ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the harness request; the handler verifies the supplied test nonce.
	$previous = $_REQUEST;
	$_REQUEST[ AI_Site_Connector_Admin_Page::NONCE_FIELD ] = $nonce;
	$result = null;
	$die = static function () use ( &$result ) {
		return static function ( $message ) use ( &$result ) {
			$result = array( 'kind' => 'die', 'message' => $message );
			throw new RuntimeException( 'asc_cache_admin_response' );
		};
	};
	$redirect = static function ( $location, $status = 302 ) use ( &$result ) {
		$result = array( 'kind' => 'redirect', 'location' => (string) $location, 'status' => (int) $status );
		throw new RuntimeException( 'asc_cache_admin_response' );
	};
	add_filter( 'wp_die_handler', $die );
	// Earliest priority: capture the handler's target before any other filter.
	add_filter( 'wp_redirect', $redirect, PHP_INT_MIN, 2 );
	try {
		do_action( 'admin_post_ai_site_connector_purge_cache' );
	} catch ( RuntimeException $error ) {
		if ( 'asc_cache_admin_response' !== $error->getMessage() ) {
			throw $error;
		}
	} finally {
		remove_filter( 'wp_die_handler', $die );
		remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
		$_REQUEST = $previous;
	}
	return $result;
}

asc_it(
	'cache admin: capability and nonce failures never purge',
	function () {
		$editor = asc_it_user( 'editor' );
		$calls = 0;
		$http = static function () use ( &$calls ) {
			++$calls;
			return new WP_Error( 'unexpected_http', 'Unexpected request from denied handler.' );
		};
		add_filter( 'pre_http_request', $http );
		$old_token = get_option( 'ai_site_connector_cloudflare_api_token', null );
		$old_zone = get_option( 'ai_site_connector_cloudflare_zone_id', null );
		update_option( 'ai_site_connector_cloudflare_api_token', 'TEST_FAKE_KEY' );
		update_option( 'ai_site_connector_cloudflare_zone_id', 'TEST_FAKE_ZONE' );
		try {
			asc_it_with_permissions(
				array( 'purge_cache' => true ),
				function () use ( $editor, &$calls ) {
					$denied = asc_it_as_user( $editor, function () {
						return asc_it_cache_admin_request( wp_create_nonce( 'ai_site_connector_purge_cache' ) );
					} );
					asc_assert_same( 'die', $denied['kind'], 'editor rejected even with valid nonce' );
					asc_assert_same( 'Insufficient permissions.', $denied['message'], 'capability denial' );
					// SEC-25: a nonce minted for another form (the legacy shared
					// action, or a different admin-post action) is not accepted.
					$foreign = array( wp_create_nonce( AI_Site_Connector_Admin_Page::NONCE_ACTION ), wp_create_nonce( 'ai_site_connector_prune_log' ) );
					foreach ( array_merge( array( '', 'TEST_FAKE_INVALID_NONCE' ), $foreign ) as $nonce ) {
						$denied = asc_it_cache_admin_request( $nonce );
						asc_assert_same( 'die', $denied['kind'], 'admin invalid nonce rejected' );
					}
					asc_assert_same( 0, $calls, 'denied request reached Cloudflare' );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $http );
			asc_it_delete_user( $editor );
			foreach ( array( 'ai_site_connector_cloudflare_api_token' => $old_token, 'ai_site_connector_cloudflare_zone_id' => $old_zone ) as $key => $value ) {
				if ( null === $value ) {
					delete_option( $key );
				} else {
					update_option( $key, $value );
				}
			}
		}
	}
);

asc_it(
	'cache admin: valid nonce still requires tool permission and successful purge redirects with report',
	function () {
		$calls = 0;
		$http = static function ( $pre, $args, $url ) use ( &$calls ) {
			++$calls;
			asc_assert_same( 'https://api.cloudflare.com/client/v4/zones/TEST_FAKE_ZONE/purge_cache', $url, 'Cloudflare URL' );
			asc_assert_same( 'POST', $args['method'], 'HTTP method' );
			asc_assert_same( 'Bearer TEST_FAKE_KEY', $args['headers']['Authorization'], 'bearer header' );
			asc_assert_same( array( 'purge_everything' => true ), json_decode( $args['body'], true ), 'JSON body' );
			return array( 'headers' => array(), 'body' => '{"success":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		$old_token = get_option( 'ai_site_connector_cloudflare_api_token', null );
		$old_zone = get_option( 'ai_site_connector_cloudflare_zone_id', null );
		$flash_key = AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id();
		$old_flash = get_transient( $flash_key );
		update_option( 'ai_site_connector_cloudflare_api_token', 'TEST_FAKE_KEY' );
		update_option( 'ai_site_connector_cloudflare_zone_id', 'TEST_FAKE_ZONE' );
		try {
			asc_it_with_permissions(
				array( 'purge_cache' => false ),
				function () use ( &$calls, $flash_key ) {
					$denied = asc_it_cache_admin_request( wp_create_nonce( 'ai_site_connector_purge_cache' ) );
					asc_assert_same( 'redirect', $denied['kind'], 'tool refusal returns to admin' );
					asc_assert_same( 'error', get_transient( $flash_key )['type'], 'tool refusal notice' );
					asc_assert_same( 0, $calls, 'disabled tool reached Cloudflare' );
				}
			);
			asc_it_with_permissions(
				array( 'purge_cache' => true ),
				function () use ( &$calls, $flash_key ) {
					$success = asc_it_cache_admin_request( wp_create_nonce( 'ai_site_connector_purge_cache' ) );
					asc_assert_same( 'redirect', $success['kind'], 'successful purge redirects' );
					asc_assert( false !== strpos( $success['location'], 'tab=diagnostics' ), 'redirect targets diagnostics, got ' . wp_json_encode( array( $success, admin_url(), home_url(), AI_Site_Connector_Admin_Page::tab_url( 'diagnostics' ) ) ) );
					asc_assert_same( 1, $calls, 'one Cloudflare request' );
					// Flash extras are sealed at rest; read them the way the admin page does.
					$flash = AI_Site_Connector_Admin_Page::consume_flash_public();
					asc_assert( is_array( $flash ), 'success flash present' );
					asc_assert_same( 'success', $flash['type'], 'success notice' );
					asc_assert( in_array( 'cloudflare', $flash['extra']['cache_report']['purged'], true ), 'report includes Cloudflare' );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
			foreach ( array( 'ai_site_connector_cloudflare_api_token' => $old_token, 'ai_site_connector_cloudflare_zone_id' => $old_zone ) as $key => $value ) {
				if ( null === $value ) {
					delete_option( $key );
				} else {
					update_option( $key, $value );
				}
			}
			if ( false === $old_flash ) {
				delete_transient( $flash_key );
			} else {
				set_transient( $flash_key, $old_flash, MINUTE_IN_SECONDS );
			}
		}
	}
);
