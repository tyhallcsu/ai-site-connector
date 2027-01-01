<?php
/**
 * R20UX-03: every Available tools "Check for an AI credential" link names
 * its tool in the accessible name (WCAG 2.4.4).
 *
 * R20UX-04: the Export tab says the admin download follows the Export
 * manifest switch and the kill switch, links to Permissions, disables the
 * button while it is off, and refuses with admin wording, not the
 * AI-facing tool message.
 *
 * R20UX-06: the Docs quick start says which steps happen in the plugin and
 * which in the AI client.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminAsc20AdminuiTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-export.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	private static function snapshot( string $name ): string {
		return self::source( 'tests/admin-snapshots/html/' . $name . '.html' );
	}

	public function test_tool_credential_links_name_their_tool_r20ux03(): void {
		$src = self::source( 'includes/admin/class-admin-connection.php' );
		$this->assertStringContainsString( "__( 'Check for an AI credential: %s', 'ai-site-connector' ), \$t['name']", $src, 'the label does not name the tool' );
		$this->assertStringContainsString( 'aria-label="<?php echo esc_attr( $check_label ); ?>"', $src, 'the link has no tool-specific aria-label' );

		foreach ( array( 'connection', 'connection-disabled' ) as $snap ) {
			$html  = self::snapshot( $snap );
			$links = preg_match_all( '#<a href="[^"]*asc_op=rest%3A([a-z0-9_]+)[^"]*"([^>]*)>Check for an AI credential</a>#', $html, $m, PREG_SET_ORDER );
			$this->assertGreaterThan( 10, $links, $snap . ': no tool credential links' );
			$names = array();
			foreach ( $m as $link ) {
				$this->assertSame( ' aria-label="Check for an AI credential: ' . $link[1] . '"', $link[2], $snap . ': link without its tool name' );
				$names[] = $link[2];
			}
			$this->assertSame( count( $names ), count( array_unique( $names ) ), $snap . ': two links share an accessible name' );
		}
	}

	public function test_export_tab_explains_and_follows_the_switches_r20ux04(): void {
		$src = self::source( 'includes/admin/class-admin-export.php' );
		$this->assertStringContainsString( 'gate_reason( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST )', $src );
		$this->assertStringContainsString( "class=\"button button-primary\"<?php disabled( 'allowed' !== \$gate ); ?>", $src, 'Download export is not disabled while the tool is off' );
		$this->assertStringContainsString( "tab_url( 'permissions' )", $src, 'no link to Permissions' );

		$html = self::snapshot( 'export' );
		$this->assertStringContainsString( 'This download follows the AI tool switches', $html );
		$this->assertStringContainsString( 'tab=permissions">Open Permissions</a>', $html );
		$this->assertStringNotContainsString( 'asc-export-blocked', $html, 'the default site must not show the blocked notice' );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary">Download export</button>', $html );
	}

	public function test_export_blocked_message_is_admin_facing_r20ux04(): void {
		$off = \AI_Site_Connector_Admin_Export::blocked_message( 'whitelist_off' );
		$this->assertStringContainsString( 'Export manifest tool is turned off on the Permissions tab', $off );
		$this->assertStringNotContainsString( 'permission settings', $off );

		$kill = \AI_Site_Connector_Admin_Export::blocked_message( 'connector_disabled' );
		$this->assertStringContainsString( 'wp ai-connector enable', $kill );

		$this->assertSame( '', \AI_Site_Connector_Admin_Export::blocked_message( 'filter_override' ), 'unknown reasons fall back to the gate message' );
	}

	public function test_handle_export_write_flashes_the_admin_message_r20ux04(): void {
		$src = self::source( 'includes/admin/class-admin-export.php' );
		$this->assertMatchesRegularExpression( '#\$message = is_array\( \$data \) && isset\( \$data\[\'reason\'\] \) \? self::blocked_message\(#', $src );
	}

	public function test_docs_quick_start_intro_names_where_each_step_happens_r20ux06(): void {
		$src = self::source( 'includes/admin/class-admin-docs.php' );
		$this->assertStringNotContainsString( 'Every step happens on this page', $src );
		$this->assertStringContainsString( 'Steps 1 and 2 happen in this plugin', $src );
		$this->assertStringContainsString( 'Steps 3 and 4 happen in the AI client or on your computer', self::snapshot( 'docs' ) );
	}
}
