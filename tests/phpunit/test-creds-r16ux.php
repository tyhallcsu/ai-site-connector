<?php
/**
 * R16UX-03: Rotate is disabled, with an explanation, when plain HTTP blocks
 * minting (rotate() mints through create_for_user(), which refuses it).
 *
 * R16UX-04: a rotated password keeps one translatable "(rotated DATE)"
 * suffix dated in the site timezone instead of growing one per rotation.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class CredsR16uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/* ---------------------------------------------------------------- R16UX-03 */

	public function test_rotate_blocked_note_explains_why_and_carries_the_id(): void {
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'esc_html_e',
			array(
				'return' => static function ( $text ) {
					echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
				},
			)
		);
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_rotate_blocked_note();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="' . \AI_Site_Connector_Admin_App_Passwords::ROTATE_BLOCKED_NOTE_ID . '"', $html );
		$this->assertStringContainsString( 'cannot be generated over plain HTTP', $html );
		$this->assertStringContainsString( 'Revoke still works', $html );
	}

	public function test_rotate_button_is_disabled_when_minting_is_blocked(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		// The Rotate button gets disabled + aria-describedby only when blocked, so the unblocked markup is unchanged.
		// R19UX-01 moved the decision into rotate_button_state(), which also disables expired rows.
		$this->assertStringContainsString(
			'aria-label="<?php echo esc_attr( $actions[\'rotate_label\'] ); ?>"<?php echo $rotate_state[\'disabled\'] ? \' disabled="disabled" aria-describedby="\' . esc_attr( $rotate_state[\'describedby\'] ) . \'"\' : \'\'; ?>><?php esc_html_e( \'Rotate\'',
			$src
		);
		$this->assertSame(
			array(
				'disabled'    => true,
				'describedby' => \AI_Site_Connector_Admin_App_Passwords::ROTATE_BLOCKED_NOTE_ID,
			),
			\AI_Site_Connector_Admin_App_Passwords::rotate_button_state( true, false, 'unused' )
		);
		// The note renders once, above the first credentials table, only when blocked.
		$this->assertStringContainsString( "if ( ! \$any && \$https_blocked ) {\n\t\t\t\t\tself::render_rotate_blocked_note();", $src );
		// The table is rendered after the HTTPS check, in the same method.
		$check = strpos( $src, '$https_blocked = self::render_https_notice(' );
		$table = strpos( $src, 'Existing Application Passwords (managed users)' );
		$this->assertNotFalse( $check );
		$this->assertGreaterThan( $check, $table );
	}

	/* ---------------------------------------------------------------- R16UX-04 */

	public function test_rotated_name_appends_one_suffix(): void {
		$this->assertSame( 'Claude (rotated 2026-12-17)', \AI_Site_Connector_Application_Passwords::rotated_name( 'Claude', '2026-12-17' ) );
	}

	public function test_rotated_name_replaces_earlier_suffixes(): void {
		$name = 'Claude (rotated 2026-10-01) (rotated 2026-11-01)';
		$this->assertSame( 'Claude (rotated 2026-12-17)', \AI_Site_Connector_Application_Passwords::rotated_name( $name, '2026-12-17' ) );

		$again = \AI_Site_Connector_Application_Passwords::rotated_name(
			\AI_Site_Connector_Application_Passwords::rotated_name( 'Claude', '2026-11-01' ),
			'2026-12-01'
		);
		$this->assertSame( 'Claude (rotated 2026-12-01)', $again );
	}

	public function test_rotated_name_keeps_other_parentheses(): void {
		$this->assertSame(
			'Claude (staging) (rotated 2026-12-17)',
			\AI_Site_Connector_Application_Passwords::rotated_name( 'Claude (staging) (rotated 2026-01-02)', '2026-12-17' )
		);
	}

	public function test_rotated_name_falls_back_when_only_a_suffix_is_left(): void {
		$this->assertSame( 'AI (rotated 2026-12-17)', \AI_Site_Connector_Application_Passwords::rotated_name( '(rotated 2026-01-02)', '2026-12-17' ) );
	}

	public function test_rotated_name_suffix_is_translated_and_strips_both_languages(): void {
		WP_Mock::userFunction(
			'__',
			array(
				'return' => static function ( $text ) {
					return '(rotated %s)' === $text ? '(rotiert am %s)' : $text;
				},
			)
		);
		$name = 'Claude (rotated 2026-10-01) (rotiert am 2026-11-01)';
		$this->assertSame( 'Claude (rotiert am 2026-12-17)', \AI_Site_Connector_Application_Passwords::rotated_name( $name, '2026-12-17' ) );
	}

	public function test_rotated_name_strips_a_positional_translation(): void {
		WP_Mock::userFunction(
			'__',
			array(
				'return' => static function ( $text ) {
					return '(rotated %s)' === $text ? '(rotiert am %1$s)' : $text;
				},
			)
		);
		$first = \AI_Site_Connector_Application_Passwords::rotated_name( 'Claude', '2026-12-17' );
		$this->assertSame( 'Claude (rotiert am 2026-12-17)', $first );
		$this->assertSame( 'Claude (rotiert am 2026-12-18)', \AI_Site_Connector_Application_Passwords::rotated_name( $first, '2026-12-18' ) );
	}

	public function test_rotated_name_keeps_a_non_date_rotated_label(): void {
		$this->assertSame(
			'Claude (rotated manually) (rotated 2026-12-17)',
			\AI_Site_Connector_Application_Passwords::rotated_name( 'Claude (rotated manually)', '2026-12-17' )
		);
	}

	public function test_rotate_uses_rotated_name_with_a_site_timezone_date(): void {
		$src = self::source( 'includes/class-application-passwords.php' );
		$this->assertStringContainsString( "self::unique_rotated_name( \$items, \$uuid, isset( \$existing['name'] ) ? (string) \$existing['name'] : 'AI', (string) wp_date( 'Y-m-d' ) )", $src );
		$this->assertStringNotContainsString( "'%s (rotated %s)'", $src );
		$this->assertMatchesRegularExpression( "#/\\* translators: %s: date the Application Password was rotated[^*]*\\*/\\s*\\\$suffix\\s*= __\\( '\\(rotated %s\\)', 'ai-site-connector' \\);#", $src );
	}

	/**
	 * WordPress 5.7 to 6.7 refuse a duplicate name, so a second same-day
	 * rotation must not mint under the old password's own name (R16UX-04).
	 */
	public function test_rotation_mints_under_a_placeholder_when_the_name_is_unchanged(): void {
		$items = array(
			array(
				'uuid' => 'aaaa-1111',
				'name' => 'Claude (rotated 2026-12-17)',
			),
			array(
				'uuid' => 'bbbb-2222',
				'name' => 'Other',
			),
		);
		$mint  = \AI_Site_Connector_Application_Passwords::rotation_mint_name( $items, 'aaaa-1111', 'claude (ROTATED 2026-12-17)' );
		$this->assertNotSame( 'claude (ROTATED 2026-12-17)', $mint );
		$this->assertStringStartsWith( 'claude (ROTATED 2026-12-17) #', $mint );
		foreach ( $items as $item ) {
			$this->assertNotSame( strtolower( $item['name'] ), strtolower( $mint ) );
		}
		// A new date, or a name that only another password has, is minted as is.
		$this->assertSame( 'Claude (rotated 2026-12-18)', \AI_Site_Connector_Application_Passwords::rotation_mint_name( $items, 'aaaa-1111', 'Claude (rotated 2026-12-18)' ) );
		$this->assertSame( 'Other', \AI_Site_Connector_Application_Passwords::rotation_mint_name( $items, 'aaaa-1111', 'Other' ) );
		$this->assertSame( 'X', \AI_Site_Connector_Application_Passwords::rotation_mint_name( null, 'aaaa-1111', 'X' ) );
	}

	/**
	 * Two passwords that differ only by an older "(rotated DATE)" suffix
	 * must not both rotate to the same name (WP 5.7 to 6.7 refuse it).
	 */
	public function test_rotated_name_is_unique_among_other_passwords(): void {
		$items = array(
			array(
				'uuid' => 'new-1',
				'name' => 'Claude (rotated 2026-12-17)',
			),
			array(
				'uuid' => 'bbbb-2222',
				'name' => 'Claude (rotated 2026-12-02)',
			),
		);
		$name  = \AI_Site_Connector_Application_Passwords::unique_rotated_name( $items, 'bbbb-2222', 'Claude (rotated 2026-12-02)', '2026-12-17' );
		$this->assertSame( 'Claude (2) (rotated 2026-12-17)', $name );
		// The password's own current name never counts as taken.
		$this->assertSame( 'Claude (rotated 2026-12-17)', \AI_Site_Connector_Application_Passwords::unique_rotated_name( $items, 'new-1', 'Claude (rotated 2026-12-17)', '2026-12-17' ) );
		$items[] = array(
			'uuid' => 'cccc-3333',
			'name' => 'claude (2) (ROTATED 2026-12-17)',
		);
		$this->assertSame( 'Claude (3) (rotated 2026-12-17)', \AI_Site_Connector_Application_Passwords::unique_rotated_name( $items, 'bbbb-2222', 'Claude (rotated 2026-12-02)', '2026-12-17' ) );
	}

	public function test_rotate_renames_the_placeholder_after_the_old_password_is_deleted(): void {
		$src    = self::source( 'includes/class-application-passwords.php' );
		$mint   = strpos( $src, '$minted    = self::create_for_user( $user_id, $mint_name );' );
		$delete = strpos( $src, '$deleted = WP_Application_Passwords::delete_application_password( $user_id, $uuid );' );
		$rename = strpos( $src, "WP_Application_Passwords::update_application_password( \$user_id, \$new_uuid, array( 'name' => \$resolved_name ) )" );
		$this->assertNotFalse( $mint );
		$this->assertNotFalse( $delete );
		$this->assertNotFalse( $rename );
		$this->assertGreaterThan( $mint, $delete );
		$this->assertGreaterThan( $delete, $rename );
	}
}
