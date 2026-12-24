<?php
/**
 * R21UX-03: the Diagnostics "Site capability report" copy must not claim the
 * report is safe to paste publicly while it carries the admin email, the
 * downloading user's login and roles, and server file paths.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminAsc21DiagTest extends TestCase {

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	public function test_site_report_copy_names_personal_data_r21ux03(): void {
		$report = self::source( 'includes/class-diagnostics.php' );
		$admin  = self::source( 'includes/admin/class-admin-diagnostics.php' );
		$html   = self::source( 'tests/admin-snapshots/html/diagnostics.html' );

		foreach ( array( $admin, $html ) as $text ) {
			$this->assertStringNotContainsString( 'safe to paste', $text, 'copy still claims the report is safe to paste' );
			$this->assertStringNotContainsString( 'No secrets are included', $text );
		}

		// Whatever the report carries, the copy must name.
		$carries = array(
			"'admin_email' =>" => 'admin email',
			"'login'        =>" => 'your username',
			"'basedir'      =>" => 'server file paths',
		);
		foreach ( $carries as $field => $words ) {
			if ( false === strpos( $report, $field ) ) {
				continue;
			}
			$this->assertStringContainsString( $words, $admin, 'report includes ' . $field . ' but the copy does not say so' );
			$this->assertStringContainsString( $words, $html, 'snapshot out of date for ' . $field );
		}
	}
}
