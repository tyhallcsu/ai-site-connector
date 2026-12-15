<?php
/**
 * Request correlation ID (R5UX-10).
 *
 * One ID per REST (and so MCP) HTTP request. It is sent back as the
 * X-Request-Id response header, added to plugin REST error data and MCP
 * error payloads, and stored on every audit row the request writes, so
 * "the agent said it failed" can be matched to the exact audit row.
 *
 * A well-formed incoming X-Request-Id (8-64 characters: letters, digits,
 * dot, underscore, colon, dash; starting with a letter or digit) is reused
 * so a client or proxy can supply its own trace ID. Anything else is
 * ignored and a random ID is generated.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Request_Id {

	const HEADER = 'X-Request-Id';

	/** Shape of an accepted incoming ID; also bounds the audit column (64). */
	const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\-]{7,63}$/';

	/** @var string Current request's ID; '' until started. */
	private static $id = '';

	public static function register_hooks(): void {
		// Priority 0: before the scope gate (9) and route callbacks, so
		// their audit rows and errors already carry the ID.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'on_pre_dispatch' ), 0, 3 );
		// Priority 20: after the error annotation (10), and also for
		// responses that never reached dispatch (authentication errors).
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'on_post_dispatch' ), 20, 3 );
		add_filter( 'rest_exposed_cors_headers', array( __CLASS__, 'expose_header' ) );
	}

	/**
	 * Whether a client-supplied ID is acceptable.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_valid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::PATTERN, $value );
	}

	/**
	 * Start (or return) this request's ID. Idempotent: the first call wins.
	 *
	 * @param mixed $incoming Client-supplied ID; null reads the
	 *                        X-Request-Id request header from $_SERVER.
	 * @return string
	 */
	public static function start( $incoming = null ): string {
		if ( '' !== self::$id ) {
			return self::$id;
		}
		if ( null === $incoming && isset( $_SERVER['HTTP_X_REQUEST_ID'] ) && is_string( $_SERVER['HTTP_X_REQUEST_ID'] ) ) {
			// Validated against PATTERN below; never stored unvalidated.
			$incoming = trim( wp_unslash( $_SERVER['HTTP_X_REQUEST_ID'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		/**
		 * Filter whether a well-formed incoming X-Request-Id is reused.
		 *
		 * @param bool $honour Default true.
		 */
		$honour   = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'ai_site_connector_honour_incoming_request_id', true ) : true;
		self::$id = ( $honour && self::is_valid( $incoming ) ) ? (string) $incoming : bin2hex( random_bytes( 16 ) );
		return self::$id;
	}

	/**
	 * This request's ID, or '' when none was started.
	 *
	 * @return string
	 */
	public static function get(): string {
		return self::$id;
	}

	/**
	 * ID for an audit row: started on demand during a REST request, so rows
	 * written before dispatch (authentication) still carry it; '' for
	 * WP-CLI, cron and admin screens unless already started.
	 *
	 * @return string
	 */
	public static function for_audit(): string {
		if ( '' === self::$id && defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return self::start();
		}
		return self::$id;
	}

	/** Forget the current ID (tests; long-running processes). */
	public static function reset(): void {
		self::$id = '';
	}

	/**
	 * Start the ID from the request's own header before dispatch.
	 *
	 * @param mixed           $result  Pre-dispatch result (passed through).
	 * @param mixed           $server  REST server (unused).
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function on_pre_dispatch( $result, $server, $request ) {
		unset( $server );
		self::start( self::header_from( $request ) );
		return $result;
	}

	/**
	 * Send the X-Request-Id header and add data.request_id to plugin
	 * namespace error bodies.
	 *
	 * @param WP_HTTP_Response|mixed $response Response.
	 * @param mixed                  $server   REST server (unused).
	 * @param WP_REST_Request|mixed  $request  Request.
	 * @return WP_HTTP_Response|mixed
	 */
	public static function on_post_dispatch( $response, $server, $request ) {
		unset( $server );
		if ( ! ( $response instanceof WP_HTTP_Response ) ) {
			return $response;
		}
		$id = self::start( self::header_from( $request ) );
		$response->header( self::HEADER, $id );

		$prefix = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/';
		$route  = ( $request instanceof WP_REST_Request ) ? (string) $request->get_route() : '';
		if ( $response->get_status() < 400 || 0 !== stripos( $route, $prefix ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['code'] ) && ( ! isset( $data['data'] ) || is_array( $data['data'] ) ) ) {
			$data['data']['request_id'] = $id;
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Let browser clients read the header.
	 *
	 * @param string[] $headers Exposed headers.
	 * @return string[]
	 */
	public static function expose_header( $headers ) {
		$headers   = (array) $headers;
		$headers[] = self::HEADER;
		return array_values( array_unique( $headers ) );
	}

	/**
	 * The X-Request-Id header of a REST request, or null.
	 *
	 * @param mixed $request Request.
	 * @return string|null
	 */
	private static function header_from( $request ) {
		if ( ! ( $request instanceof WP_REST_Request ) ) {
			return null;
		}
		$value = $request->get_header( 'x_request_id' );
		return is_string( $value ) ? trim( $value ) : null;
	}
}
