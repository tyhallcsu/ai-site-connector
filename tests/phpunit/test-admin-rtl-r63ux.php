<?php
/**
 * R63UX-03: on RTL admin pages code stays left to right and the layout
 * mirrors, without a separate RTL stylesheet.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminRtlR63uxTest extends TestCase {

	/**
	 * Every rule in admin.css as [ selector, [ property, value ][] ], without comments.
	 */
	private static function rules(): array {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.css' );
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER );
		$rules = array();
		foreach ( $matches as $m ) {
			$declarations = array();
			foreach ( array_filter( array_map( 'trim', explode( ';', $m[2] ) ) ) as $declaration ) {
				$declarations[] = array_map( 'trim', explode( ':', $declaration, 2 ) );
			}
			$rules[] = array( trim( $m[1] ), $declarations );
		}
		return $rules;
	}

	/**
	 * Declarations of the first rule whose selector is exactly $selector.
	 */
	private static function rule( string $selector ): array {
		foreach ( self::rules() as $rule ) {
			if ( $rule[0] === $selector ) {
				return array_column( $rule[1], 1, 0 );
			}
		}
		return array();
	}

	/**
	 * @dataProvider code_selectors
	 */
	public function test_code_is_always_left_to_right( string $selector ): void {
		$rule = self::rule( $selector );
		$this->assertSame( 'ltr', $rule['direction'] ?? '' );
		$this->assertSame( 'left', $rule['text-align'] ?? '' );
	}

	public static function code_selectors(): array {
		return array(
			'snippets'        => array( '.ai-site-connector-wrap .asc-codeblock' ),
			'audit meta JSON' => array( '.ai-site-connector-wrap .asc-audit-details pre' ),
		);
	}

	public function test_translated_cache_warnings_follow_the_page_direction(): void {
		$rule = self::rule( '.ai-site-connector-wrap .asc-kv .asc-codeblock' );
		$this->assertSame( 'inherit', $rule['direction'] ?? '' );
		$this->assertSame( 'start', $rule['text-align'] ?? '' );
	}

	public function test_layout_uses_no_physical_sides(): void {
		$rules = self::rules();
		$this->assertGreaterThan( 50, count( $rules ), 'admin.css was not parsed' );
		$found = array();
		foreach ( $rules as $rule ) {
			$is_code = 'ltr' === ( array_column( $rule[1], 1, 0 )['direction'] ?? '' );
			foreach ( $rule[1] as list( $property, $value ) ) {
				if ( self::is_physical( $property, $value, $is_code ) ) {
					$found[] = "{$rule[0]} { {$property}: {$value} }";
				}
			}
		}
		$this->assertSame( array(), $found, 'use logical properties (margin-inline-start, text-align: start, ...)' );
	}

	/**
	 * Whether a declaration treats the left and right sides differently.
	 */
	private static function is_physical( string $property, string $value, bool $is_code ): bool {
		if ( preg_match( '/(^|-)(left|right)(-|$)/', $property ) ) {
			return true;
		}
		if ( in_array( $property, array( 'text-align', 'float', 'clear' ), true ) ) {
			return ! $is_code && in_array( $value, array( 'left', 'right' ), true );
		}
		$parts = preg_split( '/\s+/', $value );
		if ( in_array( $property, array( 'margin', 'padding', 'inset', 'border-width', 'border-style', 'border-color' ), true ) ) {
			// top right bottom left.
			return 4 === count( $parts ) && $parts[1] !== $parts[3];
		}
		if ( 'border-radius' === $property && count( $parts ) > 1 ) {
			// top-left top-right bottom-right bottom-left, with CSS's defaults for omitted corners.
			$top_right    = $parts[1];
			$bottom_right = $parts[2] ?? $parts[0];
			$bottom_left  = $parts[3] ?? $top_right;
			return $parts[0] !== $top_right || $bottom_right !== $bottom_left;
		}
		return false;
	}
}
