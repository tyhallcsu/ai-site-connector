<?php
/**
 * Setup Wizard regressions from the asc15-wizard lane:
 *
 * - R15UX-03: the Username help only says "not taken yet" for the fresh
 *   suggestion; a kept username that is taken is described as taken and the
 *   field is marked aria-invalid.
 * - R15UX-06: the default "AI Agent" display name is translatable everywhere
 *   the wizard and the user manager use it.
 * - R15UX-08: the Get Started step markers meet WCAG AA text contrast.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminWizardR15uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-wizard.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function src( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
	}

	/* ---------------------------------------------------------------- R15UX-03 */

	public function test_fresh_suggestion_says_not_taken_and_is_valid(): void {
		$help = \AI_Site_Connector_Admin_Wizard::username_help( 'ai-agent-2', 'ai-agent-2' );
		$this->assertFalse( $help['invalid'] );
		$this->assertStringContainsString( 'The suggested name is not taken yet.', $help['text'] );
	}

	public function test_kept_taken_username_is_described_as_taken_and_invalid(): void {
		WP_Mock::userFunction(
			'username_exists',
			array(
				'args'   => array( 'ai-agent' ),
				'return' => 7,
			)
		);
		$help = \AI_Site_Connector_Admin_Wizard::username_help( 'ai-agent', 'ai-agent-2' );
		$this->assertTrue( $help['invalid'] );
		$this->assertStringNotContainsString( 'not taken', $help['text'] );
		$this->assertStringContainsString( 'The username "ai-agent" is already taken.', $help['text'] );
		$this->assertStringContainsString( '"ai-agent-2"', $help['text'] );
	}

	public function test_kept_free_username_does_not_claim_the_suggestion_is_free(): void {
		WP_Mock::userFunction( 'username_exists', array( 'return' => false ) );
		$help = \AI_Site_Connector_Admin_Wizard::username_help( 'my-bot', 'ai-agent' );
		$this->assertFalse( $help['invalid'] );
		$this->assertStringNotContainsString( 'not taken', $help['text'] );
		$this->assertStringContainsString( 'Must be unique on this site.', $help['text'] );
	}

	public function test_render_uses_the_help_and_sets_aria_invalid(): void {
		$src = self::src( 'includes/admin/class-admin-wizard.php' );
		$this->assertStringContainsString( '$username_help = self::username_help( $username, $suggested );', $src );
		$this->assertStringContainsString( "<?php echo \$username_help['invalid'] ? ' aria-invalid=\"true\"' : ''; ?>", $src );
		$this->assertStringContainsString( "<p class=\"description\" id=\"ai_username_help\"><?php echo esc_html( \$username_help['text'] ); ?></p>", $src );
	}

	/* ---------------------------------------------------------------- R15UX-06 */

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function display_name_sources(): array {
		return array(
			'wizard'       => array( 'includes/admin/class-admin-wizard.php' ),
			'user manager' => array( 'includes/class-user-manager.php' ),
		);
	}

	/**
	 * @dataProvider display_name_sources
	 */
	public function test_default_display_name_is_translatable( string $file ): void {
		$src = self::src( $file );
		$this->assertGreaterThan( 0, substr_count( $src, "__( 'AI Agent', 'ai-site-connector' )" ), $file . ' must translate the default display name' );
		$this->assertSame(
			0,
			preg_match( "/(?<!__\\( )'AI Agent'/", $src ),
			$file . ' still has an untranslated AI Agent literal'
		);
	}

	/* ---------------------------------------------------------------- R15UX-08 */

	private static function luminance( string $hex ): float {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$out = array();
		foreach ( str_split( $hex, 2 ) as $part ) {
			$c     = hexdec( $part ) / 255;
			$out[] = $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $out[0] + 0.7152 * $out[1] + 0.0722 * $out[2];
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function step_states(): array {
		return array(
			'done' => array( 'done' ),
			'todo' => array( 'todo' ),
			'warn' => array( 'warn' ),
		);
	}

	/**
	 * @dataProvider step_states
	 */
	public function test_step_marker_meets_aa_text_contrast( string $state ): void {
		$css     = self::src( 'assets/admin.css' );
		$pattern = '/\.asc-step-' . $state . ' \.asc-onboarding-marker \{([^}]*)\}/';
		$this->assertSame( 1, preg_match( $pattern, $css, $m ), $state . ' marker rule missing' );
		$this->assertSame( 1, preg_match( '/background:\s*(#[0-9a-f]{3,6})/i', $m[1], $bg ) );
		$this->assertSame( 1, preg_match( '/(?<![-\w])color:\s*(#[0-9a-f]{3,6})/i', $m[1], $fg ) );
		$l1    = self::luminance( $fg[1] );
		$l2    = self::luminance( $bg[1] );
		$ratio = ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
		$this->assertGreaterThanOrEqual( 4.5, $ratio, sprintf( '%s marker contrast %.2f:1 is below AA', $state, $ratio ) );
	}
}
