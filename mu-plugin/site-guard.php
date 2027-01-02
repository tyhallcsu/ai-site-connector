<?php
/**
 * Plugin Name: AI Site Connector site guard
 * Description: Enforces AI Site Connector per-password limits (site allowlist, expiry, IP allowlist, route scopes) wherever the connector is not running. Installed by AI Site Connector; safe to keep after the connector is removed.
 * Version:     12
 *
 * Template AI_Site_Connector_App_Password_Meta copies to
 * wp-content/mu-plugins/ai-site-connector-site-guard.php (D3, R16SEC-01).
 * Where the connector is not running it refuses an Application Password
 * limited to other sites, expired, outside its IP allowlist or with route
 * scopes (fail closed). Such a password, an AI credential or an OAuth
 * Bearer AI client (R42SEC-01) also may not manage Application Passwords,
 * logins, roles, plugins or the site address and admin email through
 * core REST (R17SEC-01, R38SEC-02, R44SEC-01) or WooCommerce's option and
 * plugin routes (R62SEC-01, R62SEC-02), WooCommerce webhooks
 * (R63SEC-01), or user registration and
 * unlisted settings through XML-RPC wp.setOptions (R45SEC-01), and
 * keeps no unfiltered_html, unfiltered_upload or edit_css (R39SEC-01,
 * R58SEC-02). It resolves
 * the REST user early so clients see its own codes (R18-01). Where the
 * connector runs, its own checks answer. See docs/SECURITY_MODEL.md.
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
			// Decided on each read: the user and cookie check settle late.
			return ai_site_connector_site_guard_bearer_client();
		}
		return $authenticated;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_bearer_client' ) ) {
	/**
	 * The record for an OAuth Bearer AI client (R42SEC-01), as
	 * AI_Site_Connector_Permissions::is_bearer_ai_request() decides it.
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
		// A nonce-checked cookie session is a browser, not an AI client.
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
	 * Whether the request carries a Bearer token in any RFC 6750 form. A
	 * copy of AI_Site_Connector_Permissions::request_has_bearer_token().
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
	 * OAuth issuers configured for this site, as
	 * AI_Site_Connector_Discovery::oauth_authorization_servers() reads them.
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

if ( ! function_exists( 'ai_site_connector_site_guard_other_user_id' ) ) {
	/**
	 * Whether a user ID sent with a delete request is anything but the
	 * caller's own ID.
	 *
	 * @param mixed $id      ID as sent.
	 * @param int   $user_id The caller's user ID.
	 * @return bool
	 */
	function ai_site_connector_site_guard_other_user_id( $id, $user_id ) {
		return ! is_scalar( $id ) || 1 !== preg_match( '/^\d+$/D', trim( (string) $id ) ) || (int) $user_id <= 0 || (int) trim( (string) $id ) !== (int) $user_id;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_wc_customer_request' ) ) {
	/**
	 * What a non-read request to WooCommerce's /wc/v<n>/customers routes,
	 * the batch route's items included, does to user accounts:
	 * 'delete_user' when it deletes another user, else the credential fields
	 * (password, email, meta_data) it sets, else ''. The same rules as
	 * AI_Site_Connector_Permissions::wc_customer_changes() (R57SEC-01).
	 *
	 * @param string $route   REST route.
	 * @param string $method  HTTP method.
	 * @param array  $params  Request params (WP_REST_Request::get_params()).
	 * @param int    $user_id The caller's user ID (its own account may be deleted).
	 * @return string|string[]
	 */
	function ai_site_connector_site_guard_wc_customer_request( $route, $method, array $params, $user_id ) {
		$method = strtoupper( trim( (string) $method ) );
		if ( in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return '';
		}
		$route  = '/' . ltrim( (string) $route, '/' );
		$target = null;
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/wc/v\d+/customers(?:/([^/]+))?/?$#i', $candidate, $m ) ) {
				$target = isset( $m[1] ) ? trim( $m[1] ) : '';
			}
		}
		if ( null === $target ) {
			return '';
		}
		$writes  = array();
		$deletes = array();
		if ( 0 === strcasecmp( $target, 'batch' ) ) {
			foreach ( array( 'create', 'update' ) as $action ) {
				foreach ( isset( $params[ $action ] ) && is_array( $params[ $action ] ) ? $params[ $action ] : array() as $item ) {
					// WooCommerce adds the batch request's query params to each created item.
					$writes[] = 'create' === $action ? (array) $item + $params : (array) $item;
				}
			}
			foreach ( isset( $params['delete'] ) && is_array( $params['delete'] ) ? $params['delete'] : array() as $item ) {
				// Kept as sent: an object is never a self-delete, because WooCommerce
				// before 10.x casts each item with (int), and (int) of a non-empty array is user 1.
				$deletes[] = $item;
			}
		} elseif ( 'DELETE' === $method ) {
			if ( '' !== $target ) {
				// WooCommerce deletes $request['id']: a JSON, body or query id outranks the route's.
				$deletes = array_key_exists( 'id', $params ) ? array( $target, $params['id'] ) : array( $target );
			}
		} else {
			$writes[] = $params;
		}
		foreach ( $deletes as $id ) {
			if ( ai_site_connector_site_guard_other_user_id( $id, $user_id ) ) {
				return 'delete_user';
			}
		}
		$fields = array();
		foreach ( array( 'password', 'email', 'meta_data' ) as $field ) {
			foreach ( $writes as $write ) {
				if ( array_key_exists( $field, $write ) ) {
					$fields[] = $field;
					break;
				}
			}
		}
		return array() === $fields ? '' : $fields;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_management_request' ) ) {
	/**
	 * What a REST request manages: 'application_passwords' for a non-read
	 * request to core's /wp/v2/users/<id>/application-passwords routes, the
	 * list of account credential fields (password, email, roles) a non-read
	 * request to /wp/v2/users, /wp/v2/users/me or /wp/v2/users/<id> sets,
	 * 'delete_user' for a DELETE of another user's /wp/v2/users/<id>
	 * (R49SEC-01), the same for WooCommerce's customers routes
	 * (R57SEC-01), else ''. The same route and field rules as
	 * AI_Site_Connector_Permissions::is_app_password_management_request(),
	 * ::is_foreign_user_delete_request() and ::account_credential_fields().
	 *
	 * @param string $route   REST route.
	 * @param string $method  HTTP method.
	 * @param array  $params  Request params (WP_REST_Request::get_params()).
	 * @param int    $user_id The caller's user ID (its own account may be deleted).
	 * @return string|string[]
	 */
	function ai_site_connector_site_guard_management_request( $route, $method, array $params, $user_id = 0 ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return '';
		}
		$route = '/' . ltrim( (string) $route, '/' );
		if ( 'DELETE' === strtoupper( trim( (string) $method ) ) ) {
			foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
				if ( 1 !== preg_match( '#^/wp/v2/users/([^/]+)/?$#i', $candidate, $m ) ) {
					continue;
				}
				$target = trim( $m[1] );
				if ( 0 === strcasecmp( $target, 'me' ) ) {
					continue;
				}
				// Core deletes $request['id']: a JSON, body or query id outranks the route's.
				$targets = array_key_exists( 'id', $params ) ? array( $target, $params['id'] ) : array( $target );
				foreach ( $targets as $id ) {
					if ( ai_site_connector_site_guard_other_user_id( $id, $user_id ) ) {
						return 'delete_user';
					}
				}
			}
		}
		// Core matches routes case-insensitively, so do the same here.
		if ( preg_match( '#^/wp/v2/users/[^/]+/application-passwords(?:/|$)#i', $route ) ) {
			return 'application_passwords';
		}
		if ( ! preg_match( '#^/wp/v2/users(?:/[^/]+)?/?$#i', $route ) ) {
			return ai_site_connector_site_guard_wc_customer_request( $route, $method, $params, $user_id );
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
	 * (install, activate, deactivate, delete) or WooCommerce's plugin
	 * and theme install and activate routes (R62SEC-02). The same rule as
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
			if ( 1 === preg_match( '#^/(?:wp/v2/plugins|wc-admin/(?:onboarding/)?(?:plugins|themes)|wc-admin/marketing/overview/activate-plugin|wc/v\d+/marketplace/subscriptions/(?:activate(?:-plugin)?|auto-update)|wccom-site/v\d+/installer|wc-analytics/admin/notes/[^/]+/action)(?:/|$)#i', $candidate ) ) {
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

if ( ! function_exists( 'ai_site_connector_site_guard_settings_request' ) ) {
	/**
	 * The /wp/v2/settings names a non-read REST request sets that an AI or
	 * restricted client may not: url, email, or any name outside
	 * ai_site_connector_ai_settings_allowlist. The same rule as
	 * AI_Site_Connector_Permissions::require_no_site_settings_change() (R44SEC-01).
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @param array  $params Request params.
	 * @return string[] Refused names; empty when none.
	 */
	function ai_site_connector_site_guard_settings_request( $route, $method, array $params ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return array();
		}
		$route = '/' . ltrim( (string) $route, '/' );
		if ( 1 !== preg_match( '#^/wp/v2/settings/?$#i', $route ) && 1 !== preg_match( '#^/wp/v2/settings/?$#i', '/' . ltrim( rawurldecode( $route ), '/' ) ) ) {
			return array();
		}
		$names = null;
		if ( function_exists( 'get_registered_settings' ) ) {
			$names = array();
			foreach ( (array) get_registered_settings() as $option => $args ) {
				if ( ! empty( $args['show_in_rest'] ) ) {
					$names[] = is_array( $args['show_in_rest'] ) && ! empty( $args['show_in_rest']['name'] ) ? (string) $args['show_in_rest']['name'] : (string) $option;
				}
			}
		}
		/** This filter is documented in includes/class-permissions.php */
		$allowed = apply_filters( 'ai_site_connector_ai_settings_allowlist', array( 'title', 'description', 'timezone', 'date_format', 'time_format', 'start_of_week', 'language', 'use_smilies', 'default_category', 'default_post_format', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts', 'default_ping_status', 'default_comment_status', 'site_logo', 'site_icon' ) );
		$allowed = array_map( 'strval', (array) $allowed );
		$blocked = array();
		foreach ( array_keys( $params ) as $key ) {
			$key     = (string) $key;
			$denied  = in_array( $key, array( 'url', 'email' ), true );
			$setting = null === $names ? ( '' !== $key && '_' !== $key[0] && ! in_array( $key, array( 'access_token', 'rest_route' ), true ) ) : in_array( $key, $names, true );
			if ( $denied || ( $setting && ! in_array( $key, $allowed, true ) ) ) {
				$blocked[] = $key;
			}
		}
		return $blocked;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_option_write_request' ) ) {
	/**
	 * Whether a REST request writes to a WooCommerce route that stores
	 * options by name, /wc-admin/options or a Blueprint importer.
	 * The same rule as AI_Site_Connector_Permissions::is_option_write_request()
	 * (R62SEC-01).
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	function ai_site_connector_site_guard_option_write_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/(?:wc-admin/options|(?:wc-admin/)?blueprint/(?:import(?:-step)?|queue|process))(?:/|$)#i', $candidate ) ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_webhook_request' ) ) {
	/**
	 * Whether a REST request creates, changes or deletes a WooCommerce
	 * webhook. The same rule as
	 * AI_Site_Connector_Permissions::is_woocommerce_webhook_write_request()
	 * (R63SEC-01).
	 *
	 * @param string $route  REST route.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	function ai_site_connector_site_guard_webhook_request( $route, $method ) {
		if ( in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		$route = '/' . ltrim( (string) $route, '/' );
		foreach ( array( $route, '/' . ltrim( rawurldecode( $route ), '/' ) ) as $candidate ) {
			if ( 1 === preg_match( '#^/wc/v\d+/webhooks(?:/|$)#i', $candidate ) ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_xmlrpc_settings_refused' ) ) {
	/**
	 * The XML-RPC wp.setOptions names an AI or restricted client may not
	 * set (R45SEC-01): users_can_register always, and any name core would
	 * write that does not map to an ai_site_connector_ai_settings_allowlist
	 * entry. The same rule as
	 * AI_Site_Connector_Permissions::xmlrpc_settings_refused().
	 *
	 * @param mixed      $options      The method's options struct (name => value).
	 * @param array|null $blog_options The server's blog_options, or null when unknown.
	 * @return string[] Refused names; empty when none.
	 */
	function ai_site_connector_site_guard_xmlrpc_settings_refused( $options, $blog_options = null ) {
		if ( ! is_array( $options ) ) {
			return array();
		}
		$map = array(
			'blog_title'             => 'title',
			'blog_tagline'           => 'description',
			'time_zone'              => 'timezone',
			'date_format'            => 'date_format',
			'time_format'            => 'time_format',
			'default_comment_status' => 'default_comment_status',
			'default_ping_status'    => 'default_ping_status',
		);
		/** This filter is documented in includes/class-permissions.php */
		$allowed = apply_filters( 'ai_site_connector_ai_settings_allowlist', array( 'title', 'description', 'timezone', 'date_format', 'time_format', 'start_of_week', 'language', 'use_smilies', 'default_category', 'default_post_format', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts', 'default_ping_status', 'default_comment_status', 'site_logo', 'site_icon' ) );
		$allowed = array_map( 'strval', (array) $allowed );
		$refused = array();
		foreach ( array_keys( $options ) as $name ) {
			$name = (string) $name;
			if ( is_array( $blog_options ) && ( ! isset( $blog_options[ $name ] ) || ! is_array( $blog_options[ $name ] ) || ! empty( $blog_options[ $name ]['readonly'] ) || ! isset( $blog_options[ $name ]['option'] ) ) ) {
				continue;
			}
			if ( 'users_can_register' === $name || ! isset( $map[ $name ] ) || ! in_array( $map[ $name ], $allowed, true ) ) {
				$refused[] = $name;
			}
		}
		return $refused;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_xmlrpc_state' ) ) {
	/**
	 * State shared by the guard's wp.setOptions wrapper (R45SEC-01): the
	 * callback it replaced, the running call (its options struct, the
	 * server's blog_options and the option names it writes) and the names
	 * it is refused for (null until its first write decides).
	 *
	 * @param array|null $set Keys to store; null to read.
	 * @return array{callback: mixed, call: array{options: array, blog_options: array, targets: string[]}|null, refused: string[]|null}
	 */
	function ai_site_connector_site_guard_xmlrpc_state( $set = null ) {
		static $state = array(
			'callback' => null,
			'call'     => null,
			'refused'  => null,
		);
		if ( is_array( $set ) ) {
			$state = array_merge( $state, $set );
		}
		return $state;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_hold_option_write' ) ) {
	/**
	 * pre_update_option callback while the guard's wp.setOptions wrapper
	 * runs a call (R45SEC-01): at the first write of an option the call
	 * names, decide whether the client core signed in is an AI or
	 * restricted Application Password (or an OAuth Bearer AI client) that
	 * sets a refused name; for one, keep every option the call names
	 * unchanged. The allowlist filter runs then, after sign-in.
	 *
	 * @param mixed  $value     New value.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Current value.
	 * @return mixed $old_value to keep the option, else $value.
	 */
	function ai_site_connector_site_guard_hold_option_write( $value, $option = '', $old_value = null ) {
		$state = ai_site_connector_site_guard_xmlrpc_state();
		$call  = $state['call'];
		if ( null === $call || ! in_array( (string) $option, $call['targets'], true ) ) {
			return $value;
		}
		if ( null === $state['refused'] ) {
			$auth       = ai_site_connector_site_guard_authenticated();
			$user_id    = (int) get_current_user_id();
			$restricted = ! empty( $auth['plugins_blocked'] ) && 0 !== $user_id && $user_id === (int) $auth['user_id'];
			$refused    = $restricted ? ai_site_connector_site_guard_xmlrpc_settings_refused( $call['options'], $call['blog_options'] ) : array();
			$state      = ai_site_connector_site_guard_xmlrpc_state( array( 'refused' => $refused ) );
		}
		return array() === $state['refused'] ? $value : $old_value;
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_xmlrpc_set_options' ) ) {
	/**
	 * XML-RPC wp.setOptions where the connector does not run (R45SEC-01):
	 * the same rule as AI_Site_Connector_Permissions::xmlrpc_set_options().
	 * An AI or restricted client that sets users_can_register, an image
	 * size or any name outside the settings allowlist gets IXR 403 and no
	 * option changes. Others are unchanged.
	 *
	 * @param mixed $args Method arguments: blog ID, username, password, options.
	 * @return mixed Core's result, or an IXR_Error.
	 */
	function ai_site_connector_site_guard_xmlrpc_set_options( $args ) {
		$state    = ai_site_connector_site_guard_xmlrpc_state();
		$server   = isset( $GLOBALS['wp_xmlrpc_server'] ) && $GLOBALS['wp_xmlrpc_server'] instanceof wp_xmlrpc_server ? $GLOBALS['wp_xmlrpc_server'] : null;
		$callback = $state['callback'];
		if ( null === $server || null === $callback ) {
			return new IXR_Error( 500, __( 'XML-RPC wp.setOptions is not available.', 'ai-site-connector' ) );
		}
		$run          = static function () use ( $server, $callback, $args ) {
			if ( is_string( $callback ) && 0 === strpos( $callback, 'this:' ) ) {
				$method = substr( $callback, 5 );
				return method_exists( $server, $method ) ? $server->$method( $args ) : new IXR_Error( -32601, 'server error. requested class method "' . $method . '" does not exist.' );
			}
			return is_callable( $callback ) ? call_user_func( $callback, $args ) : new IXR_Error( -32601, 'server error. requested method wp.setOptions does not exist.' );
		};
		$options      = is_array( $args ) && isset( $args[3] ) && is_array( $args[3] ) ? $args[3] : array();
		$blog_options = (array) $server->blog_options;
		$targets      = array();
		foreach ( array_keys( $options ) as $name ) {
			if ( isset( $blog_options[ $name ]['option'] ) && empty( $blog_options[ $name ]['readonly'] ) ) {
				$targets[] = (string) $blog_options[ $name ]['option'];
			}
		}
		if ( array() === $targets ) {
			return $run();
		}
		ai_site_connector_site_guard_xmlrpc_state(
			array(
				'call'    => array(
					'options'      => $options,
					'blog_options' => $blog_options,
					'targets'      => $targets,
				),
				'refused' => null,
			)
		);
		add_filter( 'pre_update_option', 'ai_site_connector_site_guard_hold_option_write', PHP_INT_MAX, 3 );
		try {
			$result = $run();
		} finally {
			remove_filter( 'pre_update_option', 'ai_site_connector_site_guard_hold_option_write', PHP_INT_MAX );
			$after   = ai_site_connector_site_guard_xmlrpc_state();
			$refused = (array) $after['refused'];
			ai_site_connector_site_guard_xmlrpc_state(
				array(
					'call'    => null,
					'refused' => null,
				)
			);
		}
		if ( array() === $refused ) {
			return $result;
		}
		return new IXR_Error( 403, __( 'AI clients cannot change user registration or this setting over XML-RPC. Change it from wp-admin or WP-CLI.', 'ai-site-connector' ) );
	}
}

if ( ! function_exists( 'ai_site_connector_site_guard_wrap_xmlrpc_set_options' ) ) {
	/**
	 * xmlrpc_methods callback (R45SEC-01): where the connector does not
	 * run, route wp.setOptions through
	 * ai_site_connector_site_guard_xmlrpc_set_options().
	 *
	 * @param mixed $methods XML-RPC methods, keyed by method name.
	 * @return mixed The methods.
	 */
	function ai_site_connector_site_guard_wrap_xmlrpc_set_options( $methods ) {
		$own = 'ai_site_connector_site_guard_xmlrpc_set_options';
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! is_array( $methods ) || ! isset( $methods['wp.setOptions'] ) || $own === $methods['wp.setOptions'] ) {
			return $methods;
		}
		ai_site_connector_site_guard_xmlrpc_state( array( 'callback' => $methods['wp.setOptions'] ) );
		$methods['wp.setOptions'] = $own;
		return $methods;
	}

	add_filter( 'xmlrpc_methods', 'ai_site_connector_site_guard_wrap_xmlrpc_set_options', PHP_INT_MAX, 1 );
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
	 * roles, or delete another user, through core's REST routes (R17SEC-01,
	 * R49SEC-01; WooCommerce's customers routes too, R57SEC-01), or install, activate,
	 * deactivate or delete plugins through /wp/v2/plugins (R38SEC-02), or
	 * set url, email or an unlisted setting through /wp/v2/settings (R44SEC-01),
	 * or write options or manage plugins or themes through WooCommerce's
	 * routes (R62SEC-01, R62SEC-02).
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
					__( 'AI clients cannot install, activate, deactivate or delete plugins or themes. Manage them from wp-admin or WP-CLI.', 'ai-site-connector' ),
					array( 'status' => 403, 'reason' => 'plugin_management' )
				)
			);
		}
		$settings     = empty( $auth['plugins_blocked'] ) ? array() : ai_site_connector_site_guard_settings_request( $route, $method, $params );
		$option_write = ! empty( $auth['plugins_blocked'] ) && ai_site_connector_site_guard_option_write_request( $route, $method );
		if ( $option_write ) {
			foreach ( array_slice( array_keys( $params ), 0, 20 ) as $name ) {
				$settings[] = substr( (string) $name, 0, 191 );
			}
		}
		if ( $option_write || array() !== $settings ) {
			return ai_site_connector_site_guard_error_response(
				new WP_Error(
					'ai_site_connector_settings_protected',
					__( 'AI clients cannot change the site address, the admin email or this setting. Change it from wp-admin or WP-CLI.', 'ai-site-connector' ),
					array( 'status' => 403, 'reason' => 'site_settings', 'fields' => $settings )
				)
			);
		}
		if ( ! empty( $auth['plugins_blocked'] ) && ai_site_connector_site_guard_webhook_request( $route, $method ) ) {
			/** This filter is documented in includes/class-permissions.php */
			if ( true === apply_filters( 'ai_site_connector_allow_ai_woocommerce_webhooks', false, $route, strtoupper( $method ), $params ) ) {
				return $result;
			}
			return ai_site_connector_site_guard_error_response(
				new WP_Error(
					'ai_site_connector_webhook_protected',
					__( 'AI clients and restricted Application Passwords cannot create, change or delete WooCommerce webhooks. Manage them from wp-admin or WP-CLI.', 'ai-site-connector' ),
					array( 'status' => 403, 'reason' => 'woocommerce_webhook' )
				)
			);
		}
		$managed = empty( $auth['blocked'] ) ? '' : ai_site_connector_site_guard_management_request( $route, $method, $params, $user_id );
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
		} elseif ( 'delete_user' === $managed ) {
			$error = new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot delete another user. Delete users from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array( 'status' => 403, 'reason' => 'app_password_auth' )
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
	 * AI credential keeps no unfiltered_html, unfiltered_upload or edit_css
	 * (custom CSS, R58SEC-02; core maps it to unfiltered_html) for its own user, even a super admin's, unless ai_site_connector_allow_ai_unfiltered_html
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
		if ( $checking || ! is_array( $caps ) || ! in_array( (string) $cap, array( 'unfiltered_html', 'unfiltered_upload', 'edit_css' ), true ) ) {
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
	 * rest_pre_dispatch callback (R39SEC-01): turn kses, and core's block
	 * custom CSS filters (R58SEC-02), on for an AI credential whose user
	 * core set before the guard recorded it, where kses_init() on
	 * set_current_user still found unfiltered_html. Does nothing where the
	 * connector runs, when both are already on or when the client is not an
	 * AI credential.
	 *
	 * @param mixed $result Response to short-circuit with, or null.
	 * @return mixed Unchanged.
	 */
	function ai_site_connector_site_guard_refresh_kses( $result ) {
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) ) {
			return $result;
		}
		$kses_off = function_exists( 'kses_init' ) && false === has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		// Core strips block custom CSS with filters of its own, set up apart
		// from kses_init() (WordPress 7.0+, R58SEC-02).
		$css_off = function_exists( 'wp_custom_css_kses_init' ) && false === has_filter( 'content_save_pre', 'wp_strip_custom_css_from_blocks' );
		if ( ( ! $kses_off && ! $css_off ) || ! ai_site_connector_site_guard_is_ai_user( (int) get_current_user_id() ) ) {
			return $result;
		}
		if ( $kses_off && ! current_user_can( 'unfiltered_html' ) ) {
			kses_init();
			if ( function_exists( '_wp_footnotes_kses_init' ) ) {
				_wp_footnotes_kses_init();
			}
		}
		if ( $css_off && ! current_user_can( 'edit_css' ) ) {
			wp_custom_css_kses_init();
		}
		return $result;
	}

	add_filter( 'rest_pre_dispatch', 'ai_site_connector_site_guard_refresh_kses', 0, 1 );
}

if ( ! function_exists( 'ai_site_connector_site_guard_strip_block_css' ) ) {
	/**
	 * Remove block custom CSS (the style.css block attribute, WordPress
	 * 7.0+) from content an AI credential without edit_css saves
	 * (R58SEC-02). Core strips it before kses, and only from posts; this
	 * runs on the final value, and on block widgets too.
	 *
	 * @param string $content Unslashed content.
	 * @return string
	 */
	function ai_site_connector_site_guard_strip_block_css( $content ) {
		if ( ! function_exists( 'wp_strip_custom_css_from_blocks' ) || ! class_exists( 'WP_Block_Parser' ) || false === strpos( $content, '<!--' ) || current_user_can( 'edit_css' ) ) {
			return $content;
		}
		$strip = static function ( array $style ) use ( &$strip ) {
			unset( $style['css'] );
			foreach ( $style as $key => $value ) {
				if ( is_array( $value ) && array() !== $value ) {
					$style[ $key ] = $strip( $value );
					if ( array() === $style[ $key ] ) {
						unset( $style[ $key ] );
					}
				}
			}
			return $style;
		};

		$parser           = new WP_Block_Parser();
		$parser->document = $content;
		$parser->offset   = 0;
		$length           = strlen( $content );
		$out              = '';
		$at               = 0;
		while ( $parser->offset < $length ) {
			list( $type, , $attrs, $start, $size ) = $parser->next_token();
			if ( 'no-more-tokens' === $type ) {
				break;
			}
			$parser->offset = (int) $start + (int) $size;
			if ( 'block-closer' === $type || ! is_array( $attrs ) || ! isset( $attrs['style'] ) || ! is_array( $attrs['style'] ) ) {
				continue;
			}
			$style = $strip( $attrs['style'] );
			if ( $style === $attrs['style'] ) {
				continue;
			}
			if ( array() === $style ) {
				unset( $attrs['style'] );
			} else {
				$attrs['style'] = $style;
			}
			$token = substr( $content, (int) $start, (int) $size );
			$from  = strcspn( $token, '{' );
			$tail  = substr( $token, (int) strrpos( $token, '}' ) + 1 );
			$out  .= substr( $content, $at, (int) $start - $at ) . substr( $token, 0, $from ) . ( array() === $attrs ? ltrim( $tail ) : serialize_block_attributes( $attrs ) . $tail );
			$at    = $parser->offset;
		}
		return $out . substr( $content, $at );
	}

	/**
	 * widget_update_callback callback (R58SEC-02): an AI credential stores
	 * no custom CSS in a block widget either; content it left unchanged
	 * keeps its own.
	 *
	 * @param mixed $instance     Settings about to be saved, or false.
	 * @param mixed $new_instance Submitted settings.
	 * @param mixed $old_instance Stored settings.
	 * @return mixed The settings.
	 */
	function ai_site_connector_site_guard_widget_css( $instance, $new_instance = array(), $old_instance = array() ) {
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! is_array( $instance ) || ! isset( $instance['content'] ) || ! is_string( $instance['content'] ) ) {
			return $instance;
		}
		if ( ! ai_site_connector_site_guard_is_ai_user( (int) get_current_user_id() ) ) {
			return $instance;
		}
		if ( is_array( $new_instance ) && is_array( $old_instance ) && isset( $new_instance['content'], $old_instance['content'] ) && $new_instance['content'] === $old_instance['content'] ) {
			return $instance;
		}
		$instance['content'] = ai_site_connector_site_guard_strip_block_css( $instance['content'] );
		return $instance;
	}

	add_filter( 'widget_update_callback', 'ai_site_connector_site_guard_widget_css', PHP_INT_MAX, 3 );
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
		if ( ! is_array( $data ) || ! is_array( $unsanitized_postarr ) ) {
			return $data;
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) || ! ai_site_connector_site_guard_is_ai_user( (int) get_current_user_id() ) ) {
			return $data;
		}
		// No block custom CSS in what it saves (R58SEC-02), before the loop
		// below puts a field it left unchanged back as stored.
		foreach ( array( 'post_content', 'post_content_filtered' ) as $field ) {
			if ( isset( $data[ $field ] ) && is_string( $data[ $field ] ) && false !== strpos( $data[ $field ], '<!--' ) ) {
				$data[ $field ] = wp_slash( ai_site_connector_site_guard_strip_block_css( (string) wp_unslash( $data[ $field ] ) ) );
			}
		}
		if ( ! $is_update || empty( $unsanitized_postarr['ID'] ) ) {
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
