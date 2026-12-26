<?php
/**
 * R39QA-01: keep_unchanged_markup_for_ai() (R38SEC-01, classic content)
 * finds the end of each stored run kses would alter with one forward scan.
 * It used to rescan the growing run from its start for every token added
 * to it, so a large inline script, or a tag that never closes, took
 * seconds to minutes and could stop an AI client saving the post at all.
 *
 * kses is faked here (strips script/iframe tags and on* attributes, and
 * encodes a bare '&'): the tokenizer, not kses, is under test. The real
 * kses runs in tests/integration/test-security-r38sec-review-r5.php and
 * -r6.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WP_Mock;

class SecurityR38secKeepMarkupTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_filter_post_kses' )->andReturnUsing(
			static function ( $html ) {
				$html = (string) preg_replace( '#</?(?:script|iframe)\b[^>]*>?#i', '', (string) $html );
				$html = (string) preg_replace( '#\son[a-z]+\s*=\s*("[^"]*"?|\'[^\']*\'?|[^\s>]*)#i', '', $html );
				return (string) preg_replace( '/&(?![a-z]+;|#[0-9]+;)/i', '&amp;', $html );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Stored runs kses would alter, as [ joined run => times stored ].
	 *
	 * @param string $old Stored content.
	 * @return array<string,int>
	 */
	private function atoms( string $old ): array {
		$split = new ReflectionMethod( \AI_Site_Connector_Permissions::class, 'kses_tokens' );
		$atoms = new ReflectionMethod( \AI_Site_Connector_Permissions::class, 'unfiltered_atoms' );
		if ( PHP_VERSION_ID < 80100 ) {
			$split->setAccessible( true );
			$atoms->setAccessible( true );
		}
		$out = array();
		foreach ( $atoms->invoke( null, $split->invoke( null, $old ) ) as $group ) {
			foreach ( $group['runs'] as $key => $atom ) {
				$this->assertSame( (string) $key, implode( '', $atom['tokens'] ), 'A run is keyed by its bytes (R41QA-01).' );
				$this->assertContains( count( $atom['tokens'] ), $group['lens'] );
				$out[ implode( '', $atom['tokens'] ) ] = $atom['left'];
			}
		}
		return $out;
	}

	/**
	 * About 100 KB of JavaScript full of '<', '>' and '=>', each of which
	 * is a kses token boundary.
	 */
	private function big_script_body(): string {
		$line = "const f = (a, b) => a < b ? a : b; if (x > 1 && y < 2) { z = '<b>' + q; }\n";
		return str_repeat( $line, (int) ceil( 100000 / strlen( $line ) ) );
	}

	public function test_large_stored_script_is_kept_quickly(): void {
		$script = '<script>' . $this->big_script_body() . '</script>';
		$old    = '<p>Intro &amp; more</p>' . $script . '<p>Outro</p>';
		$new    = '<p>Intro &amp; changed</p>' . $script . '<p>Outro</p>';
		$start  = microtime( true );
		$out    = \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $new );
		$took   = microtime( true ) - $start;
		$this->assertSame( $new, $out, 'The unchanged admin script is kept byte for byte.' );
		$this->assertLessThan( 3.0, $took, 'A 100 KB stored script must not be rescanned per token (R39QA-01).' );
	}

	public function test_unterminated_script_tag_is_not_kept_and_is_quick(): void {
		// '<script src=x />' opens a script body that never ends: nothing
		// after it is plain text, so no run is kept.
		$tail  = str_repeat( '<p class="c">a => b < c & d</p>', 4000 );
		$old   = '<p>Intro</p><script src=x />' . $tail;
		$new   = '<p>Changed</p><script src=x />' . $tail;
		$start = microtime( true );
		$this->assertSame( array(), $this->atoms( $old ) );
		$out  = \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $new );
		$took = microtime( true ) - $start;
		$this->assertStringNotContainsString( '<script', $out );
		$this->assertLessThan( 3.0, $took, 'A run that never ends must be scanned once, not once per token (R39QA-01).' );
	}

	public function test_unclosed_quoted_attribute_is_not_kept_and_is_quick(): void {
		$tail  = str_repeat( 'x > y < z & ', 8000 );
		$old   = '<p>Intro</p><a onclick="go(' . $tail;
		$start = microtime( true );
		$this->assertSame( array(), $this->atoms( $old ) );
		$this->assertLessThan( 3.0, microtime( true ) - $start );
	}

	public function test_many_comments_are_scanned_once_each(): void {
		// Comments kses alters (real kses rewrites "--" inside one; the
		// fake here strips on*=) and no "--!>" anywhere: each comment must
		// not search to the end of the content.
		$old   = str_repeat( '<!-- a onx=1 -->', 40000 ) . '<p onclick="z">t</p>';
		$start = microtime( true );
		$this->assertSame(
			array(
				'<!-- a onx=1 -->' => 40000,
				'<p onclick="z">'  => 1,
			),
			$this->atoms( $old )
		);
		$this->assertLessThan( 3.0, microtime( true ) - $start, 'Comment ends must not be searched to the end of the content (R39QA-01).' );
	}

	public function test_comment_ends_at_the_first_terminator(): void {
		// kses reads this as one comment token; a browser ends the comment
		// at "--!>" and is back in text at the token's end, so it is kept.
		$html = '<!-- x --!> <p onclick="z">t</p> -->';
		$this->assertSame( array( $html => 1 ), $this->atoms( $html ) );
		// A comment that never ends keeps nothing from it on.
		$this->assertSame( array( '<p onclick="y">' => 1 ), $this->atoms( '<p onclick="y">s</p><!-- x <p onclick="z">t</p>' ) );
	}

	public function test_r5_tag_with_gt_in_attribute_runs_to_its_real_end(): void {
		$old = '<p>Intro</p><button onclick="if(a>b)go()">Go</button><p>Outro</p>';
		$this->assertSame( array( '<button onclick="if(a>b)go()">' => 1 ), $this->atoms( $old ) );
		// The AI client keeps the first kses token and writes its own attribute.
		$evil = '<p>Intro</p><button onclick="if(a>0)" onmouseover="alert(1)" <br>Go</button><p>Outro</p>';
		$this->assertStringNotContainsString( 'onmouseover', \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $evil ) );
	}

	public function test_r6_double_escaped_script_runs_to_the_real_end_tag(): void {
		$script = "<script><!--\ndocument.write(\"<script src='https://example.test/TEST_FAKE.js'></script>\");\n//--></script>";
		$old    = '<p>Intro</p>' . $script . '<p>Outro</p>';
		$this->assertSame( array( $script => 1 ), $this->atoms( $old ) );
		$evil = str_replace( "\");\n//--", '");alert(1);//--', $old );
		$this->assertStringNotContainsString( '<script>', \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $evil ) );
	}

	public function test_repeated_and_separate_runs_are_counted(): void {
		$old = '<iframe src="a"></iframe><p>x &amp; y</p><iframe src="a"></iframe><p onclick="z">t</p>';
		$this->assertSame(
			array(
				'<iframe src="a"></iframe>' => 2,
				'<p onclick="z">'           => 1,
			),
			$this->atoms( $old )
		);
	}

	/**
	 * WP_Mock records every faked kses call: run apart so 20000 of them
	 * do not add to the whole suite's peak memory.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_many_distinct_scripts_are_matched_quickly(): void {
		// R41QA-01: 20000 inline scripts with different bodies all share
		// the first token '<script>' and are all 3 tokens long. Each one
		// must be found with a hash lookup, not by scanning every stored
		// script with the same first token (about K^2/2 comparisons).
		$scripts = '';
		for ( $n = 0; $n < 20000; ++$n ) {
			$scripts .= '<script>var v' . $n . ' = ' . $n . ';</script>';
		}
		$old   = '<p>Intro</p>' . $scripts . '<p>Outro</p>';
		$new   = '<p>Changed</p>' . $scripts . '<p>Outro</p>';
		$start = microtime( true );
		$out   = \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $new );
		$took  = microtime( true ) - $start;
		$this->assertSame( $new, $out, 'Every unchanged admin script is kept byte for byte.' );
		$this->assertLessThan( 3.0, $took, 'Distinct stored runs under one first token must not be scanned linearly (R41QA-01).' );
	}

	public function test_longest_stored_run_wins_and_each_is_kept_once(): void {
		// Two runs under the first token '<script>' with different token
		// counts: the whole element wins, both are kept, and a run is kept
		// no more often than it is stored.
		$long  = '<script>if (a < b && c > d) go();</script>';
		$short = '<script>x();</script>';
		$split = new ReflectionMethod( \AI_Site_Connector_Permissions::class, 'kses_tokens' );
		if ( PHP_VERSION_ID < 80100 ) {
			$split->setAccessible( true );
		}
		$this->assertCount( 5, $split->invoke( null, $long ) );
		$this->assertCount( 3, $split->invoke( null, $short ) );
		$old = '<p>a</p>' . $long . $short . '<p>b</p>';
		$this->assertSame(
			array(
				$long  => 1,
				$short => 1,
			),
			$this->atoms( $old )
		);
		$new = '<p>a</p>' . $short . $long . $short . '<p>b</p>';
		$out = \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $new );
		$this->assertSame( '<p>a</p>' . $short . $long . 'x();<p>b</p>', $out );
	}

	/**
	 * About 4 MB of content: run apart so it does not add to the whole
	 * suite's peak memory.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_long_run_that_is_used_up_does_not_slow_later_matches(): void {
		// A stored script 30002 tokens long, then 10000 short ones before
		// 4 MB of text. Once the long one is kept (or if the client
		// changed it), trying its length at every later '<script>' must
		// not copy the next 30002 tokens, text included, to build a
		// lookup key (R41QA-01 review).
		$long  = '<script>' . str_repeat( 'x<b>', 15000 ) . '</script>';
		$short = '<script>x();</script>';
		$old   = $long . str_repeat( $short, 10000 ) . str_repeat( 'a', 4000000 ) . str_repeat( $short, 1000 );
		$new   = '<p>Changed</p>' . $old;
		$start = microtime( true );
		$out   = \AI_Site_Connector_Permissions::keep_unchanged_markup_for_ai( $old, $new );
		$took  = microtime( true ) - $start;
		$this->assertSame( $new, $out );
		$this->assertLessThan( 1.5, $took, 'A used-up long run must not be looked up by copying its length in bytes (R41QA-01).' );
	}
}
