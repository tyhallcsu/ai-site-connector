<?php
/**
 * Round 33 Audit tab UX fix.
 *
 * R33UX-01: a digest save where every recipient is rejected keeps the
 * stored list (instead of quietly switching to the admin email), says who
 * the digest still goes to, and refills the field with what was typed,
 * marked invalid with an inline error.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R33UX_Digest_Redirect extends \RuntimeException {
}

class AdminAuditR33UxTest extends TestCase {

	/** @var array<string, mixed> Fake transient store. */
	private $transients = array();

	/** @var array<string, mixed> Fake option store. */
	private $options = array();

	/** @var string Location the handler redirected to. */
	private $redirect = '';

	/** @var array<string, mixed> */
	private $post_backup = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-form-state.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php';
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->transients  = array();
		$this->redirect    = '';
		$this->options     = array( 'admin_email' => 'admin@example.org' );
		\AI_Site_Connector_Audit_Log::$recorded = array();

		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		WP_Mock::userFunction( 'sanitize_email' )->andReturnUsing(
			static function ( $s ) {
				return (string) preg_replace( '/[^a-z0-9@._+-]/i', '', (string) $s );
			}
		);
		WP_Mock::userFunction( 'is_email' )->andReturnUsing(
			static function ( $s ) {
				return false !== filter_var( $s, FILTER_VALIDATE_EMAIL ) ? $s : false;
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
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		// R58UX-02: no digest event is scheduled in these tests.
		WP_Mock::userFunction( 'wp_get_schedule' )->andReturn( false );
	}

	protected function tearDown(): void {
		$_POST = $this->post_backup;
		WP_Mock::tearDown();
	}

	/** Runs the digest save handler with $post as the form body. */
	private function save_digest( array $post ): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->with( 'ai_site_connector_save_digest_settings', \AI_Site_Connector_Admin_Page::NONCE_FIELD )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector&tab=audit' );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			function ( $location ) {
				$this->redirect = (string) $location;
				throw new R33UX_Digest_Redirect( 'redirect' );
			}
		);
		$_POST = $post;
		try {
			\AI_Site_Connector_Audit_Digest::handle_save_settings();
			$this->fail( 'handler did not redirect' );
		} catch ( R33UX_Digest_Redirect $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
	}

	public function test_all_invalid_list_keeps_the_stored_recipients_and_names_them(): void {
		$this->options[ \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ] = 'ops@example.org, sec@example.com';
		$this->save_digest(
			array(
				'digest_cadence'    => 'daily',
				'digest_recipients' => 'ops@exampleorg, secexample.com',
			)
		);

		$this->assertSame( 'ops@example.org, sec@example.com', $this->options[ \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ], 'an all-invalid list must not overwrite the stored one' );
		$this->assertSame( 'daily', $this->options[ \AI_Site_Connector_Audit_Digest::CADENCE_OPTION ] );
		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'warning', $flash['type'] );
		$this->assertStringContainsString( 'the recipient list was not changed', $flash['msg'] );
		$this->assertStringContainsString( 'still goes to ops@example.org, sec@example.com', $flash['msg'] );
		$this->assertStringContainsString( 'Not valid: ops@exampleorg, secexample.com', $flash['msg'] );
		$this->assertStringEndsWith( '#' . \AI_Site_Connector_Audit_Digest::CARD_ID, $this->redirect, 'lands on the digest card' );

		$this->assertSame(
			array(
				'recipients' => 'ops@exampleorg, secexample.com',
				'error'      => 'Not valid email addresses: ops@exampleorg, secexample.com',
			),
			\AI_Site_Connector_Audit_Digest::take_form_input(),
			'the typed list is kept for the next render'
		);
		$this->assertNull( \AI_Site_Connector_Audit_Digest::take_form_input(), 'input is shown once' );
	}

	public function test_all_invalid_list_with_nothing_stored_says_it_goes_to_the_admin_email(): void {
		$this->save_digest(
			array(
				'digest_cadence'    => 'weekly',
				'digest_recipients' => 'ops@exampleorg',
			)
		);

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'warning', $flash['type'] );
		$this->assertStringContainsString( 'still goes to admin@example.org', $flash['msg'], 'the admin-email fallback is named, not silent' );
		$this->assertArrayNotHasKey( \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, $this->options );
	}

	public function test_partly_invalid_list_saves_the_valid_part_and_keeps_the_typed_list(): void {
		$this->options[ \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ] = 'old@example.org';
		$this->save_digest(
			array(
				'digest_cadence'    => 'daily',
				'digest_recipients' => 'ops@example.org, secexample.com',
			)
		);

		$this->assertSame( 'ops@example.org', $this->options[ \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ] );
		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'warning', $flash['type'] );
		$this->assertStringContainsString( 'were not saved: secexample.com', $flash['msg'] );
		$kept = \AI_Site_Connector_Audit_Digest::take_form_input();
		$this->assertSame( 'ops@example.org, secexample.com', $kept['recipients'] );
		$this->assertSame( 'Not valid email addresses: secexample.com', $kept['error'] );
	}

	public function test_valid_and_blank_lists_save_and_keep_no_form_state(): void {
		$this->options[ \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ] = 'old@example.org';
		$this->save_digest(
			array(
				'digest_cadence'    => 'daily',
				'digest_recipients' => '',
			)
		);
		$this->assertSame( '', $this->options[ \AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION ], 'a blank field still means "use the admin email"' );
		$this->assertSame( 'success', $this->transients['ai_site_connector_flash_7']['type'] );
		$this->assertNull( \AI_Site_Connector_Audit_Digest::take_form_input() );
		$this->assertStringEndsNotWith( '#' . \AI_Site_Connector_Audit_Digest::CARD_ID, $this->redirect );
	}

	public function test_a_clean_save_drops_input_kept_from_an_earlier_refused_save(): void {
		$this->save_digest(
			array(
				'digest_cadence'    => 'daily',
				'digest_recipients' => 'ops@exampleorg',
			)
		);
		$this->save_digest(
			array(
				'digest_cadence'    => 'daily',
				'digest_recipients' => 'ops@example.org',
			)
		);
		$this->assertSame( 'success', $this->transients['ai_site_connector_flash_7']['type'] );
		$this->assertNull( \AI_Site_Connector_Audit_Digest::take_form_input(), 'stale typed list must not refill the field after a clean save' );
	}

	public function test_message_when_no_recipient_is_left(): void {
		$msg = \AI_Site_Connector_Audit_Digest::rejected_recipients_message( array( 'bob@' ), true, array() );
		$this->assertStringContainsString( 'the digest has no recipient', $msg );
		$this->assertStringContainsString( 'Not valid: bob@', $msg );
	}

	public function test_recipients_field_prefers_the_kept_input(): void {
		$this->assertSame(
			array(
				'value' => 'ops@example.org',
				'error' => '',
			),
			\AI_Site_Connector_Admin_Audit::digest_recipients_field( 'ops@example.org', null )
		);
		$this->assertSame(
			array(
				'value' => 'ops@exampleorg',
				'error' => 'Not valid email addresses: ops@exampleorg',
			),
			\AI_Site_Connector_Admin_Audit::digest_recipients_field(
				'ops@example.org',
				array(
					'recipients' => 'ops@exampleorg',
					'error'      => 'Not valid email addresses: ops@exampleorg',
				)
			)
		);
	}

	public function test_take_form_input_ignores_malformed_state(): void {
		\AI_Site_Connector_Admin_Form_State::remember( \AI_Site_Connector_Audit_Digest::FORM_KEY, array( 'recipients' => array( 'x' ) ) );
		$this->assertNull( \AI_Site_Connector_Audit_Digest::take_form_input() );
		\AI_Site_Connector_Admin_Form_State::remember( \AI_Site_Connector_Audit_Digest::FORM_KEY, array( 'recipients' => 'a' ) );
		$this->assertSame(
			array(
				'recipients' => 'a',
				'error'      => '',
			),
			\AI_Site_Connector_Audit_Digest::take_form_input()
		);
	}

	public function test_card_marks_the_field_invalid_and_ties_the_error_to_it(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertSame( 1, preg_match( '/function render_audit_digest_card\(\)\s*\{(.*?)\n\t\}/s', $src, $m ) );
		$body = $m[1];
		$this->assertStringContainsString( 'AI_Site_Connector_Audit_Digest::take_form_input()', $body );
		$this->assertStringContainsString( 'id="<?php echo esc_attr( AI_Site_Connector_Audit_Digest::CARD_ID ); ?>"', $body );
		$this->assertStringContainsString( "'digest_recipients_error digest_recipients_desc'", $body );
		$this->assertStringContainsString( 'aria-describedby="<?php echo esc_attr( $recipients_desc ); ?>"', $body );
		$this->assertStringContainsString( "' aria-invalid=\"true\"'", $body );
		$this->assertStringContainsString( 'id="digest_recipients_error"', $body );
		$this->assertStringContainsString( "esc_html( \$recipients['error'] )", $body );
	}
}
