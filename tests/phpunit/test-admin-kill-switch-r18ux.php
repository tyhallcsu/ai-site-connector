<?php
/**
 * R18UX-01: the connector kill switch (`wp ai-connector disable`) is shown
 * in wp-admin: an error notice above every tab, a row on Overview and on
 * Connection Test, its state on the Permissions tab and a 'disabled' field
 * in the Diagnostics report.
 *
 * R18UX-02: the Permissions intro says what a tool switch can and cannot do.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminKillSwitchR18uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-connection.php';
		WP_Mock::passthruFunction( 'esc_html__' );
		WP_Mock::passthruFunction( 'esc_url' );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.test/wp-admin/tools.php' ) );
		WP_Mock::userFunction(
			'add_query_arg',
			array(
				'return' => static function ( $args, $url ) {
					return $url . '?' . http_build_query( $args );
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	private function stub_disabled( $value ): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $key, $default = false ) use ( $value ) {
					return \AI_Site_Connector_Permissions::DISABLED_OPTION === $key ? $value : $default;
				},
			)
		);
	}

	public function test_no_notice_while_enabled(): void {
		$this->assertSame(
			'',
			\AI_Site_Connector_Admin_Page::kill_switch_notice_html(
				array(
					'disabled' => false,
					'by'       => '',
					'at'       => '',
				)
			)
		);
	}

	public function test_notice_names_the_switch_and_the_way_back(): void {
		WP_Mock::userFunction(
			'esc_html',
			array(
				'return' => static function ( $s ) {
					return htmlspecialchars( (string) $s, ENT_QUOTES );
				},
			)
		);
		$html = \AI_Site_Connector_Admin_Page::kill_switch_notice_html(
			array(
				'disabled' => true,
				'by'       => '',
				'at'       => '',
			)
		);
		$this->assertStringContainsString( 'notice notice-error', $html );
		$this->assertStringContainsString( 'AI Site Connector is disabled on this site.', $html );
		$this->assertStringContainsString( 'show Denied', $html );
		$this->assertStringContainsString( '<code>wp ai-connector enable --user=&lt;administrator&gt;</code>', $html );
		$this->assertStringContainsString( 'filter_action=connector_disabled', $html );
		// No audit row: no "turned off by" line with empty values.
		$this->assertStringNotContainsString( 'Turned off by', $html );
	}

	public function test_notice_says_who_and_when_from_the_audit_row(): void {
		WP_Mock::userFunction( 'get_option', array( 'return' => static function ( $key, $default = false ) {
			return 'date_format' === $key ? 'Y-m-d' : ( 'time_format' === $key ? 'H:i' : $default );
		} ) );
		WP_Mock::userFunction( 'wp_date', array( 'return' => '2026-12-01 09:30' ) );
		$html = \AI_Site_Connector_Admin_Page::kill_switch_notice_html(
			array(
				'disabled' => true,
				'by'       => 'site-admin',
				'at'       => '2026-12-01 09:30:00',
			)
		);
		$this->assertStringContainsString( 'Turned off by site-admin on 2026-12-01 09:30.', $html );
	}

	public function test_state_reads_the_switch_option(): void {
		$this->stub_disabled( 0 );
		$this->assertFalse( \AI_Site_Connector_Admin_Page::kill_switch_state()['disabled'] );
	}

	public function test_state_skips_the_audit_query_while_enabled(): void {
		$this->stub_disabled( 0 );
		// The unit stub of the audit log has no recent(): reaching it would fatal.
		$state = \AI_Site_Connector_Admin_Page::kill_switch_state();
		$this->assertSame( '', $state['by'] );
		$this->assertSame( '', $state['at'] );
	}

	public function test_render_page_prints_the_notice_on_every_tab(): void {
		$src = self::source( 'includes/class-admin-page.php' );
		$this->assertMatchesRegularExpression(
			'/<hr class="wp-header-end">\s*<\?php echo wp_kses_post\( self::kill_switch_notice_html\( self::kill_switch_state\(\) \) \);/',
			$src,
			'The notice must render before the tab switch, so every tab shows it.'
		);
	}

	public function test_connection_test_row_explains_denied_tools(): void {
		$row = \AI_Site_Connector_Admin_Connection::kill_switch_check();
		$this->assertFalse( $row['ok'] );
		$this->assertStringContainsString( 'every tool is denied', $row['bad_label'] );
		$src = self::source( 'includes/admin/class-admin-connection.php' );
		$this->assertStringContainsString( "if ( ! empty( \$diag['rest_mcp']['disabled'] ) ) {\n\t\t\tarray_unshift( \$checks, self::kill_switch_check() );", $src );
	}

	public function test_overview_has_a_row_while_disabled(): void {
		$src = self::source( 'includes/admin/class-admin-overview.php' );
		$this->assertStringContainsString( "<?php if ( AI_Site_Connector_Permissions::is_disabled() ) : // R18UX-01. ?>", $src );
		$this->assertStringContainsString( 'asc-kill-switch-row', $src );
	}

	public function test_diagnostics_report_has_disabled_flag(): void {
		$this->assertStringContainsString(
			"'disabled'            => class_exists( 'AI_Site_Connector_Permissions' ) ? AI_Site_Connector_Permissions::is_disabled() : false,",
			self::source( 'includes/class-diagnostics.php' )
		);
	}

	public function test_permissions_tab_shows_state_and_names_wp_cli(): void {
		$src = self::source( 'includes/admin/class-admin-permissions.php' );
		$this->assertStringContainsString( 'asc-kill-switch-state', $src );
		$this->assertStringContainsString( '! AI_Site_Connector_Permissions::is_disabled()', $src );
		// WP-CLI refuses enable/disable without an administrator (--user).
		$this->assertStringContainsString( "esc_html( 'wp ai-connector disable --user=<administrator>' )", $src );
		$this->assertStringContainsString( "esc_html( 'wp ai-connector enable --user=<administrator>' )", $src );
		// Read-only display: no form field toggles the switch from wp-admin.
		$this->assertStringNotContainsString( 'name="ai_site_connector_disabled"', $src );
	}

	public function test_permissions_intro_is_not_inverted(): void {
		$src = self::source( 'includes/admin/class-admin-permissions.php' );
		$this->assertStringNotContainsString( 'disabling a tool here cannot grant access', $src );
		$this->assertStringContainsString( 'turning a tool on here cannot grant more than the user', $src );
		$this->assertStringContainsString( 'WordPress capabilities allow; turning it off always denies it.', $src );
	}
}
