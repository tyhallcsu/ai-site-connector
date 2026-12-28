<?php
/**
 * R57UX-05: the page tabs and the Overview grid fit a 320px viewport (a
 * phone, or 1280px at 400% zoom) without sideways scroll (WCAG 1.4.10).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminReflowR57uxTest extends TestCase {

	/**
	 * Body of the first rule whose selector is exactly $selector.
	 */
	private static function rule_body( string $selector ): string {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.css' );
		$re  = '/(?:^|[}\s])' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/';
		return preg_match( $re, $css, $m ) ? $m[1] : '';
	}

	public function test_tabs_wrap_inside_their_group(): void {
		$body = self::rule_body( '.ai-site-connector-wrap .asc-nav-group' );
		$this->assertNotSame( '', $body, 'tab group rule missing' );
		$this->assertMatchesRegularExpression( '/flex-wrap:\s*wrap\b/', $body );
	}

	public function test_grid_columns_never_exceed_the_container(): void {
		$body = self::rule_body( '.ai-site-connector-wrap .asc-grid' );
		$this->assertNotSame( '', $body, 'grid rule missing' );
		$this->assertMatchesRegularExpression( '/minmax\(\s*min\(\s*320px\s*,\s*100%\s*\)\s*,\s*1fr\s*\)/', $body );
	}
}
