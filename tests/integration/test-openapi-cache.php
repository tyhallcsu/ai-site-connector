<?php
/**
 * The cached OpenAPI document always names the current site's endpoint
 * (#129): the cache is per site and refreshed when the server URL changes.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'openapi cache: per-site and refreshed when the server URL changes (#129)',
	function () {
		$key = AI_Site_Connector_OpenAPI::CACHE_TRANSIENT;
		delete_transient( $key );
		delete_site_transient( $key );
		$server = static function () {
			$spec = AI_Site_Connector_OpenAPI::serve_spec()->get_data();
			return $spec['servers'][0]['url'];
		};
		try {
			$first = $server();
			asc_assert_same( trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE, $first, 'server URL' );
			asc_assert( is_array( get_transient( $key ) ), 'per-site cache not written' );
			if ( ! is_multisite() ) {
				asc_assert_same( false, get_site_transient( $key ), 'network-wide cache written' );
			}

			$other = asc_it_with_filter(
				'rest_url',
				static function ( $url ) {
					return str_replace( wp_parse_url( $url, PHP_URL_HOST ), 'other-site.example', $url );
				},
				$server
			);
			asc_assert( false !== strpos( $other, 'other-site.example' ), 'a cached document for another URL was served: ' . $other );
			asc_assert_same( $first, $server(), 'original URL restored after the filter' );
		} finally {
			delete_transient( $key );
		}
	}
);

asc_it(
	'openapi cache: dropped on plugin changes and rebuilt when conditional routes change (R5API-24)',
	function () {
		$key = AI_Site_Connector_OpenAPI::CACHE_TRANSIENT;
		delete_transient( $key );
		try {
			AI_Site_Connector_OpenAPI::serve_spec();
			$first = get_transient( $key );
			asc_assert( is_array( $first ) && ! empty( $first['fingerprint'] ), 'cache written without a fingerprint' );

			// The hooks are checked rather than fired: core's own
			// upgrader_process_complete callbacks phone home.
			$callback = array( 'AI_Site_Connector_OpenAPI', 'invalidate_cache' );
			foreach ( array( 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ) as $hook ) {
				asc_assert( false !== has_action( $hook, $callback ), 'invalidate_cache not hooked on ' . $hook );
			}
			AI_Site_Connector_OpenAPI::invalidate_cache();
			asc_assert_same( false, get_transient( $key ), 'invalidate_cache did not drop the cached document' );

			// A stale document (fingerprint from before an integration
			// appeared) is not served even when no hook fired.
			AI_Site_Connector_OpenAPI::serve_spec();
			$flag = AI_Site_Connector_Integrations::acf_active() ? '__return_false' : '__return_true';
			asc_it_with_filter(
				'ai_site_connector_acf_active',
				$flag,
				static function () use ( $key, $first ) {
					AI_Site_Connector_OpenAPI::serve_spec();
					$rebuilt = get_transient( $key );
					asc_assert( is_array( $rebuilt ), 'cache not rebuilt' );
					asc_assert( $first['fingerprint'] !== $rebuilt['fingerprint'], 'stale cached document served after the ACF integration flag changed' );
				}
			);
		} finally {
			delete_transient( $key );
		}
	}
);

asc_it(
	'openapi cache: a route that appears or disappears is reflected in the served paths (R5API-24)',
	function () {
		$key   = AI_Site_Connector_OpenAPI::CACHE_TRANSIENT;
		$route = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/asc-r5api24-probe';
		// Registration form, as register_rest_route() stores it: get_routes()
		// normalizes after the filter and keeps only string method values,
		// so a pre-normalized array( 'GET' => true ) would leave the probe
		// with no methods and no path.
		$add   = static function ( $endpoints ) use ( $route ) {
			$endpoints[ $route ] = array(
				array(
					'methods'             => 'GET',
					'callback'            => '__return_null',
					'permission_callback' => '__return_true',
					'args'                => array(),
				),
			);
			return $endpoints;
		};
		$paths = static function () {
			$spec = AI_Site_Connector_OpenAPI::serve_spec()->get_data();
			return $spec['paths'];
		};
		delete_transient( $key );
		try {
			asc_assert( ! isset( $paths()['/asc-r5api24-probe'] ), 'probe route listed before it exists' );
			$with = asc_it_with_filter( 'rest_endpoints', $add, $paths );
			asc_assert( isset( $with['/asc-r5api24-probe'] ), 'stale cached document served after a route appeared' );
			asc_assert( ! isset( $paths()['/asc-r5api24-probe'] ), 'stale cached document served after a route disappeared' );
		} finally {
			delete_transient( $key );
		}
	}
);

asc_it(
	'openapi cache: configuring OAuth rebuilds the document with a Bearer alternative (R60API-05)',
	function () {
		$key      = AI_Site_Connector_OpenAPI::CACHE_TRANSIENT;
		$security = static function () {
			$spec = AI_Site_Connector_OpenAPI::serve_spec()->get_data();
			asc_assert_same(
				in_array( 'oauth2_bearer', AI_Site_Connector_Discovery::auth_methods(), true ),
				isset( $spec['components']['securitySchemes']['bearerAuth'] ),
				'OpenAPI and discovery disagree about Bearer'
			);
			return $spec['security'];
		};
		$with     = static function ( $servers ) use ( $security ) {
			return asc_it_with_filter(
				'ai_site_connector_oauth_authorization_servers',
				static function () use ( $servers ) {
					return $servers;
				},
				$security
			);
		};
		$basic    = array( 'basicAuth' => array() );
		delete_transient( $key );
		try {
			asc_assert_same( array( $basic ), $with( array() ), 'Basic only without OAuth' );
			asc_assert_same( array( $basic, array( 'bearerAuth' => array() ) ), $with( array( 'https://auth.example.org' ) ), 'Bearer offered once OAuth is configured' );
			asc_assert_same( array( $basic ), $with( array() ), 'Bearer dropped once OAuth is removed' );
		} finally {
			delete_transient( $key );
		}
	}
);
