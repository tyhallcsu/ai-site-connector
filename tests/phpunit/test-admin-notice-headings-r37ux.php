<?php
/**
 * R37UX-02 (continues R5UX-13): the flash notices that carry the connection
 * pack and the cache purge report render directly under the page h1, so
 * their titles are h2 and the per-format panel titles are h3. Before the fix
 * the pack jumped h1 to h3 to h4 and the cache report h1 to h4.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminNoticeHeadingsR37uxTest extends TestCase {

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/**
	 * Heading levels in document order.
	 *
	 * @return int[]
	 */
	private static function levels( string $html ): array {
		preg_match_all( '/<h([1-6])[\s>]/', $html, $m );
		return array_map( 'intval', $m[1] );
	}

	private static function assert_no_skipped_level( string $html, string $label ): void {
		$prev = 0;
		foreach ( self::levels( $html ) as $level ) {
			self::assertLessThanOrEqual( $prev + 1, $level, $label . ': heading jumps from h' . $prev . ' to h' . $level );
			$prev = $level;
		}
		self::assertGreaterThan( 0, $prev, $label . ': no headings found' );
	}

	public function test_pack_and_cache_report_titles_are_h2_in_source(): void {
		$src = self::source( 'includes/class-admin-page.php' );
		$this->assertStringContainsString( "<h2><?php esc_html_e( 'Connection pack — copy now, you will not see this password again', 'ai-site-connector' ); ?></h2>", $src );
		$this->assertStringContainsString( "<h3 class=\"asc-fmt-panel-title\"><?php echo esc_html( \$fmt['label'] ); ?></h3>", $src );
		$this->assertStringContainsString( "<h2><?php esc_html_e( 'Cache purge report', 'ai-site-connector' ); ?></h2>", $src );
		$this->assertStringNotContainsString( '<h4', $src, 'class-admin-page.php renders no h4 under the page h1' );
	}

	public function test_notice_snapshots_never_skip_a_heading_level(): void {
		foreach ( array( 'notice-pack', 'notice-cache-report' ) as $screen ) {
			self::assert_no_skipped_level( self::source( 'tests/admin-snapshots/html/' . $screen . '.html' ), $screen );
		}
		$pack = self::source( 'tests/admin-snapshots/html/notice-pack.html' );
		$this->assertStringContainsString( '<h2>Connection pack — copy now, you will not see this password again</h2>', $pack );
		$this->assertStringContainsString( '<h3 class="asc-fmt-panel-title">Claude Desktop (MCP)</h3>', $pack );
		$this->assertStringContainsString( '<h2>Cache purge report</h2>', self::source( 'tests/admin-snapshots/html/notice-cache-report.html' ) );
	}

	public function test_pack_css_rule_follows_the_new_levels(): void {
		$css = self::source( 'assets/admin.css' );
		$this->assertStringContainsString( '.ai-site-connector-wrap .asc-pack h2, .ai-site-connector-wrap .asc-pack h3 { margin-bottom: 4px; }', $css );
		$this->assertStringNotContainsString( '.asc-pack h4', $css );
	}
}
