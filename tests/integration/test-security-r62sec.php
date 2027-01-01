<?php
/**
 * R62SEC-01 and R62SEC-02, against real WordPress: an Administrator's AI
 * credential cannot write options through WooCommerce's /wc-admin/options
 * route, or install plugins or themes through /wc-admin/plugins/install
 * and its other install routes. WooCommerce
 * is not installed here, so stand-in routes with its paths and its
 * update_option() loop (before WooCommerce 11.1.1) answer.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'WooCommerce option and plugin routes: an Administrator AI credential cannot write through them (R62SEC-01, R62SEC-02)',
	function () {
		$admin    = asc_it_user( 'administrator' );
		$option   = 'asc_it_r62_option';
		$installs = 0;
		// A copy of the server, so the stand-in routes go away with it.
		$server                    = rest_get_server();
		$GLOBALS['wp_rest_server'] = clone $server;
		$may = static function () {
			return current_user_can( 'manage_options' );
		};
		$GLOBALS['wp_rest_server']->register_route(
			'wc-admin',
			'/wc-admin/options',
			array(
				array(
					'methods'             => 'POST, PUT, PATCH',
					'permission_callback' => $may,
					'callback'            => static function ( $request ) {
						$updated = array();
						foreach ( (array) $request->get_json_params() as $name => $value ) {
							$updated[ $name ] = update_option( $name, $value );
						}
						return $updated;
					},
				),
			)
		);
		// Each route here installs or activates code in some WooCommerce version.
		$install_routes = array(
			'/wc-admin/plugins/install'                 => 'wc-admin',
			'/wc-admin/themes'                          => 'wc-admin',
			'/wc-admin/onboarding/themes/install'       => 'wc-admin',
			'/wc-admin/onboarding/themes/activate'      => 'wc-admin',
			'/wccom-site/v3/installer'                  => 'wccom-site/v3',
			'/wc-analytics/admin/notes/12/action/34'    => 'wc-analytics',
			'/wc/v3/marketplace/subscriptions/auto-update' => 'wc/v3',
		);
		foreach ( $install_routes as $install_route => $namespace ) {
			$GLOBALS['wp_rest_server']->register_route(
				$namespace,
				$install_route,
				array(
					array(
						'methods'             => 'POST, PUT, PATCH',
						'permission_callback' => $may,
						'callback'            => static function () use ( &$installs ) {
							++$installs;
							return array( 'success' => true );
						},
					),
				)
			);
		}
		$send = static function ( $route, array $body, $app_id ) use ( $admin ) {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			if ( null !== $app_id ) {
				AI_Site_Connector_App_Password_Resolver::capture_uuid(
					get_userdata( $admin ),
					array(
						'uuid'   => wp_generate_uuid4(),
						'app_id' => $app_id,
					)
				);
			}
			try {
				return asc_it_as_user(
					$admin,
					static function () use ( $route, $body ) {
						$request = new WP_REST_Request( 'POST', $route );
						$request->set_header( 'Content-Type', 'application/json' );
						$request->set_body( wp_json_encode( $body ) );
						return asc_it_response( rest_do_request( $request ) );
					}
				);
			} finally {
				AI_Site_Connector_App_Password_Resolver::reset_cache();
			}
		};
		try {
			update_option( $option, 'before' );
			$ai = AI_Site_Connector_Permissions::PLUGIN_APP_ID;
			foreach ( array( '/wc-admin/options', '/WC-Admin/Options' ) as $route ) {
				$res  = $send( $route, array( $option => 'after' ), $ai );
				$data = $res->get_data();
				asc_assert_same( 403, $res->get_status(), $route . ' status' );
				asc_assert_same( 'ai_site_connector_settings_protected', isset( $data['code'] ) ? $data['code'] : null, $route . ' code' );
				asc_assert_same( array( $option ), isset( $data['data']['fields'] ) ? $data['data']['fields'] : null, $route . ' fields' );
			}
			asc_assert_same( 'before', get_option( $option ), 'option unchanged' );

			foreach ( array_keys( $install_routes ) as $route ) {
				$res  = $send( $route, array( 'plugins' => 'code-snippets' ), $ai );
				$data = $res->get_data();
				asc_assert_same( 403, $res->get_status(), $route . ' status' );
				asc_assert_same( 'ai_site_connector_plugin_protected', isset( $data['code'] ) ? $data['code'] : null, $route . ' code' );
			}
			asc_assert_same( 0, $installs, 'install callback never ran' );

			// A cookie session (wp-admin) still reaches both routes.
			asc_assert_same( 200, $send( '/wc-admin/options', array( $option => 'after' ), null )->get_status(), 'cookie session writes' );
			asc_assert_same( 'after', get_option( $option ), 'option changed by the cookie session' );
			foreach ( array_keys( $install_routes ) as $route ) {
				asc_assert_same( 200, $send( $route, array( 'plugins' => 'code-snippets' ), null )->get_status(), $route . ' cookie session' );
			}
			asc_assert_same( count( $install_routes ), $installs, 'install callbacks ran' );
		} finally {
			delete_option( $option );
			asc_it_delete_user( $admin );
			$GLOBALS['wp_rest_server'] = $server;
		}
	}
);
