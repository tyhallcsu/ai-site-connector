<?php
/**
 * Round 18 admin UI fixes.
 *
 * R18UX-03: the retention form compares the validated stored option with
 * the effective window without re-running the filter, and when the filter
 * locks it the input is disabled and shows the effective value.
 * R18UX-04: the API Explorer live region is in the DOM from page load,
 * outside the hidden response wrapper.
 * R18UX-05: Rotate is disabled whenever generation is off, and the note
 * gives the actual reason.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminR18UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/** Body of a method in a source file, up to the next method. */
	private static function method_body( string $src, string $name ): string {
		$start = strpos( $src, 'function ' . $name . '(' );
		self::assertNotFalse( $start, $name . ' not found' );
		$next = strpos( $src, "\n\t/**", $start );
		return false === $next ? substr( $src, $start ) : substr( $src, $start, $next - $start );
	}

	/* ---------------------------------------------------------------- R18UX-03 */

	public function test_retention_unlocked_when_stored_matches_effective(): void {
		$this->assertSame(
			array(
				'locked' => false,
				'value'  => 30,
			),
			\AI_Site_Connector_Admin_Audit::retention_form_state( 30, '30' )
		);
	}

	public function test_retention_stored_zero_or_negative_is_the_default_not_a_lock(): void {
		foreach ( array( 0, '0', -5, '', false, null ) as $stored ) {
			$state = \AI_Site_Connector_Admin_Audit::retention_form_state( 90, $stored );
			$this->assertFalse( $state['locked'], 'stored ' . var_export( $stored, true ) . ' falls back to the default and is not a filter lock' );
			$this->assertSame( 90, $state['value'], 'the input shows the effective window, not the raw 0' );
		}
	}

	public function test_retention_stored_out_of_range_is_clamped_like_retention_days(): void {
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::retention_form_state( 3650, 9000 )['locked'] );
	}

	public function test_retention_locked_shows_the_effective_value(): void {
		$state = \AI_Site_Connector_Admin_Audit::retention_form_state( 30, 90 );
		$this->assertTrue( $state['locked'] );
		$this->assertSame( 30, $state['value'], 'a locked input shows the window in force, not the stored 90' );
	}

	public function test_retention_transforming_filter_is_not_applied_twice(): void {
		// A filter that doubles its input: stored 45 -> effective 90. Running
		// it again on 90 gave 180 and a false "unlocked" or a wrong lock.
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 90 )->reply( 180 );
		$state = \AI_Site_Connector_Admin_Audit::retention_form_state( 90, 45 );
		$this->assertTrue( $state['locked'] );
		$this->assertSame( 90, $state['value'] );
	}

	public function test_retention_card_disables_the_input_and_does_not_refilter(): void {
		$body = self::method_body( self::source( 'includes/admin/class-admin-audit.php' ), 'render_audit_retention_card' );
		$this->assertStringNotContainsString( 'apply_filters', $body, 'the card must not run the retention filter a second time' );
		$this->assertStringContainsString( 'self::retention_form_state( (int) $retention_days,', $body );
		$this->assertStringContainsString( 'value="<?php echo esc_attr( (string) $retention_form[\'value\'] ); ?>" <?php disabled( $retention_form[\'locked\'] ); ?> />', $body, 'the locked input is disabled' );
		$this->assertStringContainsString( '<?php disabled( $retention_form[\'locked\'] ); ?>>', $body, 'the Save button is disabled too' );
	}

	/* ---------------------------------------------------------------- R18UX-04 */

	public function test_try_it_live_region_is_outside_the_hidden_wrapper(): void {
		$src    = self::source( 'includes/admin/class-admin-api.php' );
		$status = strpos( $src, '<p id="asc-try-it-status" class="screen-reader-text" role="status" aria-live="polite"></p>' );
		$wrap   = strpos( $src, '<div id="asc-try-it-result"' );
		$this->assertNotFalse( $status, 'a permanent role=status region exists' );
		$this->assertNotFalse( $wrap );
		$this->assertLessThan( $wrap, $status, 'the live region must not sit inside the hidden wrapper' );
		$this->assertSame( 1, preg_match( '/<div id="asc-try-it-result"[^>]*>/', $src, $m ) );
		$this->assertStringContainsString( 'aria-describedby="asc-try-it-meta"', $m[0], 'focusing the region reads the status line' );
		$this->assertStringContainsString( '<span id="asc-try-it-meta"></span>', $src, 'only one live region, so the status is not read twice' );

		$js = self::source( 'assets/admin.js' );
		$this->assertStringContainsString( "document.getElementById('asc-try-it-status')", $js );
		$this->assertStringNotContainsString( 'meta.textContent = fmt(', $js, 'every status goes through setStatus()' );
	}

	/* ---------------------------------------------------------------- R18UX-05 */

	private function render_note( bool $available ): string {
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'esc_html_e',
			array(
				'return' => static function ( $text ) {
					echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
				},
			)
		);
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_rotate_blocked_note( $available );
		return (string) ob_get_clean();
	}

	public function test_rotate_note_names_unavailable_application_passwords(): void {
		$html = $this->render_note( false );
		$this->assertStringContainsString( 'id="' . \AI_Site_Connector_Admin_App_Passwords::ROTATE_BLOCKED_NOTE_ID . '"', $html );
		$this->assertStringContainsString( 'Application Passwords are not available on this site', $html );
		$this->assertStringNotContainsString( 'plain HTTP', $html );
		$this->assertStringContainsString( 'Revoke still works', $html );
	}

	public function test_rotate_note_keeps_the_http_reason(): void {
		$html = $this->render_note( true );
		$this->assertStringContainsString( 'cannot be generated over plain HTTP', $html );
		$this->assertStringNotContainsString( 'not available on this site', $html );
	}

	public function test_rotate_follows_generate_off(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$generate_off  = $https_blocked || ! $app_passwords_available;', $src );
		$this->assertStringContainsString( '<?php echo $generate_off ? \' disabled="disabled" aria-describedby="\'', $src, 'Rotate is disabled whenever Generate is' );
		$this->assertStringNotContainsString( '<?php echo $https_blocked ? \' disabled', $src );
	}
}
