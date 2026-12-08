<?php
/**
 * QAL-25 / SEC2-21: deactivation must unschedule the webhook drain event
 * (and the legacy per-row delivery event), after recording the
 * deactivation, which can itself schedule a drain. The bootstrap stubs
 * AI_Site_Connector_Plugin, so this asserts on the source of deactivate();
 * tests/integration/test-lifecycle-crons.php runs the real method.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class PluginDeactivateTest extends TestCase {

	private function deactivate_body(): string {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-plugin.php' );
		$ok  = preg_match( '/function deactivate\(\)\s*\{(.*?)\n\t\}/s', $src, $m );
		$this->assertSame( 1, $ok, 'deactivate() not found in class-plugin.php' );
		return $m[1];
	}

	public function test_deactivate_clears_webhook_drain_and_legacy_delivery_events(): void {
		$body = $this->deactivate_body();
		$this->assertStringContainsString( 'wp_unschedule_hook( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK )', $body );
		$this->assertStringContainsString( 'wp_unschedule_hook( AI_Site_Connector_Audit_Webhook::DELIVERY_HOOK )', $body );
		// wp_clear_scheduled_hook() without args misses events scheduled with args.
		$this->assertStringNotContainsString( 'wp_clear_scheduled_hook( AI_Site_Connector_Audit_Webhook::DELIVERY_HOOK )', $body );
	}

	public function test_webhook_events_are_cleared_after_the_deactivation_record(): void {
		$body   = $this->deactivate_body();
		$record = strpos( $body, "'plugin_deactivated'" );
		$clear  = strpos( $body, 'AI_Site_Connector_Audit_Webhook::DRAIN_HOOK' );
		$this->assertNotFalse( $record );
		$this->assertNotFalse( $clear );
		$this->assertGreaterThan( $record, $clear, 'recording plugin_deactivated can schedule a drain; clear it afterwards' );
	}

	public function test_hook_names_match_the_webhook_class(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-webhook.php' );
		$this->assertMatchesRegularExpression( "/const DRAIN_HOOK\s*=\s*'ai_site_connector_webhook_drain';/", $src );
		$this->assertMatchesRegularExpression( "/const DELIVERY_HOOK\s*=\s*'ai_site_connector_webhook_deliver';/", $src );
	}
}
