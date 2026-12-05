<?php
/**
 * readme.txt meets the WordPress.org directory rules Plugin Check enforces
 * and discloses every outside service the code calls.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class ReadmeTest extends TestCase {

	/** @var string */
	private $readme;

	protected function setUp(): void {
		$this->readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
	}

	private function section( $title ) {
		$this->assertSame( 1, preg_match( '/^== ' . preg_quote( $title, '/' ) . ' ==\s*$(.*?)(?=^== |\z)/ms', $this->readme, $m ), "missing == {$title} ==" );
		return $m[1];
	}

	public function test_at_most_five_tags(): void {
		$this->assertSame( 1, preg_match( '/^Tags:\s*(.+)$/m', $this->readme, $m ) );
		$tags = array_filter( array_map( 'trim', explode( ',', $m[1] ) ) );
		$this->assertLessThanOrEqual( 5, count( $tags ), 'Plugin Check flags more than 5 tags' );
	}

	public function test_short_description_fits_150_characters(): void {
		$header = preg_split( '/^== /m', $this->readme )[0];
		$lines  = array_values( array_filter( array_map( 'trim', explode( "\n", $header ) ) ) );
		$short  = end( $lines );
		$this->assertStringNotContainsString( ':', substr( $short, 0, 20 ), 'last header line should be the short description' );
		$this->assertLessThanOrEqual( 150, strlen( $short ) );
	}

	public function test_external_services_are_disclosed_with_terms_links(): void {
		$services = $this->section( 'External services' );
		foreach ( array( 'api.github.com', 'raw.githubusercontent.com', 'github.com', 'api.cloudflare.com', 'webhook', 'AI_SITE_CONNECTOR_UPDATE_DISABLE' ) as $needle ) {
			$this->assertStringContainsString( $needle, $services );
		}
		$this->assertGreaterThanOrEqual( 4, preg_match_all( '/https:\/\/\S+(terms|privacy)\S*/i', $services ), 'terms/privacy links' );
		$this->assertStringNotContainsString( 'external services are NOT required', $this->readme );
	}

	public function test_description_covers_current_features(): void {
		$description = $this->section( 'Description' );
		foreach ( array( 'MCP', 'WP-CLI', 'Content inventory', 'audit', 'cache purge', 'rolled back', 'Effective access preview' ) as $needle ) {
			$this->assertStringContainsStringIgnoringCase( $needle, $description );
		}
	}

	public function test_changelog_is_short_and_links_to_changelog_md(): void {
		$changelog = $this->section( 'Changelog' );
		$this->assertLessThanOrEqual( 5, preg_match_all( '/^= [0-9][^=]* =$/m', $changelog ), 'keep only recent releases in readme.txt' );
		$this->assertStringContainsString( 'CHANGELOG.md', $changelog );
		$this->assertSame( 1, preg_match( '/^Stable tag:\s*(\S+)/m', $this->readme, $m ) );
		$this->assertStringContainsString( '= ' . $m[1] . ' =', $changelog, 'current version entry (bin/check-version.sh --release needs it)' );
	}
}
