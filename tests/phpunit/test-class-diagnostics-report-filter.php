<?php
/**
 * R5UX-01: the diagnostic report redaction filter runs inside generate(),
 * so REST, MCP, WP-CLI, the admin preview and the download all return the
 * filtered report. End-to-end coverage per entry point lives in
 * tests/integration/test-diagnostics.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class DiagnosticsReportFilterTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_redact_report_applies_the_documented_filter(): void {
		$report = array(
			'wordpress' => array( 'admin_email' => 'owner@example.test' ),
		);
		$redacted = array(
			'wordpress' => array( 'admin_email' => '[redacted]' ),
		);
		WP_Mock::onFilter( 'ai_site_connector_diagnostic_report' )->with( $report )->reply( $redacted );

		$this->assertSame( $redacted, \AI_Site_Connector_Diagnostics::redact_report( $report ) );
	}

	public function test_generate_returns_through_redact_report_after_the_extension_filter(): void {
		$body = $this->method_body( dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php', 'generate' );

		$extend = strpos( $body, "apply_filters( 'ai_site_connector_diagnostics_report'" );
		$redact = strpos( $body, 'return self::redact_report( $report );' );
		$this->assertNotFalse( $extend, 'generate() no longer applies ai_site_connector_diagnostics_report' );
		$this->assertNotFalse( $redact, 'generate() must return self::redact_report( $report )' );
		$this->assertGreaterThan( $extend, $redact, 'redaction must run after the extension filter' );
	}

	/**
	 * Every caller gets the report from generate(); none may apply the
	 * redaction filter a second time or build its own copy.
	 */
	public function test_entry_points_use_generate_and_do_not_filter_again(): void {
		$root  = dirname( __DIR__, 2 ) . '/includes/';
		$files = array(
			'admin/class-admin-diagnostics.php' => array( 'render_diagnostics', 'handle_export_diagnostics' ),
			'rest/class-rest-diagnostics.php'   => array( 'route_site_report' ),
			'class-wp-cli.php'                  => array( 'site_report' ),
		);
		foreach ( $files as $file => $methods ) {
			$src = (string) file_get_contents( $root . $file );
			$this->assertStringNotContainsString( "'ai_site_connector_diagnostic_report'", $src, $file . ' applies the redaction filter itself' );
			foreach ( $methods as $method ) {
				$this->assertStringContainsString( 'AI_Site_Connector_Diagnostics::generate()', $this->method_body( $root . $file, $method ), $file . '::' . $method );
			}
		}
	}

	private function method_body( string $file, string $method ): string {
		$src = (string) file_get_contents( $file );
		$this->assertSame( 1, preg_match( '/function ' . preg_quote( $method, '/' ) . '\s*\(/', $src, $m, PREG_OFFSET_CAPTURE ), $file . ' has no ' . $method . '()' );
		$start = $m[0][1];
		$next  = preg_match( '/\n\t(?:public|private|protected)\s+(?:static\s+)?function /', $src, $n, PREG_OFFSET_CAPTURE, $start + 1 );
		return 1 === $next ? substr( $src, $start, $n[0][1] - $start ) : substr( $src, $start );
	}
}
