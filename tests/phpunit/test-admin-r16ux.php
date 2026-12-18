<?php
/**
 * R16UX-05: each admin tab names itself in the document title (WCAG 2.4.2).
 *
 * R16UX-07: Copy buttons only work through assets/admin.js, so they render
 * hidden for admin.js to reveal, like the R15UX-04 Try it controls.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminR16uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	protected function tearDown(): void {
		unset( $_GET['tab'] );
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	private static function nav(): array {
		return \AI_Site_Connector_Admin_Page::nav_groups( false );
	}

	public function test_title_names_the_requested_tab(): void {
		$this->assertSame(
			'Audit Log &lsaquo; AI Site Connector &lsaquo; Site &#8212; WordPress',
			\AI_Site_Connector_Admin_Page::title_with_tab( 'AI Site Connector &lsaquo; Site &#8212; WordPress', 'audit', self::nav() )
		);
		$this->assertSame(
			'Credentials &lsaquo; T',
			\AI_Site_Connector_Admin_Page::title_with_tab( 'T', 'credentials', self::nav() )
		);
	}

	public function test_title_names_the_tab_that_actually_renders(): void {
		// Unknown tabs and Get Started after onboarding fall back to Overview.
		$this->assertSame( 'Overview &lsaquo; T', \AI_Site_Connector_Admin_Page::title_with_tab( 'T', 'nope', self::nav() ) );
		$this->assertSame( 'Overview &lsaquo; T', \AI_Site_Connector_Admin_Page::title_with_tab( 'T', 'onboarding', self::nav() ) );
		$this->assertSame(
			'Get Started &lsaquo; T',
			\AI_Site_Connector_Admin_Page::title_with_tab( 'T', 'onboarding', \AI_Site_Connector_Admin_Page::nav_groups( true ) )
		);
	}

	public function test_filter_prefixes_only_this_screen(): void {
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		$_GET['tab'] = 'diagnostics';

		WP_Mock::userFunction( 'get_current_screen', array( 'return' => (object) array( 'id' => 'tools_page_' . \AI_Site_Connector_Admin_Page::PAGE_SLUG ) ) );
		$this->assertSame( 'Diagnostics &lsaquo; AI Site Connector', \AI_Site_Connector_Admin_Page::filter_admin_title( 'AI Site Connector' ) );
	}

	public function test_filter_leaves_other_screens_alone(): void {
		$_GET['tab'] = 'audit';
		WP_Mock::userFunction( 'get_current_screen', array( 'return' => (object) array( 'id' => 'tools' ) ) );
		$this->assertSame( 'Tools', \AI_Site_Connector_Admin_Page::filter_admin_title( 'Tools' ) );
	}

	public function test_filter_is_registered(): void {
		$this->assertStringContainsString(
			"add_filter( 'admin_title', array( __CLASS__, 'filter_admin_title' ) );",
			self::source( 'includes/class-admin-page.php' )
		);
	}

	/**
	 * @return array<string, array{0: string, 1: int}>
	 */
	public function copy_button_files(): array {
		return array(
			'download URL and connection pack' => array( 'includes/class-admin-page.php', 2 ),
			'agent prompt'                     => array( 'includes/admin/class-admin-connection.php', 1 ),
			'diagnostic JSON'                  => array( 'includes/admin/class-admin-diagnostics.php', 1 ),
		);
	}

	/**
	 * @dataProvider copy_button_files
	 */
	public function test_copy_buttons_render_hidden_until_javascript_runs( string $file, int $expected ): void {
		$src = self::source( $file );
		preg_match_all( '/<button\b[^>]*data-asc-copy="prev"[^>]*>/', $src, $m );
		$this->assertCount( $expected, $m[0], 'Copy button count in ' . $file );
		foreach ( $m[0] as $tag ) {
			$this->assertMatchesRegularExpression( '/\sdata-asc-js-only hidden>$/', $tag, 'Copy button is visible without JavaScript: ' . $tag );
		}
	}

	public function test_no_copy_button_anywhere_is_visible_without_javascript(): void {
		$dir   = dirname( __DIR__, 2 ) . '/includes';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		$count = 0;
		foreach ( $files as $f ) {
			if ( 'php' !== $f->getExtension() ) {
				continue;
			}
			preg_match_all( '/<button\b[^>]*data-asc-copy=[^>]*>/', (string) file_get_contents( $f->getPathname() ), $m );
			foreach ( $m[0] as $tag ) {
				++$count;
				$this->assertStringContainsString( 'data-asc-js-only hidden', $tag, $f->getPathname() );
			}
		}
		$this->assertGreaterThan( 0, $count );
	}

	public function test_hidden_js_only_buttons_beat_wp_button_display(): void {
		// WP's .button sets display: inline-block, which would override [hidden].
		$this->assertStringContainsString(
			'.ai-site-connector-wrap [data-asc-js-only][hidden] { display: none; }',
			self::source( 'assets/admin.css' )
		);
	}
}
