<?php
/**
 * R14UX-02: every scrollable <pre> on the admin screens can take keyboard
 * focus and has an accessible name (WCAG 2.1.1, axe scrollable-region-focusable).
 *
 * R14UX-03: repeated Try it / Rotate / Revoke buttons carry row context in
 * their accessible name, and the Rotate / Revoke confirm names the
 * Application Password and its user (WCAG 2.4.6).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminA11yR14uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/**
	 * The scrollable <pre> elements R14UX-02 names, by file and a marker
	 * unique to that element's opening tag.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function scrollable_pre_provider(): array {
		return array(
			'Try it response'      => array( 'includes/admin/class-admin-api.php', 'id="asc-try-it-body"' ),
			'agent prompt'         => array( 'includes/admin/class-admin-connection.php', '>You can manage this WordPress site' ),
			'diagnostics preview'  => array( 'includes/admin/class-admin-diagnostics.php', 'wp_json_encode( $report' ),
			'audit detail meta'    => array( 'includes/admin/class-admin-audit.php', "esc_html( \$detail['value'] ); ?></pre>" ),
		);
	}

	/**
	 * @dataProvider scrollable_pre_provider
	 */
	public function test_scrollable_pre_is_focusable_and_named( string $file, string $marker ): void {
		$src = self::source( $file );
		$pos = strpos( $src, $marker );
		$this->assertNotFalse( $pos, "Marker not found in $file" );
		$open = strrpos( substr( $src, 0, $pos ), '<pre' );
		$this->assertNotFalse( $open, "No <pre> before marker in $file" );
		$tag = substr( $src, $open, strpos( $src, '>', $open ) - $open + 1 );
		// The audit tag holds a PHP echo inside aria-label; take the full tag up to the marker instead.
		if ( false !== strpos( $tag, '<?php' ) ) {
			$tag = substr( $src, $open, $pos - $open );
		}

		$this->assertStringContainsString( 'tabindex="0"', $tag, "$file: <pre> must be keyboard-focusable" );
		$this->assertMatchesRegularExpression( '/aria-label(ledby)?="/', $tag, "$file: <pre> needs an accessible name" );
		// <pre> maps to the generic role, which prohibits aria-label/-labelledby; a group role may be named.
		$this->assertStringContainsString( 'role="group"', $tag, "$file: named <pre> needs a role that allows a name" );

		if ( preg_match( '/aria-labelledby="([^"]+)"/', $tag, $m ) ) {
			$this->assertStringContainsString( 'id="' . $m[1] . '"', $src, "$file: aria-labelledby target #{$m[1]} must exist" );
			$this->assertSame( 1, substr_count( $src, 'id="' . $m[1] . '"' ), "$file: #{$m[1]} must be unique" );
		}
	}

	public function test_focused_code_blocks_show_a_focus_ring(): void {
		$css = self::source( 'assets/admin.css' );
		$this->assertStringContainsString( '.asc-codeblock[tabindex]:focus-visible', $css );
		$this->assertStringContainsString( '.asc-audit-details pre[tabindex]:focus-visible', $css );
	}

	public function test_try_it_button_names_its_route(): void {
		$src = self::source( 'includes/admin/class-admin-api.php' );
		$this->assertMatchesRegularExpression(
			"/<button[^>]*class=\"[^\"]*asc-try-it\"[^>]*aria-label=\"<\\?php echo esc_attr\\( sprintf\\( [^;]*'Try it: %s'[^;]*\\\$row\\['route'\\]/",
			$src
		);
	}

	/**
	 * R15UX-04: without JavaScript the Try it controls and the query/body
	 * fields do nothing, so they render hidden for admin.js to reveal, with a
	 * noscript note in their place.
	 */
	public function test_try_it_controls_are_hidden_until_javascript_runs(): void {
		$src = self::source( 'includes/admin/class-admin-api.php' );
		$this->assertMatchesRegularExpression(
			'/<span class="asc-try-controls" data-asc-js-only hidden>\s*<\?php foreach \( AI_Site_Connector_API_Explorer::route_params/',
			$src,
			'Path params, method select and Try it button sit in a hidden JS-only wrapper.'
		);
		$this->assertMatchesRegularExpression(
			'/<div class="asc-try-fields" data-asc-js-only hidden>\s*<p>\s*<label for="asc-try-query">/',
			$src,
			'Query and body fields sit in a hidden JS-only wrapper.'
		);
		$this->assertMatchesRegularExpression( '/<noscript>\s*<p class="description asc-try-noscript">/', $src );
		$wrap_open  = strpos( $src, 'data-asc-js-only hidden>' );
		$button     = strpos( $src, 'asc-try-it" aria-label' );
		$wrap_close = strpos( $src, '</span>', (int) $button );
		$this->assertNotFalse( $wrap_open );
		$this->assertGreaterThan( $wrap_open, $button, 'Try it button is inside the wrapper.' );
		$this->assertNotFalse( $wrap_close );

		$js = self::source( 'assets/admin.js' );
		$this->assertMatchesRegularExpression(
			"/querySelectorAll\('\[data-asc-js-only\]'\)\.forEach\(function \(el\) \{\s*el\.hidden = false;/",
			$js
		);
	}

	public function test_rotate_and_revoke_buttons_use_row_context(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "data-asc-confirm=\"<?php echo esc_attr( \$actions['rotate_confirm'] ); ?>\"", $src );
		$this->assertStringContainsString( "data-asc-confirm=\"<?php echo esc_attr( \$actions['revoke_confirm'] ); ?>\"", $src );
		$this->assertStringContainsString( "aria-label=\"<?php echo esc_attr( \$actions['rotate_label'] ); ?>\"", $src );
		$this->assertStringContainsString( "aria-label=\"<?php echo esc_attr( \$actions['revoke_label'] ); ?>\"", $src );
		$this->assertStringNotContainsString( 'this Application Password?', $src );
	}

	public function test_credential_action_text_names_password_and_user(): void {
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );

		$out = \AI_Site_Connector_Admin_App_Passwords::credential_action_text( 'Claude laptop', 'ai-agent', 'TEST-UUID' );

		$this->assertSame( 'Rotate Claude laptop (ai-agent)', $out['rotate_label'] );
		$this->assertSame( 'Revoke Claude laptop (ai-agent)', $out['revoke_label'] );
		$this->assertStringContainsString( '"Claude laptop" for ai-agent?', $out['rotate_confirm'] );
		$this->assertStringContainsString( '"Claude laptop" for ai-agent?', $out['revoke_confirm'] );
		$this->assertStringStartsWith( 'Rotate ', $out['rotate_confirm'] );
		$this->assertStringStartsWith( 'Revoke ', $out['revoke_confirm'] );
	}

	public function test_credential_action_text_falls_back_to_uuid_when_unnamed(): void {
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );

		$out = \AI_Site_Connector_Admin_App_Passwords::credential_action_text( '  ', 'ai-agent', 'TEST-UUID' );

		$this->assertSame( 'Revoke TEST-UUID (ai-agent)', $out['revoke_label'] );
		$this->assertStringContainsString( '"TEST-UUID" for ai-agent?', $out['revoke_confirm'] );
	}
}
