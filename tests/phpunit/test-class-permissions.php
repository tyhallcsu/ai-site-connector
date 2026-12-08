<?php
/**
 * Unit tests for AI_Site_Connector_Permissions catalog + permission gate.
 *
 * Covers:
 *  - catalog() shape and conservative-default contract
 *  - get_all() defaults + override merge
 *  - require_permission() deny paths: unknown tool, read-only mode, wp_cap miss,
 *    whitelist off, filter override
 *  - require_permission() allow path returns true
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class PermissionsTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function stub_options( array $map ): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $key, $default = false ) use ( $map ) {
					return array_key_exists( $key, $map ) ? $map[ $key ] : $default;
				},
			)
		);
	}

	public function test_catalog_includes_read_only_and_write_tools(): void {
		$catalog = \AI_Site_Connector_Permissions::catalog();
		$this->assertArrayHasKey( 'read_content', $catalog );
		$this->assertArrayHasKey( 'purge_cache', $catalog );
		$this->assertArrayHasKey( 'upload_media', $catalog );
	}

	public function test_catalog_defaults_are_conservative(): void {
		$catalog = \AI_Site_Connector_Permissions::catalog();
		// Read tools default on.
		$this->assertTrue( $catalog['read_content']['default'] );
		$this->assertTrue( $catalog['view_diagnostics']['default'] );
		$this->assertTrue( $catalog['export_manifest']['default'] );
		// Every write/admin tool defaults off — operators opt in explicitly.
		$write_keys = array( 'write_content', 'upload_media', 'update_seo', 'purge_cache', 'update_options', 'manage_redirects', 'destructive_operations' );
		foreach ( $write_keys as $k ) {
			$this->assertFalse( $catalog[ $k ]['default'], "Tool '{$k}' must default to OFF." );
		}
	}

	public function test_get_all_falls_back_to_catalog_defaults_when_no_option(): void {
		$this->stub_options( array() );
		$all = \AI_Site_Connector_Permissions::get_all();
		$this->assertTrue( $all['read_content']['enabled'] );
		$this->assertFalse( $all['purge_cache']['enabled'] );
	}

	public function test_get_all_honors_saved_overrides(): void {
		$this->stub_options(
			array(
				'ai_site_connector_tool_permissions' => array(
					'purge_cache'  => true,
					'read_content' => false,
				),
			)
		);
		$all = \AI_Site_Connector_Permissions::get_all();
		$this->assertTrue( $all['purge_cache']['enabled'] );
		$this->assertFalse( $all['read_content']['enabled'] );
	}

	public function test_require_permission_rejects_unknown_tool(): void {
		$this->stub_options( array() );
		$result = \AI_Site_Connector_Permissions::require_permission( 'nope_not_a_tool' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden_tool', $result->get_error_code() );
	}

	public function test_require_permission_blocks_write_in_read_only_mode(): void {
		$this->stub_options(
			array(
				'ai_site_connector_read_only_mode'   => 1,
				'ai_site_connector_tool_permissions' => array( 'purge_cache' => true ),
			)
		);
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$result = \AI_Site_Connector_Permissions::require_permission( 'purge_cache' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden_tool', $result->get_error_code() );
	}

	public function test_require_permission_allows_read_in_read_only_mode(): void {
		$this->stub_options(
			array(
				'ai_site_connector_read_only_mode'   => 1,
				'ai_site_connector_tool_permissions' => array( 'read_content' => true ),
			)
		);
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => true ) );

		$result = \AI_Site_Connector_Permissions::require_permission( 'read_content' );
		$this->assertTrue( $result );
	}

	public function test_require_permission_blocks_when_whitelist_off(): void {
		$this->stub_options(
			array(
				'ai_site_connector_read_only_mode'   => 0,
				'ai_site_connector_tool_permissions' => array( 'purge_cache' => false ),
			)
		);
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$result = \AI_Site_Connector_Permissions::require_permission( 'purge_cache' );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_require_permission_blocks_when_wp_cap_missing(): void {
		$this->stub_options(
			array(
				'ai_site_connector_read_only_mode'   => 0,
				'ai_site_connector_tool_permissions' => array( 'purge_cache' => true ),
			)
		);
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );

		$result = \AI_Site_Connector_Permissions::require_permission( 'purge_cache' );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_require_permission_allows_when_cap_present_and_whitelisted(): void {
		$this->stub_options(
			array(
				'ai_site_connector_read_only_mode'   => 0,
				'ai_site_connector_tool_permissions' => array( 'purge_cache' => true ),
			)
		);
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => true ) );

		$result = \AI_Site_Connector_Permissions::require_permission( 'purge_cache' );
		$this->assertTrue( $result );
	}

	public function test_pick_forwarded_ip_uses_rightmost_hop_not_client_supplied_leftmost(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		// Client spoofs 203.0.113.9; the proxy appends the real peer 198.51.100.7.
		$ip = \AI_Site_Connector_Permissions::pick_forwarded_ip( '192.0.2.1', '203.0.113.9, 198.51.100.7', true );
		$this->assertSame( '198.51.100.7', $ip );
	}

	public function test_pick_forwarded_ip_skips_named_trusted_proxies_from_the_right(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		$ip = \AI_Site_Connector_Permissions::pick_forwarded_ip(
			'10.0.0.2',
			'203.0.113.9, 198.51.100.7, 10.0.0.5',
			array( '10.0.0.0/8' )
		);
		$this->assertSame( '198.51.100.7', $ip );
	}

	public function test_pick_forwarded_ip_ignores_xff_when_peer_is_not_a_named_proxy(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		$ip = \AI_Site_Connector_Permissions::pick_forwarded_ip( '198.51.100.50', '203.0.113.9', '10.0.0.0/8, 192.0.2.10' );
		$this->assertSame( '198.51.100.50', $ip );
	}

	public function test_pick_forwarded_ip_falls_back_on_garbage(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		$this->assertSame( '192.0.2.1', \AI_Site_Connector_Permissions::pick_forwarded_ip( '192.0.2.1', 'not-an-ip', true ) );
		$this->assertSame( '192.0.2.1', \AI_Site_Connector_Permissions::pick_forwarded_ip( '192.0.2.1', ' , ', true ) );
	}

	public function test_error_to_rest_response_passes_responses_through(): void {
		$res = new \WP_REST_Response( array( 'ok' => true ), 200 );
		$this->assertSame( $res, \AI_Site_Connector_Permissions::error_to_rest_response( $res ) );
	}

	/**
	 * A batch sub-request denied in rest_pre_dispatch reaches
	 * rest_post_dispatch as a raw WP_Error; it must leave as a response with
	 * the gate's status and code, not fatal in rest_send_allow_header (SEC-31).
	 */
	public function test_error_to_rest_response_converts_a_gate_error(): void {
		$err = new \WP_Error( 'rest_forbidden_scope', 'Not allowed.', array( 'status' => 403, 'reason' => 'scope_off' ) );
		$res = \AI_Site_Connector_Permissions::error_to_rest_response( $err );
		$this->assertInstanceOf( \WP_REST_Response::class, $res );
		$this->assertSame( 403, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 'rest_forbidden_scope', $data['code'] );
		$this->assertSame( 'scope_off', $data['data']['reason'] );
	}

	public function test_error_to_rest_response_defaults_to_500_without_status(): void {
		$res = \AI_Site_Connector_Permissions::error_to_rest_response( new \WP_Error( 'boom', 'Boom.' ) );
		$this->assertSame( 500, $res->get_status() );
	}

	/**
	 * FEAT-01: every permission key a tool does not check must be flagged
	 * reserved, so the admin screen never shows a switch that does nothing.
	 */
	public function test_every_unreserved_permission_is_checked_by_some_tool(): void {
		$ref       = new \ReflectionClass( \AI_Site_Connector_Permissions::class );
		$constants = array();
		foreach ( $ref->getConstants() as $name => $value ) {
			if ( 0 === strpos( $name, 'TOOL_' ) ) {
				$constants[ $value ] = $name;
			}
		}
		$source = '';
		// QAL-10: REST handlers live in includes/rest/.
		foreach ( array_merge( glob( dirname( __DIR__, 2 ) . '/includes/*.php' ), glob( dirname( __DIR__, 2 ) . '/includes/rest/*.php' ) ) as $file ) {
			if ( 'class-permissions.php' !== basename( $file ) ) {
				$source .= file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		foreach ( \AI_Site_Connector_Permissions::catalog() as $key => $meta ) {
			$this->assertArrayHasKey( $key, $constants, "No TOOL_ constant for {$key}" );
			$used = false !== strpos( $source, 'AI_Site_Connector_Permissions::' . $constants[ $key ] );
			if ( empty( $meta['reserved'] ) ) {
				$this->assertTrue( $used, "Permission {$key} is shown as a live switch but no tool checks it; mark it reserved." );
			} else {
				$this->assertFalse( $used, "Permission {$key} is checked by a tool now; drop its reserved flag." );
			}
		}
		$this->assertNotEmpty( \AI_Site_Connector_Permissions::catalog()['update_options']['reserved'] );
		// FEAT-03 trash (class-content-trash.php) enforces destructive_operations, so it is a live switch.
		$this->assertEmpty( \AI_Site_Connector_Permissions::catalog()['destructive_operations']['reserved'] ?? null );
	}

	/** SEC2-09: a bare true is the spoofable "any peer" mode. */
	public function test_trusted_proxies_mode(): void {
		$mode = array( \AI_Site_Connector_Permissions::class, 'trusted_proxies_mode' );
		$this->assertSame( 'off', $mode( null ) );
		$this->assertSame( 'off', $mode( false ) );
		$this->assertSame( 'off', $mode( '' ) );
		$this->assertSame( 'any', $mode( true ) );
		$this->assertSame( 'any', $mode( 1 ) );
		$this->assertSame( 'any', $mode( 'true' ) );
		$this->assertSame( 'any', $mode( ' Yes ' ) );
		$this->assertSame( 'named', $mode( '10.0.0.1, 10.0.0.0/8' ) );
		$this->assertSame( 'named', $mode( array( '203.0.113.7' ) ) );
		$this->assertSame( 'off', $mode( ' , ' ) );
	}
}
