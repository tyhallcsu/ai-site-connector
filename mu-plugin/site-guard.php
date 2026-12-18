<?php
/**
 * Plugin Name: AI Site Connector site guard
 * Description: Enforces AI Site Connector per-password limits (site allowlist, expiry, IP allowlist, route scopes) wherever the connector is not running. Installed by AI Site Connector; safe to keep after the connector is removed.
 * Version:     2
 *
 * This file is the template AI_Site_Connector_App_Password_Meta copies to
 * wp-content/mu-plugins/ai-site-connector-site-guard.php (D3, R16SEC-01).
 * Must-use plugins load on every request of every site, including sites of
 * a network where the connector is not active, sites created while it was
 * not loaded, and any site after the connector is deactivated or deleted.
 * There it refuses an Application Password that:
 *
 * - is limited to other sites of the network (blog_ids);
 * - has expired (expires_at in the past);
 * - is limited to client IPs (ip_allowlist) and REMOTE_ADDR is not in it;
 * - has route scopes: they are REST route allowlists the connector matches
 *   per route, which cannot be checked here, so such a password only works
 *   where the connector runs (fail closed).
 *
 * A password without these extras keeps working. Where the connector runs,
 * its own checks answer instead and this guard does nothing.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'ai_site_connector_site_guard_ip_matches' ) ) {
	/**
	 * Whether an IP address is inside one of the CIDR ranges or equal to one
	 * of the bare addresses (IPv4 and IPv6; IPv4-mapped IPv6 is IPv4). A
	 * self-contained copy of AI_Site_Connector_App_Password_Meta::ip_matches_cidr(),
	 * which is not loaded where this guard acts.
	 *
	 * @param string $ip    Client IP.
	 * @param array  $cidrs Allowlist entries.
	 * @return bool
	 */
	function ai_site_connector_site_guard_ip_matches( $ip, array $cidrs ) {
		$unmap = static function ( $bin ) {
			if ( is_string( $bin ) && 16 === strlen( $bin ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $bin, 0, 12 ) ) {
				return substr( $bin, 12 );
			}
			return $bin;
		};
		$ip = (string) $ip;
		if ( '' === $ip || array() === $cidrs ) {
			return false;
		}
		$ip_bin = $unmap( @inet_pton( $ip ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input answers false.
		if ( ! is_string( $ip_bin ) ) {
			return false;
		}
		foreach ( $cidrs as $cidr ) {
			$cidr = trim( (string) $cidr );
			if ( '' === $cidr ) {
				continue;
			}
			if ( false === strpos( $cidr, '/' ) ) {
				if ( $unmap( @inet_pton( $cidr ) ) === $ip_bin ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid entry never matches.
					return true;
				}
				continue;
			}
			list( $subnet, $mask ) = explode( '/', $cidr, 2 );
			$subnet_bin            = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid entry never matches.
			$mask                  = (int) $mask;
			if ( is_string( $subnet_bin ) && 16 === strlen( $subnet_bin ) && $mask >= 96 ) {
				$unmapped = $unmap( $subnet_bin );
				if ( 4 === strlen( $unmapped ) ) {
					$subnet_bin = $unmapped;
					$mask      -= 96;
				}
			}
			if ( ! is_string( $subnet_bin ) || strlen( $subnet_bin ) !== strlen( $ip_bin ) ) {
				continue;
			}
			if ( $mask < 0 || $mask > strlen( $subnet_bin ) * 8 ) {
				continue;
			}
			$full_bytes = (int) ( $mask / 8 );
			$rem_bits   = $mask % 8;
			if ( $full_bytes > 0 && 0 !== strncmp( $ip_bin, $subnet_bin, $full_bytes ) ) {
				continue;
			}
			if ( $rem_bits > 0 ) {
				$byte_mask = ~( ( 1 << ( 8 - $rem_bits ) ) - 1 ) & 0xff;
				if ( ( ord( $ip_bin[ $full_bytes ] ) & $byte_mask ) !== ( ord( $subnet_bin[ $full_bytes ] ) & $byte_mask ) ) {
					continue;
				}
			}
			return true;
		}
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_refusal' ) ) {
	/**
	 * Decide whether the guard refuses a password, from its stored extras.
	 *
	 * @param mixed  $entry     The password's extras (array or anything else).
	 * @param int    $blog_id   Current site.
	 * @param bool   $multisite Whether this is a network.
	 * @param string $ip        Client IP.
	 * @param int    $now       Current Unix time.
	 * @return string '' to allow, else the WP_Error code to refuse with.
	 */
	function ai_site_connector_site_guard_refusal( $entry, $blog_id, $multisite, $ip, $now ) {
		if ( ! is_array( $entry ) ) {
			return '';
		}
		if ( $multisite && ! empty( $entry['blog_ids'] ) && is_array( $entry['blog_ids'] )
			&& ! in_array( (int) $blog_id, array_map( 'intval', $entry['blog_ids'] ), true ) ) {
			return 'rest_forbidden_site';
		}
		if ( ! empty( $entry['expires_at'] ) && (int) $entry['expires_at'] <= (int) $now ) {
			return 'rest_application_password_expired';
		}
		if ( ! empty( $entry['scopes'] ) ) {
			return 'rest_forbidden_scope';
		}
		if ( ! empty( $entry['ip_allowlist'] ) && ( ! is_array( $entry['ip_allowlist'] ) || ! ai_site_connector_site_guard_ip_matches( $ip, $entry['ip_allowlist'] ) ) ) {
			return 'rest_forbidden_ip';
		}
		return '';
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_check' ) ) {
	/**
	 * Refuse an Application Password outside the limits the connector stored
	 * for it, wherever the connector is not running.
	 *
	 * @param WP_Error|mixed $error Errors collected for this authentication.
	 * @param WP_User|mixed  $user  User the password belongs to.
	 * @param array|mixed    $item  Core password record.
	 * @return void
	 */
	function ai_site_connector_site_guard_check( $error, $user, $item ) {
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) ) {
			return;
		}
		if ( ! ( $error instanceof WP_Error ) || ! ( $user instanceof WP_User ) || ! is_array( $item ) || empty( $item['uuid'] ) ) {
			return;
		}
		$extras = get_user_meta( (int) $user->ID, 'ai_site_connector_app_password_extras', true );
		$uuid   = (string) $item['uuid'];
		if ( ! is_array( $extras ) || ! isset( $extras[ $uuid ] ) ) {
			return;
		}
		// REMOTE_ADDR only: proxy headers are not parsed here. Where the site
		// declares trusted proxies and the request was forwarded, the
		// REMOTE_ADDR is the proxy's, not the client's, so no IP is known
		// and an IP-limited password is refused (fail closed) unless the
		// host maps the real client IP with the filter below.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( defined( 'WP_TRUSTED_PROXIES' ) && WP_TRUSTED_PROXIES && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$ip = '';
		}
		/** This filter is documented in includes/class-permissions.php */
		$ip   = (string) apply_filters( 'ai_site_connector_request_ip', $ip );
		$code = ai_site_connector_site_guard_refusal( $extras[ $uuid ], (int) get_current_blog_id(), is_multisite(), $ip, time() );
		if ( '' === $code ) {
			return;
		}
		$messages = array(
			'rest_forbidden_site'               => array( __( 'This Application Password is not allowed on this site.', 'ai-site-connector' ), 403 ),
			'rest_application_password_expired' => array( __( 'This Application Password has expired.', 'ai-site-connector' ), 401 ),
			'rest_forbidden_scope'              => array( __( 'This Application Password is not allowed to call this route.', 'ai-site-connector' ), 403 ),
			'rest_forbidden_ip'                 => array( __( 'This Application Password is not allowed from your IP.', 'ai-site-connector' ), 403 ),
		);
		$error->add( $code, $messages[ $code ][0], array( 'status' => $messages[ $code ][1] ) );
	}

	add_action( 'wp_authenticate_application_password_errors', 'ai_site_connector_site_guard_check', 10, 3 );
}
