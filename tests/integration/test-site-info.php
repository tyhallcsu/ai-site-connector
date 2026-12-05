<?php
/**
 * /site-info and wp_site_info: the administrator's contact address is only
 * returned to administrators (API-18).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'site-info: admin_email is returned to administrators only, on REST and MCP (API-18)',
	function () {
		$admin = asc_it_rest( 'GET', '/site-info' );
		asc_assert_same( 200, $admin->get_status(), 'admin /site-info status' );
		asc_assert_same( get_bloginfo( 'admin_email' ), $admin->get_data()['admin_email'], 'admin sees admin_email' );

		foreach ( array( 'contributor', 'editor' ) as $role ) {
			$user = asc_it_user( $role );
			try {
				asc_it_as_user(
					$user,
					function () use ( $role ) {
						$res = asc_it_rest( 'GET', '/site-info' );
						asc_assert_same( 200, $res->get_status(), $role . ' /site-info status' );
						$data = $res->get_data();
						asc_assert( ! array_key_exists( 'admin_email', $data ), $role . ' received admin_email over REST' );
						asc_assert( isset( $data['site_name'], $data['wp_version'] ), $role . ' lost the rest of site-info' );

						$mcp = asc_it_mcp_call( 'wp_site_info' );
						asc_assert( ! $mcp['is_error'], $role . ' wp_site_info failed: ' . wp_json_encode( $mcp['data'] ) );
						asc_assert( ! array_key_exists( 'admin_email', $mcp['data'] ), $role . ' received admin_email over MCP' );
					}
				);
			} finally {
				asc_it_delete_user( $user );
			}
		}
	}
);
