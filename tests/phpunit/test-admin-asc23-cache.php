<?php
/**
 * R23UX-01: the Diagnostics cache purge card says the admin button follows
 * the Purge cache switch, read-only mode and the kill switch, links to
 * Permissions, disables the button while it is off, and refuses with admin
 * wording, not the AI-facing tool message.
 *
 * R23UX-02: the admin purge turns the object_global advice (a REST-only
 * parameter) into a neutral note, so a persistent-cache site does not get a
 * warning on every purge, and the card says only the runtime cache is
 * cleared there.
 *
 * R23UX-03: the card and the purge report name the wp-config.php constants
 * that turn on Cloudflare purging instead of non-existent plugin options.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Cloudflare constants cannot be undefined once a test defines them.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AdminAsc23CacheTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-cache.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-diagnostics.php';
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

	private function cloudflare_options( string $token, string $zone ): void {
		WP_Mock::userFunction( 'get_option', array( 'args' => array( 'ai_site_connector_cloudflare_api_token', '' ), 'return' => $token ) );
		WP_Mock::userFunction( 'get_option', array( 'args' => array( 'ai_site_connector_cloudflare_zone_id', '' ), 'return' => $zone ) );
	}

	public function test_purge_card_follows_the_switches_r23ux01(): void {
		$src = self::source( 'includes/admin/class-admin-diagnostics.php' );
		$this->assertStringContainsString( 'gate_reason( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE )', $src );
		$this->assertStringContainsString( "class=\"button button-secondary\"<?php disabled( 'allowed' !== \$gate ); ?>", $src, 'Purge all caches now is not disabled while the tool is blocked' );
		$this->assertStringContainsString( "tab_url( 'permissions' )", $src, 'no link to Permissions' );

		$html = self::snapshot( 'diagnostics' );
		$this->assertStringContainsString( 'This button follows the AI tool switches', $html );
		$this->assertStringContainsString( 'tab=permissions">Open Permissions</a>', $html );
		// The Purge cache tool is off by default, so the snapshot site shows why.
		$this->assertStringContainsString( 'asc-cache-blocked', $html );
		$this->assertStringContainsString( 'the Purge cache tool is turned off on the Permissions tab', $html );
		// R24UX-04: the disabled button points at the notice that says why.
		$this->assertStringContainsString( '<div class="notice notice-warning inline asc-cache-blocked" id="asc-cache-blocked">', $html );
		$this->assertStringContainsString( '<button type="submit" class="button button-secondary" disabled=\'disabled\' aria-describedby="asc-cache-blocked">Purge all caches now</button>', $html );
	}

	public function test_purge_blocked_message_is_admin_facing_r23ux01(): void {
		$ro = \AI_Site_Connector_Admin_Diagnostics::purge_blocked_message( 'read_only_mode' );
		$this->assertStringContainsString( 'read-only mode is on', $ro );
		$this->assertStringContainsString( 'Permissions tab', $ro );
		$this->assertStringNotContainsString( 'for AI tools', $ro, 'AI-facing wording leaked into the admin message' );

		$off = \AI_Site_Connector_Admin_Diagnostics::purge_blocked_message( 'whitelist_off' );
		$this->assertStringContainsString( 'Purge cache tool is turned off on the Permissions tab', $off );
		$this->assertStringNotContainsString( 'permission settings', $off );

		$kill = \AI_Site_Connector_Admin_Diagnostics::purge_blocked_message( 'connector_disabled' );
		$this->assertStringContainsString( 'wp ai-connector enable', $kill );

		$this->assertSame( '', \AI_Site_Connector_Admin_Diagnostics::purge_blocked_message( 'filter_override' ), 'unknown reasons fall back to the gate message' );
	}

	public function test_handle_admin_purge_flashes_the_admin_message_r23ux01(): void {
		$src = self::source( 'includes/class-cache.php' );
		$this->assertMatchesRegularExpression( '#\$message = is_array\( \$data \) && isset\( \$data\[\'reason\'\] \) \? AI_Site_Connector_Admin_Diagnostics::purge_blocked_message\(#', $src );
		$this->assertStringContainsString( "flash_public( '' !== \$message ? \$message : \$check->get_error_message(), 'error' )", $src );
	}

	public function test_admin_report_turns_object_cache_advice_into_a_note_r23ux02(): void {
		$this->cloudflare_options( '', '' );
		$report = \AI_Site_Connector_Cache::admin_report(
			array(
				'success'  => true,
				'purged'   => array( 'object_cache_runtime' ),
				'skipped'  => array(),
				'warnings' => array( \AI_Site_Connector_Cache::OBJECT_RUNTIME_WARNING, 'wp_rocket: purge failed; check the cache provider logs.' ),
			)
		);
		$this->assertSame( array( 'wp_rocket: purge failed; check the cache provider logs.' ), $report['warnings'], 'real warnings must stay warnings' );
		$this->assertCount( 1, $report['notes'] );
		$this->assertStringContainsString( 'only the runtime object cache was cleared', $report['notes'][0] );
		$this->assertStringNotContainsString( 'object_global', $report['notes'][0] );

		$preserved = \AI_Site_Connector_Cache::admin_report(
			array(
				'success'  => true,
				'purged'   => array(),
				'skipped'  => array( 'object_cache' ),
				'warnings' => array( \AI_Site_Connector_Cache::OBJECT_PRESERVED_WARNING ),
			)
		);
		$this->assertSame( array(), $preserved['warnings'], 'the admin cannot act on object_global, so it is not a warning' );
		$this->assertStringContainsString( 'object cache was left as is', $preserved['notes'][0] );
	}

	public function test_admin_purge_on_persistent_cache_is_a_success_flash_r23ux02(): void {
		$src = self::source( 'includes/class-cache.php' );
		$this->assertStringContainsString( '$report = self::admin_report( self::purge() );', $src );
		$this->assertStringContainsString( "empty( \$report['warnings'] ) ? 'success' : 'warning'", $src );

		$card = self::snapshot( 'diagnostics' );
		$this->assertStringNotContainsString( 'Flushes WP object cache', $card );
		$this->assertStringContainsString( 'only the runtime object cache is cleared', $card );

		$notice = self::snapshot( 'notice-cache-report' );
		$this->assertStringContainsString( '<ul class="asc-cache-notes"><li>Snapshot note.</li></ul>', $notice, 'the purge report does not render notes' );
	}

	public function test_card_names_the_cloudflare_constants_r23ux03(): void {
		$card = self::snapshot( 'diagnostics' );
		$this->assertStringNotContainsString( 'in plugin options', $card );
		$this->assertStringContainsString( 'Cloudflare is not configured. To purge it too, define AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN and AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID in wp-config.php.', $card );
	}

	public function test_skipped_cloudflare_note_names_the_constants_r23ux03(): void {
		$this->cloudflare_options( '', '' );
		$this->assertFalse( \AI_Site_Connector_Cache::cloudflare_configured() );
		$report = \AI_Site_Connector_Cache::admin_report(
			array(
				'success'  => true,
				'purged'   => array(),
				'skipped'  => array( 'cloudflare' ),
				'warnings' => array(),
			)
		);
		$this->assertCount( 1, $report['notes'] );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN', $report['notes'][0] );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID', $report['notes'][0] );
	}

	public function test_rejected_cloudflare_purge_gets_no_setup_note_r23ux03(): void {
		define( 'AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN', 'TEST_FAKE_KEY' );
		define( 'AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID', 'TEST_FAKE_ZONE' );
		$this->assertTrue( \AI_Site_Connector_Cache::cloudflare_configured() );
		$report = \AI_Site_Connector_Cache::admin_report(
			array(
				'success'  => true,
				'purged'   => array(),
				'skipped'  => array( 'cloudflare' ),
				'warnings' => array( 'Cloudflare purge rejected (HTTP 403): []' ),
			)
		);
		$this->assertSame( array(), $report['notes'], 'a configured Cloudflare that failed must not be told to configure itself' );
		$this->assertSame( array( 'Cloudflare purge rejected (HTTP 403): []' ), $report['warnings'] );
	}
}
