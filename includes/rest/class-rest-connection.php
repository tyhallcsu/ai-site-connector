<?php
/**
 * Credential routes: password rotation and the one-time connection-pack link.
 *
 * Route group of AI_Site_Connector_REST_Controller (QAL-10). The facade registers
 * this group from register_routes() in the original order and keeps a
 * delegating wrapper for every public method; permission callbacks stay
 * on the facade's shared auth_* helpers.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_REST_Connection {

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/credentials/rotate-password',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_rotate_password' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_admin' ),
				'args'                => array(
					'user_id' => array( 'type' => 'integer', 'required' => true ),
					'uuid'    => array( 'type' => 'string',  'required' => true ),
					'name'    => array( 'type' => 'string',  'required' => false ),
				),
			)
		);

		// One-time-token connection-pack download. Public on purpose: the
		// token IS the credential. 5-minute single-use TTL enforced by the
		// transient. GET only shows a landing page (link-preview bots fetch
		// DMed URLs); POST consumes the token and returns the pack (SEC-05).
		// Captured tokens that have already been consumed get 410.
		register_rest_route(
			$ns,
			'/connection-pack/(?P<token>[A-Za-z0-9]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'route_pack_token_landing' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'token' => array( 'type' => 'string', 'required' => true ),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'route_consume_pack_token' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'token' => array( 'type' => 'string', 'required' => true ),
					),
				),
			)
		);
	}

	/**
	 * GET /connection-pack/<token>: a landing page with a Download button.
	 * Never consumes the token, so a chat app's link preview can't burn it.
	 */
	public static function route_pack_token_landing( WP_REST_Request $request ) {
		$token   = (string) $request->get_param( 'token' );
		$pending = AI_Site_Connector_Connection_Pack_Token::is_pending( $token );
		$data    = array(
			'status' => $pending ? 'ready' : 'expired',
			'method' => 'POST',
		);
		return self::landing_response( $token, $pending, $data );
	}

	/**
	 * Build a landing-page response (HTML, marked with LANDING_HEADER).
	 *
	 * @param string $token   Plain token (only used to build the form action).
	 * @param bool   $pending Whether the token still holds a pack.
	 * @param array  $data    Extra response data (never the pack).
	 * @return WP_REST_Response
	 */
	private static function landing_response( $token, $pending, array $data ) {
		$data['html'] = AI_Site_Connector_Connection_Pack_Token::landing_html( $token, $pending );
		$response     = new WP_REST_Response( $data, $pending ? 200 : 410 );
		$response->header( AI_Site_Connector_Connection_Pack_Token::LANDING_HEADER, '1' );
		$response->header( 'Content-Type', 'text/html; charset=utf-8' );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		return $response;
	}

	/**
	 * Print the connection-pack landing page as HTML instead of JSON.
	 * Hooked on rest_pre_serve_request; only acts on responses marked by
	 * route_pack_token_landing() (the headers, incl. Content-Type, are
	 * already sent by the time this filter runs).
	 *
	 * @param bool  $served
	 * @param mixed $result Usually a WP_HTTP_Response; other filters may pass anything.
	 * @return bool
	 */
	public static function serve_pack_landing_html( $served, $result ) {
		if ( $served || ! ( $result instanceof WP_HTTP_Response ) ) {
			return $served;
		}
		$headers = $result->get_headers();
		$data    = $result->get_data();
		if ( empty( $headers[ AI_Site_Connector_Connection_Pack_Token::LANDING_HEADER ] ) || ! is_array( $data ) || ! isset( $data['html'] ) ) {
			return $served;
		}
		echo $data['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in landing_html().
		return true;
	}

	/**
	 * POST /connection-pack/<token>: consume the token and return the pack.
	 */
	public static function route_consume_pack_token( WP_REST_Request $request ) {
		$token = (string) $request->get_param( 'token' );
		$pack  = AI_Site_Connector_Connection_Pack_Token::consume( $token );
		if ( is_wp_error( $pack ) ) {
			// A browser (the landing page's Download button, clicked again
			// or after the TTL) gets the friendly expired page instead of
			// raw REST JSON (R16UX-02). Scripts that do not ask for HTML
			// keep the JSON error. The expired page never holds the pack.
			if ( self::wants_html( $request ) ) {
				$status = $pack->get_error_data();
				return self::landing_response(
					$token,
					false,
					array(
						'status'  => 'expired',
						'code'    => $pack->get_error_code(),
						'message' => $pack->get_error_message(),
						'data'    => is_array( $status ) ? $status : array( 'status' => 410 ),
					)
				);
			}
			return $pack;
		}
		// Force download — this is JSON containing a plaintext password.
		$response = new WP_REST_Response( $pack, 200 );
		$response->header( 'Content-Disposition', 'attachment; filename="ai-site-connector-pack.json"' );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * Whether the client asked for an HTML page (a browser form POST sends
	 * Accept: text/html; curl and API clients send JSON or wildcard).
	 *
	 * @param WP_REST_Request $request
	 * @return bool
	 */
	private static function wants_html( WP_REST_Request $request ) {
		foreach ( explode( ',', (string) $request->get_header( 'accept' ) ) as $range ) {
			$parts = array_map( 'trim', explode( ';', $range ) );
			if ( 'text/html' !== strtolower( (string) array_shift( $parts ) ) ) {
				continue;
			}
			$q = 1.0;
			foreach ( $parts as $param ) {
				if ( 1 === preg_match( '/^q\s*=\s*([0-9.]+)$/i', $param, $m ) ) {
					$q = (float) $m[1];
				}
			}
			return $q > 0;
		}
		return false;
	}

	public static function route_rotate_password( WP_REST_Request $request ) {
		$guard = self::rotate_password_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$user_id = (int) $request->get_param( 'user_id' );
		$uuid    = (string) $request->get_param( 'uuid' );
		$name    = $request->get_param( 'name' );
		$allowed = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$res = AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid, $name );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( $res );
	}

	/**
	 * Request-level gate for POST /credentials/rotate-password (SEC-08).
	 *
	 * Rotation mints a new credential, so it is refused when:
	 *  - the request authenticated with an Application Password. A leaked
	 *    agent credential must not rotate the user's other passwords (lockout)
	 *    or mint a replacement that outlives revocation of the original.
	 *    Rotate from wp-admin or WP-CLI instead.
	 *  - the request is an OAuth Bearer AI client (R22SEC-01): the plaintext
	 *    password it would receive outlives revocation of the OAuth token.
	 *  - read-only mode is on.
	 *
	 * @return true|WP_Error
	 */
	private static function rotate_password_guard() {
		$app_password = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) && AI_Site_Connector_App_Password_Resolver::current_uuid();
		if ( $app_password || AI_Site_Connector_Permissions::is_bearer_ai_request() ) {
			AI_Site_Connector_Audit_Log::record(
				'application_password_rotation_refused',
				array(
					'status'  => 'denied',
					'message' => $app_password
						? 'REST rotate-password refused: the request authenticated with an Application Password.'
						: 'REST rotate-password refused: the request is an OAuth Bearer AI client.',
					'meta'    => array( 'auth' => $app_password ? 'application_password' : 'oauth2_bearer' ),
				)
			);
			return new WP_Error(
				'rest_forbidden_app_password_auth',
				__( 'Application Passwords cannot rotate credentials. Rotate from wp-admin or WP-CLI.', 'ai-site-connector' ),
				array( 'status' => 403, 'reason' => 'app_password_auth' )
			);
		}
		if ( AI_Site_Connector_Permissions::is_read_only() ) {
			return new WP_Error(
				'rest_forbidden_read_only',
				AI_Site_Connector_Permissions::gate_message( 'read_only_mode' ),
				array( 'status' => 403, 'reason' => 'read_only_mode' )
			);
		}
		return true;
	}
}
