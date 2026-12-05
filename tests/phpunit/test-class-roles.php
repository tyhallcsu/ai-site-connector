<?php
/**
 * Unit tests for AI_Site_Connector_Roles default_caps + filter contract.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class RolesTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-roles.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_default_caps_includes_least_privilege_set(): void {
		$caps = \AI_Site_Connector_Roles::default_caps();
		$this->assertIsArray( $caps );
		$this->assertTrue( $caps['read'] ?? false );
		$this->assertTrue( $caps['edit_posts'] ?? false );
		$this->assertTrue( $caps['upload_files'] ?? false );
	}

	public function test_default_caps_denies_dangerous_actions(): void {
		$caps   = \AI_Site_Connector_Roles::default_caps();
		$denied = array(
			'install_plugins', 'edit_plugins', 'install_themes', 'edit_themes',
			'edit_files', 'manage_options', 'unfiltered_html',
			'create_users', 'edit_users', 'delete_users', 'list_users',
		);
		foreach ( $denied as $cap ) {
			$this->assertFalse( $caps[ $cap ] ?? false, "Cap '{$cap}' must be denied for AI Site Operator." );
		}
	}
	public function test_matching_caps_hash_skips_every_role_mutation(): void {
		$caps = \AI_Site_Connector_Roles::default_caps();
		ksort( $caps );
		$hash = hash( 'sha256', serialize( $caps ) );
		$role = \Mockery::mock();
		$role->shouldNotReceive( 'add_cap' );
		$role->shouldNotReceive( 'remove_cap' );
		WP_Mock::userFunction( 'get_role', array( 'args' => array( AI_SITE_CONNECTOR_OPERATOR_ROLE ), 'return' => $role ) );
		WP_Mock::userFunction( 'get_option', array( 'args' => array( \AI_Site_Connector_Roles::CAPS_HASH_OPTION ), 'return' => $hash ) );
		WP_Mock::userFunction( 'update_option', array( 'times' => 0 ) );
		\AI_Site_Connector_Roles::ensure_role();
		$this->assertTrue( true );
	}

	public function test_stale_caps_hash_resyncs_and_stores_new_hash(): void {
		$caps = \AI_Site_Connector_Roles::default_caps();
		$role = \Mockery::mock();
		foreach ( $caps as $cap => $grant ) {
			$role->shouldReceive( $grant ? 'add_cap' : 'remove_cap' )->once()->with( $cap );
		}
		ksort( $caps );
		WP_Mock::userFunction( 'get_role', array( 'return' => $role ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => 'old_hash' ) );
		WP_Mock::userFunction( 'update_option', array(
			'args' => array( \AI_Site_Connector_Roles::CAPS_HASH_OPTION, hash( 'sha256', serialize( $caps ) ), false ),
			'times' => 1,
		) );
		\AI_Site_Connector_Roles::ensure_role();
		$this->assertTrue( true );
	}

	public function test_missing_role_is_recreated_even_if_hash_exists(): void {
		WP_Mock::userFunction( 'get_role', array( 'return' => null ) );
		WP_Mock::userFunction( 'add_role', array( 'times' => 1, 'return' => (object) array() ) );
		WP_Mock::userFunction( 'update_option', array( 'times' => 1 ) );
		\AI_Site_Connector_Roles::ensure_role();
		$this->assertTrue( true );
	}

}
