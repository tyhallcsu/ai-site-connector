<?php
/**
 * tools.listChanged for the MCP endpoint (FEAT-30).
 *
 * tools/list marks each tool available, dry-run only or UNAVAILABLE for
 * the caller. Clients cache that list, so after an administrator changes
 * tool permissions, read-only mode, the caller's role or the password's
 * route scopes, expiry, IP allowlist or site allowlist, or activates ACF or WooCommerce, they keep offering
 * tools that are now refused, or hide ones that were just enabled.
 *
 * The endpoint has no standing server-to-client stream (GET answers 405),
 * so the notification rides on the next request instead: Streamable HTTP
 * lets a server answer a POSTed request with a text/event-stream that
 * carries notifications before the response. When the access state differs
 * from what this credential last listed, and the client accepts
 * text/event-stream (the spec requires clients to), the reply is
 * notifications/tools/list_changed followed by the JSON-RPC response, both
 * as SSE "message" events. Every other reply stays plain JSON.
 *
 * "Last listed" is a fingerprint per user and Application Password, kept
 * in a transient for a day; a client that never called tools/list is never
 * notified.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_MCP_List_Changed {

	const TRANSIENT_PREFIX = 'asc_mcp_tools_seen_';

	/** @var array[] Notifications to send before the current response. */
	private static $pending = array();

	/**
	 * Fingerprint of everything an administrator can change that alters
	 * the caller's tools/list: tool permissions, read-only mode, the
	 * core-route switch, the kill switch, the caller's capabilities, the
	 * route scopes, expiry, IP allowlist and site allowlist of the
	 * Application Password in use, and whether ACF and WooCommerce are
	 * active (their tools appear and disappear with them) (R5API-04,
	 * R5SEC-19).
	 *
	 * @return string
	 */
	public static function fingerprint() {
		$caps = array();
		if ( function_exists( 'get_userdata' ) ) {
			$user = get_userdata( (int) get_current_user_id() );
			if ( $user ) {
				$caps = array_keys( array_filter( (array) $user->allcaps ) );
				sort( $caps );
			}
		}
		$state = array(
			'permissions'  => (array) get_option( AI_Site_Connector_Permissions::OPTION_KEY, array() ),
			'read_only'    => (bool) get_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, false ),
			'core'         => (bool) get_option( AI_Site_Connector_Permissions::CORE_SWITCHES_OPTION, 1 ),
			'disabled'     => (bool) get_option( AI_Site_Connector_Permissions::DISABLED_OPTION, false ),
			'caps'         => $caps,
			'credential'   => self::credential_state(),
			'integrations' => class_exists( 'AI_Site_Connector_Integrations' ) ? array(
				'acf'         => AI_Site_Connector_Integrations::acf_active(),
				'woocommerce' => AI_Site_Connector_Integrations::woocommerce_active(),
			) : array(),
		);
		ksort( $state['permissions'] );
		return substr( md5( (string) wp_json_encode( $state ) ), 0, 16 );
	}

	/**
	 * Access limits of the Application Password in use, in a stable order:
	 * route scopes, expiry, IP allowlist and site allowlist (R5API-04,
	 * R5SEC-19). Empty when no password is in use. Read from one extras
	 * lookup so the fingerprint stays one meta read per request; usage
	 * counters and reminder flags in the same blob are left out because they
	 * change on every call without changing the tool list.
	 *
	 * @return array
	 */
	private static function credential_state() {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) || ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return array();
		}
		$uuid = AI_Site_Connector_App_Password_Resolver::current_uuid();
		$user = (int) get_current_user_id();
		if ( ! $uuid || ! $user ) {
			return array();
		}
		$extras = AI_Site_Connector_App_Password_Meta::get_extras( $user, $uuid );

		$scopes = array();
		foreach ( isset( $extras['scopes'] ) && is_array( $extras['scopes'] ) ? $extras['scopes'] : array() as $scope ) {
			if ( is_array( $scope ) && isset( $scope['route'] ) ) {
				$scopes[] = strtoupper( isset( $scope['method'] ) ? (string) $scope['method'] : '*' ) . ' ' . (string) $scope['route'];
			}
		}
		sort( $scopes );

		$ips = array();
		foreach ( isset( $extras['ip_allowlist'] ) && is_array( $extras['ip_allowlist'] ) ? $extras['ip_allowlist'] : array() as $cidr ) {
			if ( is_scalar( $cidr ) ) {
				$ips[] = strtolower( trim( (string) $cidr ) );
			}
		}
		sort( $ips );

		$sites = isset( $extras['blog_ids'] ) && is_array( $extras['blog_ids'] ) ? array_map( 'intval', $extras['blog_ids'] ) : array();
		sort( $sites );

		return array(
			'scopes'  => $scopes,
			'expires' => isset( $extras['expires_at'] ) && (int) $extras['expires_at'] > 0 ? (int) $extras['expires_at'] : 0,
			'ips'     => array_values( array_unique( $ips ) ),
			'sites'   => array_values( array_unique( $sites ) ),
		);
	}

	/**
	 * Note a request (one with an id) before it is answered. initialize and
	 * tools/list record the current fingerprint; any other request queues
	 * notifications/tools/list_changed when the fingerprint moved since.
	 *
	 * @param WP_REST_Request|mixed $request MCP request.
	 * @param string               $method  JSON-RPC method.
	 */
	public static function observe( $request, $method ) {
		self::$pending = array();
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) || ! function_exists( 'get_current_user_id' ) ) {
			return;
		}
		$key     = self::storage_key();
		$current = self::fingerprint();
		$seen    = get_transient( $key );
		if ( in_array( $method, array( 'initialize', 'tools/list' ), true ) ) {
			if ( $seen !== $current ) {
				set_transient( $key, $current, DAY_IN_SECONDS );
			}
			return;
		}
		if ( ! is_string( $seen ) || '' === $seen || $seen === $current ) {
			return;
		}
		if ( ! ( $request instanceof WP_REST_Request ) || ! self::accepts_event_stream( $request->get_header( 'accept' ) ) ) {
			// Cannot deliver it on this reply; try again on the next one.
			return;
		}
		self::$pending[] = array(
			'jsonrpc' => '2.0',
			'method'  => 'notifications/tools/list_changed',
		);
		// Told once; the client re-lists, which records the fingerprint again.
		set_transient( $key, $current, DAY_IN_SECONDS );
	}

	/**
	 * Notifications queued for the current reply.
	 *
	 * @return array[]
	 */
	public static function pending() {
		return self::$pending;
	}

	/**
	 * Whether an Accept header allows text/event-stream.
	 *
	 * @param string|null $accept Accept header.
	 * @return bool
	 */
	public static function accepts_event_stream( $accept ) {
		if ( ! is_string( $accept ) || '' === $accept ) {
			return false;
		}
		foreach ( explode( ',', strtolower( $accept ) ) as $part ) {
			$bits = array_map( 'trim', explode( ';', $part ) );
			if ( 'text/event-stream' !== $bits[0] ) {
				continue;
			}
			foreach ( array_slice( $bits, 1 ) as $param ) {
				if ( 1 === preg_match( '/^q\s*=\s*0(\.0*)?$/', $param ) ) {
					return false;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * rest_pre_serve_request: send a reply with queued notifications as an
	 * SSE stream. Runs after the MCP server's own 202 handling.
	 *
	 * @param bool                  $served  Whether the request was already served.
	 * @param WP_HTTP_Response|mixed $result  Response about to be sent.
	 * @param WP_REST_Request|mixed  $request Request being served.
	 * @return bool
	 */
	public static function serve( $served, $result, $request ) {
		if ( $served || ! self::$pending || ! ( $result instanceof WP_HTTP_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $served;
		}
		if ( 200 !== (int) $result->get_status() || ! is_array( $result->get_data() ) ) {
			return $served;
		}
		$route = strtolower( untrailingslashit( (string) $request->get_route() ) );
		if ( strtolower( '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ) !== $route ) {
			return $served;
		}
		$body          = self::event_stream( self::$pending, $result->get_data() );
		self::$pending = array();
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/event-stream; charset=utf-8' );
			header( 'Cache-Control: no-cache' );
		}
		// SSE framing of JSON-encoded JSON-RPC messages, not HTML.
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		return true;
	}

	/**
	 * SSE body: one "message" event per notification, then the response.
	 * wp_json_encode() never emits a raw newline, so each message fits one
	 * data line.
	 *
	 * @param array[] $notifications JSON-RPC notifications.
	 * @param array   $response      JSON-RPC response.
	 * @return string
	 */
	public static function event_stream( array $notifications, array $response ) {
		$out = '';
		foreach ( array_merge( $notifications, array( $response ) ) as $message ) {
			$out .= "event: message\ndata: " . wp_json_encode( $message, JSON_UNESCAPED_SLASHES ) . "\n\n";
		}
		return $out;
	}

	/**
	 * Transient key for this user and Application Password.
	 *
	 * @return string
	 */
	private static function storage_key() {
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		return self::TRANSIENT_PREFIX . md5( (int) get_current_user_id() . '|' . $uuid );
	}
}
