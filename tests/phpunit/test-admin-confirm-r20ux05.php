<?php
/**
 * R20UX-05: Revoke, Reset to defaults, Prune now and Rollback ask for
 * confirmation on the server when admin.js did not (scripts blocked), so
 * the data-asc-confirm dialog is a shortcut, not the only safeguard.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R20UX05_Died extends \RuntimeException {
	/** @var mixed */
	public $html;

	/** @var mixed */
	public $died_args;

	public function __construct( $html, $died_args ) {
		parent::__construct( 'wp_die' );
		$this->html      = $html;
		$this->died_args = $died_args;
	}
}

class R20UX05_Redirect extends \RuntimeException {
}

class AdminConfirmR20ux05Test extends TestCase {

	/** @var array<string, mixed> */
	private $post_backup = array();

	/** @var array|null Last notice stored with set_transient(). */
	private $flash = null;

	/** @var bool Whether current_user_can( 'edit_user' ) passes. */
	private $may_edit_user = true;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-confirm.php';
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$_POST             = array();

		$this->may_edit_user = true;
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			function ( $cap ) {
				return 'edit_user' === $cap ? $this->may_edit_user : true;
			}
		);
		WP_Mock::userFunction( 'check_admin_referer' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing(
			static function ( $value ) {
				return $value;
			}
		);
		WP_Mock::userFunction( 'wp_create_nonce' )->andReturnUsing(
			static function ( $action ) {
				return 'nonce-for-' . $action;
			}
		);
		WP_Mock::userFunction( 'admin_url' )->andReturnUsing(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		WP_Mock::userFunction( 'wp_die' )->andReturnUsing(
			static function ( $html = '', $title = '', $args = array() ) {
				throw new R20UX05_Died( $html, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, never rendered.
			}
		);
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new R20UX05_Redirect( 'redirect' );
			}
		);
		$this->flash = null;
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $key, $value ) {
				$this->flash = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
	}

	protected function tearDown(): void {
		$_POST = $this->post_backup;
		WP_Mock::tearDown();
	}

	/**
	 * Run a handler and return the interstitial it showed.
	 *
	 * @param callable $handler Admin-post handler.
	 * @return R20UX05_Died
	 */
	private function interstitial_of( callable $handler ): R20UX05_Died {
		try {
			$handler();
		} catch ( R20UX05_Died $died ) {
			return $died;
		}
		$this->fail( 'handler ran without asking for confirmation' );
	}

	public function test_interstitial_reposts_the_fields_with_a_fresh_nonce_and_the_flag(): void {
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing(
			static function ( $text ) {
				return htmlspecialchars( (string) $text, ENT_QUOTES );
			}
		);
		$html = \AI_Site_Connector_Admin_Confirm::interstitial_html(
			array(
				'title'        => 'Confirm revoke',
				'question'     => 'Revoke "<b>x</b>"?',
				'button'       => 'Revoke',
				'cancel_url'   => 'https://example.com/wp-admin/tools.php?tab=credentials',
				'nonce_action' => 'ai_site_connector_revoke_password',
				'fields'       => array(
					'action'     => 'ai_site_connector_revoke_password',
					'ai_user_id' => 7,
					'ai_uuid'    => 'TEST-UUID',
				),
			)
		);
		$this->assertStringContainsString( '<form method="post" action="https://example.com/wp-admin/admin-post.php">', $html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_site_connector_nonce" value="nonce-for-ai_site_connector_revoke_password" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="ai_site_connector_revoke_password" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_user_id" value="7" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_uuid" value="TEST-UUID" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_site_connector_confirmed" value="1" />', $html );
		$this->assertStringContainsString( 'href="https://example.com/wp-admin/tools.php?tab=credentials"', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html, 'question is escaped' );
	}

	public function test_confirmed_request_passes_and_unconfirmed_one_stops_with_a_200_page(): void {
		$args = array(
			'title'        => 'Confirm prune',
			'question'     => 'Prune?',
			'button'       => 'Prune now',
			'cancel_url'   => 'https://example.com/',
			'nonce_action' => 'ai_site_connector_prune_log',
			'fields'       => array( 'action' => 'ai_site_connector_prune_log' ),
		);
		$died = $this->interstitial_of(
			static function () use ( $args ) {
				\AI_Site_Connector_Admin_Confirm::require_confirmation( $args );
			}
		);
		$this->assertSame( 200, $died->died_args['response'] );

		$_POST[ \AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD ] = '0';
		$this->interstitial_of(
			static function () use ( $args ) {
				\AI_Site_Connector_Admin_Confirm::require_confirmation( $args );
			}
		);

		$_POST[ \AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD ] = '1';
		\AI_Site_Connector_Admin_Confirm::require_confirmation( $args );
		$this->assertTrue( \AI_Site_Connector_Admin_Confirm::is_confirmed() );
	}

	public function test_prune_without_confirmation_shows_the_page_and_deletes_nothing(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php';
		$died = $this->interstitial_of( array( 'AI_Site_Connector_Admin_Audit', 'handle_prune_log' ) );
		$this->assertStringContainsString( 'name="action" value="ai_site_connector_prune_log"', $died->html );
		$this->assertStringContainsString( 'Prune audit log entries older than the retention window now?', $died->html );
	}

	public function test_reset_without_confirmation_shows_the_page_and_writes_nothing(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		WP_Mock::userFunction( 'update_option', array( 'times' => 0 ) );
		$died = $this->interstitial_of( array( 'AI_Site_Connector_Permissions', 'handle_reset' ) );
		$this->assertStringContainsString( 'name="action" value="ai_site_connector_reset_permissions"', $died->html );
		$this->assertStringContainsString( 'value="nonce-for-ai_site_connector_reset_permissions"', $died->html );
		// R21UX-06: the standalone page has nothing "above" it to discard.
		$this->assertStringContainsString( 'Reset every tool switch to the Default column? Read-only mode and the core-routes switch are not changed.', $died->html );
		$this->assertStringNotContainsString( 'above', $died->html );
	}

	public function test_revoke_without_confirmation_shows_the_page_and_keeps_the_password(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		\WP_Application_Passwords::$deleted_with = null;
		$items_backup                            = \WP_Application_Passwords::$items;
		\WP_Application_Passwords::$items        = array(
			array(
				'uuid' => 'TEST-UUID',
				'name' => 'Claude Desktop',
			),
		);
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'user_login' => 'ai-agent' ) );
		$_POST = array(
			'ai_user_id' => '7',
			'ai_uuid'    => 'TEST-UUID',
		);
		try {
			$died = $this->interstitial_of( array( 'AI_Site_Connector_Admin_App_Passwords', 'handle_revoke_password' ) );
		} finally {
			\WP_Application_Passwords::$items = $items_backup;
		}
		$this->assertNull( \WP_Application_Passwords::$deleted_with, 'nothing revoked' );
		$this->assertStringContainsString( '<input type="hidden" name="ai_uuid" value="TEST-UUID" />', $died->html );
		$this->assertStringContainsString( 'Revoke the Application Password "Claude Desktop" for ai-agent? AI tools using it will lose access immediately.', $died->html );
	}

	public function test_revoke_for_a_target_the_user_cannot_manage_is_refused_without_naming_it(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		\WP_Application_Passwords::$deleted_with = null;
		$this->may_edit_user = false;
		$_POST = array(
			'ai_user_id' => '99',
			'ai_uuid'    => 'TEST-UUID',
		);
		try {
			\AI_Site_Connector_Admin_App_Passwords::handle_revoke_password();
			$this->fail( 'handler did not redirect' );
		} catch ( R20UX05_Died $died ) {
			$this->fail( 'confirmation page shown for a target the user cannot manage' );
		} catch ( R20UX05_Redirect $redirect ) {
			$this->assertSame( 'redirect', $redirect->getMessage() );
		}
		$this->assertNull( \WP_Application_Passwords::$deleted_with, 'nothing revoked' );
	}

	/**
	 * Notice of a confirmed revoke that core answers with an error.
	 *
	 * @param string $code  Core error code.
	 * @param array  $items Passwords the user still has.
	 * @param string $uuid  Posted UUID.
	 * @return array Notice: msg and type.
	 */
	private function failed_revoke_flash( $code, array $items, $uuid = 'TEST-UUID' ): array {
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		WP_Mock::userFunction( 'wp_cache_delete' )->andReturn( true );
		$items_backup  = \WP_Application_Passwords::$items;
		$result_backup = \WP_Application_Passwords::$delete_result;

		\WP_Application_Passwords::$items         = $items;
		\WP_Application_Passwords::$delete_result = new \WP_Error( $code, 'Core error.' );
		$_POST = array(
			'ai_user_id'                                    => '7',
			'ai_uuid'                                       => $uuid,
			\AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD => '1',
		);
		try {
			\AI_Site_Connector_Admin_App_Passwords::handle_revoke_password();
			$this->fail( 'handler did not redirect' );
		} catch ( R20UX05_Redirect $redirect ) {
			$this->assertSame( 'redirect', $redirect->getMessage() );
		} finally {
			\WP_Application_Passwords::$items         = $items_backup;
			\WP_Application_Passwords::$delete_result = $result_backup;
		}
		return (array) $this->flash;
	}

	/**
	 * R63UX-02: the second of two Revoke clicks is not a failure.
	 */
	public function test_revoking_a_password_that_is_already_gone_is_not_an_error(): void {
		foreach ( array( 'application_password_not_found', 'db_error' ) as $code ) {
			$flash = $this->failed_revoke_flash( $code, array() );
			$this->assertSame( 'info', $flash['type'], $code );
			$this->assertSame( 'This Application Password was already revoked or rotated. It no longer works.', $flash['msg'], $code );
		}
	}

	public function test_a_revoke_that_really_failed_is_still_an_error(): void {
		$items = array(
			array(
				'uuid' => 'TEST-UUID',
				'name' => 'Claude Desktop',
			),
		);
		foreach ( array( array( 'db_error', $items, 'TEST-UUID' ), array( 'application_password_not_found', array(), '' ), array( 'other', array(), 'TEST-UUID' ) ) as $case ) {
			$flash = $this->failed_revoke_flash( $case[0], $case[1], $case[2] );
			$this->assertSame( 'error', $flash['type'], $case[0] );
			$this->assertSame( 'Core error.', $flash['msg'], $case[0] );
		}
	}

	/**
	 * R21UX-01 / R21QA-01: Rotate deletes the old password at once, so it
	 * gets the same server-side confirmation as Revoke.
	 */
	public function test_rotate_without_confirmation_shows_the_page_and_keeps_the_password(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		\WP_Application_Passwords::$deleted_with = null;
		$items_backup                            = \WP_Application_Passwords::$items;
		\WP_Application_Passwords::$items        = array(
			array(
				'uuid' => 'TEST-UUID',
				'name' => 'Claude Desktop',
			),
		);
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'user_login' => 'ai-agent' ) );
		$_POST = array(
			'ai_user_id' => '7',
			'ai_uuid'    => 'TEST-UUID',
		);
		try {
			$died = $this->interstitial_of( array( 'AI_Site_Connector_Admin_App_Passwords', 'handle_rotate_password' ) );
		} finally {
			\WP_Application_Passwords::$items = $items_backup;
		}
		$this->assertNull( \WP_Application_Passwords::$deleted_with, 'nothing rotated' );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="ai_site_connector_rotate_password" />', $died->html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_user_id" value="7" />', $died->html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_uuid" value="TEST-UUID" />', $died->html );
		$this->assertStringContainsString( 'value="nonce-for-ai_site_connector_rotate_password"', $died->html );
		$this->assertStringContainsString( 'Rotate the Application Password "Claude Desktop" for ai-agent?', $died->html );
	}

	public function test_rotate_for_a_target_the_user_cannot_manage_is_refused_without_naming_it(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		\WP_Application_Passwords::$deleted_with = null;
		$this->may_edit_user = false;
		$_POST = array(
			'ai_user_id' => '99',
			'ai_uuid'    => 'TEST-UUID',
		);
		try {
			\AI_Site_Connector_Admin_App_Passwords::handle_rotate_password();
			$this->fail( 'handler did not redirect' );
		} catch ( R20UX05_Died $died ) {
			$this->fail( 'confirmation page shown for a target the user cannot manage' );
		} catch ( R20UX05_Redirect $redirect ) {
			$this->assertSame( 'redirect', $redirect->getMessage() );
		}
		$this->assertNull( \WP_Application_Passwords::$deleted_with, 'nothing rotated' );
	}

	public function test_rollback_waits_for_confirmation_then_proceeds(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-backup-manager.php';
		$_POST = array( 'to_version' => '0.30.0' );
		$died  = $this->interstitial_of( array( 'AI_Site_Connector_Backup_Manager', 'handle_rollback' ) );
		$this->assertStringContainsString( '<input type="hidden" name="_wpnonce" value="nonce-for-ai_site_connector_rollback" />', $died->html );
		$this->assertStringContainsString( '<input type="hidden" name="to_version" value="0.30.0" />', $died->html );

		// Confirmed: the handler goes on to rollback_to(), which refuses
		// this invalid target and redirects with the error.
		$_POST = array(
			'to_version'                                   => '.hidden',
			\AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD => '1',
		);
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		try {
			\AI_Site_Connector_Backup_Manager::handle_rollback();
			$this->fail( 'handler did not redirect' );
		} catch ( R20UX05_Redirect $redirect ) {
			$this->assertSame( 'redirect', $redirect->getMessage() );
		} finally {
			\AI_Site_Connector_Backup_Manager::release_lock();
		}
	}
}
