<?php
/**
 * Credentialed loopback TLS regression coverage (SEC-14).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class DiagnosticsAuthTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php';
		WP_Mock::userFunction( 'rest_url', array( 'return' => 'https://example.com/wp-json/wp/v2/users/me' ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_auth_probe_verifies_tls_and_does_not_retry_certificate_errors(): void {
		WP_Mock::userFunction(
			'wp_remote_get',
			array(
				'times'  => 1,
				'return' => function ( $url, $args ) {
					$this->assertSame( 'https://example.com/wp-json/wp/v2/users/me', $url );
					$this->assertTrue( $args['sslverify'] );
					$this->assertSame( 'Basic ' . base64_encode( 'test_user:TEST_FAKE_KEY' ), $args['headers']['Authorization'] );
					return new \WP_Error( 'http_request_failed', 'Certificate verification failed.' );
				},
			)
		);
		$result = \AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
		$this->assertSame( 'fail', $result['status'] );
		$this->assertSame( 'http_request_failed', $result['code'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $result['hint'] );
	}
}
