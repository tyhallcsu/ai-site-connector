<?php
/**
 * Checks that keep reference documents in step with the code.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class DocsTest extends TestCase {

	private function read( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
	}

	public function test_security_model_covers_the_known_gaps(): void {
		$model = $this->read( 'docs/SECURITY_MODEL.md' );
		foreach ( array( 'Route scope semantics', 'XML-RPC', 'Multisite', 'Outbound requests and redirects' ) as $heading ) {
			$this->assertStringContainsString( "\n## {$heading}\n", $model );
		}
	}

	public function test_testing_checklist_names_every_admin_tab(): void {
		$admin = $this->read( 'includes/class-admin-page.php' );
		$this->assertSame( 1, preg_match( '/function nav_groups\(.*?\n\t}\n/s', $admin, $m ) );
		preg_match_all( "/(?:\\\$setup\['\w+'\]\s*=|'(?!label)\w+'\s*=>)\s*__\( '([^']+)'/", $m[0], $labels );
		$this->assertGreaterThanOrEqual( 11, count( $labels[1] ) );
		$this->assertSame( 1, preg_match( '/^- \[ \] Every tab renders:.*$/m', $this->read( 'TESTING_CHECKLIST.md' ), $line ) );
		foreach ( $labels[1] as $label ) {
			$this->assertStringContainsString( $label, $line[0] );
		}
	}

	public function test_readme_documentation_library_lists_every_reference_doc(): void {
		$readme  = $this->read( 'README.md' );
		$library = (string) strstr( $readme, '## Documentation library' );
		$library = (string) strstr( $library, '## Contributing and test layout', true );
		foreach ( array( 'docs/HOSTING_LIMITS.md', 'docs/ERROR_CODES.md', 'docs/FEATURES.md', 'docs/SECURITY_MODEL.md', 'CONTRIBUTING.md' ) as $doc ) {
			$this->assertStringContainsString( '](' . $doc . ')', $library );
		}
	}

	public function test_phpstan_readme_has_no_hand_maintained_baseline_count(): void {
		$readme = $this->read( 'tests/phpstan/README.md' );
		$this->assertDoesNotMatchRegularExpression( '/records\s+\d+/', $readme );
		$this->assertStringContainsString( 'tests/phpstan/baseline.neon', $readme );
	}

	public function test_readme_txt_has_listing_sections(): void {
		$readme = $this->read( 'readme.txt' );
		$this->assertSame( 1, preg_match( '/^== Screenshots ==\n\n(?:\d+\. .+\n)+/m', $readme ) );
		$this->assertSame( 1, preg_match( '/^Stable tag:\s*(\S+)/m', $readme, $tag ) );
		$notice = (string) strstr( $readme, '== Upgrade Notice ==' );
		$this->assertStringContainsString( '= ' . $tag[1] . ' =', $notice );
	}
}
