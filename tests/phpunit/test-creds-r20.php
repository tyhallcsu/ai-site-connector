<?php
/**
 * R20UX-02: the suggested App Password name is unique among the target
 * user's passwords, and core's duplicate-name refusal marks the name field.
 *
 * R20QA-03: a refused Generate keeps an emptied name as typed, and name or
 * user refusals mark their field (aria-invalid, described error).
 *
 * R20-01: Rotate is disabled for a user whose Application Passwords are
 * turned off by wp_is_application_passwords_available_for_user.
 *
 * R20QA-01: rotate() refusals carry an HTTP status, so REST does not
 * answer a client error with 500.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class CredsR20Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		\WP_Application_Passwords::$deleted_with = null;
		\WP_Application_Passwords::$items        = array();
	}

	protected function tearDown(): void {
		\WP_Application_Passwords::$items = array();
		WP_Mock::tearDown();
	}

	/** Sleep past UTC midnight when it is under 3s away, so the date in suggested names cannot roll mid-test (R21QA-02). */
	private function avoid_utc_midnight(): void {
		$left = DAY_IN_SECONDS - ( time() % DAY_IN_SECONDS );
		if ( $left < 3 ) {
			sleep( $left + 1 );
		}
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/* ---------------------------------------------------------------- R20UX-02 */

	public function test_suggested_name_gets_a_counter_when_the_user_has_it(): void {
		$this->avoid_utc_midnight();
		$base                             = \AI_Site_Connector_Application_Passwords::suggested_name();
		\WP_Application_Passwords::$items = array(
			array( 'uuid' => 'a', 'name' => $base ),
			array( 'uuid' => 'b', 'name' => strtoupper( $base . ' (2)' ) ),
		);
		$this->assertSame( $base . ' (3)', \AI_Site_Connector_Application_Passwords::suggested_name( 42 ) );
	}

	public function test_suggested_name_is_unchanged_without_a_user_or_a_clash(): void {
		$this->avoid_utc_midnight();
		$base                             = \AI_Site_Connector_Application_Passwords::suggested_name();
		\WP_Application_Passwords::$items = array( array( 'uuid' => 'a', 'name' => $base ) );
		$this->assertSame( $base, \AI_Site_Connector_Application_Passwords::suggested_name( 0 ) );
		\WP_Application_Passwords::$items = array( array( 'uuid' => 'a', 'name' => 'Something else' ) );
		$this->assertSame( $base, \AI_Site_Connector_Application_Passwords::suggested_name( 42 ) );
	}

	public function test_unique_name_ignores_malformed_items(): void {
		$this->assertSame( 'Agent', \AI_Site_Connector_Application_Passwords::unique_name( null, 'Agent' ) );
		$this->assertSame( 'Agent (2)', \AI_Site_Connector_Application_Passwords::unique_name( array( 'x', array( 'name' => 'agent' ) ), 'Agent' ) );
	}

	public function test_generate_uniquifies_the_untouched_default_for_the_chosen_user(): void {
		$src  = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$auth = strpos( $src, '$authorized = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );' );
		$uniq = strpos( $src, '$app_name = AI_Site_Connector_Application_Passwords::default_name_for( $user_id, $app_name );' );
		$mint = strpos( $src, '$res = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, $app_name );' );
		$this->assertNotFalse( $uniq );
		$this->assertGreaterThan( $auth, $uniq, 'the target user\'s passwords are read only after authorization' );
		$this->assertGreaterThan( $uniq, $mint );
	}

	public function test_default_name_for_replaces_only_a_taken_suggestion(): void {
		$this->avoid_utc_midnight();
		$base                             = \AI_Site_Connector_Application_Passwords::suggested_name();
		\WP_Application_Passwords::$items = array(
			array( 'uuid' => 'a', 'name' => $base ),
			array( 'uuid' => 'b', 'name' => $base . ' (2)' ),
			array( 'uuid' => 'c', 'name' => 'Agent laptop' ),
		);
		// The plain default and a counter suggested for another user both move to a free counter.
		$this->assertSame( $base . ' (3)', \AI_Site_Connector_Application_Passwords::default_name_for( 42, $base ) );
		$this->assertSame( $base . ' (3)', \AI_Site_Connector_Application_Passwords::default_name_for( 42, $base . ' (2)' ) );
		// A free counter is kept as submitted.
		$this->assertSame( $base . ' (7)', \AI_Site_Connector_Application_Passwords::default_name_for( 42, $base . ' (7)' ) );
		// A name the admin typed is never changed, even when taken (core then refuses it on the field).
		$this->assertSame( 'Agent laptop', \AI_Site_Connector_Application_Passwords::default_name_for( 42, 'Agent laptop' ) );
		$this->assertSame( $base . ' (2) copy', \AI_Site_Connector_Application_Passwords::default_name_for( 42, $base . ' (2) copy' ) );
	}

	public function test_preselected_suggestion_reads_only_a_manageable_user(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( 'suggested_name( AI_Site_Connector_Application_Passwords::may_manage_target( $preselect ) ? $preselect : 0 )', $src );
	}

	public function test_core_duplicate_name_maps_to_the_name_field(): void {
		$this->assertSame( 'app_name', \AI_Site_Connector_Admin_App_Passwords::generate_error_field( 'application_password_duplicate_name' ) );
		$kept = array(
			'error'         => 'application_password_duplicate_name',
			'error_message' => 'Each application name should be unique.',
		);
		$this->assertSame( 'Each application name should be unique.', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'app_name' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'user_id' ) );
	}

	/* ---------------------------------------------------------------- R20QA-03 */

	public function test_name_and_user_refusals_map_to_their_fields(): void {
		$map = array(
			'invalid_name'               => 'app_name',
			'rest_forbidden_target_user' => 'user_id',
			'invalid_user'               => 'user_id',
		);
		foreach ( $map as $code => $field ) {
			$this->assertSame( $field, \AI_Site_Connector_Admin_App_Passwords::generate_error_field( $code ), $code );
		}
	}

	public function test_an_emptied_name_is_not_refilled_with_the_suggestion(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "\$app_name_value = \$kept ? \$kept['app_name'] : AI_Site_Connector_Application_Passwords::suggested_name(", $src );
		$this->assertStringNotContainsString( "'' !== \$kept['app_name']", $src );
	}

	public function test_name_and_user_fields_are_described_and_marked_invalid(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "\$user_error    = self::generate_field_error( \$kept, 'user_id' );", $src );
		$this->assertStringContainsString( "\$name_error    = self::generate_field_error( \$kept, 'app_name' );", $src );
		$this->assertStringContainsString( 'name="ai_user_id" required aria-describedby="ai_user_id_help"<?php echo \'\' !== $user_error ? \' aria-invalid="true"\' : \'\'; ?>>', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_user_id_help"><?php self::render_field_error( $user_error ); ?>', $src );
		$this->assertStringContainsString( 'required aria-describedby="ai_app_name_help"<?php echo \'\' !== $name_error ? \' aria-invalid="true"\' : \'\'; ?> />', $src );
		$this->assertStringContainsString( '<p class="description" id="ai_app_name_help"><?php self::render_field_error( $name_error ); ?>', $src );
	}

	/* ---------------------------------------------------------------- R20-01 */

	public function test_rotate_is_disabled_for_a_user_without_application_passwords(): void {
		$note  = \AI_Site_Connector_Admin_App_Passwords::ROTATE_USER_BLOCKED_NOTE_PREFIX . '7';
		$state = \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( false, false, 'asc-rotate-expired-1', $note );
		$this->assertSame( array( 'disabled' => true, 'describedby' => $note ), $state );
		$both = \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( true, true, 'asc-rotate-expired-1', $note );
		$this->assertSame( \AI_Site_Connector_Admin_App_Passwords::ROTATE_BLOCKED_NOTE_ID . ' ' . $note . ' asc-rotate-expired-1', $both['describedby'] );
		$this->assertFalse( \AI_Site_Connector_Admin_App_Passwords::rotate_button_state( false, false, 'asc-rotate-expired-1', '' )['disabled'] );
	}

	public function test_user_blocked_note_id_follows_the_per_user_filter(): void {
		// The picker rows are plain objects; the helper loads a WP_User,
		// because core calls ->exists() on what it is given.
		$user     = new \WP_User();
		$user->ID = 7;
		WP_Mock::userFunction( 'get_userdata' )->with( 7 )->andReturn( $user );
		WP_Mock::userFunction( 'get_userdata' )->with( 8 )->andReturn( false );
		WP_Mock::userFunction( 'wp_is_application_passwords_available_for_user' )->with( $user )->andReturn( false, true );
		$this->assertSame( \AI_Site_Connector_Admin_App_Passwords::ROTATE_USER_BLOCKED_NOTE_PREFIX . '7', \AI_Site_Connector_Admin_App_Passwords::rotate_user_blocked_note_id( 7 ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::rotate_user_blocked_note_id( 7 ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::rotate_user_blocked_note_id( 8 ), 'unknown user' );
	}

	public function test_credentials_table_renders_the_user_note_and_passes_it_to_rotate(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$user_blocked_note = self::rotate_user_blocked_note_id( (int) $u->ID );', $src );
		$this->assertStringContainsString( "if ( '' !== \$user_blocked_note ) {\n\t\t\t\t\tself::render_rotate_user_blocked_note( \$user_blocked_note, (int) \$u->ID );", $src );
		$this->assertStringContainsString( "self::rotate_button_state( \$https_blocked, 'expired' === \$limits['expiry_state'], \$expired_note, \$user_blocked_note );", $src );
	}

	/* ---------------------------------------------------------------- R20QA-01 */

	public function test_rotate_refusals_carry_a_client_status(): void {
		$missing = \AI_Site_Connector_Application_Passwords::rotate( 42, '' );
		$this->assertSame( 'invalid_input', $missing->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $missing->get_error_data() );

		\WP_Application_Passwords::$items = array( array( 'uuid' => 'known', 'name' => 'Claude' ) );
		$unknown                          = \AI_Site_Connector_Application_Passwords::rotate( 42, 'not-a-real-uuid' );
		$this->assertSame( 'password_not_found', $unknown->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $unknown->get_error_data() );
		$this->assertNull( \WP_Application_Passwords::$deleted_with );
	}

	public function test_every_refusal_code_has_a_status(): void {
		$this->assertSame(
			array(
				'invalid_input'             => 400,
				'invalid_name'              => 400,
				'invalid_site_allowlist'    => 400,
				'https_required'            => 403,
				'app_passwords_unavailable' => 403,
				'invalid_user'              => 404,
				'password_not_found'        => 404,
				'site_lock_failed'          => 500,
				'limits_save_failed'        => 500,
			),
			\AI_Site_Connector_Application_Passwords::ERROR_STATUS
		);
		$src = self::source( 'includes/class-application-passwords.php' );
		foreach ( array_keys( \AI_Site_Connector_Application_Passwords::ERROR_STATUS ) as $code ) {
			$this->assertStringNotContainsString( "new WP_Error( '{$code}'", $src, $code . ' bypasses error()' );
		}
	}
}
