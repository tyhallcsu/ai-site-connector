<?php
/**
 * R5UX-11: the Setup Wizard and Generate Application Password forms keep
 * the admin's non-secret input across a validation-error redirect.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Form_State_Redirect extends \RuntimeException {
}

class AdminFormStateTest extends TestCase {

	/** @var array<string, mixed> Fake transient store. */
	private $transients = array();

	/** @var array<string, mixed> */
	private $post_backup = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->transients  = array();
		\AI_Site_Connector_Audit_Log::$recorded = array();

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

	/** Stubs the shared request plumbing of an admin-post handler. */
	private function expect_admin_post( $action, bool $can_create_users = true ): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( $can_create_users );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->with( $action, \AI_Site_Connector_Admin_Page::NONCE_FIELD )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'sanitize_textarea_field' )->andReturnUsing(
			static function ( $s ) {
				return trim( (string) $s );
			}
		);
		WP_Mock::userFunction( 'sanitize_email' )->andReturnUsing(
			static function ( $s ) {
				return false !== strpos( (string) $s, '@' ) ? (string) $s : '';
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			static function ( $n ) {
				return abs( (int) $n );
			}
		);
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector' );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new Form_State_Redirect( 'redirect' );
			}
		);
	}

	private function run_handler( callable $handler ): void {
		try {
			$handler();
			$this->fail( 'handler did not redirect' );
		} catch ( Form_State_Redirect $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
	}

	public function test_form_state_is_per_user_and_read_once(): void {
		\AI_Site_Connector_Admin_Form_State::remember( 'generate', array( 'app_name' => 'x' ) );
		$this->assertArrayHasKey( 'ai_site_connector_form_generate_7', $this->transients );
		$this->assertSame( array( 'app_name' => 'x' ), \AI_Site_Connector_Admin_Form_State::take( 'generate' ) );
		$this->assertSame( array(), \AI_Site_Connector_Admin_Form_State::take( 'generate' ), 'state must be consumed' );
		$this->assertSame( array(), \AI_Site_Connector_Admin_Form_State::take( 'wizard' ) );
	}

	/**
	 * One bad CIDR used to send the admin back to an empty form: scopes,
	 * IP list, expiry and name were all lost.
	 */
	public function test_bad_cidr_keeps_the_generate_input(): void {
		$this->expect_admin_post( 'ai_site_connector_generate_password' );
		$_POST = array(
			'ai_user_id'      => '12',
			'ai_app_name'     => 'Agent laptop',
			'ai_expires_at'   => '2099-01-02T03:04',
			'ai_ip_allowlist' => "192.0.2.0/24\nnot-a-cidr",
			'ai_scopes'       => array( 'GET:/wp/v2/posts', 'GET:/wp/v2/pages', 'GET:/wp/v2/posts' ),
		);
		$this->run_handler( array( 'AI_Site_Connector_Admin_App_Passwords', 'handle_generate_password' ) );

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertStringContainsString( 'not-a-cidr', $flash['msg'] );

		$kept = \AI_Site_Connector_Admin_App_Passwords::take_generate_input();
		$this->assertSame(
			array(
				'user_id'        => 12,
				'app_name'       => 'Agent laptop',
				'expires_at'     => '2099-01-02T03:04',
				'ip_allowlist'   => "192.0.2.0/24\nnot-a-cidr",
				'site_allowlist' => '',
				'scopes'         => array( 'GET:/wp/v2/posts', 'GET:/wp/v2/pages' ),
				'error'          => 'invalid_ip_allowlist',
				'error_message'  => $flash['msg'],
			),
			$kept
		);
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::take_generate_input(), 'input is shown once' );
	}

	public function test_past_expiry_keeps_the_generate_input(): void {
		$this->expect_admin_post( 'ai_site_connector_generate_password' );
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'UTC' ) );
		$_POST = array(
			'ai_user_id'      => '12',
			'ai_app_name'     => 'Agent laptop',
			'ai_expires_at'   => '2001-01-01T00:00',
			'ai_ip_allowlist' => '192.0.2.0/24',
			'ai_scopes'       => array( 'GET:/wp/v2/pages' ),
		);
		$this->run_handler( array( 'AI_Site_Connector_Admin_App_Passwords', 'handle_generate_password' ) );

		$kept = \AI_Site_Connector_Admin_App_Passwords::take_generate_input();
		$this->assertSame( '2001-01-01T00:00', $kept['expires_at'] );
		$this->assertSame( '192.0.2.0/24', $kept['ip_allowlist'] );
		$this->assertSame( array( 'GET:/wp/v2/pages' ), $kept['scopes'] );
		// R19UX-02: the refusal is tied to the expiry field.
		$this->assertSame( 'invalid_expires', $kept['error'] );
		$this->assertSame( 'expires_at', \AI_Site_Connector_Admin_App_Passwords::generate_error_field( $kept['error'] ) );
		$this->assertSame( 'Expiration date must be in the future.', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'expires_at' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_App_Passwords::generate_field_error( $kept, 'ip_allowlist' ) );
	}

	public function test_take_generate_input_drops_non_scalar_scopes(): void {
		\AI_Site_Connector_Admin_Form_State::remember(
			'generate',
			array(
				'user_id' => '-3',
				'scopes'  => array( 'GET:/wp/v2/posts', array( 'nested' ), null ),
			)
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			static function ( $n ) {
				return abs( (int) $n );
			}
		);
		$kept = \AI_Site_Connector_Admin_App_Passwords::take_generate_input();
		$this->assertSame( 3, $kept['user_id'] );
		$this->assertSame( '', $kept['app_name'] );
		$this->assertSame( array( 'GET:/wp/v2/posts' ), $kept['scopes'] );
		$this->assertSame( '', $kept['error'] );
		$this->assertSame( '', $kept['error_message'] );
	}

	/**
	 * A refused Administrator user used to lose username and email; the
	 * typed confirmation phrase must still never come back.
	 */
	public function test_refused_admin_role_keeps_wizard_input_but_not_the_phrase(): void {
		$this->expect_admin_post( 'ai_site_connector_create_user' );
		// R24SEC-01: the phrase is only asked of a user who may give Administrator.
		$roles = array( 'administrator' => array( 'name' => 'Administrator' ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'promote_users' )->andReturn( true );
		WP_Mock::userFunction( 'get_editable_roles' )->andReturn( $roles );
		WP_Mock::userFunction( 'wp_roles' )->andReturn( (object) array( 'roles' => $roles ) );
		$_POST = array(
			'ai_username'      => 'ai-agent-2',
			'ai_email'         => 'agent@example.test',
			'ai_role'          => 'administrator',
			'ai_display'       => 'Agent Two',
			'ai_admin_confirm' => 'TEST_FAKE_WRONG_PHRASE',
		);
		$this->run_handler( array( 'AI_Site_Connector_Admin_Wizard', 'handle_create_user' ) );

		$this->assertStringNotContainsString( 'TEST_FAKE_WRONG_PHRASE', serialize( $this->transients ) );
		$this->assertSame(
			array(
				'username' => 'ai-agent-2',
				'email'    => 'agent@example.test',
				'role'     => 'administrator',
				'display'  => 'Agent Two',
				'error'    => '',
			),
			\AI_Site_Connector_Admin_Wizard::take_wizard_input()
		);
	}

	/**
	 * A create_user() refusal (here an invalid email) keeps the input,
	 * with the email exactly as typed so the admin can correct it.
	 */
	public function test_invalid_email_is_kept_as_typed(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		$this->expect_admin_post( 'ai_site_connector_create_user' );
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'is_email' )->andReturn( false );
		$_POST = array(
			'ai_username' => 'ai-agent-3',
			'ai_email'    => 'agent-at-example.test',
			'ai_role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
		);
		$this->run_handler( array( 'AI_Site_Connector_Admin_Wizard', 'handle_create_user' ) );

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertSame( 'A valid email address is required.', $flash['msg'] );
		$kept = \AI_Site_Connector_Admin_Wizard::take_wizard_input();
		$this->assertSame( 'ai-agent-3', $kept['username'] );
		$this->assertSame( 'agent-at-example.test', $kept['email'] );
		$this->assertSame( AI_SITE_CONNECTOR_OPERATOR_ROLE, $kept['role'] );
		$this->assertSame( 'AI Agent', $kept['display'] );
		// R18UX-06: the code comes back so the Email field can be marked.
		$this->assertSame( 'invalid_email', $kept['error'] );
	}

	/**
	 * R18SEC-02: a multisite site admin has manage_options but not
	 * create_users unless the network allows it; the handler must stop
	 * before any user is created or input is kept.
	 */
	public function test_create_user_without_create_users_is_refused(): void {
		$this->expect_admin_post( 'ai_site_connector_create_user', false );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'esc_html__' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'wp_die' )->once()->andReturnUsing(
			static function ( $msg ) {
				throw new Form_State_Redirect( 'died: ' . $msg ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
			}
		);
		$_POST = array(
			'ai_username' => 'ai-agent-4',
			'ai_email'    => 'agent4@example.test',
			'ai_role'     => 'administrator',
		);
		try {
			\AI_Site_Connector_Admin_Wizard::handle_create_user();
			$this->fail( 'handler did not stop' );
		} catch ( Form_State_Redirect $e ) {
			$this->assertSame( 'died: You are not allowed to create user accounts on this site.', $e->getMessage() );
		}
		$this->assertSame( array(), $this->transients );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_no_state_means_no_kept_input(): void {
		$this->assertNull( \AI_Site_Connector_Admin_Wizard::take_wizard_input() );
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::take_generate_input() );
	}
}
