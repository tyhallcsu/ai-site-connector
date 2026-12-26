<?php
/**
 * R44UX-02: the "%d characters" limits for the webhook secret and the API
 * Explorer query go through _n() so translators get every plural form.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminPluralsR44UX02Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-api-explorer.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * The plural (second) literal of every _n() call in a file, keyed by the
	 * singular (first) literal; plus every first literal of the non-plural
	 * gettext calls.
	 *
	 * @param string $relative Path from the plugin root.
	 * @return array{plural: array<string, string>, single: array<int, string>}
	 */
	private static function gettext_calls( string $relative ): array {
		$tokens = token_get_all( (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative ) );
		$single = array( '__', '_e', '_x', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' );
		$out    = array(
			'plural' => array(),
			'single' => array(),
		);
		$n      = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] ) {
				continue;
			}
			$name = $tokens[ $i ][1];
			if ( '_n' !== $name && ! in_array( $name, $single, true ) ) {
				continue;
			}
			$lits  = array();
			$depth = 0;
			for ( $k = $i + 1; $k < $n && count( $lits ) < 2; $k++ ) {
				$t = $tokens[ $k ];
				if ( '(' === $t ) {
					$depth++;
				} elseif ( ')' === $t || ( 1 === $depth && ',' === $t && '_n' !== $name ) ) {
					break;
				} elseif ( 1 === $depth && is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
					$lits[] = stripcslashes( substr( $t[1], 1, -1 ) );
				} elseif ( 0 === $depth && ! ( is_array( $t ) && T_WHITESPACE === $t[0] ) ) {
					break;
				}
			}
			if ( '_n' === $name && 2 === count( $lits ) ) {
				$out['plural'][ $lits[0] ] = $lits[1];
			} elseif ( '_n' !== $name && $lits ) {
				$out['single'][] = $lits[0];
			}
		}
		return $out;
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function limit_strings(): array {
		return array(
			'secret minimum'    => array(
				'includes/admin/class-admin-audit.php',
				'At least %d character. "Generate secret" fills in a random 64-character secret: copy it to your receiver before saving.',
				'At least %d characters. "Generate secret" fills in a random 64-character secret: copy it to your receiver before saving.',
			),
			'weak secret'       => array(
				'includes/admin/class-admin-audit.php',
				'The current webhook secret is shorter than %d character, so its signatures can be forged by brute force. Deliveries are still signed with it; replace it with a longer secret.',
				'The current webhook secret is shorter than %d characters, so its signatures can be forged by brute force. Deliveries are still signed with it; replace it with a longer secret.',
			),
			'explorer query max' => array(
				'includes/class-api-explorer.php',
				'Query arguments must be at most %d character.',
				'Query arguments must be at most %d characters.',
			),
		);
	}

	/**
	 * @dataProvider limit_strings
	 */
	public function test_limit_text_has_plural_forms( string $file, string $singular, string $plural ): void {
		$calls = self::gettext_calls( $file );
		$this->assertArrayHasKey( $singular, $calls['plural'], 'Wrap the limit text in _n().' );
		$this->assertSame( $plural, $calls['plural'][ $singular ] );
		$this->assertNotContains( $plural, $calls['single'], 'The plural form must not also be a fixed __() string.' );
	}

	public function test_oversized_query_error_uses_the_plural_form_and_the_limit(): void {
		WP_Mock::userFunction(
			'_n',
			array(
				'return' => static function ( $single, $plural, $number ) {
					return 1 === (int) $number ? $single : $plural;
				},
			)
		);
		$max = \AI_Site_Connector_API_Explorer::MAX_QUERY_LENGTH;
		$err = \AI_Site_Connector_API_Explorer::parse_query( 'a=' . str_repeat( 'x', $max ) );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 'Query arguments must be at most ' . $max . ' characters.', $err->get_error_message() );
	}
}
