<?php
/**
 * R57UX-06: one rendered Generate form mints at most one Application
 * Password, and a repeat never replaces the notice with the first secret.
 * R58UX-01: the same for Rotate. R59UX-01: no other Generate, Rotate or
 * notice replaces an unread new password. R58UX-04: a skipped pre-flight check is
 * not audited as failed. R60UX-02: the translated pre-flight hint stays out
 * of the audit log.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R57ux_Redirect extends \RuntimeException {
}

/** Records lock queries and answers GET_LOCK with a fixed value. */
class R57ux_Wpdb {
	/** @var string */
	public $prefix = 'wp_';

	/** @var string|null */
	public $answer = '1';

	/** @var string[] */
	public $queries = array();

	public function prepare( $sql, ...$args ) {
		return vsprintf( $sql, $args );
	}

	public function get_var( $sql ) {
		$this->queries[] = $sql;
		return $this->answer;
	}
}

class CredsR57uxTest extends TestCase {

	const FLASH = 'ai_site_connector_flash_7';

	/** Key of a notice that holds a new password (R59UX-01). */
	const SECRET_FLASH = 'ai_site_connector_flash_secret_7';

	/** @var array<string, mixed> */
	private $transients = array();

	/** @var mixed */
	private $wpdb_backup;

	/** @var array<string, mixed> */
	private $post_backup = array();

	/** @var R57ux_Wpdb */
	private $db;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		$this->wpdb_backup = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->db          = new R57ux_Wpdb();
		$GLOBALS['wpdb']   = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture.
		$this->transients  = array();
		$_POST             = array( \AI_Site_Connector_Admin_App_Passwords::FORM_TOKEN_FIELD => 'TEST_FAKE_TOKEN' );

		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector' );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new R57ux_Redirect( 'redirect' );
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
	}

	protected function tearDown(): void {
		$_POST           = $this->post_backup;
		\WP_Application_Passwords::$items = array();
		$GLOBALS['wpdb'] = $this->wpdb_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the harness value.
		foreach ( array( 'generate_lock', 'generate_claim' ) as $name ) {
			$prop = new \ReflectionProperty( \AI_Site_Connector_Admin_App_Passwords::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$prop->setAccessible( true );
			}
			$prop->setValue( null, '' );
		}
		WP_Mock::tearDown();
	}

	private function call( string $method, array $args ) {
		$ref = new \ReflectionMethod( \AI_Site_Connector_Admin_App_Passwords::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		return $ref->invokeArgs( null, $args );
	}

	/** Whether the submission may mint (true) or was redirected away (false). */
	private function claim(): bool {
		try {
			$this->call( 'claim_generate_form', array( array( 'app_name' => 'Agent' ) ) );
			return true;
		} catch ( R57ux_Redirect $e ) {
			return false;
		}
	}

	public function test_repeat_leaves_the_unread_pack_alone(): void {
		$this->assertTrue( $this->claim() );
		$this->assertStringContainsString( 'GET_LOCK(asc_generate_', $this->db->queries[0] );
		$pack                             = array( 'msg' => 'generated', 'type' => 'success' );
		$this->transients[ self::SECRET_FLASH ] = $pack;
		$this->assertFalse( $this->claim(), 'the same form minted twice' );
		$this->assertSame( $pack, $this->transients[ self::SECRET_FLASH ] );
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->db->queries ) );
	}

	public function test_a_new_form_and_a_form_without_a_token_may_mint(): void {
		$this->assertTrue( $this->claim() );
		$_POST = array( \AI_Site_Connector_Admin_App_Passwords::FORM_TOKEN_FIELD => 'TEST_FAKE_TOKEN_2' );
		$this->assertTrue( $this->claim() );
		$_POST = array();
		$this->assertTrue( $this->claim() );
		$this->assertTrue( $this->claim() );
	}

	public function test_a_running_submission_blocks_another_one(): void {
		$this->db->answer = '0';
		$this->assertFalse( $this->claim() );
		$this->assertStringContainsString( 'still being generated', $this->transients[ self::FLASH ]['msg'] );
	}

	public function test_a_database_without_named_locks_still_generates_once(): void {
		$this->db->answer = null;
		$this->assertTrue( $this->claim() );
		$this->transients[ self::SECRET_FLASH ] = array( 'msg' => 'generated', 'type' => 'success' );
		$this->assertFalse( $this->claim() );
	}

	public function test_a_refused_submission_frees_its_form(): void {
		$this->assertTrue( $this->claim() );
		try {
			$this->call( 'refuse', array( new \WP_Error( 'invalid_name', 'Name refused.' ), array() ) );
			$this->fail( 'refuse() did not redirect' );
		} catch ( R57ux_Redirect $e ) {
			unset( $e );
		}
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->db->queries ) );
		$this->assertTrue( $this->claim(), 'nothing was minted, so the form may be sent again' );
	}

	public function test_handler_claims_the_form_before_minting(): void {
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php' );
		$claim = strpos( $src, 'self::claim_generate_form( $input );' );
		$mint  = strpos( $src, '$res = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, $app_name );' );
		$this->assertNotFalse( $claim );
		$this->assertNotFalse( $mint );
		$this->assertLessThan( $mint, $claim );
	}

	/* ------------------------------------------------- R58UX-01: Rotate */

	const OLD_UUID = '00000000-0000-4000-8000-0000000000aa';

	/** Whether the rotation may run (true) or was redirected away (false). */
	private function claim_rotation(): bool {
		try {
			$this->call( 'claim_rotation', array( 9, self::OLD_UUID ) );
			return true;
		} catch ( R57ux_Redirect $e ) {
			return false;
		}
	}

	private function old_password_exists( bool $exists ): void {
		\WP_Application_Passwords::$items = $exists ? array( array( 'uuid' => self::OLD_UUID, 'name' => 'Agent' ) ) : array();
	}

	public function test_repeated_rotation_returns_to_the_unread_pack(): void {
		$this->old_password_exists( true );
		$this->assertTrue( $this->claim_rotation() );
		$this->assertStringContainsString( 'GET_LOCK(asc_generate_', $this->db->queries[0] );
		$this->old_password_exists( false );
		$pack                             = array( 'msg' => 'rotated', 'type' => 'success' );
		$this->transients[ self::SECRET_FLASH ] = $pack;
		$this->assertFalse( $this->claim_rotation() );
		$this->assertSame( $pack, $this->transients[ self::SECRET_FLASH ], 'the notice with the new secret was replaced' );
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->db->queries ) );
	}

	public function test_repeated_rotation_after_the_pack_was_shown_says_so(): void {
		$this->old_password_exists( true );
		$this->assertTrue( $this->claim_rotation() );
		$this->old_password_exists( false );
		$this->assertFalse( $this->claim_rotation() );
		$this->assertStringContainsString( 'was already rotated', $this->transients[ self::FLASH ]['msg'] );
	}

	public function test_rotation_waits_for_a_running_submission(): void {
		$this->old_password_exists( true );
		$this->db->answer = '0';
		$this->assertFalse( $this->claim_rotation() );
		$this->assertStringContainsString( 'still being generated or rotated', $this->transients[ self::FLASH ]['msg'] );
	}

	public function test_a_rotation_that_died_or_was_refused_can_be_repeated(): void {
		$this->old_password_exists( true );
		$this->assertTrue( $this->claim_rotation() );
		$this->assertTrue( $this->claim_rotation(), 'the first request died before rotating' );
		try {
			$this->call( 'refuse_rotation', array( 'Refused.' ) );
			$this->fail( 'refuse_rotation() did not redirect' );
		} catch ( R57ux_Redirect $e ) {
			unset( $e );
		}
		$this->assertSame( array( self::FLASH ), array_keys( $this->transients ), 'claim freed' );
		$this->assertTrue( $this->claim_rotation() );
	}

	public function test_without_named_locks_a_claimed_rotation_is_not_run_twice(): void {
		$this->old_password_exists( true );
		$this->db->answer = null;
		$this->assertTrue( $this->claim_rotation() );
		$this->assertFalse( $this->claim_rotation() );
	}

	/** A confirmed repeat, as the script-free confirmation page sends it, through the real handler. */
	public function test_rotate_handler_sends_a_repeat_back_to_the_first_pack(): void {
		$this->old_password_exists( true );
		$this->assertTrue( $this->claim_rotation() );
		$this->old_password_exists( false );
		$pack                             = array( 'msg' => 'rotated', 'type' => 'success' );
		$this->transients[ self::SECRET_FLASH ] = $pack;
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->andReturn( 1 );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'ID' => 9, 'user_login' => 'ai-agent' ) );
		$_POST = array(
			'ai_user_id'                                    => '9',
			'ai_uuid'                                       => self::OLD_UUID,
			\AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD => '1',
		);
		try {
			\AI_Site_Connector_Admin_App_Passwords::handle_rotate_password();
			$this->fail( 'handler did not redirect' );
		} catch ( R57ux_Redirect $e ) {
			unset( $e );
		}
		$this->assertSame( $pack, $this->transients[ self::SECRET_FLASH ] );
	}

	/* ------------------------- R59UX-01: another password's unread secret */

	private function flash_pack(): void {
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
		\AI_Site_Connector_Admin_Page::flash_public( 'rotated', 'success', array( 'connection_pack' => array( 'application_password' => 'TEST_FAKE_KEY' ) ) );
	}

	private function assert_pack_unread(): void {
		$pack = \AI_Site_Connector_Admin_Page::consume_secret_flash();
		$this->assertSame( 'TEST_FAKE_KEY', $pack['extra']['connection_pack']['application_password'] );
	}

	public function test_rotating_another_password_keeps_the_unread_pack(): void {
		$this->old_password_exists( true );
		$this->flash_pack();
		$this->assertFalse( $this->claim_rotation(), 'rotated while another new password was unread' );
		$this->assertStringContainsString( 'did not rotate', $this->transients[ self::FLASH ]['msg'] );
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->db->queries ) );
		$this->assert_pack_unread();
		$this->assertTrue( $this->claim_rotation(), 'the pack was read, so the rotation may run' );
	}

	public function test_another_generate_form_keeps_the_unread_pack(): void {
		$this->flash_pack();
		$this->assertFalse( $this->claim(), 'minted while another new password was unread' );
		$this->assertStringContainsString( 'No new Application Password was created', $this->transients[ self::FLASH ]['msg'] );
		$this->assert_pack_unread();
		$this->assertTrue( $this->claim(), 'the pack was read, so the form may be sent again' );
	}

	public function test_ordinary_notices_leave_the_unread_pack_alone(): void {
		$this->flash_pack();
		\AI_Site_Connector_Admin_Page::flash_public( 'Application Password revoked.' );
		$notice = \AI_Site_Connector_Admin_Page::consume_flash_public();
		$this->assertSame( 'Application Password revoked.', $notice['msg'] );
		$this->assertNull( \AI_Site_Connector_Admin_Page::consume_flash_public(), 'other screens never take the pack' );
		$this->assert_pack_unread();
	}

	/* --------------------------------------------- R58UX-04: pre-flight */

	/**
	 * @dataProvider preflight_actions
	 */
	public function test_preflight_audit_action_matches_its_status( $response, string $action, string $message, string $hint ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();
		foreach ( array( 'home_url', 'rest_url' ) as $fn ) {
			WP_Mock::userFunction( $fn )->andReturn( 'https://example.com/' );
		}
		WP_Mock::userFunction( 'trailingslashit' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_bloginfo' )->andReturn( 'Example' );
		WP_Mock::userFunction( 'wp_parse_url' )->andReturn( 'example.com' );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'ID' => 9, 'user_login' => 'ai-agent' ) );
		WP_Mock::userFunction( 'wp_remote_get' )->andReturn( $response );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		WP_Mock::onFilter( 'ai_site_connector_skip_preflight' )->withAnyArgs()->reply( null === $response );
		$extras = \AI_Site_Connector_Admin_App_Passwords::connection_pack_extras( 9, array( 'password' => 'TEST_FAKE_PASSWORD' ) );
		$this->assertSame( array( $action ), array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 ) );
		// R60UX-02: status and code only; the hint is for the notice.
		$this->assertSame( $message, \AI_Site_Connector_Audit_Log::$recorded[0][1]['message'] );
		$this->assertStringContainsString( $hint, $extras['preflight']['hint'] );
	}

	public static function preflight_actions(): array {
		return array(
			'skipped by the filter' => array( null, 'pre_flight_skipped', 'Pre-flight skipped (code filter).', 'Pre-flight check skipped' ),
			'failed'                => array( new \WP_Error( 'http_request_failed', 'TEST_FAKE_FAILURE' ), 'pre_flight_failed', 'Pre-flight fail (code http_request_failed).', 'TEST_FAKE_FAILURE' ),
			'passed'                => array( array(), 'pre_flight_passed', 'Pre-flight pass (code 200).', 'accepts the Application Password' ),
		);
	}
}
