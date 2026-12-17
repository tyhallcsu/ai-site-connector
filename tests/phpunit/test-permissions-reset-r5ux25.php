<?php
/**
 * R5UX-25: the Permissions tab can put every tool switch back to its
 * default in one action, audit-logged like a save.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class PermissionsResetR5ux25Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::tearDown();
	}

	public function test_default_switches_follow_the_catalog_defaults(): void {
		$catalog  = \AI_Site_Connector_Permissions::catalog();
		$switches = \AI_Site_Connector_Permissions::default_switches();
		$this->assertSame( array_keys( $catalog ), array_keys( $switches ) );
		foreach ( $catalog as $key => $meta ) {
			$this->assertSame( (bool) $meta['default'], $switches[ $key ], $key );
		}
	}

	public function test_reset_stores_the_defaults_and_leaves_read_only_alone(): void {
		$expected = \AI_Site_Connector_Permissions::default_switches();
		$stored   = null;
		WP_Mock::userFunction(
			'update_option',
			array(
				'times'  => 1,
				'return' => function ( $key, $value ) use ( &$stored ) {
					$stored = array( $key, $value );
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $key, $default = false ) {
					// Read-only mode on: a reset must keep it on.
					return \AI_Site_Connector_Permissions::READ_ONLY_OPTION === $key ? 1 : $default;
				},
			)
		);

		$result = \AI_Site_Connector_Permissions::reset_to_defaults();

		$this->assertSame( $expected, $result );
		$this->assertSame( array( \AI_Site_Connector_Permissions::OPTION_KEY, $expected ), $stored, 'only the tool switches option is written' );
		$this->assertTrue( $result['read_content'] );
		$this->assertFalse( $result['destructive_operations'] );
	}

	public function test_reset_is_audit_logged_as_a_permissions_change(): void {
		WP_Mock::userFunction( 'update_option', array( 'return' => true ) );
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $key, $default = false ) {
					return \AI_Site_Connector_Permissions::READ_ONLY_OPTION === $key ? 1 : $default;
				},
			)
		);

		\AI_Site_Connector_Permissions::reset_to_defaults();

		$this->assertCount( 1, \AI_Site_Connector_Audit_Log::$recorded );
		list( $action, $args ) = \AI_Site_Connector_Audit_Log::$recorded[0];
		$this->assertSame( 'permissions_updated', $action );
		$this->assertSame( 'success', $args['status'] );
		$this->assertStringContainsString( 'reset to defaults', $args['summary'] );
		$this->assertTrue( $args['meta']['reset'] );
		$this->assertTrue( $args['meta']['read_only'] );
		$defaults = \AI_Site_Connector_Permissions::default_switches();
		$this->assertSame( array_keys( array_filter( $defaults ) ), $args['meta']['enabled'] );
		$this->assertContains( 'destructive_operations', $args['meta']['disabled'] );
	}

	public function test_reset_handler_is_registered_with_its_own_action(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-permissions.php' );
		$this->assertStringContainsString( "add_action( 'admin_post_ai_site_connector_reset_permissions', array( __CLASS__, 'handle_reset' ) );", $src );
	}

	public function test_permissions_tab_offers_bulk_buttons_and_a_confirmed_reset_form(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-permissions.php' );
		// Bulk buttons sit in a bar that is hidden until admin.js shows it.
		$this->assertMatchesRegularExpression( '/<p class="asc-perm-bulk" data-asc-perm-bulk-bar hidden>/', $src );
		$this->assertStringContainsString( 'type="button" class="button" data-asc-perm-bulk="on"', $src );
		$this->assertStringContainsString( 'type="button" class="button" data-asc-perm-bulk="off"', $src );
		// Reset is its own server-side form with its own nonce and a confirm prompt.
		$this->assertStringContainsString( "nonce_field( 'ai_site_connector_reset_permissions' )", $src );
		$this->assertStringContainsString( 'name="action" value="ai_site_connector_reset_permissions"', $src );
		$this->assertMatchesRegularExpression( '/class="asc-perm-reset" data-asc-confirm="/', $src );

		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );
		$this->assertStringContainsString( '[data-asc-perm-bulk-bar]', $js );
		$this->assertStringContainsString( 'if (!box.disabled) box.checked = on;', $js, 'reserved switches stay untouched' );
	}
}
