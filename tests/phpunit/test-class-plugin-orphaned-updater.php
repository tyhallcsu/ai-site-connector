<?php
/**
 * OPS-18: a site switched from the GitHub build to the WordPress.org build
 * (no class-updater.php) must not keep the daily update-check event and the
 * cached GitHub release. The bootstrap stubs AI_Site_Connector_Plugin, so
 * this asserts on class-plugin.php's source; the behaviour itself runs in
 * tests/integration/test-updater.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-updater.php';

class PluginOrphanedUpdaterTest extends TestCase {

	private function source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-plugin.php' );
	}

	private function method_body( string $name ): string {
		$ok = preg_match( '/function ' . $name . '\([^)]*\)\s*\{(.*?)\n\t\}/s', $this->source(), $m );
		$this->assertSame( 1, $ok, $name . '() not found in class-plugin.php' );
		return $m[1];
	}

	private function constant( string $name ): string {
		$ok = preg_match( '/const ' . $name . "\s*=\s*'([^']+)'/", $this->source(), $m );
		$this->assertSame( 1, $ok, $name . ' not found in class-plugin.php' );
		return $m[1];
	}

	public function test_names_match_the_updater(): void {
		$this->assertSame( \AI_Site_Connector_Updater::CRON_HOOK, $this->constant( 'UPDATER_CRON_HOOK' ) );
		$this->assertSame( \AI_Site_Connector_Updater::TRANSIENT_KEY, $this->constant( 'UPDATER_TRANSIENT' ) );
	}

	public function test_boot_clears_orphaned_state_when_the_updater_is_absent(): void {
		$boot = $this->method_body( 'boot' );
		$this->assertMatchesRegularExpression(
			"/class_exists\( 'AI_Site_Connector_Updater' \) \)\s*\{\s*AI_Site_Connector_Updater::register_hooks\(\);\s*\}\s*else\s*\{\s*self::clear_orphaned_updater_state\(\);/",
			$boot
		);
	}

	public function test_cleanup_removes_the_event_and_the_cached_release(): void {
		$body = $this->method_body( 'clear_orphaned_updater_state' );
		$this->assertStringContainsString( 'wp_next_scheduled( self::UPDATER_CRON_HOOK )', $body );
		$this->assertStringContainsString( 'wp_clear_scheduled_hook( self::UPDATER_CRON_HOOK )', $body );
		$this->assertStringContainsString( 'delete_site_transient( self::UPDATER_TRANSIENT )', $body );
	}

	public function test_deactivate_and_activate_do_not_depend_on_the_updater_class(): void {
		$this->assertStringContainsString( 'wp_clear_scheduled_hook( self::UPDATER_CRON_HOOK )', $this->method_body( 'deactivate' ) );
		$activate = $this->method_body( 'activate' );
		$this->assertStringContainsString( 'delete_site_transient( self::UPDATER_TRANSIENT )', $activate );
		$this->assertStringNotContainsString( "class_exists( 'AI_Site_Connector_Updater' )", $activate );
	}
}
