<?php
/**
 * Unit tests for AI_Site_Connector_Onboarding pure helpers.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class OnboardingTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::tearDown();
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
	 * R38UX-01: plain HTTP without the opt-in was the generic "checks
	 * failed" hint with a CTA to Overview, which names no fix.
	 */
	public function test_blocked_plain_http_hint_names_the_fix_and_links_to_credentials(): void {
		$step = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, true, null );
		$this->assertSame( 'credentials', $step['tab'] );
		$this->assertSame( 'Open Credentials', $step['cta'] );
		$this->assertStringContainsString( 'cannot be generated over plain HTTP', $step['hint'] );
		$this->assertStringContainsString( 'Settings → General', $step['hint'] );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $step['hint'] );
		$this->assertStringNotContainsString( 'One or more connectivity checks failed', $step['hint'] );
	}

	/**
	 * R38UX-01 review: on a real plain-HTTP site (environment type not
	 * "local") WordPress core's wp_is_application_passwords_supported()
	 * returns false, so app_passwords_available() is false, no security
	 * plugin blocker is found, and step 1 must still name the HTTPS fix
	 * instead of falling back to the generic "checks failed" hint.
	 */
	public function test_plain_http_on_non_local_site_still_names_the_https_fix(): void {
		$step = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, false, null );
		$this->assertSame( 'credentials', $step['tab'] );
		$this->assertStringContainsString( 'Settings → General', $step['hint'] );
		$this->assertStringNotContainsString( 'One or more connectivity checks failed', $step['hint'] );
	}

	/**
	 * R38UX-01 review (D1): plain HTTP with AI_SITE_CONNECTOR_ALLOW_HTTP
	 * already defined on a non-local site. WordPress core still turns off
	 * Application Passwords, so the hint must not tell the admin to define
	 * the constant again, and must not send them to Credentials, whose
	 * notice says HTTP is allowed.
	 */
	public function test_plain_http_with_allow_http_defined_names_the_environment_fix(): void {
		$step = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, false, null, true );
		// R39UX-02: Credentials now names the same fix, so step 1 links there.
		$this->assertSame( 'credentials', $step['tab'] );
		$this->assertStringNotContainsString( 'define AI_SITE_CONNECTOR_ALLOW_HTTP as true', $step['hint'] );
		$this->assertStringContainsString( 'WP_ENVIRONMENT_TYPE', $step['hint'] );
		$this->assertStringContainsString( 'Settings → General', $step['hint'] );
		$this->assertStringNotContainsString( 'One or more connectivity checks failed', $step['hint'] );

		$blocked = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, false, array( 'message' => 'Wordfence is blocking.', 'fix' => 'Uncheck it.' ), true );
		$this->assertSame( 'Wordfence is blocking. Uncheck it.', $blocked['hint'] );
	}

	/**
	 * R39UX-02: on a non-local plain-HTTP site with no plugin blocker,
	 * AI_SITE_CONNECTOR_ALLOW_HTTP alone cannot bring Application Passwords
	 * back, so the hint must name WP_ENVIRONMENT_TYPE alongside it, not the
	 * constant on its own.
	 */
	public function test_plain_http_without_opt_in_names_environment_type_with_the_constant(): void {
		$step = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, false, null, false );
		$this->assertSame( 'credentials', $step['tab'] );
		$this->assertStringContainsString( "WP_ENVIRONMENT_TYPE as 'local' and AI_SITE_CONNECTOR_ALLOW_HTTP as true", $step['hint'] );
		$this->assertStringContainsString( 'Settings → General', $step['hint'] );
		$this->assertStringContainsString( \AI_Site_Connector_Onboarding::plain_http_app_passwords_fix( false ), $step['hint'] );
		$this->assertStringContainsString( \AI_Site_Connector_Onboarding::plain_http_app_passwords_cause( false ), $step['hint'] );
	}

	/**
	 * R39UX-02: Application Passwords working over plain HTTP means the
	 * environment is already "local", so only the constant is named.
	 */
	public function test_plain_http_with_working_passwords_names_only_the_constant(): void {
		$step = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, true, null, false );
		$this->assertStringContainsString( 'define AI_SITE_CONNECTOR_ALLOW_HTTP as true', $step['hint'] );
		$this->assertStringNotContainsString( 'WP_ENVIRONMENT_TYPE', $step['hint'] );
	}

	public function test_plain_http_helpers_name_the_real_fix(): void {
		$without = \AI_Site_Connector_Onboarding::plain_http_app_passwords_fix( false );
		$this->assertStringContainsString( 'HTTPS', $without );
		$this->assertStringContainsString( 'WP_ENVIRONMENT_TYPE', $without );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $without );

		$with = \AI_Site_Connector_Onboarding::plain_http_app_passwords_fix( true );
		$this->assertStringContainsString( 'HTTPS', $with );
		$this->assertStringContainsString( 'WP_ENVIRONMENT_TYPE', $with );
		$this->assertStringNotContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $with );

		$this->assertStringContainsString( 'environment type is "local"', \AI_Site_Connector_Onboarding::plain_http_app_passwords_cause( false ) );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP is defined', \AI_Site_Connector_Onboarding::plain_http_app_passwords_cause( true ) );
	}

	public function test_other_connectivity_states_keep_the_overview_cta(): void {
		$done = \AI_Site_Connector_Onboarding::connectivity_step( 'done', true, true, true, null );
		$this->assertSame( 'overview', $done['tab'] );
		$this->assertStringContainsString( 'all look healthy', $done['hint'] );

		$warn = \AI_Site_Connector_Onboarding::connectivity_step( 'warn', false, true, true, null );
		$this->assertSame( 'overview', $warn['tab'] );
		$this->assertStringContainsString( 'allowed by AI_SITE_CONNECTOR_ALLOW_HTTP', $warn['hint'] );

		$blocked = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, true, false, array( 'message' => 'Wordfence is blocking.', 'fix' => 'Uncheck it.' ) );
		$this->assertSame( 'overview', $blocked['tab'] );
		$this->assertSame( 'Wordfence is blocking. Uncheck it.', $blocked['hint'] );

		$rest_down = \AI_Site_Connector_Onboarding::connectivity_step( 'todo', false, false, true, null );
		$this->assertSame( 'overview', $rest_down['tab'] );
		$this->assertStringContainsString( 'One or more connectivity checks failed', $rest_down['hint'] );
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

	/**
	 * QA-19: AI users are the operator-role users plus every wizard-created
	 * (flagged) user, de-duplicated and sorted.
	 */
	public function test_ai_user_ids_merge_role_and_managed_flag(): void {
		WP_Mock::userFunction(
			'get_users',
			array(
				'times'  => 2,
				'return' => static function ( $args ) {
					if ( isset( $args['role'] ) ) {
						return array( '9', '4' );
					}
					return isset( $args['meta_key'] ) && \AI_Site_Connector_User_Manager::META_KEY_AI_USER === $args['meta_key'] ? array( 4, 2 ) : array( 100 );
				},
			)
		);
		$this->assertSame( array( 2, 4, 9 ), \AI_Site_Connector_Onboarding::ai_user_ids() );
	}

	public function test_is_completed_reads_the_option(): void {
		WP_Mock::userFunction( 'get_option', array( 'args' => array( \AI_Site_Connector_Onboarding::OPTION, false ), 'return_in_order' => array( '1', false ) ) );
		$this->assertTrue( \AI_Site_Connector_Onboarding::is_completed() );
		$this->assertFalse( \AI_Site_Connector_Onboarding::is_completed() );
	}

	public function test_mark_completed_stores_a_non_autoloaded_flag_and_audits(): void {
		WP_Mock::userFunction( 'update_option', array( 'times' => 1, 'args' => array( \AI_Site_Connector_Onboarding::OPTION, 1, false ) ) );
		\AI_Site_Connector_Onboarding::mark_completed();
		$this->assertSame( 'onboarding_completed', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
	}

	public function test_dismiss_refuses_non_admins_before_touching_state(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'args' => array( 'manage_options' ), 'return' => false ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'wp_die',
			array(
				'return' => static function () {
					throw new \RuntimeException( 'wp_die' );
				},
			)
		);
		WP_Mock::userFunction( 'check_admin_referer', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'update_option', array( 'times' => 0 ) );

		try {
			\AI_Site_Connector_Onboarding::handle_dismiss();
			$this->fail( 'non-admin dismissed onboarding' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_dismiss_checks_the_nonce_before_completing(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction(
			'check_admin_referer',
			array(
				'times'  => 1,
				'args'   => array( 'ai_site_connector_dismiss_onboarding' ),
				'return' => static function () {
					throw new \RuntimeException( 'bad_nonce' );
				},
			)
		);
		WP_Mock::userFunction( 'update_option', array( 'times' => 0 ) );

		try {
			\AI_Site_Connector_Onboarding::handle_dismiss();
			$this->fail( 'dismissed without a nonce check' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'bad_nonce', $e->getMessage() );
		}
	}

	public function test_welcome_is_hidden_from_non_admins_and_once_completed(): void {
		WP_Mock::userFunction( 'get_option', array( 'return_in_order' => array( '1', false ) ) );
		WP_Mock::userFunction( 'current_user_can', array( 'times' => 1, 'return' => false ) );
		WP_Mock::userFunction( 'get_current_screen', array( 'times' => 0 ) );

		ob_start();
		\AI_Site_Connector_Onboarding::maybe_show_welcome();
		\AI_Site_Connector_Onboarding::maybe_show_welcome();
		$this->assertSame( '', ob_get_clean() );
	}
	/**
	 * #562: the step 5 hint keeps the credentials in the AI tool's private
	 * configuration, suggests a signed-in check (GET /me/capabilities or
	 * the wp_whoami MCP tool) and no longer offers the public /health
	 * route, which answers anonymous callers and never completes the step.
	 */
	public function test_step_five_hint_guides_a_signed_in_check(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-onboarding.php' );
		$pos = strpos( $src, "'5. Connect your AI tool'" );
		$this->assertNotFalse( $pos );
		$step = substr( $src, $pos, strpos( $src, "'cta'", $pos ) - $pos );
		$this->assertStringContainsString( 'private', $step );
		$this->assertStringContainsString( 'not into the chat', $step );
		$this->assertStringContainsString( 'GET /me/capabilities', $step );
		$this->assertStringContainsString( 'wp_whoami', $step );
		$this->assertStringContainsString( 'login', $step );
		$this->assertStringNotContainsString( '/health', $step );
		$this->assertStringContainsString( 'signed-in', $step );
	}

	/**
	 * R57UX-04: with Application Passwords blocked nothing can be listed,
	 * so step 4 must say that instead of asking for a new password.
	 */
	public function test_step_four_hint_says_when_passwords_are_blocked(): void {
		$blocked = \AI_Site_Connector_Onboarding::password_step_hint( false, false );
		$this->assertSame( \AI_Site_Connector_Onboarding::app_passwords_blocked_text(), $blocked );
		$this->assertStringContainsString( 'Application Passwords are blocked; stored passwords cannot be listed', $blocked );
		$this->assertStringContainsString( 'click Generate Connection Pack', \AI_Site_Connector_Onboarding::password_step_hint( false, true ) );
		$this->assertStringContainsString( 'At least one Application Password exists', \AI_Site_Connector_Onboarding::password_step_hint( true, true ) );
	}
}
