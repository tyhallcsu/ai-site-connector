<?php
/**
 * Round 49 audit retention card fixes.
 *
 * R49UX-01: with ai_site_connector_log_skip_prune on, the Retention card
 * says pruning is disabled instead of promising daily deletes and a next
 * scheduled prune, Prune now is disabled, and the handler flashes an info
 * notice saying why nothing was pruned instead of "Pruned 0 rows".
 * R49UX-02: a retention filter that pins the window to the stored value
 * still locks the form, and Save warns when the filter keeps a different
 * window in force.
 * R55UX-01: an empty or invalid retention value is refused, not clamped to 1.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R49UX_Redirect extends \RuntimeException {
}

class AdminR49UxTest extends TestCase {

	/** @var array<string, mixed> */
	private $post_backup = array();

	/** @var bool Whether a retention filter is hooked. */
	private $retention_hooked = false;

	/** @var array<int, array{msg: string, type: string}> Flashes set. */
	private $flashes = array();

	/** @var int prune() calls that reached the database. */
	private $pruned = 0;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-confirm.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php';
		$this->post_backup      = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$_POST                  = array();
		$this->retention_hooked = false;
		$this->flashes          = array();
		$this->pruned           = 0;

		$self = $this;
		WP_Mock::userFunction( 'has_filter' )->andReturnUsing(
			static function ( $hook ) use ( $self ) {
				return 'ai_site_connector_log_retention_days' === $hook && $self->retention_hooked;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing(
			static function ( $value ) {
				return $value;
			}
		);
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static function ( $value ) {
				return trim( (string) $value );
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
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new R49UX_Redirect( 'redirect' );
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			static function ( $key, $data ) use ( $self ) {
				$self->flashes[] = array(
					'msg'  => (string) $data['msg'],
					'type' => (string) $data['type'],
				);
				return true;
			}
		);
		WP_Mock::userFunction( 'disabled' )->andReturnUsing(
			static function ( $disabled ) {
				if ( $disabled ) {
					echo " disabled='disabled'";
				}
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Admin_Page::nonce_field',
			static function () {
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Audit_Log::record',
			static function () {
			}
		);
	}

	protected function tearDown(): void {
		$_POST = $this->post_backup;
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/** Run a handler that ends in a redirect. */
	private function run_handler( callable $handler ): void {
		try {
			$handler();
		} catch ( R49UX_Redirect $redirect ) {
			return;
		}
		$this->fail( 'handler did not redirect' );
	}

	/** Render the Retention card. */
	private function render_card( int $retention_days, $next_run ): string {
		$method = new \ReflectionMethod( 'AI_Site_Connector_Admin_Audit', 'render_audit_retention_card' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		ob_start();
		$method->invoke( null, $retention_days, $next_run );
		return (string) ob_get_clean();
	}

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R49UX01';

	/** Load includes/class-audit-log.php under another class name. */
	private static function real_audit_log(): string {
		if ( ! class_exists( self::REAL, false ) ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
			$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
			self::assertSame( 1, $count, 'class declaration not found' );
			$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
			file_put_contents( $file, $src );
			require $file;
			unlink( $file );
		}
		return self::REAL;
	}

	/* ---------------------------------------------------------------- R49UX-01 */

	public function test_prune_skipped_follows_the_filter(): void {
		$real = self::real_audit_log();
		$this->assertFalse( $real::prune_skipped() );
		WP_Mock::onFilter( 'ai_site_connector_log_skip_prune' )->with( false )->reply( true );
		$this->assertTrue( $real::prune_skipped() );
		// No $wpdb is set up: a skipped prune must return before any query.
		$this->assertSame( 0, $real::prune(), 'prune() keeps every row when skipped' );
	}

	public function test_prune_now_flashes_why_nothing_was_pruned_when_skipped(): void {
		WP_Mock::onFilter( 'ai_site_connector_log_skip_prune' )->with( false )->reply( true );
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Audit_Log::prune',
			static function () use ( $self ) {
				++$self->pruned;
				return 0;
			}
		);
		$_POST[ \AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD ] = '1';
		$this->run_handler( array( 'AI_Site_Connector_Admin_Audit', 'handle_prune_log' ) );

		$this->assertSame( 0, $this->pruned, 'prune() is not run when the filter turns it off' );
		$this->assertCount( 1, $this->flashes );
		$this->assertSame( 'info', $this->flashes[0]['type'], 'not a success notice' );
		$this->assertStringContainsString( 'pruning is disabled by the ai_site_connector_log_skip_prune filter', $this->flashes[0]['msg'] );
		$this->assertStringNotContainsString( 'Pruned', $this->flashes[0]['msg'] );
	}

	public function test_prune_now_still_reports_the_count_when_pruning_is_on(): void {
		\Patchwork\redefine(
			'AI_Site_Connector_Audit_Log::prune',
			static function () {
				return 3;
			}
		);
		$_POST[ \AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD ] = '1';
		$this->run_handler( array( 'AI_Site_Connector_Admin_Audit', 'handle_prune_log' ) );
		$this->assertSame( 'success', $this->flashes[0]['type'] );
		$this->assertStringContainsString( 'Pruned 3 audit log row', $this->flashes[0]['msg'] );
	}

	public function test_card_says_pruning_is_disabled_and_disables_prune_now(): void {
		WP_Mock::onFilter( 'ai_site_connector_log_skip_prune' )->with( false )->reply( true );
		WP_Mock::userFunction( 'get_option' )->andReturn( 90 );
		$html = $this->render_card( 90, time() + 3600 );

		$this->assertStringContainsString( '<p id="audit_prune_skipped">', $html );
		$this->assertStringContainsString( 'Pruning is disabled by the ai_site_connector_log_skip_prune filter in code', $html );
		$this->assertStringNotContainsString( 'auto-pruned daily', $html );
		$this->assertStringNotContainsString( 'Next scheduled prune', $html );
		$this->assertSame( 1, preg_match( '/<button type="submit" class="button button-secondary"([^>]*)>\s*Prune now/', $html, $m ), 'Prune now button rendered' );
		$this->assertStringContainsString( 'disabled="disabled"', $m[1] );
		$this->assertStringContainsString( 'aria-describedby="audit_prune_skipped"', $m[1] );
	}

	public function test_card_unchanged_when_pruning_is_on(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( 90 );
		$html = $this->render_card( 90, false );
		$this->assertStringContainsString( 'auto-pruned daily', $html );
		$this->assertStringNotContainsString( 'audit_prune_skipped', $html );
		$this->assertSame( 1, preg_match( '/<button type="submit" class="button button-secondary">\s*Prune now/', $html ), 'Prune now stays enabled' );
	}

	/* ---------------------------------------------------------------- R49UX-02 */

	public function test_retention_pinned_to_the_stored_value_is_locked(): void {
		// The filter pins the window to 90, which is also the stored value.
		$this->retention_hooked = true;
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 89 )->reply( 90 );
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 91 )->reply( 90 );
		$state = \AI_Site_Connector_Admin_Audit::retention_form_state( 90, 90 );
		$this->assertTrue( $state['locked'], 'a filter that ignores its input locks the form even when it equals the option' );
		$this->assertSame( 90, $state['value'] );
	}

	public function test_retention_pass_through_filter_is_not_a_lock(): void {
		$this->retention_hooked = true;
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::retention_form_state( 30, 30 )['locked'], 'a filter that follows its input does not lock' );
	}

	public function test_retention_capped_filter_is_not_a_lock(): void {
		// min( $days, 90 ) with 90 stored: shorter windows still take effect.
		$this->retention_hooked = true;
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 91 )->reply( 90 );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::retention_form_state( 90, 90 )['locked'], 'a cap still lets the admin lower the window' );
	}

	public function test_retention_floored_filter_is_not_a_lock(): void {
		// max( $days, 30 ) with 30 stored: longer windows still take effect.
		$this->retention_hooked = true;
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 29 )->reply( 30 );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::retention_form_state( 30, 30 )['locked'] );
	}

	public function test_retention_probe_stays_in_range_at_the_maximum(): void {
		$this->retention_hooked = true;
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 3649 )->reply( 3650 );
		$this->assertTrue( \AI_Site_Connector_Admin_Audit::retention_form_state( 3650, 3650 )['locked'] );
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 2 )->reply( 1 );
		$this->assertTrue( \AI_Site_Connector_Admin_Audit::retention_form_state( 1, 1 )['locked'], 'and at the minimum' );
	}

	public function test_retention_probe_treats_a_zero_filter_return_as_the_default(): void {
		// R50QA-01: a filter that returns 0 for every input keeps the 90-day
		// default in force, so with 90 stored the form is pinned and locked.
		$this->retention_hooked = true;
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 89 )->reply( 0 );
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 91 )->reply( null );
		$this->assertTrue( \AI_Site_Connector_Admin_Audit::retention_form_state( 90, 90 )['locked'], 'a 0 or null return is the default, not a 1-day window' );
	}

	public function test_retention_probe_counts_a_zero_return_as_the_default_window(): void {
		// R50QA-01: stored 89 and the filter maps 88 and 90 to 0. A 0 return
		// is the 90-day default, so saving 90 still takes effect and the form
		// must stay editable. The old (int) cast read 0 as a 1-day window and
		// locked the form.
		$this->retention_hooked = true;
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 88 )->reply( 0 );
		WP_Mock::onFilter( 'ai_site_connector_log_retention_days' )->with( 90 )->reply( 0 );
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::retention_form_state( 89, 89 )['locked'] );
	}

	public function test_retention_probe_uses_the_shared_clamp(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'AI_Site_Connector_Audit_Log::clamp_retention( apply_filters( \'ai_site_connector_log_retention_days\', $probe ) )', $src, 'the probe validates filter returns the way retention_days() does' );
		$this->assertStringNotContainsString( '(int) apply_filters( \'ai_site_connector_log_retention_days\'', $src );
	}

	public function test_save_warns_when_the_filter_keeps_another_window(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( 90 );
		WP_Mock::userFunction( 'update_option' )->andReturn( true );
		\Patchwork\redefine(
			'AI_Site_Connector_Audit_Log::retention_days',
			static function () {
				return 90;
			}
		);
		$_POST['retention_days'] = '30';
		$this->run_handler( array( 'AI_Site_Connector_Admin_Audit', 'handle_save_retention' ) );

		$this->assertCount( 1, $this->flashes );
		$this->assertSame( 'warning', $this->flashes[0]['type'], 'not a success notice' );
		$this->assertStringContainsString( 'ai_site_connector_log_retention_days filter', $this->flashes[0]['msg'] );
		$this->assertStringContainsString( 'at 90 day', $this->flashes[0]['msg'] );
		$this->assertStringContainsString( 'saved value of 30 is ignored', $this->flashes[0]['msg'] );
	}

	public function test_save_succeeds_when_the_window_follows_the_option(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( 90 );
		WP_Mock::userFunction( 'update_option' )->andReturn( true );
		\Patchwork\redefine(
			'AI_Site_Connector_Audit_Log::retention_days',
			static function () {
				return 30;
			}
		);
		$_POST['retention_days'] = '30';
		$this->run_handler( array( 'AI_Site_Connector_Admin_Audit', 'handle_save_retention' ) );
		$this->assertSame( 'success', $this->flashes[0]['type'] );
		$this->assertStringContainsString( 'Audit retention saved: 30', $this->flashes[0]['msg'] );
	}

	/* ---------------------------------------------------------------- R55UX-01 */

	/**
	 * Values that must not change the stored retention window.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public static function invalid_retention_values(): array {
		return array(
			'empty'        => array( '' ),
			'whitespace'   => array( '   ' ),
			'zero'         => array( '0' ),
			'negative'     => array( '-5' ),
			'non-numeric'  => array( 'abc' ),
			'decimal'      => array( '7.5' ),
			'field absent' => array( null ),
		);
	}

	/**
	 * @dataProvider invalid_retention_values
	 *
	 * @param string|null $value Posted retention_days, or null for no field.
	 */
	public function test_save_refuses_an_invalid_value_and_keeps_the_window( $value ): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( 90 );
		$updates = 0;
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			static function () use ( &$updates ) {
				++$updates;
				return true;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Audit_Log::retention_days',
			static function () {
				return 90;
			}
		);
		if ( null !== $value ) {
			$_POST['retention_days'] = $value;
		}
		$this->run_handler( array( 'AI_Site_Connector_Admin_Audit', 'handle_save_retention' ) );

		$this->assertSame( 0, $updates, 'stored retention window left unchanged' );
		$this->assertCount( 1, $this->flashes );
		$this->assertSame( 'error', $this->flashes[0]['type'] );
		$this->assertStringContainsString( 'Audit retention not saved', $this->flashes[0]['msg'] );
		$this->assertStringContainsString( 'stays at 90 days', $this->flashes[0]['msg'] );
	}

	public function test_retention_input_is_required(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( 90 );
		$html = $this->render_card( 90, false );
		$this->assertSame( 1, preg_match( '/<input type="number" id="retention_days"[^>]*>/', $html, $m ), 'retention input rendered' );
		$this->assertStringContainsString( ' required ', $m[0] );
	}
}
