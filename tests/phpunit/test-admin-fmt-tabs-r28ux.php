<?php
/**
 * R28UX-03: the selected connection-format tab is marked by more than a
 * 1.13:1 background shift (WCAG 1.4.11), and still stands out in
 * forced-colours / Windows High Contrast mode.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminFmtTabsR28uxTest extends TestCase {

	private static function css(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.css' );
	}

	/**
	 * Body of the first rule whose selector is exactly $selector, searched in $css.
	 */
	private static function rule_body( string $css, string $selector ): string {
		$re = '/(?:^|[}\s])' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/';
		return preg_match( $re, $css, $m ) ? $m[1] : '';
	}

	private static function forced_colors_block( string $css ): string {
		$start = strpos( $css, '@media (forced-colors: active)' );
		if ( false === $start ) {
			return '';
		}
		$open  = strpos( $css, '{', $start );
		$depth = 0;
		$len   = strlen( $css );
		for ( $i = $open; $i < $len; $i++ ) {
			if ( '{' === $css[ $i ] ) {
				++$depth;
			} elseif ( '}' === $css[ $i ] && 0 === --$depth ) {
				return substr( $css, $open + 1, $i - $open - 1 );
			}
		}
		return '';
	}

	public function test_selected_tab_has_a_non_colour_bar_indicator(): void {
		$body = self::rule_body( self::css(), '.ai-site-connector-wrap .asc-fmt-tab[aria-selected="true"]' );
		$this->assertNotSame( '', $body, 'selected-tab rule missing' );
		$this->assertMatchesRegularExpression( '/box-shadow:\s*inset\s+0\s+3px\s+0\s+#2271b1/', $body );
	}

	public function test_unselected_tab_has_no_bar(): void {
		$body = self::rule_body( self::css(), '.ai-site-connector-wrap .asc-fmt-tab' );
		$this->assertNotSame( '', $body );
		$this->assertStringNotContainsString( 'box-shadow', $body );
	}

	public function test_forced_colors_marks_the_selected_tab(): void {
		$block = self::forced_colors_block( self::css() );
		$this->assertNotSame( '', $block, 'forced-colors block missing' );
		$body = self::rule_body( $block, '.ai-site-connector-wrap .asc-fmt-tab[aria-selected="true"]' );
		$this->assertNotSame( '', $body, 'forced-colors block does not style the selected tab' );
		$this->assertMatchesRegularExpression( '/border:\s*3px\s+solid\s+Highlight/', $body );
	}
}
