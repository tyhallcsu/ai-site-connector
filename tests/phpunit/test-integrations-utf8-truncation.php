<?php
/**
 * R5API-27: ACF and WooCommerce string truncation cuts on a UTF-8 character
 * boundary (mb_strcut) instead of a raw byte substr(), and keeps the
 * [truncated] marker.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class IntegrationsUtf8TruncationTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-integrations.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * A string whose MAX_STRING byte boundary falls inside a 3-byte character.
	 */
	private static function straddling_text() {
		// One ASCII byte, then 3-byte characters: byte MAX_STRING (20000) is mid-character.
		return 'a' . str_repeat( '€', 8000 );
	}

	public function test_acf_field_value_is_cut_on_a_character_boundary() {
		$text = self::straddling_text();
		$row  = \AI_Site_Connector_Integrations::field_row(
			array(
				'name'  => 'notes',
				'label' => 'Notes',
				'type'  => 'textarea',
				'key'   => 'field_1',
				'value' => $text,
			)
		);
		$value = $row['value'];
		$this->assertStringEndsWith( '[truncated]', $value );
		$this->assertTrue( mb_check_encoding( $value, 'UTF-8' ), 'truncated ACF value is valid UTF-8' );
		$body = substr( $value, 0, -strlen( '[truncated]' ) );
		$this->assertLessThanOrEqual( \AI_Site_Connector_Integrations::MAX_STRING, strlen( $body ) );
		$this->assertSame( 0, strpos( $text, $body ), 'truncated value is a prefix of the original' );
		$this->assertNotFalse( json_encode( $row ), 'row stays JSON-encodable' );
	}

	public function test_nested_acf_value_is_cut_on_a_character_boundary() {
		$row = \AI_Site_Connector_Integrations::field_row(
			array(
				'name'  => 'group',
				'type'  => 'group',
				'value' => array( 'inner' => self::straddling_text() ),
			)
		);
		$this->assertTrue( mb_check_encoding( $row['value']['inner'], 'UTF-8' ) );
		$this->assertStringEndsWith( '[truncated]', $row['value']['inner'] );
	}

	public function test_product_text_bound_is_utf8_safe_and_short_text_untouched() {
		$method = new \ReflectionMethod( \AI_Site_Connector_Integrations::class, 'bounded' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$cut = $method->invoke( null, self::straddling_text() );
		$this->assertTrue( mb_check_encoding( $cut, 'UTF-8' ), 'truncated product text is valid UTF-8' );
		$this->assertStringEndsWith( '[truncated]', $cut );
		$this->assertSame( 'a' . str_repeat( '€', 6666 ) . '[truncated]', $cut );

		$this->assertSame( 'Kaffee ☕', $method->invoke( null, 'Kaffee ☕' ) );
	}
}
