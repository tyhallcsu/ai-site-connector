<?php
/**
 * R15UX-01: the Credentials tab, Overview and Connection Test describe plain
 * HTTP the way create_for_user() treats it. Without the
 * AI_SITE_CONNECTOR_ALLOW_HTTP opt-in generation is refused, so the page
 * shows an error with the fix and disables Generate instead of a "recommended"
 * warning above a working form.
 *
 * R15UX-07: Overview's next steps name the tab that holds each control (Revoke
 * lives on Credentials) and link to it.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminHttpsCopyR15uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-overview.php';
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'esc_html_e',
			array(
				'return' => static function ( $text ) {
					echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	private static function notice( bool $is_https, bool $allowed ): array {
		ob_start();
		$blocked = \AI_Site_Connector_Admin_App_Passwords::render_https_notice( $is_https, $allowed );
		return array( $blocked, (string) ob_get_clean() );
	}

	/* ---------------------------------------------------------------- R15UX-01 */

	public function test_plain_http_without_opt_in_blocks_with_an_error_and_the_fix(): void {
		list( $blocked, $html ) = self::notice( false, false );
		$this->assertTrue( $blocked );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'cannot be generated over plain HTTP', $html );
		$this->assertStringContainsString( 'HTTPS', $html );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $html );
		$this->assertStringNotContainsString( 'recommended', $html );
	}

	public function test_plain_http_with_opt_in_warns_without_blocking(): void {
		list( $blocked, $html ) = self::notice( false, true );
		$this->assertFalse( $blocked );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $html );
	}

	public function test_https_prints_nothing(): void {
		list( $blocked, $html ) = self::notice( true, true );
		$this->assertFalse( $blocked );
		$this->assertSame( '', $html );
	}

	public function test_generate_button_is_disabled_when_generation_is_blocked(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$https_blocked = self::render_https_notice( AI_Site_Connector_Plugin::is_https(), AI_Site_Connector_Plugin::require_https(), AI_Site_Connector_Plugin::app_passwords_off_over_plain_http() );', $src );
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button button-primary" <\?php disabled\( \$generate_off \); \?><\?php echo \'\' !== \$generate_why [^>]*\?>><\?php esc_html_e\( \'Generate Connection Pack\'/', $src );
		$this->assertStringContainsString( '$generate_off  = $https_blocked || ! $app_passwords_available;', $src );
	}

	public function test_plain_http_badge_says_whether_generation_is_blocked(): void {
		$blocked = \AI_Site_Connector_Admin_App_Passwords::plain_http_label( false );
		$allowed = \AI_Site_Connector_Admin_App_Passwords::plain_http_label( true );
		$this->assertStringContainsString( 'cannot be generated', $blocked );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $allowed );
		$this->assertStringNotContainsString( 'not recommended', $blocked . $allowed );
	}

	public function test_overview_and_connection_test_use_the_shared_badge(): void {
		foreach ( array( 'includes/admin/class-admin-overview.php', 'includes/admin/class-admin-connection.php' ) as $file ) {
			$src = self::source( $file );
			$this->assertStringNotContainsString( 'not recommended', $src, $file );
			$this->assertStringContainsString( 'AI_Site_Connector_Admin_App_Passwords::plain_http_label( AI_Site_Connector_Plugin::require_https() )', $src, $file );
		}
	}

	/* ---------------------------------------------------------------- R15UX-07 */

	public function test_next_steps_point_revoke_at_the_credentials_tab(): void {
		$steps = \AI_Site_Connector_Admin_Overview::next_steps();
		$this->assertCount( 4, $steps );
		$revoke = $steps[3];
		$this->assertSame( 'credentials', $revoke['tab'] );
		$this->assertStringContainsString( 'Revoke', $revoke['text'] );
		$this->assertStringNotContainsString( 'this page', $revoke['text'] );
	}

	public function test_every_next_step_links_to_an_existing_tab(): void {
		$tabs = array();
		foreach ( \AI_Site_Connector_Admin_Page::nav_groups( false ) as $group ) {
			$tabs = array_merge( $tabs, array_keys( $group['tabs'] ) );
		}
		foreach ( \AI_Site_Connector_Admin_Overview::next_steps() as $i => $step ) {
			$this->assertContains( $step['tab'], $tabs, "step $i" );
			$this->assertSame( 1, substr_count( $step['text'], '%s' ), "step $i has one link placeholder" );
			$this->assertNotSame( '', $step['label'], "step $i" );
		}
		$this->assertSame( 'wizard', \AI_Site_Connector_Admin_Overview::next_steps()[0]['tab'] );
	}

	public function test_overview_renders_each_step_with_a_tab_link(): void {
		$src = self::source( 'includes/admin/class-admin-overview.php' );
		$this->assertStringContainsString( 'foreach ( self::next_steps() as $step )', $src );
		$this->assertStringContainsString( 'wp_kses_post( self::next_step_html( $step ) )', $src );
	}

	public function test_next_step_html_links_the_tab_name(): void {
		WP_Mock::userFunction( 'esc_html', array( 'return' => static function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } ) );
		WP_Mock::userFunction( 'esc_url', array( 'return' => static function ( $u ) { return str_replace( '&', '&#038;', (string) $u ); } ) );
		WP_Mock::userFunction( 'sanitize_key', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => static function ( $p ) { return 'https://example.test/wp-admin/' . $p; } ) );
		WP_Mock::userFunction(
			'add_query_arg',
			array(
				'return' => static function ( $args, $url ) {
					return $url . '?' . http_build_query( $args );
				},
			)
		);
		$html = \AI_Site_Connector_Admin_Overview::next_step_html( \AI_Site_Connector_Admin_Overview::next_steps()[3] );
		$this->assertStringStartsWith( 'Revoke the password on the <a href="https://example.test/wp-admin/tools.php?page=ai-site-connector&#038;tab=credentials">Credentials</a> tab', $html );
	}
}
