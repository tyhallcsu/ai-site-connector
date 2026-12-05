<?php
/**
 * SEC-15: WP_DEBUG must not let the plugin mint Application Passwords over
 * plain HTTP. The bootstrap stubs AI_Site_Connector_Plugin (and the
 * constants cannot be undefined in-process), so this asserts on the
 * source of require_https() directly.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class PluginHttpsTest extends TestCase {

	private function require_https_body(): string {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-plugin.php' );
		$ok  = preg_match( '/function require_https\(\)\s*\{(.*?)\n\t\}/s', $src, $m );
		$this->assertSame( 1, $ok, 'require_https() not found in class-plugin.php' );
		return $m[1];
	}

	public function test_wp_debug_is_not_an_http_opt_in(): void {
		$this->assertStringNotContainsString( 'WP_DEBUG', $this->require_https_body() );
	}

	public function test_explicit_constant_is_the_only_http_opt_in(): void {
		$body = $this->require_https_body();
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_ALLOW_HTTP', $body );
		$this->assertStringContainsString( 'self::is_https()', $body );
	}
}
