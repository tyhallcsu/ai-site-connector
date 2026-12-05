<?php
/**
 * Unit tests for AI_Site_Connector_Connection_Pack_Token.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ConnectionPackTokenTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-connection-pack-token.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function stored() {
		return array(
			'user_id'   => 5,
			'uuid'      => 'uuid-test',
			'pack'      => array( 'application_password' => 'TEST_FAKE_KEY' ),
			'minted_at' => time(),
		);
	}

	public function test_mint_stores_only_a_hash_of_the_token_with_the_ttl(): void {
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'TESTFAKETOKEN' ) );
		WP_Mock::userFunction(
			'set_site_transient',
			array(
				'times'  => 1,
				'args'   => array(
					\AI_Site_Connector_Connection_Pack_Token::TRANSIENT_PRE . hash( 'sha256', 'TESTFAKETOKEN' ),
					\WP_Mock\Functions::type( 'array' ),
					\AI_Site_Connector_Connection_Pack_Token::TTL_SECONDS,
				),
				'return' => true,
			)
		);
		$this->assertSame( 'TESTFAKETOKEN', \AI_Site_Connector_Connection_Pack_Token::mint( 5, 'uuid-test', array( 'x' => 1 ) ) );
	}

	public function test_consume_returns_the_pack_when_this_request_deletes_it(): void {
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => $this->stored() ) );
		WP_Mock::userFunction( 'delete_site_transient', array( 'times' => 1, 'return' => true ) );
		$pack = \AI_Site_Connector_Connection_Pack_Token::consume( 'TESTFAKETOKEN' );
		$this->assertSame( array( 'application_password' => 'TEST_FAKE_KEY' ), $pack );
	}

	public function test_consume_refuses_when_a_concurrent_request_already_deleted_it(): void {
		// QA-13: both requests read the pack; only the delete winner may return it.
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => $this->stored() ) );
		WP_Mock::userFunction( 'delete_site_transient', array( 'times' => 1, 'return' => false ) );
		$res = \AI_Site_Connector_Connection_Pack_Token::consume( 'TESTFAKETOKEN' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'pack_token_invalid', $res->get_error_code() );
	}

	public function test_consume_refuses_a_missing_or_expired_token(): void {
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => false ) );
		WP_Mock::userFunction( 'delete_site_transient', array( 'times' => 0 ) );
		$res = \AI_Site_Connector_Connection_Pack_Token::consume( 'TESTFAKETOKEN' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'pack_token_invalid', $res->get_error_code() );
	}

	public function test_consume_refuses_an_empty_token(): void {
		$res = \AI_Site_Connector_Connection_Pack_Token::consume( '' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'pack_token_missing', $res->get_error_code() );
	}
}
