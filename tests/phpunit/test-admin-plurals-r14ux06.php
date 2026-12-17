<?php
/**
 * R14UX-06: counts use _n() instead of "(s)" or a fixed plural, sentences
 * are whole translatable strings instead of glued fragments, and the
 * "Next send" / "Next scheduled prune" times read "in ..." or "overdue".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminPluralsR14UX06Test extends TestCase {

	const NOW = 1800000000;

	/**
	 * "(s)" strings that stay as they are: a REST error message pinned by
	 * other tests (see test-review-digest-export-source.php).
	 */
	const PAREN_S_ALLOWED = array( 'Unknown section(s): %s.' );

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		WP_Mock::userFunction(
			'human_time_diff',
			array(
				'return' => static function ( $from, $to ) {
					return abs( $to - $from ) . ' secs';
				},
			)
		);
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $name, $fallback = false ) {
					return $fallback;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_date',
			array(
				'return' => static function ( $format, $ts ) {
					return 'D' . $ts;
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_next_run_in_the_future_reads_in(): void {
		$this->assertSame( 'in 300 secs (D' . ( self::NOW + 300 ) . ')', \AI_Site_Connector_Admin_Audit::next_run_time( self::NOW + 300, self::NOW ) );
	}

	public function test_overdue_next_run_says_so(): void {
		$this->assertSame(
			'overdue since D' . ( self::NOW - 600 ) . '; runs on the next WP-Cron request',
			\AI_Site_Connector_Admin_Audit::next_run_time( self::NOW - 600, self::NOW )
		);
	}

	/**
	 * Every gettext string literal (first argument; both forms of _n()) in
	 * the plugin sources.
	 *
	 * @return array<int, array{file:string, line:int, text:string}>
	 */
	private static function gettext_literals(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array( $root . '/ai-site-connector.php' );
		foreach ( array( '/includes/*.php', '/includes/rest/*.php', '/includes/admin/*.php' ) as $pattern ) {
			$files = array_merge( $files, glob( $root . $pattern ) ?: array() );
		}
		$calls = array( '__', '_e', '_x', '_ex', '_n', '_nx', 'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x' );
		$out   = array();
		foreach ( $files as $file ) {
			$tokens = token_get_all( (string) file_get_contents( $file ) );
			$n      = count( $tokens );
			for ( $i = 0; $i < $n; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || ! in_array( $tokens[ $i ][1], $calls, true ) ) {
					continue;
				}
				$args  = 0 === strpos( $tokens[ $i ][1], '_n' ) ? 2 : 1;
				$depth = 0;
				$found = 0;
				for ( $k = $i + 1; $k < $n && $found < $args; $k++ ) {
					$t = $tokens[ $k ];
					if ( '(' === $t ) {
						$depth++;
					} elseif ( ')' === $t ) {
						break;
					} elseif ( 1 === $depth && is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
						$out[] = array(
							'file' => substr( $file, strlen( $root ) + 1 ),
							'line' => $t[2],
							'text' => stripcslashes( substr( $t[1], 1, -1 ) ),
						);
						++$found;
					} elseif ( 0 === $depth && ! ( is_array( $t ) && T_WHITESPACE === $t[0] ) ) {
						break; // Not a call.
					}
				}
			}
		}
		return $out;
	}

	public function test_gettext_literals_are_found(): void {
		$this->assertGreaterThan( 500, count( self::gettext_literals() ) );
	}

	public function test_no_paren_s_plurals(): void {
		$bad = array();
		foreach ( self::gettext_literals() as $lit ) {
			if ( false !== strpos( $lit['text'], '(s)' ) && ! in_array( $lit['text'], self::PAREN_S_ALLOWED, true ) ) {
				$bad[] = $lit['file'] . ':' . $lit['line'] . ' ' . $lit['text'];
			}
		}
		$this->assertSame( array(), $bad, "Use _n() for counts, not \"(s)\":\n" . implode( "\n", $bad ) );
	}

	public function test_no_sentence_fragments_ending_in_a_space(): void {
		$bad = array();
		foreach ( self::gettext_literals() as $lit ) {
			if ( '' !== $lit['text'] && ' ' === substr( $lit['text'], -1 ) ) {
				$bad[] = $lit['file'] . ':' . $lit['line'] . ' "' . $lit['text'] . '"';
			}
		}
		$this->assertSame( array(), $bad, "Put the whole sentence in one string with a sprintf() placeholder:\n" . implode( "\n", $bad ) );
	}

	/**
	 * The fixed plurals R14UX-06 found now have a singular form.
	 */
	public function test_listed_counts_have_singular_forms(): void {
		$texts = array_column( self::gettext_literals(), 'text' );
		foreach ( array(
			'%d route',
			'Cache purge complete: %1$d purged, %2$d skipped, %3$d warning.',
			'Audit log entries older than %d day are auto-pruned daily.',
			'The most recent %d row is always kept for debugging.',
			'Audit retention saved: %d day.',
			'Releases are offered once they are %d hour old (AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS)',
			'REST test failed: %s',
			'Live sign-in check skipped: %s',
		) as $expected ) {
			$this->assertContains( $expected, $texts );
		}
		foreach ( $texts as $text ) {
			$this->assertStringNotContainsString( 'Passwords were saved with an older "MCP (all tools)" preset and lacks', $text );
		}
	}
}
