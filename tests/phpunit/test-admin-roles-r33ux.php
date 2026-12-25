<?php
/**
 * R33UX-02: Overview "Authenticated as" and Connection "Signed in as" show
 * translated role names, not raw slugs, and a user with no role on the
 * current site reads "Super Admin" (network super admin) or "No role on
 * this site" instead of an empty list.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminRolesR33UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-overview.php';
		WP_Mock::userFunction(
			'wp_roles',
			array(
				'return' => (object) array(
					'role_names' => array(
						'administrator'    => 'Administrator',
						'ai_site_operator' => 'AI Site Operator',
					),
				),
			)
		);
		WP_Mock::userFunction(
			'translate_user_role',
			array(
				'return' => static function ( $name ) {
					return 'T:' . $name;
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function user( array $roles ) {
		return (object) array(
			'ID'         => 7,
			'user_login' => 'someone',
			'roles'      => $roles,
		);
	}

	public function test_slugs_become_translated_role_names(): void {
		// R34UX-01: the operator name comes from the plugin's text domain
		// (role_label()), not from translate_user_role()'s 'default' domain.
		$this->assertSame(
			'T:Administrator, AI Site Operator',
			\AI_Site_Connector_Admin_Overview::role_labels( self::user( array( 'administrator', 'ai_site_operator' ) ) )
		);
	}

	public function test_unknown_slug_is_kept_as_is(): void {
		$this->assertSame(
			'T:Administrator, removed_role',
			\AI_Site_Connector_Admin_Overview::role_labels( self::user( array( 'administrator', 'removed_role' ) ) )
		);
	}

	public function test_network_super_admin_without_site_role(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction(
			'is_super_admin',
			array(
				'args'   => array( 7 ),
				'return' => true,
			)
		);
		$this->assertSame( 'Super Admin', \AI_Site_Connector_Admin_Overview::role_labels( self::user( array() ) ) );
	}

	public function test_no_role_on_this_site(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction( 'is_super_admin', array( 'return' => false ) );
		$this->assertSame( 'No role on this site', \AI_Site_Connector_Admin_Overview::role_labels( self::user( array() ) ) );
	}

	public function test_render_sites_use_the_helper_not_raw_slugs(): void {
		$root = dirname( __DIR__, 2 ) . '/includes/admin/';
		foreach ( array( 'class-admin-overview.php', 'class-admin-connection.php' ) as $file ) {
			$src = (string) file_get_contents( $root . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test reads plugin source.
			$this->assertStringNotContainsString( "implode( ', ', (array) \$user->roles )", $src, $file );
			$this->assertStringContainsString( 'role_labels( $user )', $src, $file );
		}
	}
}
