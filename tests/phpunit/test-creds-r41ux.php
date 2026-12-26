<?php
/**
 * R41UX-02: Generate refused because Application Passwords are off for
 * the chosen user (Solid Security user group, core filter) marks the
 * User field (aria-invalid, error first in its description), like every
 * other Generate refusal since R19UX-02, not only the page flash.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class CredsR41uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	public function test_per_user_unavailable_maps_to_the_user_field(): void {
		$this->assertSame( 'user_id', \AI_Site_Connector_Admin_App_Passwords::generate_error_field( 'app_passwords_unavailable' ) );
	}

	public function test_per_user_unavailable_text_lands_on_the_user_field_only(): void {
		$kept = array(
			'error'         => 'app_passwords_unavailable',
			'error_message' => 'Solid Security turns off Application Passwords for this user. Add the user to a group that allows them.',
		);
		$this->assertSame( $kept['error_message'], \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'user_id' ) );
		foreach ( array( 'app_name', 'expires_at', 'ip_allowlist', 'site_allowlist', 'scopes' ) as $field ) {
			$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, $field ), $field );
		}
	}

	public function test_limits_refusal_does_not_mark_the_user_field(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "self::refuse( new WP_Error( 'limits_save_failed', __( 'The limits of this Application Password", $src );
		$this->assertStringNotContainsString( "new WP_Error( 'app_passwords_unavailable'", $src );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_error_field( 'limits_save_failed' ) );
	}

	public function test_create_for_user_refusal_reaches_refuse_and_the_user_select(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "\$res = AI_Site_Connector_Application_Passwords::create_for_user( \$user_id, \$app_name );\n\t\tif ( is_wp_error( \$res ) ) {\n\t\t\tself::refuse( \$res, \$input );", $src );
		$this->assertStringContainsString( "\$user_error    = self::generate_field_error( \$kept, 'user_id' );", $src );
		$this->assertStringContainsString( 'name="ai_user_id" required aria-describedby="ai_user_id_help"<?php echo \'\' !== $user_error ? \' aria-invalid="true"\' : \'\'; ?>>', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_user_id_help"><?php self::render_field_error( $user_error ); ?>', $src );
	}
}
