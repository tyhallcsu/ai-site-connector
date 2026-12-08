<?php
/**
 * Unit tests for AI_Site_Connector_Onboarding pure helpers.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class OnboardingTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
	}

	public function test_https_with_working_rest_and_passwords_is_done(): void {
		$this->assertSame( 'done', \AI_Site_Connector_Onboarding::connectivity_state( true, true, true, true ) );
	}

	/**
	 * UX-14: a local HTTP site with AI_SITE_CONNECTOR_ALLOW_HTTP could
	 * never finish step 1.
	 */
	public function test_allowed_plain_http_is_a_warning_not_a_blocker(): void {
		$this->assertSame( 'warn', \AI_Site_Connector_Onboarding::connectivity_state( false, true, true, true ) );
	}

	public function test_plain_http_without_the_opt_in_is_not_done(): void {
		$this->assertSame( 'todo', \AI_Site_Connector_Onboarding::connectivity_state( false, false, true, true ) );
	}

	public function test_broken_rest_or_passwords_is_not_done_even_over_https(): void {
		$this->assertSame( 'todo', \AI_Site_Connector_Onboarding::connectivity_state( true, true, false, true ) );
		$this->assertSame( 'todo', \AI_Site_Connector_Onboarding::connectivity_state( true, true, true, false ) );
		$this->assertSame( 'todo', \AI_Site_Connector_Onboarding::connectivity_state( false, true, true, false ) );
	}

	/**
	 * UX-15: the ✓/○/! marker is decorative (aria-hidden) and each step
	 * states its status in screen-reader text, so status is not conveyed
	 * by glyph and colour alone.
	 */
	public function test_step_markers_have_text_status(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-onboarding.php' );
		$this->assertMatchesRegularExpression( '/<span class="asc-onboarding-marker" aria-hidden="true">/', $src );
		$this->assertMatchesRegularExpression( '/<span class="screen-reader-text"><\?php echo esc_html\( \$step_status \); \?><\/span>/', $src );
		foreach ( array( "'Done'", "'Not done yet'", "'Done, with a warning'" ) as $label ) {
			$this->assertStringContainsString( '$step_status = __( ' . $label, $src );
		}
	}
}

