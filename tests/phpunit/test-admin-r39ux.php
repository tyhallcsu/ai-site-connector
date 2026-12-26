<?php
/**
 * Round 39 admin UI fixes.
 *
 * R39UX-01: the Application Passwords blocker notice names the plugin that
 * blocks on its button and documentation link, not always Wordfence.
 *
 * R39UX-02: on a plain-HTTP site where WordPress core itself turns
 * Application Passwords off (environment type not "local"), the
 * Credentials tab names HTTPS or WP_ENVIRONMENT_TYPE instead of security
 * plugins and filters, and does not offer AI_SITE_CONNECTOR_ALLOW_HTTP
 * alone as the fix.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminR39UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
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

	private static function blocker_html( array $blocker ): string {
		ob_start();
		\AI_Site_Connector_Admin_Page::render_app_passwords_blocker_notice( $blocker );
		return (string) ob_get_clean();
	}

	/* ---------------------------------------------------------------- R39UX-01 */

	public function test_aios_blocker_renders_aios_labels_and_no_wordfence(): void {
		$html = self::blocker_html(
			array(
				'source'         => 'aios',
				'message'        => 'AIOS is blocking.',
				'fix'            => 'Turn it off.',
				'settings_url'   => 'https://example.test/wp-admin/admin.php?page=aiowpsec_usersec&tab=additional',
				'settings_label' => 'Open AIOS user security settings',
				'doc_url'        => 'https://wordpress.org/plugins/all-in-one-wp-security-and-firewall/',
				'doc_label'      => 'AIOS plugin page on WordPress.org',
			)
		);
		$this->assertStringContainsString( '>Open AIOS user security settings</a>', $html );
		$this->assertStringContainsString( 'AIOS plugin page on WordPress.org', $html );
		$this->assertStringNotContainsString( 'Wordfence', $html );
	}

	public function test_blocker_without_labels_uses_neutral_wording(): void {
		$html = self::blocker_html(
			array(
				'message'      => 'Something is blocking.',
				'fix'          => 'Fix it.',
				'settings_url' => 'https://example.test/',
				'doc_url'      => 'https://example.test/doc',
			)
		);
		$this->assertStringNotContainsString( 'Wordfence', $html );
		$this->assertStringContainsString( 'Documentation for this setting', $html );
	}

	public function test_every_plugin_blocker_carries_its_own_labels(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-plugin.php' );
		$this->assertSame( substr_count( $src, "'doc_url'        =>" ), substr_count( $src, "'doc_label'      =>" ) );
		$this->assertSame( substr_count( $src, "'settings_url'   =>" ), substr_count( $src, "'settings_label' =>" ) );
		$this->assertStringContainsString( "__( 'Open AIOS user security settings'", $src );
		$admin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-admin-page.php' );
		$this->assertStringNotContainsString( "esc_html_e( 'Open Wordfence options'", $admin );
	}

	/* ---------------------------------------------------------------- R39UX-02 */

	public function test_core_http_block_with_opt_in_names_environment_type_not_security_plugins(): void {
		$text = \AI_Site_Connector_Admin_App_Passwords::app_passwords_unavailable_text( true, true );
		$this->assertStringContainsString( 'WP_ENVIRONMENT_TYPE', $text );
		$this->assertStringContainsString( 'HTTPS', $text );
		$this->assertStringNotContainsString( 'security plugins', $text );
	}

	public function test_core_http_block_without_opt_in_names_the_cause_and_leaves_the_fix_to_the_https_error(): void {
		$text = \AI_Site_Connector_Admin_App_Passwords::app_passwords_unavailable_text( true, false );
		$this->assertStringContainsString( 'environment type is "local"', $text );
		$this->assertStringNotContainsString( 'security plugins', $text );

		ob_start();
		$blocked = \AI_Site_Connector_Admin_App_Passwords::render_https_notice( false, false, true );
		$html    = (string) ob_get_clean();
		$this->assertTrue( $blocked );
		$this->assertStringContainsString( "WP_ENVIRONMENT_TYPE as 'local' and AI_SITE_CONNECTOR_ALLOW_HTTP as true", $html );
	}

	public function test_core_http_block_with_opt_in_hides_the_http_allowed_warning(): void {
		ob_start();
		$blocked = \AI_Site_Connector_Admin_App_Passwords::render_https_notice( false, true, true );
		$html    = (string) ob_get_clean();
		$this->assertFalse( $blocked );
		$this->assertSame( '', $html );
	}

	/**
	 * wp_is_application_passwords_supported() arrived in WordPress 5.9; the
	 * plugin supports 5.6, where core ran the same check inline. The
	 * bootstrap stubs AI_Site_Connector_Plugin, so this reads the source.
	 */
	public function test_core_http_detection_falls_back_before_wordpress_5_9(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-plugin.php' );
		$ok  = preg_match( '/function app_passwords_off_over_plain_http\(\)\s*\{(.*?)\n\t\}/s', $src, $m );
		$this->assertSame( 1, $ok );
		$this->assertStringContainsString( "function_exists( 'wp_is_application_passwords_supported' )", $m[1] );
		$this->assertStringContainsString( "! is_ssl() && function_exists( 'wp_get_environment_type' ) && 'local' !== wp_get_environment_type()", $m[1] );
	}

	public function test_unknown_cause_keeps_the_generic_text(): void {
		$this->assertStringContainsString( 'security plugins', \AI_Site_Connector_Admin_App_Passwords::app_passwords_unavailable_text( false, true ) );
	}
}
