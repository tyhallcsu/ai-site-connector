<?php
/**
 * R19UX-01: an expired Application Password cannot be rotated, because
 * rotation keeps its past expiry; the Rotate button is disabled on
 * Expired rows with a note pointing to Generate.
 *
 * R19UX-02: a refused Generate submission marks the rejected field
 * (aria-invalid, error first in its description), not only a page flash.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class CredsR19uxTest extends TestCase {

	const UUID = 'aaaa-1111-test';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		\WP_Application_Passwords::$deleted_with = null;
		\WP_Application_Passwords::$items        = array(
			array(
				'uuid' => self::UUID,
				'name' => 'Claude',
			),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'] );
		\WP_Application_Passwords::$items = array();
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/** Give user 42's password an expiry. */
	private function set_expiry( int $expires_at ): void {
		$GLOBALS['asc_ut_user_meta'] = array(
			42 => array(
				\AI_Site_Connector_App_Password_Meta::META_KEY => array(
					self::UUID => array(
						'expires_at'   => $expires_at,
						'ip_allowlist' => array( '192.0.2.0/24' ),
					),
				),
			),
		);
	}

	/* ---------------------------------------------------------------- R19UX-01 */

	public function test_rotate_refuses_an_expired_password_without_minting(): void {
		$this->set_expiry( time() - HOUR_IN_SECONDS );

		// The test double has no create_new_application_password(), so a
		// rotation that reached the mint step would fatal here.
		$res = \AI_Site_Connector_Application_Passwords::rotate( 42, self::UUID );

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'password_expired', $res->get_error_code() );
		$this->assertStringContainsString( 'Generate a new Application Password', $res->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $res->get_error_data() );
		$this->assertNull( \WP_Application_Passwords::$deleted_with, 'the expired password is left alone' );
	}

	public function test_rotate_refuses_a_password_that_expires_this_second(): void {
		// is_expired() treats expires_at <= now as expired, as the auth check does.
		$this->set_expiry( time() );
		$res = \AI_Site_Connector_Application_Passwords::rotate( 42, self::UUID );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'password_expired', $res->get_error_code() );
	}

	public function test_rotate_checks_expiry_before_minting(): void {
		$src    = self::source( 'includes/class-application-passwords.php' );
		$check  = strpos( $src, "AI_Site_Connector_App_Password_Meta::is_expired( \$user_id, \$uuid )" );
		$mint   = strpos( $src, '$minted    = self::create_for_user( $user_id, $mint_name );' );
		$lookup = strpos( $src, "'password_not_found'" );
		$this->assertNotFalse( $check );
		$this->assertNotFalse( $mint );
		$this->assertGreaterThan( $lookup, $check, 'an unknown UUID still reports password_not_found' );
		$this->assertLessThan( $mint, $check );
	}

	public function test_rotate_button_state_for_an_expired_row(): void {
		$state = \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( false, true, 'asc-rotate-expired-3' );
		$this->assertTrue( $state['disabled'] );
		$this->assertSame( 'asc-rotate-expired-3', $state['describedby'] );
	}

	public function test_rotate_button_state_names_both_reasons(): void {
		$state = \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( true, true, 'asc-rotate-expired-1' );
		$this->assertTrue( $state['disabled'] );
		$this->assertSame( \AI_Site_Connector_Admin_App_Passwords::ROTATE_BLOCKED_NOTE_ID . ' asc-rotate-expired-1', $state['describedby'] );

		$https = \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( true, false, 'asc-rotate-expired-1' );
		$this->assertSame( \AI_Site_Connector_Admin_App_Passwords::ROTATE_BLOCKED_NOTE_ID, $https['describedby'] );
	}

	public function test_rotate_button_state_for_a_usable_row(): void {
		$state = \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( false, false, 'asc-rotate-expired-1' );
		$this->assertFalse( $state['disabled'] );
		$this->assertSame( '', $state['describedby'] );
	}

	public function test_expired_note_points_to_generate(): void {
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_kses', array( 'return_arg' => 0 ) );
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_rotate_expired_note( 'asc-rotate-expired-2' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="asc-rotate-expired-2"', $html );
		$this->assertStringContainsString( 'has expired', $html );
		$this->assertStringContainsString( '<a href="#ai_user_id">Generate a new Application Password</a> with a future expiry', $html );
	}

	public function test_credentials_table_uses_the_rotate_state_and_note(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "\$rotate_state = self::rotate_button_state( \$https_blocked, 'expired' === \$limits['expiry_state'], \$expired_note, \$user_blocked_note );", $src );
		$this->assertStringContainsString( "<?php echo \$rotate_state['disabled'] ? ' disabled=\"disabled\" aria-describedby=\"' . esc_attr( \$rotate_state['describedby'] ) . '\"' : ''; ?>><?php esc_html_e( 'Rotate'", $src );
		$this->assertStringContainsString( "if ( 'expired' === \$limits['expiry_state'] ) {\n\t\t\t\t\t\t\t\t\tself::render_rotate_expired_note( \$expired_note );", $src );
	}

	/* ---------------------------------------------------------------- R19UX-02 */

	public function test_error_codes_map_to_their_fields(): void {
		$map = array(
			'invalid_expires'          => 'expires_at',
			'invalid_ip_allowlist'     => 'ip_allowlist',
			'invalid_site_allowlist'   => 'site_allowlist',
			'asc_unknown_scope_preset' => 'scopes',
			'app_passwords_unavailable' => '',
			''                         => '',
		);
		foreach ( $map as $code => $field ) {
			$this->assertSame( $field, \AI_Site_Connector_Admin_App_Passwords::generate_error_field( $code ), (string) $code );
		}
	}

	public function test_field_error_is_only_on_the_rejected_field(): void {
		$kept = array(
			'error'         => 'invalid_site_allowlist',
			'error_message' => 'Site allowlist has entries that are not sites on this network: 99.',
		);
		$this->assertSame( $kept['error_message'], \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'site_allowlist' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'expires_at' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( null, 'site_allowlist' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( array( 'error' => '' ), 'expires_at' ) );
	}

	public function test_generate_fields_carry_aria_invalid_and_described_errors(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "\$input['error']         = sanitize_key( (string) \$error->get_error_code() );", $src );
		$this->assertStringContainsString( 'aria-describedby="ai_expires_at_help ai_expires_at_tz"<?php echo \'\' !== $expires_error ? \' aria-invalid="true"\' : \'\'; ?>', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_expires_at_help"><?php self::render_field_error( $expires_error ); ?>', $src );
		$this->assertStringContainsString( 'aria-describedby="ai_ip_allowlist_help"<?php echo \'\' !== $ip_error ? \' aria-invalid="true"\' : \'\'; ?>', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_ip_allowlist_help"><?php self::render_field_error( $ip_error ); ?>', $src );
		$this->assertStringContainsString( 'aria-describedby="ai_site_allowlist_help"<?php echo \'\' !== $sites_error ? \' aria-invalid="true"\' : \'\'; ?>', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_site_allowlist_help"><?php self::render_field_error( $sites_error ); ?>', $src );
		$this->assertStringContainsString( '<fieldset aria-describedby="ai_scopes_help">', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_scopes_help"><?php self::render_field_error( $scopes_error ); ?>', $src );
	}
}
