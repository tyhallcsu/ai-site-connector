<?php
/**
 * Unit tests for AI_Site_Connector_Secret_Box (SEC-11, UX-19).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class SecretBoxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		WP_Mock::userFunction( 'wp_salt', array( 'return' => 'TEST_FAKE_SALT' ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_round_trip_returns_the_value(): void {
		$value  = array( 'application_password' => 'TEST_FAKE_KEY', 'n' => 3 );
		$sealed = \AI_Site_Connector_Secret_Box::seal( $value, 'ctx' );
		$this->assertStringStartsWith( \AI_Site_Connector_Secret_Box::PREFIX, $sealed );
		$this->assertSame( $value, \AI_Site_Connector_Secret_Box::open( $sealed, 'ctx' ) );
	}

	public function test_sealed_value_holds_no_plaintext(): void {
		$sealed = \AI_Site_Connector_Secret_Box::seal( array( 'application_password' => 'TEST_FAKE_KEY' ), 'ctx' );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $sealed );
		$this->assertStringNotContainsString( 'application_password', $sealed );
	}

	public function test_a_different_context_cannot_open_it(): void {
		$sealed = \AI_Site_Connector_Secret_Box::seal( array( 'x' => 'TEST_FAKE_KEY' ), 'pack-token|A' );
		$this->assertNull( \AI_Site_Connector_Secret_Box::open( $sealed, 'pack-token|B' ) );
	}

	public function test_tampered_or_foreign_input_is_refused(): void {
		$sealed   = \AI_Site_Connector_Secret_Box::seal( array( 'x' => 'TEST_FAKE_KEY' ), 'ctx' );
		$raw      = hex2bin( substr( $sealed, strlen( \AI_Site_Connector_Secret_Box::PREFIX ) ) );
		$raw[30]  = chr( ord( $raw[30] ) ^ 1 );
		$tampered = \AI_Site_Connector_Secret_Box::PREFIX . bin2hex( $raw );
		$this->assertNull( \AI_Site_Connector_Secret_Box::open( $tampered, 'ctx' ) );
		$this->assertNull( \AI_Site_Connector_Secret_Box::open( 'not sealed', 'ctx' ) );
		$this->assertNull( \AI_Site_Connector_Secret_Box::open( \AI_Site_Connector_Secret_Box::PREFIX . 'abcd', 'ctx' ) );
		$this->assertNull( \AI_Site_Connector_Secret_Box::open( \AI_Site_Connector_Secret_Box::PREFIX . 'zz', 'ctx' ) );
		$this->assertNull( \AI_Site_Connector_Secret_Box::open( null, 'ctx' ) );
	}

	public function test_each_seal_uses_a_fresh_nonce(): void {
		$a = \AI_Site_Connector_Secret_Box::seal( array( 'x' => 1 ), 'ctx' );
		$b = \AI_Site_Connector_Secret_Box::seal( array( 'x' => 1 ), 'ctx' );
		$this->assertNotSame( $a, $b );
	}
}
