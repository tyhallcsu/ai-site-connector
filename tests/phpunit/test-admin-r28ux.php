<?php
/**
 * R28UX-01: rotating a password for the operator user through the
 * multisite carve-out locks the new password to this site (R23SEC-01).
 * When that narrows the old password, the Rotate confirm (data-asc-confirm
 * and the no-JS interstitial) and the success flash say so.
 *
 * R28UX-02: the multisite Sites field no longer promises "every site" to a
 * site admin whose passwords for other users are locked to this site, and
 * is prefilled with this blog ID for a preselected locked user.
 *
 * tests/multisite/app-passwords.php covers rotation_site_lock() on a real
 * two-site network in CI.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminR28uxTest extends TestCase {

	const OPERATOR = 42;
	const BLOG     = 3;
	const UUID     = 'uuid-r28ux-old';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		$GLOBALS['asc_ut_user_meta'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'] );
		WP_Mock::tearDown();
	}

	/**
	 * A multisite site admin on blog 3. With $edit_user the caller can edit
	 * the operator user (a super admin), so no site lock applies.
	 */
	private function as_site_admin( bool $edit_user = false ): void {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( self::BLOG );
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) use ( $edit_user ) {
				if ( 'manage_options' === $cap ) {
					return true;
				}
				return in_array( $cap, array( 'edit_user', 'manage_network_users' ), true ) && $edit_user;
			}
		);
		WP_Mock::userFunction( 'is_super_admin' )->andReturn( false );
		WP_Mock::userFunction( 'get_blogs_of_user' )->andReturn( array( self::BLOG => (object) array( 'userblog_id' => self::BLOG ) ) );
		$user             = new \stdClass();
		$user->ID         = self::OPERATOR;
		$user->user_login = 'ai-operator';
		$user->caps       = array( AI_SITE_CONNECTOR_OPERATOR_ROLE => true );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( $user );
	}

	private function old_extras( array $extras ): void {
		$GLOBALS['asc_ut_user_meta'][ self::OPERATOR ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array( self::UUID => $extras );
	}

	/* ------------------------------------------------------------ R28UX-01 */

	public function test_rotation_lock_is_reported_for_a_password_that_allowed_every_site(): void {
		$this->as_site_admin();
		$this->old_extras( array( 'ip_allowlist' => array( '192.0.2.0/24' ) ) );
		$this->assertSame( self::BLOG, \AI_Site_Connector_Admin_App_Passwords::rotation_site_lock( self::OPERATOR, self::UUID ) );
	}

	public function test_rotation_lock_is_reported_for_a_password_that_named_other_sites(): void {
		$this->as_site_admin();
		$this->old_extras( array( 'blog_ids' => array( 1, self::BLOG, 5 ) ) );
		$this->assertSame( self::BLOG, \AI_Site_Connector_Admin_App_Passwords::rotation_site_lock( self::OPERATOR, self::UUID ) );
	}

	public function test_no_rotation_lock_when_the_password_is_already_locked_to_this_site(): void {
		$this->as_site_admin();
		$this->old_extras( array( 'blog_ids' => array( self::BLOG ) ) );
		$this->assertSame( 0, \AI_Site_Connector_Admin_App_Passwords::rotation_site_lock( self::OPERATOR, self::UUID ) );
	}

	public function test_no_rotation_lock_for_a_caller_with_edit_user(): void {
		$this->as_site_admin( true );
		$this->old_extras( array() );
		$this->assertSame( 0, \AI_Site_Connector_Admin_App_Passwords::rotation_site_lock( self::OPERATOR, self::UUID ) );
	}

	public function test_site_lock_narrows_compares_sorted_unique_ids(): void {
		$this->assertSame( 0, \AI_Site_Connector_Admin_App_Passwords::site_lock_narrows( null, array() ) );
		$this->assertSame( 0, \AI_Site_Connector_Admin_App_Passwords::site_lock_narrows( array( 3 ), array( 'blog_ids' => array( '3', 3 ) ) ) );
		$this->assertSame( 3, \AI_Site_Connector_Admin_App_Passwords::site_lock_narrows( array( 3 ), array() ) );
		$this->assertSame( 3, \AI_Site_Connector_Admin_App_Passwords::site_lock_narrows( array( 3 ), array( 'blog_ids' => array( 3, 1 ) ) ) );
	}

	public function test_rotate_confirm_names_the_site_lock(): void {
		$out = \AI_Site_Connector_Admin_App_Passwords::credential_action_text( 'Claude', 'ai-operator', self::UUID, self::BLOG );
		$this->assertStringContainsString( 'work on this site only (blog ID 3)', $out['rotate_confirm'] );
		$this->assertStringContainsString( 'lose access there', $out['rotate_confirm'] );
		$this->assertStringNotContainsString( 'this site only', $out['revoke_confirm'] );
	}

	public function test_rotate_confirm_without_a_lock_is_unchanged(): void {
		$out = \AI_Site_Connector_Admin_App_Passwords::credential_action_text( 'Claude', 'ai-operator', self::UUID );
		$this->assertSame(
			'Rotate the Application Password "Claude" for ai-operator? A new one will be minted with the same scopes/IP/expiry; AI tools must use the new password going forward.',
			$out['rotate_confirm']
		);
	}

	public function test_rotate_flash_names_the_site_lock(): void {
		$msg = \AI_Site_Connector_Admin_App_Passwords::rotated_message( 'uuid-new', self::BLOG );
		$this->assertStringContainsString( 'New UUID: uuid-new.', $msg );
		$this->assertStringContainsString( 'works on this site only (blog ID 3)', $msg );
		$this->assertStringNotContainsString( 'this site only', \AI_Site_Connector_Admin_App_Passwords::rotated_message( 'uuid-new' ) );
	}

	public function test_no_js_confirm_and_flash_read_the_lock_before_rotating(): void {
		$src     = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php' );
		$handler = substr( $src, (int) strpos( $src, 'public static function handle_rotate_password()' ) );
		$handler = substr( $handler, 0, (int) strpos( $handler, 'public static function rotated_message(' ) );
		$read    = strpos( $handler, '$site_lock = self::rotation_site_lock( $user_id, $uuid );' );
		$rotate  = strpos( $handler, 'AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid );' );
		$this->assertNotFalse( $read );
		$this->assertNotFalse( $rotate );
		$this->assertLessThan( $rotate, $read );
		$this->assertStringContainsString( "self::rotated_message( (string) \$res['uuid'], \$site_lock )", $handler );
		$this->assertStringContainsString( "self::rotation_site_lock( \$user_id, \$uuid ) : 0;\n\t\t\$text  = self::credential_action_text( \$name, \$login, (string) \$uuid, \$lock );", $src );
	}

	/* ------------------------------------------------------------ R28UX-02 */

	public function test_sites_help_names_the_lock_for_a_site_admin(): void {
		$this->as_site_admin();
		$field = \AI_Site_Connector_Admin_App_Passwords::site_allowlist_field( null, 0 );
		$this->assertSame( '', $field['value'] );
		$this->assertStringContainsString( 'limited to this site (blog ID 3)', $field['help'] );
		$this->assertStringNotContainsString( 'Leave blank for every site.', $field['help'] );
	}

	public function test_sites_field_is_prefilled_for_a_preselected_locked_user(): void {
		$this->as_site_admin();
		$field = \AI_Site_Connector_Admin_App_Passwords::site_allowlist_field( null, self::OPERATOR );
		$this->assertSame( '3', $field['value'] );
	}

	public function test_sites_field_keeps_a_refused_submission(): void {
		$this->as_site_admin();
		$field = \AI_Site_Connector_Admin_App_Passwords::site_allowlist_field( array( 'site_allowlist' => '5' ), self::OPERATOR );
		$this->assertSame( '5', $field['value'] );
	}

	public function test_network_admin_keeps_the_every_site_help(): void {
		$this->as_site_admin( true );
		$field = \AI_Site_Connector_Admin_App_Passwords::site_allowlist_field( null, self::OPERATOR );
		$this->assertSame( '', $field['value'] );
		$this->assertStringContainsString( 'Leave blank for every site.', $field['help'] );
	}

	public function test_credentials_form_uses_the_sites_field_helper(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$site_field = self::site_allowlist_field( $kept, $preselect );', $src );
		$this->assertStringContainsString( 'value="<?php echo esc_attr( $site_field[\'value\'] ); ?>"', $src );
		$this->assertStringContainsString( '<?php echo esc_html( $site_field[\'help\'] ); ?>', $src );
	}
}
