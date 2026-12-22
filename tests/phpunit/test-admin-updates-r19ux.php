<?php
/**
 * R19UX-03: the Overview Updates card explains a failed update check
 * (what went wrong, which wp-config.php constant to fix, when the cached
 * result expires) instead of a bare error code, and shows a rollout
 * setting that holds back every release as neutral rather than red.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminUpdatesR19UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-updater.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-overview.php';
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'admin_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_create_nonce', array( 'return' => 'NONCE' ) );
		WP_Mock::userFunction( 'wp_referer_field', array( 'return' => '' ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'human_time_diff', array( 'return' => '25 mins' ) );
		// The rollback list, when the backup manager is loaded: no backups.
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => '/nonexistent-asc-test-dir/' ) );
		WP_Mock::userFunction(
			'esc_html_e',
			array(
				'return' => static function ( $text ) {
					echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** Render the Updates card with $cached as the update-check transient. */
	private static function card( array $cached ): string {
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => $cached ) );
		$m = new \ReflectionMethod( 'AI_Site_Connector_Admin_Overview', 'render_updates_card' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		ob_start();
		$m->invoke( null );
		$html = (string) ob_get_clean();
		self::assertSame( 1, preg_match( '#<th>Status</th>\s*<td>(.*?)</td>#s', $html, $s ) );
		return trim( $s[1] );
	}

	public function test_failed_check_says_why_and_when_it_is_retried(): void {
		$status = self::card(
			array(
				'error'    => 'http_error',
				'detail'   => 'cURL error 28: Operation timed out',
				'retry_at' => time() + 1500,
			)
		);
		$this->assertStringContainsString( '<span class="asc-badge asc-bad">Check failed</span>', $status );
		$this->assertStringContainsString( 'Could not connect to GitHub: cURL error 28: Operation timed out Automatic checks resume in about 25 mins.', $status );
		$this->assertStringContainsString( '<code>http_error</code>', $status );
		$this->assertStringNotContainsString( 'Check failed (http_error)', $status );
	}

	public function test_invalid_pin_names_the_constant(): void {
		$status = self::card( array( 'error' => 'invalid_update_pin' ) );
		$this->assertStringContainsString( 'asc-badge asc-bad', $status );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_UPDATE_PIN in wp-config.php', $status );
	}

	public function test_no_valid_release_is_neutral_not_red(): void {
		$status = self::card( array( 'error' => 'no_valid_release' ) );
		$this->assertStringContainsString( '<span class="asc-badge asc-na">No release to offer</span>', $status );
		$this->assertStringNotContainsString( 'asc-badge asc-bad', $status );
		$this->assertStringContainsString( 'This is not an error.', $status );
	}

	public function test_check_failure_flash_explains_and_is_info_when_nothing_failed(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-updater.php' );
		$this->assertStringNotContainsString( 'Try again in ~30 minutes', $src );
		$this->assertStringContainsString( "\$about['neutral'] ? 'info' : 'error'", $src );
	}

	/** @var string Flash type the fake transient holds. */
	private $flash_type = '';

	/** Render the Plugins-screen notice for a flash of the given type. */
	private function plugins_notice( string $type ): string {
		$this->flash_type         = $type;
		$_GET['asc_update_check'] = '1';
		WP_Mock::userFunction( 'get_current_screen', array( 'return' => (object) array( 'id' => 'plugins' ) ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction(
			'get_transient',
			array(
				'return' => function () {
					return array(
						'msg'  => 'GitHub lists no release this site can install yet. This is not an error.',
						'type' => $this->flash_type,
					);
				},
			)
		);
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		ob_start();
		\AI_Site_Connector_Updater::plugins_screen_notice();
		unset( $_GET['asc_update_check'] );
		return (string) ob_get_clean();
	}

	public function test_plugins_screen_keeps_an_info_notice_neutral(): void {
		$this->assertStringContainsString( '<div class="notice notice-info is-dismissible">', $this->plugins_notice( 'info' ) );
		$this->assertStringContainsString( '<div class="notice notice-error is-dismissible">', $this->plugins_notice( 'error' ) );
		$this->assertStringContainsString( '<div class="notice notice-error is-dismissible">', $this->plugins_notice( 'bogus' ) );
	}
}
