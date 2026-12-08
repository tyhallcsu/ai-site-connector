<?php
/**
 * Static source checks for the audit digest and the export bundle.
 *
 * - QAL-13: no dead "weekly" schedule shim (WordPress 5.4+ ships it).
 * - QAL-14: each translators comment lists every placeholder of its string.
 * - QAL-15: the digest does not force a From header.
 * - QAL-26: export-bundle error messages go through __().
 *
 * Behavior is covered by tests/integration/test-audit-digest.php and
 * tests/integration/test-export-bundle.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class DigestExportSourceTest extends TestCase {

	private static function source( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/' . $file );
	}

	public function test_digest_has_no_dead_weekly_schedule_shim(): void {
		$src = self::source( 'class-audit-digest.php' );
		$this->assertStringNotContainsString( 'wp_get_schedules(', $src );
		$this->assertStringNotContainsString( 'register_weekly_schedule', $src );
		$this->assertStringNotContainsString( 'cron_schedules', $src );
	}

	public function test_digest_does_not_force_a_from_header(): void {
		$this->assertDoesNotMatchRegularExpression( "/['\"]From:/i", self::source( 'class-audit-digest.php' ) );
	}

	public function test_export_bundle_messages_are_translatable(): void {
		$src = self::source( 'class-export-bundle.php' );
		// Every sprintf() format string is a __() call, never a raw literal.
		$this->assertDoesNotMatchRegularExpression( "/sprintf\\(\\s*['\"]/", $src );
		$this->assertStringContainsString( "__( 'max_items must be between 1 and %d.', 'ai-site-connector' )", $src );
		$this->assertStringContainsString( "__( 'Unknown section(s): %s.', 'ai-site-connector' )", $src );
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public function translator_files(): array {
		return array(
			'audit digest'  => array( 'class-audit-digest.php' ),
			'export bundle' => array( 'class-export-bundle.php' ),
		);
	}

	/**
	 * @dataProvider translator_files
	 */
	public function test_translator_comments_match_placeholders( string $file ): void {
		$src = self::source( $file );
		$n   = preg_match_all( "#/\\*\\s*translators:(.*?)\\*/\\s*(?:sprintf\\(\\s*)?(?:_[_nx]|esc_html__|esc_attr__)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'#s", $src, $m, PREG_SET_ORDER );
		$this->assertGreaterThan( 0, $n, 'no translators comments found' );
		foreach ( $m as $match ) {
			$comment = $match[1];
			$string  = $match[2];
			preg_match_all( '/%(\d+)\$[a-z]/', $string, $numbered );
			$placeholders = $numbered[1]
				? count( array_unique( $numbered[1] ) )
				: preg_match_all( '/%[a-z]/', str_replace( '%%', '', $string ) );
			preg_match_all( '/(?:^|[,.;]\s*)(\d+):/', trim( $comment ), $listed );
			$described = $listed[1] ? count( $listed[1] ) : (int) (bool) preg_match( '/%[a-z]:/', $comment );
			$this->assertSame( $placeholders, $described, "{$file}: translators comment does not match \"{$string}\"" );
			if ( $listed[1] ) {
				$this->assertSame( range( 1, count( $listed[1] ) ), array_map( 'intval', $listed[1] ), "{$file}: translators numbering for \"{$string}\"" );
			}
		}
	}
}
