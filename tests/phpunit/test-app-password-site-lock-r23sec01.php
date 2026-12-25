<?php
/**
 * R23SEC-01: on multisite, a site admin who manages the AI operator user
 * only through the site-admin carve-out (no edit_user) may mint or rotate
 * that user's network-wide Application Passwords for the current site
 * only. Generate forces the site allowlist to this blog and refuses any
 * other blog ID; rotate (admin and REST) forces it on the new password.
 *
 * Runs with is_multisite() and the user lookups stubbed through WP_Mock;
 * tests/multisite/app-passwords.php covers the same path on a real
 * two-site network in CI.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Site_Lock_Redirect extends \RuntimeException {
}

class AppPasswordSiteLockR23sec01Test extends TestCase {

	const OPERATOR = 42;
	const BLOG     = 3;
	const UUID     = 'uuid-r23sec01-old';
	const NEW_UUID = 'uuid-r23sec01-new';

	/** @var array<string, mixed> */
	private $transients = array();

	/** @var array<string, mixed> */
	private $post_backup = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		$this->post_backup                       = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->transients                        = array();
		$GLOBALS['asc_ut_user_meta']             = array();
		\AI_Site_Connector_Audit_Log::$recorded  = array();
		\WP_Application_Passwords::$deleted_with = null;
		\WP_Application_Passwords::$mint         = null;
		\WP_Application_Passwords::$items        = array(
			array(
				'uuid'   => self::UUID,
				'name'   => 'Claude',
				'app_id' => 'ai-site-connector',
			),
		);
		$this->set_meta_state( 'site_guard_active', null );
		$this->set_meta_state( 'wrap_needed', null );
	}

	protected function tearDown(): void {
		$_POST = $this->post_backup;
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'], $GLOBALS['asc_ut_user_meta_fail'] );
		\WP_Application_Passwords::$items         = array();
		\WP_Application_Passwords::$mint          = null;
		\WP_Application_Passwords::$delete_result = true;
		$this->set_meta_state( 'site_guard_active', null );
		WP_Mock::tearDown();
	}

	private function set_meta_state( string $name, $value ): void {
		$prop = new \ReflectionProperty( \AI_Site_Connector_App_Password_Meta::class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}

	/**
	 * A multisite site admin on blog 3. With $carve_out the target is the
	 * operator user, a member of blog 3 only with exactly the operator role;
	 * $edit_user says whether the caller also has edit_user (a super admin).
	 */
	private function as_site_admin( bool $edit_user = false, bool $carve_out = true ): void {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( self::BLOG );
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) use ( $edit_user ) {
				return 'manage_options' === $cap || ( 'edit_user' === $cap && $edit_user );
			}
		);
		WP_Mock::userFunction( 'is_super_admin' )->andReturn( false );
		WP_Mock::userFunction( 'get_blogs_of_user' )->andReturn(
			$carve_out ? array( self::BLOG => (object) array( 'userblog_id' => self::BLOG ) ) : array( 1 => (object) array(), self::BLOG => (object) array() )
		);
		$user             = new \stdClass();
		$user->ID         = self::OPERATOR;
		$user->user_login = 'ai-operator';
		$user->caps       = array( AI_SITE_CONNECTOR_OPERATOR_ROLE => true );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( $user );
		WP_Mock::userFunction( 'get_site' )->andReturnUsing(
			static function ( $id ) {
				return in_array( (int) $id, array( 1, self::BLOG, 5 ), true ) ? new \WP_Site() : null;
			}
		);
	}

	/* ------------------------------------------------------------ the lock */

	public function test_carve_out_caller_is_locked_to_the_current_site(): void {
		$this->as_site_admin();
		$this->assertTrue( \AI_Site_Connector_Application_Passwords::may_manage_target( self::OPERATOR ) );
		$this->assertSame( array( self::BLOG ), \AI_Site_Connector_Application_Passwords::required_site_lock( self::OPERATOR ) );
	}

	public function test_caller_with_edit_user_is_not_locked(): void {
		$this->as_site_admin( true );
		$this->assertNull( \AI_Site_Connector_Application_Passwords::required_site_lock( self::OPERATOR ) );
		$this->assertSame( array( 1, 5 ), \AI_Site_Connector_Application_Passwords::locked_site_allowlist( self::OPERATOR, array( 1, 5 ) ) );
		$this->assertSame( array(), \AI_Site_Connector_Application_Passwords::locked_site_allowlist( self::OPERATOR, array() ) );
	}

	public function test_single_site_is_not_locked(): void {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
		$this->assertNull( \AI_Site_Connector_Application_Passwords::required_site_lock( self::OPERATOR ) );
	}

	public function test_blank_allowlist_becomes_the_current_site(): void {
		$this->as_site_admin();
		$this->assertSame( array( self::BLOG ), \AI_Site_Connector_Application_Passwords::locked_site_allowlist( self::OPERATOR, array() ) );
		$this->assertSame( array( self::BLOG ), \AI_Site_Connector_Application_Passwords::locked_site_allowlist( self::OPERATOR, array( self::BLOG ) ) );
	}

	public function test_other_sites_are_refused(): void {
		$this->as_site_admin();
		foreach ( array( array( 5 ), array( 1, self::BLOG ), array( self::BLOG, 5 ) ) as $requested ) {
			$res = \AI_Site_Connector_Application_Passwords::locked_site_allowlist( self::OPERATOR, $requested );
			$this->assertInstanceOf( \WP_Error::class, $res, 'allowed ' . implode( ',', $requested ) );
			$this->assertSame( 'invalid_site_allowlist', $res->get_error_code() );
			$this->assertSame( 400, $res->get_error_data()['status'] );
		}
	}

	/* ------------------------------------------------------------ rotate */

	public function test_rotate_locks_the_new_password_to_the_current_site(): void {
		$this->as_site_admin();
		$this->stub_rotate_plumbing();
		// Minted before the lock: an IP allowlist but every site allowed.
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::UUID, array( 'ip_allowlist' => array( '192.0.2.0/24' ) ) );

		$res = \AI_Site_Connector_Application_Passwords::rotate( self::OPERATOR, self::UUID );

		$this->assertIsArray( $res );
		$this->assertSame( self::NEW_UUID, $res['uuid'] );
		$this->assertSame( array( self::BLOG ), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::OPERATOR, self::NEW_UUID ) );
		$this->assertSame( array( '192.0.2.0/24' ), \AI_Site_Connector_App_Password_Meta::get_ip_allowlist( self::OPERATOR, self::NEW_UUID ), 'other extras are kept' );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::site_allowed( self::OPERATOR, self::NEW_UUID, 5 ) );
	}

	public function test_rotate_narrows_an_allowlist_that_names_other_sites(): void {
		$this->as_site_admin();
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::UUID, array( 'blog_ids' => array( 1, self::BLOG, 5 ) ) );

		\AI_Site_Connector_Application_Passwords::rotate( self::OPERATOR, self::UUID );

		$this->assertSame( array( self::BLOG ), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::OPERATOR, self::NEW_UUID ) );
	}

	public function test_rotate_by_a_caller_with_edit_user_keeps_every_site(): void {
		$this->as_site_admin( true );
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::UUID, array( 'ip_allowlist' => array( '192.0.2.0/24' ) ) );

		\AI_Site_Connector_Application_Passwords::rotate( self::OPERATOR, self::UUID );

		$this->assertSame( array(), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::OPERATOR, self::NEW_UUID ) );
	}

	public function test_rest_rotate_route_goes_through_the_locking_rotate(): void {
		// The REST route and the admin handler both rotate through
		// Application_Passwords::rotate(), which applies the lock.
		$root = dirname( __DIR__, 2 );
		$rest = (string) file_get_contents( $root . '/includes/rest/class-rest-connection.php' );
		$this->assertStringContainsString( '$res = AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid, $name );', $rest );
		$admin = (string) file_get_contents( $root . '/includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$res = AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid );', $admin );
	}

	/* ------------------------------------------------- R24QA-02 failed write */

	public function test_rotate_revokes_the_new_password_when_the_lock_does_not_save(): void {
		$this->as_site_admin();
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::UUID, array( 'ip_allowlist' => array( '192.0.2.0/24' ) ) );
		$GLOBALS['asc_ut_user_meta_fail'] = true;

		$res = \AI_Site_Connector_Application_Passwords::rotate( self::OPERATOR, self::UUID );

		$this->assertInstanceOf( \WP_Error::class, $res, 'no plaintext is returned' );
		$this->assertSame( 'site_lock_failed', $res->get_error_code() );
		$this->assertSame( 500, $res->get_error_data()['status'] );
		$this->assertSame( array( self::OPERATOR, self::NEW_UUID ), \WP_Application_Passwords::$deleted_with, 'the new password is revoked, the old one kept' );
		$this->assertContains( 'application_password_site_lock_failed', array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ) );
	}

	public function test_rotate_without_a_lock_ignores_the_check(): void {
		$this->as_site_admin( true );
		$this->assertTrue( \AI_Site_Connector_Application_Passwords::ensure_site_lock_saved( self::OPERATOR, self::NEW_UUID, null ) );
	}

	public function test_lock_check_refuses_an_allowlist_that_differs(): void {
		$this->as_site_admin();
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::NEW_UUID, array( 'blog_ids' => array( 1 ) ) );
		$res = \AI_Site_Connector_Application_Passwords::ensure_site_lock_saved( self::OPERATOR, self::NEW_UUID, array( self::BLOG ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( array( self::OPERATOR, self::NEW_UUID ), \WP_Application_Passwords::$deleted_with );
		$this->assertTrue(
			\AI_Site_Connector_Application_Passwords::ensure_site_lock_saved( self::OPERATOR, self::UUID, array() ) instanceof \WP_Error,
			'an empty lock never counts as saved'
		);
	}

	public function test_failed_revoke_is_reported_and_keeps_the_saved_extras(): void {
		$this->as_site_admin();
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::NEW_UUID, array( 'ip_allowlist' => array( '192.0.2.0/24' ) ) );
		\WP_Application_Passwords::$delete_result = new \WP_Error( 'db_error', 'TEST_FAKE_DB_ERROR' );

		$res = \AI_Site_Connector_Application_Passwords::ensure_site_lock_saved( self::OPERATOR, self::NEW_UUID, array( self::BLOG ) );

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'site_lock_failed', $res->get_error_code() );
		$this->assertStringContainsString( 'revoking it failed', $res->get_error_message() );
		$this->assertSame( array( '192.0.2.0/24' ), \AI_Site_Connector_App_Password_Meta::get_ip_allowlist( self::OPERATOR, self::NEW_UUID ), 'extras that did save are kept' );
		$last = end( \AI_Site_Connector_Audit_Log::$recorded );
		$this->assertSame( 'application_password_site_lock_failed', $last[0] );
		$this->assertStringContainsString( 'revoking it failed too', $last[1]['message'] );
	}

	public function test_generate_revokes_the_new_password_when_the_lock_does_not_save(): void {
		$this->as_site_admin();
		$this->stub_rotate_plumbing();
		$this->expect_generate_post();
		$_POST                            = array(
			'ai_user_id'  => (string) self::OPERATOR,
			'ai_app_name' => 'Agent laptop',
		);
		$GLOBALS['asc_ut_user_meta_fail'] = true;

		$this->run_generate();

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'], 'no connection pack is flashed' );
		$this->assertStringContainsString( 'could not be limited to this site', $flash['msg'] );
		$this->assertArrayNotHasKey( 'password', (array) ( isset( $flash['extras'] ) ? $flash['extras'] : array() ) );
		$this->assertSame( array( self::OPERATOR, self::NEW_UUID ), \WP_Application_Passwords::$deleted_with );
		$this->assertNotContains( 'connection_pack_generated', array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ) );
	}

	/* ------------------------------------- R25QA-01 every limit must save */

	/**
	 * A caller with edit_user (no site lock) whose extras write fails gets
	 * no password for any one limit: scopes, IPs, sites or expiry.
	 *
	 * @dataProvider provide_limits
	 */
	public function test_limit_that_did_not_save_revokes_the_new_password( string $key, $value ): void {
		$this->as_site_admin( true );
		$this->stub_rotate_plumbing();
		$GLOBALS['asc_ut_user_meta_fail'] = true;
		$requested                        = array(
			'created_by' => 7,
			$key         => $value,
		);
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::NEW_UUID, $requested );

		$res = \AI_Site_Connector_Application_Passwords::ensure_extras_saved( self::OPERATOR, self::NEW_UUID, $requested, null );

		$this->assertInstanceOf( \WP_Error::class, $res, $key );
		$this->assertSame( 'limits_save_failed', $res->get_error_code() );
		$this->assertSame( 500, $res->get_error_data()['status'] );
		$this->assertSame( array( self::OPERATOR, self::NEW_UUID ), \WP_Application_Passwords::$deleted_with );
		$last = end( \AI_Site_Connector_Audit_Log::$recorded );
		$this->assertSame( 'application_password_limits_failed', $last[0] );
		$this->assertStringContainsString( $key, $last[1]['message'] );
	}

	/**
	 * @dataProvider provide_limits
	 */
	public function test_limit_that_saved_passes( string $key, $value ): void {
		$this->as_site_admin( true );
		$this->stub_rotate_plumbing();
		$requested = array( $key => $value );
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::NEW_UUID, $requested );

		$this->assertTrue( \AI_Site_Connector_Application_Passwords::ensure_extras_saved( self::OPERATOR, self::NEW_UUID, $requested, null ), $key );
		$this->assertNull( \WP_Application_Passwords::$deleted_with );
	}

	public function provide_limits(): array {
		return array(
			'scopes'       => array( 'scopes', array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) ),
			'ip_allowlist' => array( 'ip_allowlist', array( '192.0.2.0/24' ) ),
			'blog_ids'     => array( 'blog_ids', array( 1, 5 ) ),
			'expires_at'   => array( 'expires_at', 1893456000 ),
		);
	}

	public function test_expiry_that_differs_is_refused(): void {
		$this->as_site_admin( true );
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras( self::OPERATOR, self::NEW_UUID, array( 'expires_at' => 1893456000 ) );

		$res = \AI_Site_Connector_Application_Passwords::ensure_extras_saved( self::OPERATOR, self::NEW_UUID, array( 'expires_at' => 1893459600 ) );

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'limits_save_failed', $res->get_error_code() );
	}

	public function test_nothing_requested_needs_no_check(): void {
		$this->as_site_admin( true );
		$GLOBALS['asc_ut_user_meta_fail'] = true;
		$this->assertTrue( \AI_Site_Connector_Application_Passwords::ensure_extras_saved( self::OPERATOR, self::NEW_UUID, array( 'created_by' => 7, 'scopes' => array(), 'expires_at' => null ) ) );
		$this->assertNull( \WP_Application_Passwords::$deleted_with );
	}

	public function test_rotate_without_a_lock_revokes_a_new_password_that_lost_its_limits(): void {
		$this->as_site_admin( true );
		$this->stub_rotate_plumbing();
		\AI_Site_Connector_App_Password_Meta::set_extras(
			self::OPERATOR,
			self::UUID,
			array(
				'scopes'     => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ),
				'expires_at' => 1893456000,
			)
		);
		$GLOBALS['asc_ut_user_meta_fail'] = true;

		$res = \AI_Site_Connector_Application_Passwords::rotate( self::OPERATOR, self::UUID );

		$this->assertInstanceOf( \WP_Error::class, $res, 'no plaintext is returned' );
		$this->assertSame( 'limits_save_failed', $res->get_error_code() );
		$this->assertSame( array( self::OPERATOR, self::NEW_UUID ), \WP_Application_Passwords::$deleted_with, 'the new password is revoked, the old one kept' );
		$this->assertNotEmpty( \AI_Site_Connector_App_Password_Meta::get_scopes( self::OPERATOR, self::UUID ), 'the old password keeps its scopes' );
	}

	public function test_generate_without_a_lock_revokes_a_new_password_that_lost_its_ip_allowlist(): void {
		$this->as_site_admin( true );
		$this->stub_rotate_plumbing();
		$this->expect_generate_post();
		$_POST                            = array(
			'ai_user_id'      => (string) self::OPERATOR,
			'ai_app_name'     => 'Agent laptop',
			'ai_ip_allowlist' => '192.0.2.0/24',
		);
		$GLOBALS['asc_ut_user_meta_fail'] = true;

		$this->run_generate();

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'], 'no connection pack is flashed' );
		$this->assertStringContainsString( 'could not be saved, so it was revoked', $flash['msg'] );
		$this->assertArrayNotHasKey( 'password', (array) ( isset( $flash['extras'] ) ? $flash['extras'] : array() ) );
		$this->assertSame( array( self::OPERATOR, self::NEW_UUID ), \WP_Application_Passwords::$deleted_with );
		$this->assertNotContains( 'connection_pack_generated', array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ) );
	}

	private function stub_rotate_plumbing(): void {
		\WP_Application_Passwords::$mint = array(
			'TEST_FAKE_PASSWORD',
			array(
				'uuid'    => self::NEW_UUID,
				'app_id'  => 'ai-site-connector',
				'name'    => 'Claude (rotated 2026-12-24)',
				'created' => 1,
			),
		);
		WP_Mock::userFunction( 'wp_date' )->andReturn( '2026-12-24' );
		// set_extras() re-checks the mu-plugin guard for a newly restricted password.
		WP_Mock::userFunction( 'get_site_option' )->andReturn( '' );
		WP_Mock::userFunction( 'update_site_option' )->andReturn( true );
		WP_Mock::userFunction( 'has_action' )->andReturn( 10 );
		WP_Mock::userFunction( 'is_ssl' )->andReturn( true );
	}

	/* ------------------------------------------------------------ generate */

	public function test_generate_refuses_another_site_before_minting(): void {
		$this->as_site_admin();
		$this->expect_generate_post();
		$_POST = array(
			'ai_user_id'        => (string) self::OPERATOR,
			'ai_app_name'       => 'Agent laptop',
			'ai_site_allowlist' => '3, 5',
		);

		// $mint stays null: reaching the mint step would throw a LogicException.
		$this->run_generate();

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertStringContainsString( 'blog ID 3', $flash['msg'] );
		$kept = \AI_Site_Connector_Admin_App_Passwords::take_generate_input();
		$this->assertSame( 'invalid_site_allowlist', $kept['error'] );
		$this->assertSame( 'site_allowlist', \AI_Site_Connector_Admin_App_Passwords::generate_error_field( $kept['error'] ) );
	}

	public function test_generate_applies_the_lock_after_authorizing_and_before_minting(): void {
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php' );
		$auth  = strpos( $src, '$authorized = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );' );
		$lock  = strpos( $src, '$sites_parsed = AI_Site_Connector_Application_Passwords::locked_site_allowlist( $user_id, (array) $sites_parsed );' );
		$mint  = strpos( $src, '$res = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, $app_name );' );
		$store = strpos( $src, "\$extras['blog_ids'] = \$sites_parsed;" );
		$this->assertNotFalse( $auth );
		$this->assertNotFalse( $lock );
		$this->assertGreaterThan( $auth, $lock );
		$this->assertLessThan( $mint, $lock );
		$this->assertGreaterThan( $mint, $store );
	}

	private function expect_generate_post(): void {
		WP_Mock::userFunction( 'check_admin_referer' )->andReturn( 1 );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'sanitize_textarea_field' )->andReturnUsing(
			static function ( $s ) {
				return trim( (string) $s );
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			static function ( $n ) {
				return abs( (int) $n );
			}
		);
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
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector&tab=credentials' );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new Site_Lock_Redirect( 'redirect' );
			}
		);
	}

	private function run_generate(): void {
		try {
			\AI_Site_Connector_Admin_App_Passwords::handle_generate_password();
			$this->fail( 'handler did not redirect' );
		} catch ( Site_Lock_Redirect $e ) {
			unset( $e );
		}
	}
}
