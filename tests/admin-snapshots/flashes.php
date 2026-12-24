<?php
/**
 * Flash notice fixtures shared by the admin HTML snapshots (QAL-11) and the
 * axe accessibility gate (R5UX-05): one entry per notice shape
 * AI_Site_Connector_Admin_Page::render_page() knows, as
 * key => array( message, type, extra ).
 *
 * Only fake values: the Application Password and download token are
 * obvious placeholders.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable -- Developer harness, never loaded by the plugin.

if ( ! function_exists( 'asc_snapshot_flashes' ) ) {
	/**
	 * Flash fixtures keyed by name.
	 *
	 * @param string $asc_uuid UUID of an Application Password to show in the pack.
	 * @return array<string, array{0:string, 1:string, 2:array}>
	 */
	function asc_snapshot_flashes( $asc_uuid ) {
		$asc_pack = array(
			'site_name'              => 'Snapshot site',
			'site_url'               => home_url(),
			'rest_api_base'          => trailingslashit( rest_url() ),
			'mcp_endpoint'           => rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ),
			'auth_method'            => 'basic_auth_application_password',
			'username'               => 'ai-snapshot',
			'application_password'   => 'TEST FAKE PASS WORD XXXX YYYY',
			'app_password_uuid'      => $asc_uuid,
			'app_password_name'      => 'Snapshot agent',
			'test_endpoint'          => trailingslashit( rest_url() ) . 'wp/v2/users/me',
			'plugin_health_endpoint' => trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE . '/health',
			'site_host'              => 'example.test',
			'generated_at'           => '2026-01-01T00:00:00+00:00',
			'notes'                  => 'Snapshot fixture.',
		);
		$asc_flashes = array(
			'success'      => array( 'Saved.', 'success', array() ),
			'warning'      => array( 'Careful.', 'warning', array() ),
			'info'         => array( 'For your information.', 'info', array() ),
			'error'        => array( 'Something failed.', 'error', array() ),
			'pack'         => array(
				'Application Password generated.',
				'success',
				array(
					'connection_pack' => $asc_pack,
					'preflight'       => array(
						'status' => 'fail',
						'code'   => 401,
						'hint'   => 'Snapshot preflight hint.',
					),
					'download_url'    => home_url( '/?asc_pack=TEST_FAKE_TOKEN' ),
					'download_ttl'    => 300,
				),
			),
			'preflight-pass' => array(
				'Rotated.',
				'success',
				array(
					'preflight' => array(
						'status' => 'pass',
						'code'   => 200,
						'hint'   => 'OK.',
					),
				),
			),
			'withheld'     => array( 'Generated.', 'success', array( 'secrets_withheld' => true ) ),
			'cache-report' => array(
				'Caches purged.',
				'success',
				array(
					'cache_report' => array(
						'purged'   => array( 'object' ),
						'skipped'  => array( 'rocket', 'litespeed' ),
						'warnings' => array( 'Snapshot warning one.', 'Snapshot warning two.' ),
						'notes'    => array( 'Snapshot note.' ),
					),
				),
			),
		);
		return $asc_flashes;
	}
}
