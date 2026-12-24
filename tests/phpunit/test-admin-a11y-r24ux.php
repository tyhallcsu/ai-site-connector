<?php
/**
 * R24UX-04: a disabled Generate, Purge all caches now or Download export
 * button points with aria-describedby at the notice that says why, as
 * Rotate already does (rotate_button_state()).
 *
 * R24UX-05: each managed user's Application Password table is named by
 * that user's heading (aria-labelledby), so screen-reader table lists
 * can tell the tables apart.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminA11yR24uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_html_e', array( 'return' => null ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/* ---------------------------------------------------------------- R24UX-04 */

	public function test_generate_describedby_names_each_blocker(): void {
		$c = \AI_Site_Connector_Admin_App_Passwords::class;
		$this->assertSame( '', $c::generate_blocked_describedby( false, true ), 'enabled Generate gets no describedby' );
		$this->assertSame( $c::HTTPS_BLOCKER_ID, $c::generate_blocked_describedby( true, true ) );
		$this->assertSame( $c::APP_PASSWORDS_BLOCKER_ID, $c::generate_blocked_describedby( false, false ) );
		$this->assertSame( $c::APP_PASSWORDS_BLOCKER_ID . ' ' . $c::HTTPS_BLOCKER_ID, $c::generate_blocked_describedby( true, false ) );
	}

	public function test_https_blocker_carries_the_id_generate_points_at(): void {
		ob_start();
		$blocked = \AI_Site_Connector_Admin_App_Passwords::render_https_notice( false, false );
		$html    = (string) ob_get_clean();
		$this->assertTrue( $blocked );
		$this->assertStringContainsString( 'id="' . \AI_Site_Connector_Admin_App_Passwords::HTTPS_BLOCKER_ID . '"', $html );
	}

	public function test_generate_button_and_app_passwords_blocker_are_wired(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$generate_why  = self::generate_blocked_describedby( $https_blocked, $app_passwords_available );', $src );
		$this->assertStringContainsString( "<?php disabled( \$generate_off ); ?><?php echo '' !== \$generate_why ? ' aria-describedby=\"' . esc_attr( \$generate_why ) . '\"' : ''; ?>>", $src );
		$this->assertStringContainsString( '<div id="<?php echo esc_attr( self::APP_PASSWORDS_BLOCKER_ID ); ?>"><?php AI_Site_Connector_Admin_Page::render_app_passwords_blocker(', $src );
	}

	public function test_purge_and_export_point_at_their_blocked_notice(): void {
		$diag = self::source( 'includes/admin/class-admin-diagnostics.php' );
		$this->assertStringContainsString( 'asc-cache-blocked" id="asc-cache-blocked"', $diag );
		$this->assertStringContainsString( "<?php echo 'allowed' !== \$gate ? ' aria-describedby=\"asc-cache-blocked\"' : ''; ?>><?php esc_html_e( 'Purge all caches now'", $diag );
		$export = self::source( 'includes/admin/class-admin-export.php' );
		$this->assertStringContainsString( 'asc-export-blocked" id="asc-export-blocked"', $export );
		$this->assertStringContainsString( "<?php echo 'allowed' !== \$gate ? ' aria-describedby=\"asc-export-blocked\"' : ''; ?>><?php esc_html_e( 'Download export'", $export );

		// The snapshot site has the Purge cache tool off, Export on.
		$html = self::source( 'tests/admin-snapshots/html/diagnostics.html' );
		$this->assertStringContainsString( 'disabled=\'disabled\' aria-describedby="asc-cache-blocked">Purge all caches now</button>', $html );
		$this->assertStringContainsString( 'id="asc-cache-blocked"', $html );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary">Download export</button>', self::source( 'tests/admin-snapshots/html/export.html' ), 'an enabled button gets no describedby' );
	}

	/* ---------------------------------------------------------------- R24UX-05 */

	public function test_each_user_table_is_named_by_its_heading(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '<h3 id="<?php echo esc_attr( self::USER_HEADING_PREFIX . (int) $u->ID ); ?>">', $src );
		$this->assertStringContainsString( '<table class="widefat striped" aria-labelledby="<?php echo esc_attr( self::USER_HEADING_PREFIX . (int) $u->ID ); ?>">', $src );
		foreach ( array( 'app-passwords', 'app-passwords-user', 'app-passwords-preview' ) as $screen ) {
			$html = self::source( 'tests/admin-snapshots/html/' . $screen . '.html' );
			$this->assertStringContainsString( '<h3 id="asc-credentials-user-{AI_USER_ID}">ai-snapshot', $html, $screen );
			$this->assertStringContainsString( '<table class="widefat striped" aria-labelledby="asc-credentials-user-{AI_USER_ID}">', $html, $screen );
		}
	}
}
