<?php
/**
 * Plugin Name: AI Site Connector site guard
 * Description: Enforces AI Site Connector per-password limits (site allowlist, expiry, IP allowlist, route scopes) wherever the connector is not running. Installed by AI Site Connector; safe to keep after the connector is removed.
 * Version:     6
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
 * A password without these extras keeps working. A password with any of
 * these extras, or an AI credential (app_id ai-site-connector, or a user
 * with the AI operator role), also cannot create, change or delete
 * Application Passwords, or set a login password, email or roles, through
 * core's REST routes (R17SEC-01, the same rule as R14SEC-01 and R15SEC-01
 * where the connector runs): a password minted or a login set that way
 * would carry none of these limits. It cannot install, activate,
 * deactivate or delete plugins through core's /wp/v2/plugins routes either
 * (R38SEC-02, the same rule as R35SEC-01): a plugin it activated on one
 * site of a network runs code that can reach the sites where the
 * connector runs. An AI credential also keeps no unfiltered_html or
 * unfiltered_upload, even on a super admin (R39SEC-01, the same rule as
 * R38SEC-01), so core's kses filters run on the posts, widgets and
 * templates it saves through REST or XML-RPC: a script it stored on one
 * site would otherwise run with a super admin's cookies when they view or
 * edit it. A field such a client leaves unchanged on update keeps its
 * stored value, so kses does not strip a human admin's markup from it.
 * An OAuth Bearer AI client (a signed-in request with no Application
 * Password or nonce-checked cookie that carries a Bearer token, where an
 * authorization server is configured or ai_site_connector_is_bearer_ai_request
 * opts it in) is held to the same rules as an AI credential (R42SEC-01,
 * the same rule as R21SEC-01).
 * Where the connector runs, its own checks answer instead and this guard
 * does nothing.
 *
 * It also resolves the REST user before core reports Application Password
 * errors, so clients see its own codes (rest_forbidden_scope and the rest)
 * rather than 401 rest_not_logged_in (R18-01).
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
			// A prefix that is not 1-3 digits ('1.2.3.4/', '/x') would cast
			// to /0 and match every address: never match it (R20SEC-02).
			if ( 1 !== preg_match( '/^[0-9]{1,3}$/', $mask ) ) {
				continue;
			}
			$subnet_bin = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid entry never matches.
			$mask       = (int) $mask;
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
		$entry  = is_array( $extras ) && isset( $extras[ $uuid ] ) ? $extras[ $uuid ] : null;
		$code   = null === $entry ? '' : ai_site_connector_site_guard_limit_refusal( $entry );
		if ( '' === $code ) {
			// Accepted as far as this guard goes: remember whether the
			// password may manage credentials for the REST dispatch check,
			// and whether it is an AI credential for the unfiltered_html
			// check (R39SEC-01).
			ai_site_connector_site_guard_authenticated(
				array(
					'user_id'         => (int) $user->ID,
					'blocked'         => ai_site_connector_site_guard_blocks_management( $user, $item, $entry ),
					'plugins_blocked' => ai_site_connector_site_guard_is_restricted( $user, $item, $entry ),
					'ai'              => ai_site_connector_site_guard_is_ai_credential( $user, $item ),
				)
			);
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

if ( ! function_exists( 'ai_site_connector_site_guard_limit_refusal' ) ) {
	/**
	 * Refusal code for a password's stored limits on the current request.
	 *
	 * @param mixed $entry The password's extras.
	 * @return string '' to allow, else the WP_Error code to refuse with.
	 */
	function ai_site_connector_site_guard_limit_refusal( $entry ) {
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
		$ip = (string) apply_filters( 'ai_site_connector_request_ip', $ip );
		return ai_site_connector_site_guard_refusal( $entry, (int) get_current_blog_id(), is_multisite(), $ip, time() );
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_authenticated' ) ) {
	/**
	 * The Application Password this request authenticated with, as the
	 * guard saw it: the user ID and whether it may not manage credentials.
	 * With none, an OAuth Bearer AI client's record (R42SEC-01).
	 *
	 * @param array|null $set Pass an array to store it; null to read.
	 * @return array{user_id?: int, blocked?: bool, plugins_blocked?: bool, ai?: bool} Empty when none.
	 */
	function ai_site_connector_site_guard_authenticated( $set = null ) {
		static $authenticated = array();
		if ( is_array( $set ) ) {
			$authenticated = $set;
		}
		if ( array() === $authenticated ) {
			// No Application Password accepted: an OAuth Bearer AI client
			// gets the same record as an AI credential (R42SEC-01). Decided
			// on each read, since the signed-in user and the cookie check
			// settle during the request.
			return ai_site_connector_site_guard_bearer_client();
		}
		return $authenticated;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_bearer_client' ) ) {
	/**
	 * The record for an OAuth Bearer AI client (R42SEC-01): a signed-in
	 * request with no Application Password and no nonce-checked cookie
	 * session that carries a Bearer access token, on a site where an OAuth
	 * authorization server is configured, or that
	 * ai_site_connector_is_bearer_ai_request opts in. The same rule as
	 * AI_Site_Connector_Permissions::is_bearer_ai_request() (R21SEC-01),
	 * so such a client is refused credential and plugin management and
	 * keeps no unfiltered_html where the connector does not run either.
	 * Never resolves the current user itself.
	 *
	 * @return array{user_id?: int, blocked?: bool, plugins_blocked?: bool, ai?: bool} Empty when not a Bearer AI client.
	 */
	function ai_site_connector_site_guard_bearer_client() {
		static $deciding = false;
		$user_id         = isset( $GLOBALS['current_user'] ) && $GLOBALS['current_user'] instanceof WP_User ? (int) $GLOBALS['current_user']->ID : 0;
		if ( $deciding || 0 === $user_id || class_exists( 'AI_Site_Connector_App_Password_Meta', false ) ) {
			return array();
		}
		// Core records the Application Password it signed the request in with.
		if ( ! empty( $GLOBALS['wp_rest_application_password_uuid'] ) ) {
			return array();
		}
		// A cookie session that survived rest_cookie_check_errors() carried
		// a valid REST nonce: a browser in wp-admin, not an AI client.
		if ( isset( $GLOBALS['wp_rest_auth_cookie'] ) && true === $GLOBALS['wp_rest_auth_cookie'] ) {
			return array();
		}
		$has_token = ai_site_connector_site_guard_has_bearer_token();
		// Without a token only a REST request can be an AI client.
		if ( ! $has_token && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return array();
		}
		$deciding = true;
		try {
			$is_ai = $has_token && array() !== ai_site_connector_site_guard_oauth_servers();
			/** This filter is documented in includes/class-permissions.php */
			$is_ai = (bool) apply_filters( 'ai_site_connector_is_bearer_ai_request', $is_ai, $user_id, $has_token );
			if ( ! $is_ai ) {
				return array();
			}
			/** This filter is documented in includes/class-permissions.php */
			$blocked = (bool) apply_filters( 'ai_site_connector_block_app_password_management', true, $user_id, '', '' );
		} finally {
			$deciding = false;
		}
		return array(
			'user_id'         => $user_id,
			'blocked'         => $blocked,
			'plugins_blocked' => true,
			'ai'              => true,
		);
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_has_bearer_token' ) ) {
	/**
	 * Whether the HTTP request carries an OAuth Bearer access token in any
	 * form RFC 6750 defines: an Authorization: Bearer header, or a
	 * non-empty access_token form-body or query parameter. Read from the
	 * server environment, so /batch/v1 sub-requests are covered too. A
	 * self-contained copy of
	 * AI_Site_Connector_Permissions::request_has_bearer_token().
	 *
	 * @return bool
	 */
	function ai_site_connector_site_guard_has_bearer_token() {
		$values = array();
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$values[] = wp_unslash( $_SERVER[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against a pattern, never stored or output.
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) && 0 === strcasecmp( $name, 'authorization' ) ) {
					$values[] = $value;
				}
			}
		}
		foreach ( $values as $value ) {
			if ( 1 === preg_match( '/^\s*Bearer\s+\S/i', (string) $value ) ) {
				return true;
			}
		}
		$body = array();
		// PHP fills $_POST for POST only; REST and RFC 6750 2.2 accept a
		// form-encoded body on any method.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$type   = isset( $_SERVER['CONTENT_TYPE'] ) && is_string( $_SERVER['CONTENT_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : '';
		if ( ! in_array( $method, array( '', 'GET', 'HEAD', 'OPTIONS', 'POST' ), true ) && 1 === preg_match( '#^\s*application/x-www-form-urlencoded\b#i', $type ) ) {
			$raw = class_exists( 'WP_REST_Server' ) ? WP_REST_Server::get_raw_data() : file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the request body, not a file.
			parse_str( is_string( $raw ) ? $raw : '', $body );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Presence check only, never stored or output.
		foreach ( array( $_POST, $_GET, $body ) as $params ) {
			if ( isset( $params['access_token'] ) && is_string( $params['access_token'] ) && '' !== trim( $params['access_token'] ) ) {
				return true;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_oauth_servers' ) ) {
	/**
	 * OAuth authorization server issuers configured for this site: the
	 * network-wide AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS constant
	 * and the ai_site_connector_oauth_authorization_servers filter, as
	 * AI_Site_Connector_Discovery::oauth_authorization_servers() reads them
	 * (https issuers, http for a loopback host only).
	 *
	 * @return string[]
	 */
	function ai_site_connector_site_guard_oauth_servers() {
		$servers    = array();
		$configured = defined( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS' ) ? constant( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS' ) : null;
		if ( is_string( $configured ) && '' !== $configured ) {
			$servers = explode( ',', $configured );
		}
		/** This filter is documented in includes/class-discovery.php */
		$servers = apply_filters( 'ai_site_connector_oauth_authorization_servers', $servers );
		$out     = array();
		foreach ( (array) $servers as $server ) {
			$server = is_string( $server ) ? trim( $server ) : '';
			$parts  = '' === $server ? false : wp_parse_url( $server );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
				continue;
			}
			$scheme = strtolower( (string) $parts['scheme'] );
			if ( 'https' === $scheme || ( 'http' === $scheme && in_array( strtolower( (string) $parts['host'] ), array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) ) {
				$out[] = $server;
			}
		}
		return $out;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_is_ai_credential' ) ) {
	/**
	 * Whether a password is an AI credential: app_id ai-site-connector, or a
	 * user with the AI operator role, as ai_site_connector_is_ai_credential
	 * decides (the same rule as AI_Site_Connector_Permissions::is_ai_credential()).
	 *
	 * @param WP_User $user User the password belongs to.
	 * @param array   $item Core password record.
	 * @return bool
	 */
	function ai_site_connector_site_guard_is_ai_credential( $user, array $item ) {
		$app_id = isset( $item['app_id'] ) ? (string) $item['app_id'] : '';
		// The operator role also counts from the user's stored grant ($user->caps):
		// core leaves a role whose definition was removed (wipe on uninstall)
		// out of $user->roles.
		$is_ai = 'ai-site-connector' === $app_id
			|| in_array( 'ai_site_operator', (array) $user->roles, true )
			|| ! empty( $user->caps['ai_site_operator'] );
		/** This filter is documented in includes/class-permissions.php */
		return (bool) apply_filters( 'ai_site_connector_is_ai_credential', $is_ai, $user, $app_id );
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_is_restricted' ) ) {
	/**
	 * Whether a password is an AI credential (app_id ai-site-connector, or a
	 * user with the AI operator role, as ai_site_connector_is_ai_credential
	 * decides) or carries an expiry, scopes, an IP allowlist or a site
	 * allowlist. Such a password may not manage plugins (R38SEC-02),
	 * whatever ai_site_connector_block_app_password_management answers for
	 * credentials.
	 *
	 * @param WP_User $user  User the password belongs to.
	 * @param array   $item  Core password record.
	 * @param mixed   $entry The password's extras (null when none).
	 * @return bool
	 */
	function ai_site_connector_site_guard_is_restricted( $user, array $item, $entry ) {
		if ( ai_site_connector_site_guard_is_ai_credential( $user, $item ) ) {
			return true;
		}
		if ( is_array( $entry ) ) {
			foreach ( array( 'expires_at', 'scopes', 'ip_allowlist', 'blog_ids' ) as $key ) {
				if ( ! empty( $entry[ $key ] ) ) {
					return true;
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_blocks_management' ) ) {
	/**
	 * Whether a password may not manage Application Passwords or set a
	 * login password, email or roles through core's REST routes: an AI
	 * credential, or a password with an expiry, scopes, an IP allowlist or
	 * a site allowlist. A self-contained copy of the decision in
	 * AI_Site_Connector_Permissions::check_app_password_management().
	 *
	 * @param WP_User $user  User the password belongs to.
	 * @param array   $item  Core password record.
	 * @param mixed   $entry The password's extras (null when none).
	 * @return bool
	 */
	function ai_site_connector_site_guard_blocks_management( $user, array $item, $entry ) {
		$app_id = isset( $item['app_id'] ) ? (string) $item['app_id'] : '';
		$block  = ai_site_connector_site_guard_is_restricted( $user, $item, $entry );
		/** This filter is documented in includes/class-permissions.php */
		return (bool) apply_filters( 'ai_site_connector_block_app_password_management', $block, (int) $user->ID, isset( $item['uuid'] ) ? (string) $item['uuid'] : '', $app_id );
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_management_request' ) ) {
	/**
	 * What a REST request manages: 'application_passwords' for a non-read
	 * request to core's /wp/v2/users/<id>/application-passwords routes, the
	 * list of account credential fields (password, email, roles) a non-read
	 * request to /wp/v2/users, /wp/v2/users/me or /wp/v2/users/<id> sets,
	 * else ''. The same route and field rules as
	 * AI_Site_Connector_Permissions::is_app_password_management_request()
	 * and ::account_credential_fields().
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params (WP_REST_Request::get_params()).
	 * @return string|string[]
	 */
	function ai_site_connector_site_guard_management_request( $route, $method, array $params ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return '';
		}
		$route = '/' . ltrim( (string) $route, '/' );
		// Core matches routes case-insensitively, so do the same here.
		if ( preg_match( '#^/wp/v2/users/[^/]+/application-passwords(?:/|$)#i', $route ) ) {
			return 'application_passwords';
		}
		if ( ! preg_match( '#^/wp/v2/users(?:/[^/]+)?/?$#i', $route ) ) {
			return '';
		}
		$fields = array();
		foreach ( array( 'password', 'email', 'roles' ) as $field ) {
			// Present at all, as core's WP_REST_Request::offsetExists() sees it (null too).
			if ( array_key_exists( $field, $params ) ) {
				$fields[] = $field;
			}
		}
		return array() === $fields ? '' : $fields;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_plugin_request' ) ) {
	/**
	 * Whether a REST request writes to core's /wp/v2/plugins routes
	 * (install, activate, deactivate, delete). The same rule as
	 * AI_Site_Connector_Permissions::is_plugin_management_request()
	 * (R38SEC-02): reads are not; any case; the route as given and
	 * URL-decoded; a trailing line break counts as the end of the route.
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	function ai_site_connector_site_guard_plugin_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/wp/v2/plugins(?:/|$)#i', $candidate ) ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_names_connector' ) ) {
	/**
	 * Whether a /wp/v2/plugins write names AI Site Connector itself: its
	 * main file is ai-site-connector.php in any plugin folder, matched as
	 * written (any case, ".php" and surrounding slashes ignored), URL-decoded
	 * and as core turns the parameter into a plugin file, as in
	 * AI_Site_Connector_Permissions::is_connector_plugin_change_request().
	 * The ai_site_connector_allow_ai_plugin_management filter never opens
	 * these: deleting the plugin from one site of a network deletes its
	 * files for every site (R38SEC-02).
	 *
	 * @param string $route  REST route.
	 * @param array  $params Request params.
	 * @return bool
	 */
	function ai_site_connector_site_guard_names_connector( $route, array $params ) {
		$route  = '/' . ltrim( (string) $route, '/' );
		$prefix = '/wp/v2/plugins/';
		$values = array();
		if ( 0 === stripos( $route, $prefix ) ) {
			$segment  = (string) substr( $route, strlen( $prefix ) );
			$values[] = $segment;
			$values[] = rawurldecode( $segment );
		}
		if ( isset( $params['plugin'] ) && is_scalar( $params['plugin'] ) ) {
			$values[] = (string) $params['plugin'];
		}
		foreach ( $values as $value ) {
			$forms = array( $value );
			if ( function_exists( 'sanitize_text_field' ) && function_exists( 'plugin_basename' ) ) {
				$forms[] = (string) plugin_basename( sanitize_text_field( $value . '.php' ) );
			}
			foreach ( $forms as $form ) {
				$form  = (string) preg_replace( '/\.php$/i', '', trim( str_replace( '\\', '/', (string) $form ), " \t\n\r\0\x0B/" ) );
				$parts = explode( '/', $form );
				if ( 0 === strcasecmp( (string) end( $parts ), 'ai-site-connector' ) ) {
					return true;
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_error_response' ) ) {
	/**
	 * The WP_REST_Response core's dispatch() builds from a WP_Error. Core's
	 * converter arrived in WordPress 5.7; on 5.6 mirror its error envelope
	 * (the same fallback as AI_Site_Connector_Permissions::error_to_rest_response()),
	 * so a /batch/v1 sub-request gets a 403, not a fatal error (R18QA-02).
	 *
	 * @param WP_Error $error Error to answer with.
	 * @return WP_REST_Response
	 */
	function ai_site_connector_site_guard_error_response( WP_Error $error ) {
		if ( function_exists( 'rest_convert_error_to_response' ) ) {
			return rest_convert_error_to_response( $error );
		}
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		return new WP_REST_Response(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $data,
			),
			$status
		);
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_resolve_user' ) ) {
	/**
	 * rest_authentication_errors callback, before core's
	 * rest_application_password_check_errors (priority 90): resolve the
	 * current user, so an Application Password this guard (or core) refused
	 * is already recorded when core reports it. Otherwise nothing resolves
	 * the user before priority 100 on a site without the connector, core
	 * drops the collected error and the client only sees 401
	 * rest_not_logged_in (R18-01). Resolving changes no decision: a refused
	 * password still leaves the request signed out. Only REST requests that
	 * carry Basic credentials pay for it, and only where the connector does
	 * not run.
	 *
	 * @param mixed $result Authentication result so far (null when undecided).
	 * @return mixed Unchanged.
	 */
	function ai_site_connector_site_guard_resolve_user( $result ) {
		if ( null === $result && isset( $_SERVER['PHP_AUTH_USER'] ) && ! class_exists( 'AI_Site_Connector_App_Password_Meta', false ) ) {
			is_user_logged_in();
		}
		return $result;
	}

	add_filter( 'rest_authentication_errors', 'ai_site_connector_site_guard_resolve_user', 85 );
}

if ( ! function_exists( 'ai_site_connector_site_guard_pre_dispatch' ) ) {
	/**
	 * rest_pre_dispatch callback: where the connector does not run, refuse
	 * an AI or restricted Application Password that tries to create, change
	 * or delete Application Passwords, or set a login password, email or
	 * roles, through core's REST routes (R17SEC-01), or install, activate,
	 * deactivate or delete plugins through /wp/v2/plugins (R38SEC-02).
	 * Batch sub-requests run rest_pre_dispatch too, so they are covered.
	 *
	 * @param mixed                $result  Response to short-circuit with, or null.
	 * @param WP_REST_Server|mixed $server  Server instance.
	 * @param WP_REST_Request|mixed $request Request.
	 * @return mixed
	 */
	function ai_site_connector_site_guard_pre_dispatch( $result, $server, $request ) {
		unset( $server );
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || is_wp_error( $result ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $result;
		}
		$auth    = ai_site_connector_site_guard_authenticated();
		$user_id = (int) get_current_user_id();
		if ( ( empty( $auth['blocked'] ) && empty( $auth['plugins_blocked'] ) ) || 0 === $user_id || $user_id !== (int) $auth['user_id'] ) {
			return $result;
		}
		$route  = (string) $request->get_route();
		$method = (string) $request->get_method();
		$params = (array) $request->get_params();
		if ( ! empty( $auth['plugins_blocked'] ) && ai_site_connector_site_guard_plugin_request( $route, $method ) ) {
			/** This filter is documented in includes/class-permissions.php */
			if ( ! ai_site_connector_site_guard_names_connector( $route, $params )
				&& true === apply_filters( 'ai_site_connector_allow_ai_plugin_management', false, $route, strtoupper( $method ), $params ) ) {
				return $result;
			}
			return ai_site_connector_site_guard_error_response(
				new WP_Error(
					'ai_site_connector_plugin_protected',
					__( 'AI clients cannot install, activate, deactivate or delete plugins. Manage plugins from wp-admin or WP-CLI.', 'ai-site-connector' ),
					array( 'status' => 403, 'reason' => 'plugin_management' )
				)
			);
		}
		$managed = empty( $auth['blocked'] ) ? '' : ai_site_connector_site_guard_management_request( $route, $method, $params );
		if ( '' === $managed ) {
			return $result;
		}
		if ( is_array( $managed ) ) {
			$error = new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot change a login password, email address or roles. Make these changes from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array(
					'status' => 403,
					'reason' => 'app_password_auth',
					'fields' => $managed,
				)
			);
		} else {
			$error = new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot create, change or delete Application Passwords. Manage them from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array( 'status' => 403, 'reason' => 'app_password_auth' )
			);
		}
		// A batch request (/batch/v1, which /wp/v2/users allows) does not
		// convert a WP_Error from rest_pre_dispatch, so answer with the 403
		// response itself.
		return ai_site_connector_site_guard_error_response( $error );
	}

	add_filter( 'rest_pre_dispatch', 'ai_site_connector_site_guard_pre_dispatch', 9, 3 );
}

if ( ! function_exists( 'ai_site_connector_site_guard_is_ai_user' ) ) {
	/**
	 * Whether a user is the signed-in user this request authenticated with
	 * an AI credential the guard accepted (R39SEC-01). Never resolves the
	 * current user itself: until core has set it, nothing is an AI user.
	 *
	 * @param int $user_id User being checked.
	 * @return bool
	 */
	function ai_site_connector_site_guard_is_ai_user( $user_id ) {
		$auth = ai_site_connector_site_guard_authenticated();
		if ( empty( $auth['ai'] ) || empty( $auth['user_id'] ) ) {
			return false;
		}
		$current = isset( $GLOBALS['current_user'] ) && $GLOBALS['current_user'] instanceof WP_User ? (int) $GLOBALS['current_user']->ID : 0;
		return 0 !== $current && (int) $user_id === $current && $current === (int) $auth['user_id'];
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_drop_unfiltered_caps' ) ) {
	/**
	 * map_meta_cap callback (R39SEC-01): where the connector does not run, an
	 * AI credential keeps no unfiltered_html or unfiltered_upload for its own
	 * user, even a super admin's, unless ai_site_connector_allow_ai_unfiltered_html
	 * allows it. core's kses_init() on set_current_user then turns kses on,
	 * so scripts and event handlers are stripped from what it saves through
	 * REST or XML-RPC. The same rule as
	 * AI_Site_Connector_Permissions::drop_unfiltered_caps_for_ai() (R38SEC-01).
	 *
	 * @param mixed  $caps    Primitive capabilities core requires (string[]).
	 * @param string $cap     Capability being checked.
	 * @param int    $user_id User being checked.
	 * @return mixed The capabilities, or array( 'do_not_allow' ).
	 */
	function ai_site_connector_site_guard_drop_unfiltered_caps( $caps, $cap = '', $user_id = 0 ) {
		static $checking = false;
		if ( $checking || ! is_array( $caps ) || ! in_array( (string) $cap, array( 'unfiltered_html', 'unfiltered_upload' ), true ) ) {
			return $caps;
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! ai_site_connector_site_guard_is_ai_user( (int) $user_id ) ) {
			return $caps;
		}
		$checking = true;
		try {
			/** This filter is documented in includes/class-permissions.php */
			$allow = true === apply_filters( 'ai_site_connector_allow_ai_unfiltered_html', false, (string) $cap, (int) $user_id );
		} finally {
			$checking = false;
		}
		return $allow ? $caps : array( 'do_not_allow' );
	}

	add_filter( 'map_meta_cap', 'ai_site_connector_site_guard_drop_unfiltered_caps', PHP_INT_MAX, 3 );
}

if ( ! function_exists( 'ai_site_connector_site_guard_refresh_kses' ) ) {
	/**
	 * rest_pre_dispatch callback (R39SEC-01): turn kses on for an AI
	 * credential whose user core set before the guard recorded it, where
	 * kses_init() on set_current_user still found unfiltered_html. Does
	 * nothing where the connector runs, when kses is already on or when the
	 * client is not an AI credential.
	 *
	 * @param mixed $result Response to short-circuit with, or null.
	 * @return mixed Unchanged.
	 */
	function ai_site_connector_site_guard_refresh_kses( $result ) {
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! function_exists( 'kses_init' ) ) {
			return $result;
		}
		if ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
			return $result;
		}
		$user_id = (int) get_current_user_id();
		if ( ai_site_connector_site_guard_is_ai_user( $user_id ) && ! current_user_can( 'unfiltered_html' ) ) {
			kses_init();
			if ( function_exists( '_wp_footnotes_kses_init' ) ) {
				_wp_footnotes_kses_init();
			}
		}
		return $result;
	}

	add_filter( 'rest_pre_dispatch', 'ai_site_connector_site_guard_refresh_kses', 0, 1 );
}

if ( ! function_exists( 'ai_site_connector_site_guard_keep_unchanged_fields' ) ) {
	/**
	 * wp_insert_post_data and wp_insert_attachment_data callback (R39SEC-01):
	 * when an AI credential updates a post or attachment where the
	 * connector does not run, wp_update_post() merges the stored post into
	 * the update and re-saves every field through kses, so
	 * a title-only (or status, or excerpt) change through REST or XML-RPC
	 * would strip a human admin's iframes and scripts from content the
	 * client never sent. A field whose submitted value equals the stored one
	 * keeps the stored value as it is; any field the client changed is still
	 * filtered. The whole-field rule of
	 * AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai() (R38SEC-01
	 * review); its per-block rule serves the connector's partial content
	 * tools, which do not exist here.
	 *
	 * @param mixed $data                Slashed, sanitized post data.
	 * @param mixed $postarr             Slashed, sanitized post array.
	 * @param mixed $unsanitized_postarr Slashed post array before sanitizing.
	 * @param bool  $update              Whether this updates an existing post
	 *                                   (passed by core since 6.0 only).
	 * @return mixed The post data.
	 */
	function ai_site_connector_site_guard_keep_unchanged_fields( $data, $postarr = array(), $unsanitized_postarr = array(), $update = false ) {
		unset( $postarr );
		// Core passes $update only since WordPress 6.0; on 5.6-5.9 an update
		// is told by the post ID instead.
		$is_update = func_num_args() >= 4 ? (bool) $update : ( is_array( $unsanitized_postarr ) && ! empty( $unsanitized_postarr['ID'] ) );
		if ( ! $is_update || ! is_array( $data ) || ! is_array( $unsanitized_postarr ) || empty( $unsanitized_postarr['ID'] ) ) {
			return $data;
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! ai_site_connector_site_guard_is_ai_user( (int) get_current_user_id() ) ) {
			return $data;
		}
		$stored = get_post( (int) $unsanitized_postarr['ID'] );
		if ( ! $stored instanceof WP_Post ) {
			return $data;
		}
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' ) as $field ) {
			if ( ! array_key_exists( $field, $data ) || ! isset( $unsanitized_postarr[ $field ] ) || ! is_string( $unsanitized_postarr[ $field ] ) ) {
				continue;
			}
			$old = (string) $stored->$field;
			if ( wp_unslash( $unsanitized_postarr[ $field ] ) === $old ) {
				$data[ $field ] = wp_slash( $old );
			}
		}
		return $data;
	}

	add_filter( 'wp_insert_post_data', 'ai_site_connector_site_guard_keep_unchanged_fields', PHP_INT_MAX, 4 );
	// Core runs this one instead for attachments (a media title or alt text
	// update must not strip markup from an unchanged caption or description).
	add_filter( 'wp_insert_attachment_data', 'ai_site_connector_site_guard_keep_unchanged_fields', PHP_INT_MAX, 4 );
}
