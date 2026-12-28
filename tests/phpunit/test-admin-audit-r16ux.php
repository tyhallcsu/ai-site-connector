<?php
/**
 * Round 16 Audit tab UX fixes.
 *
 * R16UX-01: a refused webhook save keeps the form input (never the secret)
 * and says the settings were not saved.
 * R16UX-06: an audit log page past the end shows the last page of rows.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R16UX_Webhook_Redirect extends \RuntimeException {
}

class AdminAuditR16UxTest extends TestCase {

	/** @var array<string, mixed> Fake transient store. */
	private $transients = array();

	/** @var string[] Options written by the handler. */
	private $updated = array();

	/** @var array<string, mixed> */
	private $post_backup = array();

	/** @var string Location the handler redirected to. */
	private $redirect = '';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-form-state.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-webhook.php';
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->transients  = array();
		$this->updated     = array();
		\AI_Site_Connector_Audit_Log::$recorded = array();

		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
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
		$_POST = $this->post_backup;
		WP_Mock::tearDown();
	}

	/** Runs the webhook save handler with $post as the form body. */
	private function save_webhook( array $post ): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->with( 'ai_site_connector_save_webhook', \AI_Site_Connector_Admin_Page::NONCE_FIELD )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		// Like core: a scheme outside the allowed list gives ''.
		WP_Mock::userFunction( 'esc_url_raw' )->andReturnUsing(
			static function ( $url ) {
				return preg_match( '#^(https?|ftp)://#i', $url ) ? $url : '';
			}
		);
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing(
			static function ( $url ) {
				return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test double.
			}
		);
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector&tab=audit' );
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			function ( $name ) {
				$this->updated[] = $name;
				return true;
			}
		);
		WP_Mock::userFunction( 'delete_option' )->andReturnUsing(
			function ( $name ) {
				$this->updated[] = $name;
				return true;
			}
		);
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			function ( $location ) {
				$this->redirect = (string) $location;
				throw new R16UX_Webhook_Redirect( 'redirect' );
			}
		);
		$_POST = $post;
		try {
			\AI_Site_Connector_Audit_Webhook::handle_save();
			$this->fail( 'handler did not redirect' );
		} catch ( R16UX_Webhook_Redirect $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
	}

	private function form( array $extra = array() ): array {
		return $extra + array(
			'webhook_url'     => 'https://hooks.example.org/new',
			'webhook_format'  => 'slack',
			'webhook_events'  => array( 'login_failed', 'app_password_created' ),
			'webhook_v2_only' => '1',
		);
	}

	// --- R16UX-01 ---------------------------------------------------------

	public function test_short_secret_keeps_the_rest_of_the_form(): void {
		$this->save_webhook( $this->form( array( 'webhook_secret' => 'TEST_FAKE_SHORT' ) ) );

		$this->assertSame( array(), $this->updated, 'a refused save must not write any setting' );
		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertStringStartsWith( 'Webhook settings not saved:', $flash['msg'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_SHORT', serialize( $this->transients ), 'the secret is never kept' );

		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame(
			array(
				'url'            => 'https://hooks.example.org/new',
				'format'         => 'slack',
				'events'         => array( 'login_failed', 'app_password_created' ),
				'v2_only'        => true,
				'clear'          => false,
				'secret_dropped' => true,
				'error_field'    => 'secret',
				'error_message'  => $flash['msg'],
			),
			$kept
		);
		$this->assertNull( \AI_Site_Connector_Audit_Webhook::take_form_input(), 'input is shown once' );
	}

	public function test_rejected_url_keeps_the_form_and_flags_the_dropped_secret(): void {
		$secret = 'TEST_FAKE_KEY_' . str_repeat( 'x', 40 );
		$this->save_webhook(
			$this->form(
				array(
					'webhook_url'    => 'ftp://hooks.example.org/new',
					'webhook_secret' => $secret,
				)
			)
		);

		$this->assertSame( array(), $this->updated, 'a refused save must not write any setting' );
		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertStringStartsWith( 'Webhook settings not saved: the URL was rejected:', $flash['msg'] );
		$this->assertStringContainsString( 'enter it again', $flash['msg'] );
		$this->assertStringNotContainsString( $secret, serialize( $this->transients ), 'the secret is never kept' );

		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( 'ftp://hooks.example.org/new', $kept['url'] );
		$this->assertSame( 'slack', $kept['format'] );
		$this->assertSame( array( 'login_failed', 'app_password_created' ), $kept['events'] );
		$this->assertTrue( $kept['secret_dropped'] );
	}

	public function test_rejected_url_without_a_secret_does_not_flag_one(): void {
		$this->save_webhook( $this->form( array( 'webhook_url' => 'ftp://hooks.example.org/new' ) ) );

		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertStringNotContainsString( 'enter it again', $flash['msg'] );
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertFalse( $kept['secret_dropped'] );
	}

	public function test_take_form_input_drops_non_string_events(): void {
		\AI_Site_Connector_Admin_Form_State::remember(
			\AI_Site_Connector_Audit_Webhook::FORM_KEY,
			array(
				'url'    => array( 'x' ),
				'events' => array( 'login_failed', array( 'nested' ), null, 'login_failed' ),
			)
		);
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( '', $kept['url'] );
		$this->assertSame( 'auto', $kept['format'] );
		$this->assertSame( array( 'login_failed' ), $kept['events'] );
		$this->assertFalse( $kept['v2_only'] );
	}

	public function test_form_values_prefer_kept_input_but_respect_the_v2_constant(): void {
		$saved = array(
			'url'     => 'https://hooks.example.org/old',
			'format'  => 'generic',
			'events'  => array( 'login_failed' ),
			'v2_only' => true,
		);
		$kept  = array(
			'url'            => 'https://hooks.example.org/new',
			'format'         => 'discord',
			'events'         => array( 'app_password_created' ),
			'v2_only'        => false,
			'clear'          => true,
			'secret_dropped' => true,
			'error_field'    => 'url',
			'error_message'  => 'Webhook settings not saved: the URL was rejected: TEST',
		);

		$none = \AI_Site_Connector_Admin_Audit::webhook_form_values( $saved, null, false );
		$this->assertSame( 'https://hooks.example.org/old', $none['url'] );
		$this->assertFalse( $none['secret_dropped'] );

		$refill = \AI_Site_Connector_Admin_Audit::webhook_form_values( $saved, $kept, false );
		$this->assertSame( $kept, $refill );

		$locked = \AI_Site_Connector_Admin_Audit::webhook_form_values( $saved, $kept, true );
		$this->assertTrue( $locked['v2_only'], 'a constant-locked V2-only setting is not overridden' );
		$this->assertSame( 'discord', $locked['format'] );
	}

	// --- R21UX-02 ---------------------------------------------------------

	public function test_new_secret_with_remove_ticked_is_refused_not_silently_dropped(): void {
		$secret = 'TEST_FAKE_KEY_' . str_repeat( 'x', 40 );
		$this->save_webhook(
			$this->form(
				array(
					'webhook_secret'       => $secret,
					'webhook_secret_clear' => '1',
				)
			)
		);

		$this->assertSame( array(), $this->updated, 'neither the new secret is dropped nor the stored one deleted' );
		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertStringStartsWith( 'Webhook settings not saved:', $flash['msg'] );
		$this->assertStringContainsString( 'Remove the stored secret', $flash['msg'] );
		$this->assertStringNotContainsString( $secret, serialize( $this->transients ), 'the secret is never kept' );

		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertFalse( $kept['clear'], 'Remove is unticked on the re-shown form' );
		$this->assertTrue( $kept['secret_dropped'] );
		$this->assertSame( 'https://hooks.example.org/new', $kept['url'] );
	}

	// --- R31UX-02 ---------------------------------------------------------

	public function test_rejected_url_is_kept_as_a_url_field_error_and_lands_on_the_card(): void {
		$this->save_webhook(
			$this->form(
				array(
					'webhook_url'    => 'ftp://hooks.example.org/new',
					'webhook_secret' => 'TEST_FAKE_KEY_' . str_repeat( 'x', 40 ),
				)
			)
		);

		$this->assertStringEndsWith( '#asc-audit-webhook', $this->redirect, 'a refused save lands on the webhook card' );
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( 'url', $kept['error_field'] );
		$this->assertStringStartsWith( 'Webhook settings not saved: the URL was rejected:', $kept['error_message'] );
		$this->assertStringNotContainsString( 'enter it again', $kept['error_message'], 'the secret sentence belongs to the secret field' );
	}

	public function test_short_secret_and_secret_with_remove_are_secret_field_errors_on_the_card(): void {
		$this->save_webhook( $this->form( array( 'webhook_secret' => 'TEST_FAKE_SHORT' ) ) );
		$this->assertStringEndsWith( '#asc-audit-webhook', $this->redirect );
		$this->assertSame( 'secret', \AI_Site_Connector_Audit_Webhook::take_form_input()['error_field'] );

		$this->redirect = '';
		$this->save_webhook(
			$this->form(
				array(
					'webhook_secret'       => 'TEST_FAKE_KEY_' . str_repeat( 'x', 40 ),
					'webhook_secret_clear' => '1',
				)
			)
		);
		$this->assertStringEndsWith( '#asc-audit-webhook', $this->redirect );
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( 'secret', $kept['error_field'] );
		$this->assertStringContainsString( 'Remove the stored secret', $kept['error_message'] );
	}

	public function test_unknown_error_field_is_dropped(): void {
		\AI_Site_Connector_Admin_Form_State::remember(
			\AI_Site_Connector_Audit_Webhook::FORM_KEY,
			array(
				'error_field'   => 'events',
				'error_message' => 'TEST',
			)
		);
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( '', $kept['error_field'] );

		$values = \AI_Site_Connector_Admin_Audit::webhook_form_values(
			array(
				'url'     => '',
				'format'  => 'auto',
				'events'  => array(),
				'v2_only' => false,
			),
			array( 'url' => '', 'format' => 'auto', 'events' => array(), 'error_field' => 'events', 'error_message' => 'TEST' ),
			false
		);
		$this->assertSame( '', $values['error_field'] );
		$this->assertSame( '', $values['error_message'], 'no message without a known field' );
	}

	public function test_webhook_card_marks_the_refused_field_inline(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'id="<?php echo esc_attr( AI_Site_Connector_Audit_Webhook::CARD_ID ); ?>"', $src, 'the redirect target exists' );
		$this->assertStringContainsString( "' aria-invalid=\"true\" aria-describedby=\"webhook_url_error\"'", $src );
		$this->assertStringContainsString( '<p class="description" id="webhook_url_error"><strong class="asc-field-error"><?php echo esc_html( $url_error ); ?></strong></p>', $src );
		$this->assertStringContainsString( 'asc-webhook-secret-dropped" id="webhook_secret_dropped"', $src );
		$this->assertStringContainsString( "'webhook_secret_dropped webhook_secret_desc webhook_secret_rule'", $src, 'the secret input points at the dropped notice' );
		$this->assertStringContainsString( "' aria-invalid=\"true\"' : ''; ?> placeholder=", $src );
	}

	// --- R57UX-02 ---------------------------------------------------------

	public function test_mistyped_scheme_is_refused_not_saved_as_blank(): void {
		$typed = 'htps://hooks.example.org/a%20b';
		$this->save_webhook( $this->form( array( 'webhook_url' => ' ' . $typed . ' ' ) ) );

		$this->assertSame( array(), $this->updated, 'the stored URL and its health must survive a typo' );
		$this->assertStringEndsWith( '#asc-audit-webhook', $this->redirect );
		$flash = $this->transients['ai_site_connector_flash_7'];
		$this->assertSame( 'error', $flash['type'] );
		$this->assertSame( 'Webhook settings not saved: the URL was rejected: URL scheme must be http or https.', $flash['msg'] );
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( 'url', $kept['error_field'] );
		$this->assertSame( $typed, $kept['url'], 'the typed URL is shown again for correction' );
	}

	public function test_secret_refusal_keeps_a_mistyped_url_instead_of_blanking_it(): void {
		$this->save_webhook(
			$this->form(
				array(
					'webhook_url'    => 'htps://hooks.example.org/new',
					'webhook_secret' => 'TEST_FAKE_SHORT',
				)
			)
		);
		$kept = \AI_Site_Connector_Audit_Webhook::take_form_input();
		$this->assertSame( 'secret', $kept['error_field'] );
		$this->assertSame( 'htps://hooks.example.org/new', $kept['url'], 'a blank field would wipe the URL on the next save' );
	}

	// --- R16UX-06 ---------------------------------------------------------

	/**
	 * @dataProvider page_cases
	 */
	public function test_audit_page_is_clamped_to_existing_pages( int $requested, int $total, int $expected ): void {
		$this->assertSame( $expected, \AI_Site_Connector_Admin_Audit::clamp_audit_page( $requested, $total, 50 ) );
	}

	public static function page_cases(): array {
		return array(
			'stale bookmark past the end' => array( 9, 120, 3 ),
			'last page'                   => array( 3, 120, 3 ),
			'middle page'                 => array( 2, 120, 2 ),
			'exact multiple'              => array( 4, 100, 2 ),
			'no rows'                     => array( 5, 0, 1 ),
			'zero or negative'            => array( -2, 120, 1 ),
		);
	}
}
