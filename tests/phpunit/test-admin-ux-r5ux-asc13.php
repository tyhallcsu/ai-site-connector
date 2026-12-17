<?php
/**
 * Admin UX regressions from the asc13 lane:
 *
 * - R5UX-20: the Get Started checklist can be reopened after it was
 *   completed or skipped (nonce-protected, manage_options only).
 * - R5UX-22: every target="_blank" admin link carries rel="noopener
 *   noreferrer" and an "(opens in a new tab)" cue.
 * - R5UX-26: the Administrator confirmation row is rendered visible so it
 *   works without JavaScript; admin.js hides it progressively.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminUxAsc13Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::tearDown();
	}

	private static function src( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
	}

	/**
	 * Admin page sources that print links: the facade, every tab class and
	 * the onboarding view.
	 *
	 * @return array<string, string>
	 */
	private static function admin_sources(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array_merge(
			array( $root . '/includes/class-admin-page.php', $root . '/includes/class-onboarding.php' ),
			glob( $root . '/includes/admin/*.php' ) ?: array()
		);
		$out = array();
		foreach ( $files as $file ) {
			$out[ substr( $file, strlen( $root ) + 1 ) ] = (string) file_get_contents( $file );
		}
		return $out;
	}

	/* ---------------------------------------------------------------- R5UX-20 */

	public function test_reopen_clears_the_completed_flag_and_audits(): void {
		WP_Mock::userFunction( 'update_option', array( 'times' => 1, 'args' => array( \AI_Site_Connector_Onboarding::OPTION, 0, false ) ) );
		\AI_Site_Connector_Onboarding::reopen();
		$this->assertCount( 1, \AI_Site_Connector_Audit_Log::$recorded );
		$this->assertSame( 'onboarding_reopened', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
	}

	public function test_reopen_handler_refuses_non_admins_before_the_nonce(): void {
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
			\AI_Site_Connector_Onboarding::handle_reopen();
			$this->fail( 'non-admin reopened onboarding' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_reopen_handler_checks_its_own_nonce_before_reopening(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction(
			'check_admin_referer',
			array(
				'times'  => 1,
				'args'   => array( \AI_Site_Connector_Onboarding::REOPEN_ACTION ),
				'return' => static function () {
					throw new \RuntimeException( 'bad_nonce' );
				},
			)
		);
		WP_Mock::userFunction( 'update_option', array( 'times' => 0 ) );

		try {
			\AI_Site_Connector_Onboarding::handle_reopen();
			$this->fail( 'reopened without a nonce check' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'bad_nonce', $e->getMessage() );
		}
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_reopen_url_is_signed_for_the_reopen_action(): void {
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/admin-post.php' ) );
		WP_Mock::userFunction(
			'add_query_arg',
			array(
				'return' => static function ( $args, $url ) {
					return $url . '?' . http_build_query( $args );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_nonce_url',
			array(
				'times'  => 1,
				'return' => static function ( $url, $action ) {
					return $url . '&_wpnonce=nonce-for-' . $action;
				},
			)
		);
		$this->assertSame(
			'https://example.com/wp-admin/admin-post.php?action=ai_site_connector_reopen_onboarding&_wpnonce=nonce-for-ai_site_connector_reopen_onboarding',
			\AI_Site_Connector_Onboarding::reopen_url()
		);
	}

	public function test_reopen_link_only_shows_once_setup_is_closed_and_to_admins(): void {
		WP_Mock::userFunction( 'get_option', array( 'return_in_order' => array( false, '1', '1' ) ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return_in_order' => array( false, true ) ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/admin-post.php' ) );
		WP_Mock::userFunction( 'add_query_arg', array( 'return' => 'https://example.com/wp-admin/admin-post.php?action=ai_site_connector_reopen_onboarding' ) );
		WP_Mock::userFunction( 'wp_nonce_url', array( 'return' => 'https://example.com/reopen?_wpnonce=TEST_FAKE_NONCE' ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_html_e', array( 'return' => static function ( $text ) { echo $text; } ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.

		ob_start();
		\AI_Site_Connector_Onboarding::render_reopen_link(); // Still open: nothing.
		\AI_Site_Connector_Onboarding::render_reopen_link(); // Closed, not an admin: nothing.
		$this->assertSame( '', ob_get_clean() );

		ob_start();
		\AI_Site_Connector_Onboarding::render_reopen_link();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'href="https://example.com/reopen?_wpnonce=TEST_FAKE_NONCE"', $html );
		$this->assertStringContainsString( 'Reopen Get Started checklist', $html );
	}

	public function test_overview_renders_the_reopen_link(): void {
		$this->assertStringContainsString( 'AI_Site_Connector_Onboarding::render_reopen_link();', self::src( 'includes/admin/class-admin-overview.php' ) );
		$this->assertStringContainsString( "add_action( 'admin_post_ai_site_connector_reopen_onboarding', array( __CLASS__, 'handle_reopen' ) );", self::src( 'includes/class-onboarding.php' ) );
	}

	/* ---------------------------------------------------------------- R5UX-22 */

	public function test_new_tab_cue_has_screen_reader_text_and_a_decorative_icon(): void {
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		$cue = \AI_Site_Connector_Admin_Page::new_tab_cue();
		$this->assertStringContainsString( '<span class="screen-reader-text"> (opens in a new tab)</span>', $cue );
		$this->assertMatchesRegularExpression( '/<span class="[^"]*dashicons-external[^"]*" aria-hidden="true"><\/span>/', $cue );

		ob_start();
		\AI_Site_Connector_Admin_Page::render_new_tab_cue();
		$this->assertSame( $cue, ob_get_clean() );
	}

	public function test_every_new_tab_link_has_noreferrer_and_the_cue(): void {
		$found = 0;
		foreach ( self::admin_sources() as $file => $src ) {
			preg_match_all( '#<a\b(?:(?!</a>).)*?target="_blank".*?</a>#s', $src, $links );
			foreach ( $links[0] as $link ) {
				++$found;
				$this->assertMatchesRegularExpression( '/rel="noopener noreferrer"/', $link, $file . ': new-tab link without rel="noopener noreferrer": ' . $link );
				$this->assertMatchesRegularExpression( '/(?:render_new_tab_cue\(\); \?>|%2\$s)<\/a>$/', $link, $file . ': new-tab link without the "(opens in a new tab)" cue: ' . $link );
			}
		}
		// Wordfence doc, web-connector note, two Overview links, Docs list.
		$this->assertGreaterThanOrEqual( 5, $found );
	}

	public function test_translated_link_keeps_the_cue_through_kses(): void {
		$src = self::src( 'includes/class-admin-page.php' );
		$this->assertMatchesRegularExpression( "/Why, and what to use instead%2\\\$s<\\/a>.*?self::new_tab_cue\\(\\)/s", $src );
		$this->assertMatchesRegularExpression( "/'span'\\s*=>\\s*array\\(\\s*'class'\\s*=>\\s*true,\\s*'aria-hidden'\\s*=>\\s*true,/", $src );
	}

	/* ---------------------------------------------------------------- R5UX-26 */

	public function test_admin_confirm_row_is_not_server_hidden(): void {
		$src = self::src( 'includes/admin/class-admin-wizard.php' );
		$this->assertSame( 1, preg_match( '/<tr id="asc-admin-warn-row"([^>]*)>/', $src, $m ), 'confirmation row missing' );
		$this->assertStringNotContainsString( 'hidden', $m[1], 'the confirmation row must render visible so it works without JavaScript' );
		$this->assertStringNotContainsString( 'required', $m[1] );
		// A server-side required input would block every non-Administrator
		// submission without JavaScript; only admin.js may add it.
		$this->assertSame( 1, preg_match( '/<input type="text" id="ai_admin_confirm"([^\n]*)\/>/', $src, $input ), 'confirmation input missing' );
		$this->assertStringNotContainsString( 'required', $input[1], 'the confirmation input must not be required server-side' );
	}

	public function test_admin_js_hides_the_row_on_load_and_on_change(): void {
		$js = self::src( 'assets/admin.js' );
		$this->assertMatchesRegularExpression( '/warnRow\.hidden = !isAdmin;/', $js );
		$this->assertMatchesRegularExpression( "/addEventListener\\('DOMContentLoaded', function \\(\\) \\{\\s*syncAdminWarning\\(\\);/", $js );
		$this->assertMatchesRegularExpression( "/matches\\('\\[data-asc-role\\]'\\)\\) syncAdminWarning\\(\\);/", $js );
	}
}
