<?php
/**
 * tools.listChanged (FEAT-30) and resources.listChanged (R16API-04) for
 * the MCP endpoint.
 *
 * tools/list marks each tool available, dry-run only or UNAVAILABLE for
 * the caller. Clients cache that list, so after an administrator changes
 * tool permissions, read-only mode, the caller's role or the password's
 * route scopes, expiry, IP allowlist or site allowlist, or activates ACF or WooCommerce, they keep offering
 * tools that are now refused, or hide ones that were just enabled. The
 * same holds after a plugin upgrade that changes the tools, or a plugin
 * that registers a post status or REST post type (R17API-02).
 *
 * The endpoint has no standing server-to-client stream (GET answers 405),
 * so the notification rides on the next request instead: Streamable HTTP
 * lets a server answer a POSTed request with a text/event-stream that
 * carries notifications before the response. When the access state differs
 * from what this credential last listed, and the client accepts
 * text/event-stream (the spec requires clients to), the reply is
 * notifications/tools/list_changed followed by the JSON-RPC response, both
 * as SSE "message" events. Every other reply stays plain JSON.
 * resources/list and resources/templates/list are filtered by the same
 * access state, so a client that listed resources gets
 * notifications/resources/list_changed the same way.
 *
 * "Last listed" is a fingerprint per user, Application Password and list,
 * kept in a transient for a day; a client that never called tools/list
 * (or resources/list) is never notified about that list.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_MCP_List_Changed {

	const TRANSIENT_PREFIX = 'asc_mcp_tools_seen_';

	/**
	 * The lists a client can cache, keyed by the suffix of their transient
	 * prefix (R16API-04): the requests that (re)fetch each one, and the
	 * notification that tells the client it moved. initialize counts for
	 * tools: clients list tools right after it. Static resources and
	 * resource templates share one notification but are fetched separately,
	 * so each keeps its own fingerprint: re-fetching one must not hide that
	 * the other is stale. Every prefix starts with TRANSIENT_PREFIX, so
	 * uninstall.php removes them with the tools/list fingerprints.
	 */
	const LISTS = array(
		''              => array( array( 'initialize', 'tools/list' ), 'notifications/tools/list_changed' ),
		'resources_'    => array( array( 'resources/list' ), 'notifications/resources/list_changed' ),
		'res_template_' => array( array( 'resources/templates/list' ), 'notifications/resources/list_changed' ),
	);

	/** @var array[] Notifications to send before the current response. */
	private static $pending = array();

	/**
	 * Fingerprint of everything an administrator can change that alters
	 * the caller's tools/list: tool permissions, read-only mode, the
	 * core-route switch, the kill switch, the caller's capabilities, the
	 * route scopes, expiry, IP allowlist and site allowlist of the
	 * Application Password in use, and whether ACF and WooCommerce are
	 * active (their tools appear and disappear with them) (R5API-04,
	 * R5SEC-19). Also the plugin version and a hash of the tool and
	 * resource definitions, post statuses and REST post type routes, so an
	 * upgrade that adds, removes or re-schemas a tool, or a plugin that
	 * registers a status or post type, notifies too (R17API-02).
	 *
	 * @return string
	 */
	public static function fingerprint() {
		return substr( md5( (string) wp_json_encode( self::state() ) ), 0, 16 );
	}

	/**
	 * What fingerprint() hashes, see there.
	 *
	 * @return array
	 */
	public static function state() {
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
			'version'      => defined( 'AI_SITE_CONNECTOR_VERSION' ) ? (string) AI_SITE_CONNECTOR_VERSION : '',
			'definitions'  => self::definitions_signature(),
		);
		ksort( $state['permissions'] );
		return $state;
	}

	/**
	 * Hash of the tool and resource definitions (R17API-02), or '' when the
	 * MCP server is not loaded. A failure to build them must not break the
	 * request being observed: tools/list reports that failure itself.
	 *
	 * @return string
	 */
	private static function definitions_signature() {
		if ( ! class_exists( 'AI_Site_Connector_MCP_Server' ) ) {
			return '';
		}
		try {
			return AI_Site_Connector_MCP_Server::list_signature();
		} catch ( Throwable $e ) {
			return '';
		}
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
	 * Note a request (one with an id, or the requests of one batch) before
	 * it is answered. initialize and tools/list record the current
	 * fingerprint for the tool list; resources/list and
	 * resources/templates/list each record it for their own list (R16API-04:
	 * all are filtered by the same access state). Any other request
	 * queues notifications/tools/list_changed and/or
	 * notifications/resources/list_changed (once) for each list the
	 * credential fetched whose fingerprint moved since.
	 *
	 * @param WP_REST_Request|mixed $request MCP request.
	 * @param string|string[]      $methods JSON-RPC method, or the methods of a batch.
	 */
	public static function observe( $request, $methods ) {
		self::$pending = array();
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) || ! function_exists( 'get_current_user_id' ) ) {
			return;
		}
		$methods = array_map( 'strval', (array) $methods );
		$current = self::fingerprint();
		$stream  = null;
		foreach ( self::LISTS as $list => $spec ) {
			$key  = self::storage_key( $list );
			$seen = get_transient( $key );
			if ( array_intersect( $methods, $spec[0] ) ) {
				if ( $seen !== $current ) {
					set_transient( $key, $current, DAY_IN_SECONDS );
				}
				continue;
			}
			if ( ! is_string( $seen ) || '' === $seen || $seen === $current ) {
				continue;
			}
			if ( null === $stream ) {
				$stream = $request instanceof WP_REST_Request && self::accepts_event_stream( $request->get_header( 'accept' ) );
			}
			if ( ! $stream ) {
				// Cannot deliver it on this reply; try again on the next one.
				continue;
			}
			$note = array(
				'jsonrpc' => '2.0',
				'method'  => $spec[1],
			);
			if ( ! in_array( $note, self::$pending, true ) ) {
				self::$pending[] = $note;
			}
			// Told once; the client re-lists, which records the fingerprint again.
			set_transient( $key, $current, DAY_IN_SECONDS );
		}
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
	 * Transient key for this user, Application Password and list.
	 *
	 * @param string $list Key of LISTS ('' for tools).
	 * @return string
	 */
	public static function storage_key( $list = '' ) {
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		return self::TRANSIENT_PREFIX . $list . md5( (int) get_current_user_id() . '|' . $uuid );
	}
}
