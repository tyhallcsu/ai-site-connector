<?php
/**
 * Setup Wizard regressions from the asc18-wizard lane:
 *
 * - R18SEC-02: the Create AI user form is only offered to users with
 *   create_users (a multisite site admin may not add network users).
 * - R18UX-06: an email refusal marks the Email field aria-invalid and puts
 *   the error first in its help text, as the Username field already did.
 * - R37UX-01: Email and Display name carry their users-table maxlength
 *   (100 and 250), and a too-long refusal is tied to its field.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminWizardR18Test extends TestCase {

	/** @var array<string, mixed> Fake transient store. */
	private $transients = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		$this->transients = array();

		$echo = static function ( $s ) {
			echo $s; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
		};
		WP_Mock::userFunction( 'esc_html_e' )->andReturnUsing( $echo );
		WP_Mock::userFunction( 'esc_attr' )->andReturnUsing(
			static function ( $s ) {
				return htmlspecialchars( (string) $s, ENT_QUOTES );
			}
		);
		WP_Mock::userFunction( 'esc_url' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/admin-post.php' );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			function ( $key ) {
				return array_key_exists( $key, $this->transients ) ? $this->transients[ $key ] : false;
			}
		);
		WP_Mock::userFunction( 'delete_transient' )->andReturnUsing(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** Render the wizard tab with the given kept state (null: none). */
	private function render( ?array $kept ): string {
		if ( null !== $kept ) {
			$this->transients['ai_site_connector_form_wizard_7'] = $kept;
		}
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'promote_users' )->andReturn( true );
		WP_Mock::userFunction( 'get_editable_roles' )->andReturnUsing(
			static function () {
				return wp_roles()->roles;
			}
		);
		WP_Mock::userFunction(
			'wp_roles',
			array(
				'return' => (object) array(
					'roles' => array(
						'editor'           => array( 'name' => 'Editor' ),
						'ai_site_operator' => array( 'name' => 'AI Site Operator' ),
					),
				),
			)
		);
		WP_Mock::userFunction( 'username_exists' )->andReturn( false );
		WP_Mock::userFunction( 'get_option' )->with( 'admin_email', '' )->andReturn( 'owner@example.com' );
		WP_Mock::userFunction( 'wp_create_nonce' )->andReturn( 'NONCE' );
		WP_Mock::userFunction( 'wp_referer_field' )->andReturn( '' );
		WP_Mock::userFunction( 'selected' )->andReturn( '' );
		ob_start();
		\AI_Site_Connector_Admin_Wizard::render_wizard();
		return (string) ob_get_clean();
	}

	private static function email_input( string $html ): string {
		self::assertSame( 1, preg_match( '#<input type="email" id="ai_email"[^>]*>#', $html, $m ) );
		return $m[0];
	}

	private static function email_help( string $html ): string {
		self::assertSame( 1, preg_match( '#<p class="description" id="ai_email_help">(.*?)</p>#s', $html, $m ) );
		return trim( $m[1] );
	}

	/* ---------------------------------------------------------------- R18SEC-02 */

	public function test_wizard_hides_the_create_form_without_create_users(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( false );
		ob_start();
		\AI_Site_Connector_Admin_Wizard::render_wizard();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'ai_site_connector_create_user', $html );
		$this->assertStringContainsString( 'Your account cannot create user accounts on this site.', $html );
	}

	public function test_wizard_shows_the_create_form_with_create_users(): void {
		$html = $this->render( null );
		$this->assertStringContainsString( 'name="action" value="ai_site_connector_create_user"', $html );
	}

	/* ---------------------------------------------------------------- R18UX-06 */

	public function test_email_error_text_for_email_codes_only(): void {
		$this->assertSame( 'A valid email address is required.', \AI_Site_Connector_Admin_Wizard::email_error( 'invalid_email' ) );
		$this->assertSame( 'A user with that email address already exists.', \AI_Site_Connector_Admin_Wizard::email_error( 'email_exists' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::email_error( 'username_exists' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::email_error( '' ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function email_errors(): array {
		return array(
			'invalid' => array( 'invalid_email', 'A valid email address is required.' ),
			'taken'   => array( 'email_exists', 'A user with that email address already exists.' ),
			'long'    => array( 'user_email_too_long', 'The email address is too long. Use 100 characters or fewer.' ),
		);
	}

	/**
	 * @dataProvider email_errors
	 */
	public function test_email_refusal_marks_the_email_field( string $code, string $text ): void {
		$html = $this->render(
			array(
				'username' => 'ai-agent',
				'email'    => 'bad-address',
				'role'     => 'ai_site_operator',
				'display'  => 'AI Agent',
				'error'    => $code,
			)
		);
		$this->assertStringContainsString( ' aria-invalid="true"', self::email_input( $html ) );
		$this->assertStringContainsString( 'aria-describedby="ai_email_help"', self::email_input( $html ) );
		$this->assertStringStartsWith( $text . ' Required:', self::email_help( $html ) );
	}

	public function test_other_refusals_leave_the_email_field_alone(): void {
		$html = $this->render(
			array(
				'username' => 'ai-agent',
				'email'    => 'agent@example.test',
				'role'     => 'ai_site_operator',
				'display'  => 'AI Agent',
				'error'    => 'invalid_role',
			)
		);
		$this->assertStringNotContainsString( 'aria-invalid', self::email_input( $html ) );
		$this->assertStringStartsWith( 'Required:', self::email_help( $html ) );
	}

	public function test_fresh_form_email_field_is_not_invalid(): void {
		$html = $this->render( null );
		$this->assertStringNotContainsString( 'aria-invalid', self::email_input( $html ) );
		$this->assertStringStartsWith( 'Required:', self::email_help( $html ) );
	}

	/* ---------------------------------------------------------------- R37UX-01 */

	private static function display_input( string $html ): string {
		self::assertSame( 1, preg_match( '#<input type="text" id="ai_display"[^>]*>#', $html, $m ) );
		return $m[0];
	}

	public function test_email_and_display_fields_have_column_maxlength(): void {
		$html = $this->render( null );
		$this->assertStringContainsString( ' maxlength="100"', self::email_input( $html ) );
		$this->assertStringContainsString( ' maxlength="250"', self::display_input( $html ) );
		$this->assertStringNotContainsString( 'aria-invalid', self::display_input( $html ) );
		$this->assertStringNotContainsString( 'ai_display_help', $html );
	}

	public function test_length_error_codes(): void {
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::length_error( str_repeat( 'a', 87 ) . '@example.test', str_repeat( 'd', 250 ) ) );
		$this->assertSame( 'user_email_too_long', \AI_Site_Connector_Admin_Wizard::length_error( str_repeat( 'a', 88 ) . '@example.test', 'AI Agent' ) );
		$this->assertSame( 'display_name_too_long', \AI_Site_Connector_Admin_Wizard::length_error( 'agent@example.test', str_repeat( 'é', 251 ) ) );
	}

	public function test_display_refusal_marks_the_display_field(): void {
		$html = $this->render(
			array(
				'username' => 'ai-agent',
				'email'    => 'agent@example.test',
				'role'     => 'ai_site_operator',
				'display'  => str_repeat( 'd', 251 ),
				'error'    => 'display_name_too_long',
			)
		);
		$input = self::display_input( $html );
		$this->assertStringContainsString( ' aria-invalid="true"', $input );
		$this->assertStringContainsString( 'aria-describedby="ai_display_help"', $input );
		$this->assertStringContainsString( '<p class="description" id="ai_display_help">The display name is too long. Use 250 characters or fewer.</p>', $html );
		$this->assertStringNotContainsString( 'aria-invalid', self::email_input( $html ) );
	}

	public function test_email_length_refusal_leaves_the_display_field_alone(): void {
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::display_error( 'user_email_too_long' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::email_error( 'display_name_too_long' ) );
	}
}
