<?php
/**
 * /.well-known/ai-site-connector.json discovery file.
 *
 * Lets AI tools auto-detect the plugin's REST namespace, MCP endpoint,
 * OpenAPI URL, and supported auth methods without trial-and-error
 * probing. Modeled on the OAuth well-known pattern.
 *
 * Also serves OAuth 2.0 Protected Resource Metadata (RFC 9728) at
 * /.well-known/oauth-protected-resource[/<resource path>] for the MCP
 * endpoint, but only when an OAuth authorization server is configured
 * (API-29). This plugin is not an authorization server: an OAuth server
 * plugin (or an external identity provider) must issue the tokens and
 * authenticate Bearer requests through WordPress's determine_current_user.
 * Configure the issuer URL(s) with the AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS
 * constant (comma-separated) or the ai_site_connector_oauth_authorization_servers
 * filter.
 *
 * Disable via constant AI_SITE_CONNECTOR_DISCOVERY_DISABLE.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Discovery {

	const QUERY_VAR = 'ai_site_connector_wellknown';

	/** RFC 9728 well-known path prefix. */
	const PROTECTED_RESOURCE_PATH = '/.well-known/oauth-protected-resource';

	public static function register_hooks() {
		if ( defined( 'AI_SITE_CONNECTOR_DISCOVERY_DISABLE' ) && AI_SITE_CONNECTOR_DISCOVERY_DISABLE ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'register_rewrite' ) );
		add_filter( 'query_vars', array( __CLASS__, 'register_query_var' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ) );
		// No rewrite rule: matched on the raw path so upgrades need no flush
		// and it answers before WordPress resolves a query.
		add_action( 'parse_request', array( __CLASS__, 'maybe_serve_protected_resource' ), 0 );
	}

	/**
	 * OAuth authorization server issuer URLs that protect the MCP endpoint.
	 * Empty (the default) means Application Passwords only.
	 *
	 * @return string[] Absolute https:// issuer URLs (http:// only for localhost).
	 */
	public static function oauth_authorization_servers() {
		$servers = array();
		// wp-config.php may define any type; only a string is used.
		$configured = defined( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS' ) ? constant( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS' ) : null;
		if ( is_string( $configured ) && '' !== $configured ) {
			$servers = explode( ',', $configured );
		}
		/**
		 * OAuth 2.0 authorization servers (issuer URLs) whose access tokens
		 * this site accepts for the MCP endpoint. Return the issuer(s) of the
		 * OAuth server plugin or identity provider that authenticates Bearer
		 * tokens on this site. The connector advertises them; it does not
		 * validate tokens itself.
		 *
		 * @param array $servers Issuer URLs (strings; anything else is ignored).
		 */
		$servers = apply_filters( 'ai_site_connector_oauth_authorization_servers', $servers );
		$out     = array();
		foreach ( (array) $servers as $server ) {
			$server = is_string( $server ) ? trim( $server ) : '';
			if ( self::is_valid_issuer( $server ) && ! in_array( $server, $out, true ) ) {
				$out[] = $server;
			}
		}
		return $out;
	}

	/**
	 * RFC 8414 issuers: https, no query or fragment. http is accepted only
	 * for a loopback host (local development).
	 */
	private static function is_valid_issuer( $url ) {
		$parts = '' === $url ? false : wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/**
	 * The MCP endpoint URL, the protected resource identifier.
	 */
	public static function mcp_resource_url() {
		return rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
	}

	/**
	 * RFC 9728 metadata URL for the MCP resource: the well-known prefix is
	 * inserted between the host and the resource's full path (section 3.1).
	 *
	 * R22API-01: built from the resource URL's scheme, host and port, not
	 * home_url(), so on a subdirectory install (home https://ex.com/blog)
	 * the URL is https://ex.com/.well-known/oauth-protected-resource/blog/wp-json/...
	 * rather than a non-standard /blog/.well-known/... location.
	 */
	public static function protected_resource_metadata_url() {
		$parts    = wp_parse_url( self::mcp_resource_url() );
		$parts    = is_array( $parts ) ? $parts : array();
		$resource = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		if ( empty( $parts['host'] ) ) {
			return home_url( self::PROTECTED_RESOURCE_PATH . '/' . ltrim( $resource, '/' ) );
		}
		$origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$url    = $origin . self::PROTECTED_RESOURCE_PATH . '/' . ltrim( $resource, '/' );
		/**
		 * Filters the advertised RFC 9728 metadata URL. A subdirectory site
		 * that cannot route the host-root well-known path to WordPress can
		 * return the in-WordPress form, home_url( '/.well-known/oauth-protected-resource' ).
		 *
		 * @param string $url Metadata URL, well-known segment right after the host.
		 */
		/** @var mixed $filtered A filter callback can return anything. */
		$filtered = apply_filters( 'ai_site_connector_oauth_protected_resource_metadata_url', $url );
		return is_string( $filtered ) && '' !== $filtered ? $filtered : $url;
	}

	/**
	 * RFC 9728 protected resource metadata, or null when no authorization
	 * server is configured.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function protected_resource_metadata() {
		$servers = self::oauth_authorization_servers();
		if ( empty( $servers ) ) {
			return null;
		}
		return array(
			'resource'                 => self::mcp_resource_url(),
			'authorization_servers'    => $servers,
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => 'AI Site Connector MCP',
			'resource_documentation'   => 'https://github.com/tyhallcsu/ai-site-connector/blob/main/docs/DISCOVERY.md',
		);
	}

	/**
	 * The WWW-Authenticate value for a 401 from the MCP endpoint: always the
	 * Basic (Application Password) challenge, preceded by a Bearer challenge
	 * pointing at the resource metadata when OAuth is configured (RFC 9728
	 * section 5.1), so remote MCP clients can discover how to sign in.
	 *
	 * @return string
	 */
	public static function www_authenticate_header() {
		$basic = 'Basic realm="' . self::quote( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '", charset="UTF-8"';
		$served = ! ( defined( 'AI_SITE_CONNECTOR_DISCOVERY_DISABLE' ) && AI_SITE_CONNECTOR_DISCOVERY_DISABLE );
		if ( ! $served || empty( self::oauth_authorization_servers() ) ) {
			return $basic;
		}
		return 'Bearer resource_metadata="' . self::quote( self::protected_resource_metadata_url() ) . '", ' . $basic;
	}

	/** Escape a quoted-string parameter value (RFC 9110 section 5.6.4). */
	private static function quote( $value ) {
		return addcslashes( (string) $value, '"\\' );
	}

	/**
	 * Whether a request path addresses the protected resource metadata,
	 * either the root form or the MCP-path form.
	 *
	 * @param string $path Request path relative to the site root, no query.
	 * @return bool
	 */
	public static function is_protected_resource_path( $path ) {
		$path = '/' . trim( (string) $path, '/' );
		if ( self::PROTECTED_RESOURCE_PATH === $path ) {
			return true;
		}
		$resource = '/' . trim( (string) wp_parse_url( self::mcp_resource_url(), PHP_URL_PATH ), '/' );
		return strtolower( self::PROTECTED_RESOURCE_PATH . $resource ) === strtolower( $path );
	}

	/**
	 * Serve the RFC 9728 document. 404 (nothing echoed by us) when OAuth is
	 * not configured, so sites without it look exactly as before.
	 *
	 * @return void
	 */
	public static function maybe_serve_protected_resource() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared, never output.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		if ( '' !== $home && '/' !== $home && 0 === strpos( $path, rtrim( $home, '/' ) . '/' ) ) {
			$path = substr( $path, strlen( rtrim( $home, '/' ) ) );
		}
		if ( false === strpos( $path, '/.well-known/' ) || ! self::is_protected_resource_path( $path ) ) {
			return;
		}
		$metadata = self::protected_resource_metadata();
		if ( null === $metadata ) {
			return;
		}
		self::send_public_json_headers();
		echo wp_json_encode( $metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Headers of the public well-known documents. They are the same for every
	 * caller and cacheable for five minutes.
	 *
	 * @return array<string, string>
	 */
	public static function public_json_headers() {
		return array(
			'Content-Type'                => 'application/json; charset=utf-8',
			'Cache-Control'               => 'public, max-age=300',
			'Access-Control-Allow-Origin' => '*',
		);
	}

	/**
	 * Send public_json_headers(). WordPress may already have queued no-cache
	 * headers (it does for signed-in visitors); Expires and Pragma would
	 * contradict max-age, so they are removed (API-34).
	 *
	 * @return void
	 */
	private static function send_public_json_headers() {
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		foreach ( self::public_json_headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	public static function register_rewrite() {
		add_rewrite_rule(
			'^\.well-known/ai-site-connector\.json/?$',
			'index.php?' . self::QUERY_VAR . '=1',
			'top'
		);
	}

	public static function register_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Build the discovery payload. Pure function of plugin constants + rest_url()
	 * so it can be exercised in unit tests without spinning up WP request state.
	 *
	 * Shape contract documented in docs/DISCOVERY.md. spec_version MUST be bumped
	 * when an existing field is renamed/removed/reshaped (additive changes do not
	 * require a bump).
	 *
	 * @return array<string, mixed>
	 */
	public static function build_payload() {
		$payload = array(
			'spec_version'      => '1',
			'plugin'            => 'ai-site-connector',
			'version'           => AI_SITE_CONNECTOR_VERSION,
			'homepage'          => 'https://github.com/tyhallcsu/ai-site-connector',
			'rest_namespace'    => AI_SITE_CONNECTOR_REST_NAMESPACE,
			'rest_base'         => trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE,
			'openapi_url'       => rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/openapi.json' ),
			'tools_catalog_url' => rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/tools' ),
			// The calling user's own access (needs authentication).
			'capabilities_url'  => rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/me/capabilities' ),
			'mcp'               => self::mcp_payload(),
			// RFC 9728 metadata URL, or null when OAuth is not configured.
			'oauth_protected_resource' => empty( self::oauth_authorization_servers() ) ? null : self::protected_resource_metadata_url(),
			'auth_methods'      => self::auth_methods(),
			'status'            => class_exists( 'AI_Site_Connector_Permissions' ) && AI_Site_Connector_Permissions::is_disabled() ? 'disabled' : 'active',
		);
		// Plain permalinks: rest_base is home/index.php?rest_route=/..., so
		// clients must join query parameters with '&' (R17API-01). Pretty
		// permalink payloads are unchanged.
		if ( false !== strpos( (string) $payload['rest_base'], '?' ) ) {
			$payload['rest_route_style'] = 'query';
		}
		return $payload;
	}

	/**
	 * Whether AI_SITE_CONNECTOR_MCP_DISABLE turns the /mcp route off.
	 *
	 * @return bool
	 */
	public static function mcp_disabled() {
		return defined( 'AI_SITE_CONNECTOR_MCP_DISABLE' ) && AI_SITE_CONNECTOR_MCP_DISABLE;
	}

	/**
	 * The discovery `mcp` object. With AI_SITE_CONNECTOR_MCP_DISABLE the
	 * route is not registered, so the same keys say so (enabled false, no
	 * URL, no versions) instead of advertising an endpoint that answers
	 * 404 rest_no_route (R19API-03). The keys stay, so the shape does not
	 * change and spec_version is not bumped.
	 *
	 * @return array{enabled:bool,http:string|null,protocol_version:string|null,protocol_versions:string[]}
	 */
	private static function mcp_payload() {
		if ( self::mcp_disabled() ) {
			return array(
				'enabled'           => false,
				'http'              => null,
				'protocol_version'  => null,
				'protocol_versions' => array(),
			);
		}
		return array(
			'enabled'           => true,
			'http'              => rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ),
			'protocol_version'  => AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS[0],
			'protocol_versions' => AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS,
		);
	}

	/**
	 * Auth schemes the MCP and REST endpoints accept. `oauth2_bearer` is
	 * listed only when an authorization server is configured.
	 *
	 * @return string[]
	 */
	public static function auth_methods() {
		$methods = array( 'basic_auth_application_password' );
		if ( ! empty( self::oauth_authorization_servers() ) ) {
			$methods[] = 'oauth2_bearer';
		}
		return $methods;
	}

	public static function maybe_serve() {
		if ( '1' !== (string) get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		self::send_public_json_headers();

		echo wp_json_encode( self::build_payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}
}
