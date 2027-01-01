<?php
/**
 * R19UX-04: Setup Wizard refusals stay on their fields.
 *
 * - An invalid username (sanitize_user() empties "!!!") is kept as typed,
 *   not replaced by the suggestion, and the Username field is marked
 *   aria-invalid with the error first in its help text.
 * - A handler-side Administrator refusal marks the confirmation field the
 *   same way, instead of only flashing at the top of the page.
 *
 * R36UX-01: the Username field has core's maxlength="60", and a
 * user_login_too_long refusal is tied to the field like invalid_username.
 * R37UX-01: a too-long email or display name is refused by the handler
 * before wp_insert_user() and kept with a code its field shows.
 *
 * R30UX-01: the Role select and the Administrator confirmation field are
 * described by their help, DANGER notice and required-phrase paragraphs.
 *
 * R60UX-03: the form is marked to be sent once, so a double click cannot
 * replace the success step with "already exists".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Wizard_R19_Redirect extends \RuntimeException {
}

class AdminWizardR19UxTest extends TestCase {

	/** @var array<string, mixed> Fake transient store. */
	private $transients = array();

	/** @var array<string, mixed> */
	private $post_backup = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		$this->transients  = array();
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		\AI_Site_Connector_Audit_Log::$recorded = array();

		$echo = static function ( $s ) {
			echo $s; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
		};
		WP_Mock::userFunction( 'esc_html_e' )->andReturnUsing( $echo );
		WP_Mock::userFunction( 'esc_attr_e' )->andReturnUsing( $echo );
		WP_Mock::userFunction( 'esc_attr' )->andReturnUsing(
			static function ( $s ) {
				return htmlspecialchars( (string) $s, ENT_QUOTES );
			}
		);
		WP_Mock::userFunction( 'esc_url' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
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
		$_POST = $this->post_backup;
		WP_Mock::tearDown();
	}

	/** Render the wizard tab with the given kept state (null: none). */
	private function render( ?array $kept ): string {
		if ( null !== $kept ) {
			$this->transients['ai_site_connector_form_wizard_7'] = $kept;
		}
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/admin-post.php' );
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
						'administrator'    => array( 'name' => 'Administrator' ),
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

	private static function field( string $html, string $id ): string {
		self::assertSame( 1, preg_match( '#<input type="text" id="' . $id . '"[^>]*>#', $html, $m ) );
		return $m[0];
	}

	private static function help( string $html, string $id ): string {
		self::assertSame( 1, preg_match( '#<p class="description" id="' . $id . '_help">(.*?)</p>#s', $html, $m ) );
		return trim( $m[1] );
	}

	private static function kept( string $username, string $role, string $error ): array {
		return array(
			'username' => $username,
			'email'    => 'agent@example.test',
			'role'     => $role,
			'display'  => 'AI Agent',
			'error'    => $error,
		);
	}

	/* ------------------------------------------------------------ username */

	public function test_username_error_only_for_invalid_username(): void {
		$this->assertSame( 'A valid username is required.', \AI_Site_Connector_Admin_Wizard::username_error( 'invalid_username' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::username_error( 'invalid_email' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::username_error( '' ) );
	}

	public function test_invalid_username_is_kept_as_typed_and_marked(): void {
		$html  = $this->render( self::kept( '!!!', 'ai_site_operator', 'invalid_username' ) );
		$input = self::field( $html, 'ai_username' );
		$this->assertStringContainsString( 'value="!!!"', $input, 'the typed username was replaced' );
		$this->assertStringContainsString( ' aria-invalid="true"', $input );
		$help = self::help( $html, 'ai_username' );
		$this->assertStringStartsWith( 'A valid username is required. ', $help );
		$this->assertStringNotContainsString( 'not taken', $help );
	}

	/**
	 * R36UX-01: core refuses a login over 60 characters with
	 * user_login_too_long; the field is marked and its help says why.
	 */
	public function test_username_error_maps_user_login_too_long(): void {
		$this->assertSame( 'The username is too long. Use 60 characters or fewer.', \AI_Site_Connector_Admin_Wizard::username_error( 'user_login_too_long' ) );
	}

	public function test_too_long_username_is_kept_and_marked(): void {
		$long  = str_repeat( 'a', 61 );
		$html  = $this->render( self::kept( $long, 'ai_site_operator', 'user_login_too_long' ) );
		$input = self::field( $html, 'ai_username' );
		$this->assertStringContainsString( 'value="' . $long . '"', $input );
		$this->assertStringContainsString( ' aria-invalid="true"', $input );
		$help = self::help( $html, 'ai_username' );
		$this->assertStringStartsWith( 'The username is too long. Use 60 characters or fewer. ', $help );
		$this->assertStringContainsString( 'Use up to 60 letters', $help );
	}

	public function test_username_field_has_core_maxlength(): void {
		$html = $this->render( null );
		$this->assertStringContainsString( ' maxlength="60"', self::field( $html, 'ai_username' ) );
		$this->assertStringContainsString( 'Use up to 60 letters', self::help( $html, 'ai_username' ) );
	}

	public function test_emptied_username_is_not_refilled_with_the_suggestion(): void {
		$html = $this->render( self::kept( '', 'ai_site_operator', 'invalid_username' ) );
		$this->assertStringContainsString( 'value=""', self::field( $html, 'ai_username' ) );
		$this->assertStringContainsString( ' aria-invalid="true"', self::field( $html, 'ai_username' ) );
	}

	public function test_email_refusal_leaves_the_username_field_valid(): void {
		$html = $this->render( self::kept( 'my-bot', 'ai_site_operator', 'invalid_email' ) );
		$this->assertStringNotContainsString( 'aria-invalid', self::field( $html, 'ai_username' ) );
		$this->assertStringStartsWith( 'Must be unique on this site.', self::help( $html, 'ai_username' ) );
	}

	/* ------------------------------------------------- Administrator confirm */

	public function test_handler_side_admin_refusal_marks_the_confirmation_field(): void {
		$html  = $this->render( self::kept( 'ai-agent-2', 'administrator', '' ) );
		$input = self::field( $html, 'ai_admin_confirm' );
		$this->assertStringContainsString( ' aria-invalid="true"', $input );
		$this->assertStringContainsString( 'value=""', $input, 'the phrase must never be refilled' );
		$help = self::help( $html, 'ai_admin_confirm' );
		$this->assertStringStartsWith( 'Administrator role refused: the confirmation phrase was missing or wrong.', $help );
		$this->assertStringContainsString( \AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE, $help );
	}

	public function test_confirmation_field_is_valid_otherwise(): void {
		foreach (
			array(
				'fresh form'                    => null,
				'operator refused by handler'   => self::kept( 'ai-agent-2', 'ai_site_operator', '' ),
				'administrator, email refusal'  => self::kept( 'ai-agent-2', 'administrator', 'invalid_email' ),
			) as $case => $kept
		) {
			$html = $this->render( $kept );
			$this->assertStringNotContainsString( 'aria-invalid', self::field( $html, 'ai_admin_confirm' ), $case );
			$this->assertStringStartsWith( 'Only needed when the role is Administrator', self::help( $html, 'ai_admin_confirm' ), $case );
		}
	}

	/* ------------------------------------------- R30UX-01 describedby wiring */

	/** Every id in the element's aria-describedby must exist in $html. */
	private static function described_by( string $html, string $tag ): array {
		self::assertSame( 1, preg_match( '#aria-describedby="([^"]+)"#', $tag, $m ), 'no aria-describedby on ' . $tag );
		$ids = preg_split( '/\\s+/', trim( $m[1] ) );
		foreach ( $ids as $id ) {
			self::assertSame( 1, substr_count( $html, ' id="' . $id . '"' ), 'aria-describedby points at missing or duplicate id ' . $id );
		}
		return $ids;
	}

	public function test_role_select_is_described_by_its_help(): void {
		$html = $this->render( null );
		$this->assertSame( 1, preg_match( '#<select id="ai_role"[^>]*>#', $html, $m ) );
		$this->assertSame( array( 'ai_role_help' ), self::described_by( $html, $m[0] ) );
		$this->assertSame( 1, preg_match( '#<p class="description" id="ai_role_help">AI Site Operator is the recommended#', $html ) );
	}

	public function test_admin_confirm_is_described_by_danger_and_phrase(): void {
		$html = $this->render( null );
		$ids  = self::described_by( $html, self::field( $html, 'ai_admin_confirm' ) );
		$this->assertSame( array( 'ai_admin_confirm_danger', 'ai_admin_confirm_phrase', 'ai_admin_confirm_help' ), $ids );
		$this->assertSame( 1, preg_match( '#<p id="ai_admin_confirm_danger"><strong>DANGER:</strong>#', $html ) );
		$this->assertSame( 1, preg_match( '#<p id="ai_admin_confirm_phrase">.*?' . preg_quote( \AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE, '#' ) . '</p>#s', $html ) );
	}

	/* ------------------------------------------------- R60UX-03 submit once */

	public function test_create_user_form_is_sent_once(): void {
		$html = $this->render( null );
		$this->assertSame( 1, preg_match( '#<form [^>]*data-asc-submit-once="Creating…"[^>]*>(.*?)</form>#s', $html, $m ) );
		$this->assertStringContainsString( 'value="ai_site_connector_create_user"', $m[1] );
		// assets/admin.js disables this button and writes the progress text here.
		$this->assertSame( 1, preg_match( '#<button type="submit"[^>]*>Create AI user</button><span [^>]*role="status"#', $m[1] ) );
	}

	/* --------------------------------------------------------------- handler */

	/** Run the Create AI user handler on $post; it must redirect. */
	private function submit( array $post ): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'sanitize_email' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector' );
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new Wizard_R19_Redirect( 'redirect' );
			}
		);
		$_POST = $post;
		try {
			\AI_Site_Connector_Admin_Wizard::handle_create_user();
			$this->fail( 'handler did not redirect' );
		} catch ( Wizard_R19_Redirect $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
	}

	public function test_handler_keeps_the_raw_username_when_it_is_refused(): void {
		$this->submit(
			array(
				'ai_username' => '!!!',
				'ai_email'    => 'agent@example.test',
				'ai_role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
			)
		);
		$kept = \AI_Site_Connector_Admin_Wizard::take_wizard_input();
		$this->assertSame( '!!!', $kept['username'] );
		$this->assertSame( 'invalid_username', $kept['error'] );
	}

	/**
	 * A username that sanitizes to a taken one is kept as the name
	 * create_user() checked, so the Username field still says it is taken.
	 */
	public function test_handler_keeps_the_checked_username_when_it_is_taken(): void {
		WP_Mock::userFunction( 'username_exists' )->andReturnUsing(
			static function ( $name ) {
				return 'taken' === $name ? 12 : false;
			}
		);
		WP_Mock::userFunction( 'is_email' )->andReturn( true );
		$this->submit(
			array(
				'ai_username' => 'taken!',
				'ai_email'    => 'agent@example.test',
				'ai_role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
			)
		);
		$kept = \AI_Site_Connector_Admin_Wizard::take_wizard_input();
		$this->assertSame( 'taken', $kept['username'] );
		$this->assertSame( 'username_exists', $kept['error'] );
		$help = \AI_Site_Connector_Admin_Wizard::username_help( $kept['username'], 'ai-agent' );
		$this->assertTrue( $help['invalid'] );
	}

	/**
	 * R37UX-01: an email over the 100-character users column is refused
	 * before wp_insert_user() (which does not check it) and kept with an
	 * error code the Email field shows inline. R38QA-01: the refusal now
	 * comes from create_user(), shared with WP-CLI.
	 */
	public function test_handler_refuses_a_too_long_email_on_its_field(): void {
		WP_Mock::userFunction( 'is_email' )->andReturn( true );
		$email = str_repeat( 'a', 89 ) . '@example.test';
		$this->submit(
			array(
				'ai_username' => 'ai-agent',
				'ai_email'    => $email,
				'ai_role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
				'ai_display'  => 'AI Agent',
			)
		);
		$kept = \AI_Site_Connector_Admin_Wizard::take_wizard_input();
		$this->assertSame( 'user_email_too_long', $kept['error'] );
		$this->assertSame( $email, $kept['email'] );
		$this->assertSame( 'The email address is too long. Use 100 characters or fewer.', \AI_Site_Connector_Admin_Wizard::email_error( $kept['error'] ) );
	}

	public function test_handler_refuses_a_too_long_display_name_on_its_field(): void {
		WP_Mock::userFunction( 'is_email' )->andReturn( true );
		$this->submit(
			array(
				'ai_username' => 'ai-agent',
				'ai_email'    => 'agent@example.test',
				'ai_role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
				'ai_display'  => str_repeat( 'd', 251 ),
			)
		);
		$kept = \AI_Site_Connector_Admin_Wizard::take_wizard_input();
		$this->assertSame( 'display_name_too_long', $kept['error'] );
	}
}
